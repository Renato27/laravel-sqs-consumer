<?php

namespace Renatomaldonado\LaravelSqsConsume\Executer;

use Illuminate\Queue\Jobs\SqsJob;
use Illuminate\Queue\SqsQueue;
use Renatomaldonado\LaravelSqsConsume\Contracts\SqsPayload;
use ReflectionMethod;
use ReflectionNamedType;
use Throwable;

class QueueSqs extends SqsQueue
{
    /**
     * Sole key of a retry payload, holding the original message body as a string.
     */
    public const RETRY_BODY_KEY = 'sqs-consumer.raw-body';

    /**
     * Invalid messages one poll may reject before giving control back, so the worker still sees quit and restart.
     */
    private const MAX_REJECTIONS_PER_POLL = 10;

    /**
     * SQS accepts at most 100 message attributes, so a full message is sent without OriginalMessageId.
     */
    private const MAX_MESSAGE_ATTRIBUTES = 100;

    /**
     * Per-connection consumer options: wait_time (long poll seconds), visibility_timeout (seconds a received
     * message stays hidden) and queues (overrides the global sqs-consumer.queues list).
     *
     * @var array
     */
    protected $consumerOptions = [];

    /**
     * Position in the configured list of the queue to poll next. It lives as long as the worker process.
     *
     * @var int
     */
    protected $nextQueue = 0;

    /**
     * @param array $options
     * @return $this
     */
    public function setConsumerOptions(array $options)
    {
        $this->consumerOptions = $options;

        return $this;
    }

    /**
     * @return array
     */
    public function getConsumerOptions()
    {
        return $this->consumerOptions;
    }

    /**
     * Pops from the requested queue, or rotates the configured list when the default queue is asked for.
     *
     * The cursor moves before each receive so a throwing queue is not retried first, and once more after an idle
     * sweep. All polls of a sweep but the last send an explicit 0s wait, so an empty queue does not delay the ones
     * after it; omitting it would apply the queue's own ReceiveMessageWaitTimeSeconds.
     *
     * @param  string|null  $queue
     * @return \Illuminate\Contracts\Queue\Job|null
     */
    public function pop($queue = null)
    {
        $queues = $this->consumerOptions['queues'] ?? $this->container['config']->get('sqs-consumer.queues');
        $waitTime = $this->consumerOptions['wait_time'] ?? null;

        if (empty($queues) || ($queue && $queue !== $this->default)) {
            return $this->executeQueue($queue, $waitTime);
        }

        $queues = array_values($queues);
        $count = count($queues);

        for ($poll = 1; $poll <= $count; $poll++) {
            $name = $queues[$this->nextQueue % $count];
            $this->nextQueue = ($this->nextQueue + 1) % $count;

            $job = $this->executeQueue($name, $poll === $count ? $waitTime : 0);

            if (! is_null($job)) {
                return $job;
            }
        }

        $this->nextQueue = ($this->nextQueue + 1) % $count;

        return null;
    }

    /**
     * Sends a payload to the queue, unwrapping the retry marker so the original message body is what is sent.
     *
     * @param  string  $payload
     * @param  string|null  $queue
     * @param  array  $options
     * @return mixed
     */
    public function pushRaw($payload, $queue = null, array $options = [])
    {
        $decoded = json_decode($payload, true);

        if (is_array($decoded) && array_keys($decoded) === [self::RETRY_BODY_KEY] && is_string($decoded[self::RETRY_BODY_KEY])) {
            $payload = $decoded[self::RETRY_BODY_KEY];
        }

        return parent::pushRaw($payload, $queue, $options);
    }

    /**
     * @param string|array $payload
     * @param string $class
     * @return array
     */
    private function modifyPayload($payload, $class)
    {
        if (!is_array($payload)) $payload = json_decode($payload, true);

        $body = json_decode($payload['Body'], true);

        $body = [
            'job' => $class . '@handle',
            'data' => $body ?? $payload['Body'],
            'uuid' => $payload['MessageId']
        ];

        $payload['Body'] = json_encode($body);

        return $payload;
    }

    /**
     * Receives the next message of a queue and wraps it in a job for that queue's handler.
     *
     * With a DTO typed handler and a dead-letter queue the DTO is built here, not when the job runs: the worker
     * deletes a job that fails on its last try, so it would never reach the dead-letter queue. Receives after a
     * rejection do not wait, so rejections cannot add up to several long polls.
     *
     * @param  string|null  $queue
     * @param  int|null  $waitTime
     * @return \Illuminate\Contracts\Queue\Job|null
     */
    private function executeQueue(?string $queue, ?int $waitTime)
    {
        $url = $this->getQueue($queue);
        $class = $this->configuredFor('handlers', $url, $queue)
            ?? $this->container['config']->get('sqs-consumer.default-handler');
        $payloadType = $this->payloadType($class);
        $deadLetterQueue = $payloadType ? $this->configuredFor('dead-letter-queues', $url, $queue) : null;
        $deadLetterUrl = $deadLetterQueue ? $this->getQueue($deadLetterQueue) : null;

        $request = array_filter([
            'QueueUrl' => $url,
            'AttributeNames' => $deadLetterUrl ? ['ApproximateReceiveCount', 'MessageGroupId'] : ['ApproximateReceiveCount'],
            'MessageAttributeNames' => $deadLetterUrl ? ['All'] : null,
            'WaitTimeSeconds' => $waitTime,
            'VisibilityTimeout' => $this->consumerOptions['visibility_timeout'] ?? null,
        ], fn ($value) => $value !== null);

        for ($rejections = 0; $rejections < self::MAX_REJECTIONS_PER_POLL; $rejections++) {
            $response = $this->sqs->receiveMessage($request);

            if (! isset($response['Messages']) || count($response['Messages']) === 0) {
                return null;
            }

            $message = $response['Messages'][0];
            $arguments = [$this->container, $this->sqs, $this->modifyPayload($message, $class), $this->connectionName, $url];

            if (! $payloadType) {
                return new SqsJob(...$arguments);
            }

            $job = new TypedSqsJob(...$arguments);

            if (! $deadLetterUrl) {
                return $job->setPayloadResolver(fn ($data) => $payloadType::fromPayload($data));
            }

            try {
                $payload = $payloadType::fromPayload($job->payload()['data']);
            } catch (Throwable $e) {
                $this->deadLetter($message, $url, $deadLetterUrl, $e);
                $request['WaitTimeSeconds'] = 0;

                continue;
            }

            return $job->setPayloadResolver(fn () => $payload);
        }

        return null;
    }

    /**
     * Gets a queue's entry of a per-queue config map, by the URL name and then by the configured name.
     *
     * @param  string  $key
     * @param  string  $url
     * @param  string|null  $queue
     * @return string|null
     */
    private function configuredFor(string $key, string $url, ?string $queue)
    {
        $map = $this->container['config']->get("sqs-consumer.$key");

        return $map[basename($url)] ?? $map[basename($queue ?: $this->default)] ?? null;
    }

    /**
     * Gets the SqsPayload class the handler's second parameter asks for, if any.
     *
     * @param  string|null  $class
     * @return string|null
     */
    private function payloadType(?string $class)
    {
        if (! $class || ! method_exists($class, 'handle')) {
            return null;
        }

        $parameter = (new ReflectionMethod($class, 'handle'))->getParameters()[1] ?? null;
        $type = $parameter?->getType();

        return $type instanceof ReflectionNamedType && is_subclass_of($type->getName(), SqsPayload::class)
            ? $type->getName()
            : null;
    }

    /**
     * Moves an invalid message, as received, to the dead-letter queue.
     *
     * It is deleted only after the send succeeded; a failed send escapes and the message becomes visible again.
     *
     * @param  array  $message
     * @param  string  $url
     * @param  string  $deadLetterUrl
     * @param  \Throwable  $exception
     * @return void
     */
    private function deadLetter(array $message, string $url, string $deadLetterUrl, Throwable $exception)
    {
        $attributes = array_map(
            fn ($attribute) => array_intersect_key($attribute, array_flip(['DataType', 'StringValue', 'BinaryValue'])),
            $message['MessageAttributes'] ?? []
        );

        if (count($attributes) < self::MAX_MESSAGE_ATTRIBUTES) {
            $attributes += ['OriginalMessageId' => ['DataType' => 'String', 'StringValue' => $message['MessageId']]];
        }

        $this->sqs->sendMessage(array_filter([
            'QueueUrl' => $deadLetterUrl,
            'MessageBody' => $message['Body'],
            'MessageAttributes' => $attributes,
            'MessageGroupId' => $message['Attributes']['MessageGroupId'] ?? null,
            'MessageDeduplicationId' => str_ends_with($deadLetterUrl, '.fifo') ? $message['MessageId'] : null,
        ], fn ($value) => $value !== null));

        $this->container->make('log')->warning('Invalid SQS message sent to the dead-letter queue.', [
            'queue' => $url,
            'dead_letter_queue' => $deadLetterUrl,
            'message_id' => $message['MessageId'],
            'exception' => get_class($exception) . ': ' . $exception->getMessage() . ' at ' . $exception->getFile() . ':' . $exception->getLine(),
        ]);

        $this->sqs->deleteMessage(['QueueUrl' => $url, 'ReceiptHandle' => $message['ReceiptHandle']]);
    }
}
