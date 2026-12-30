<?php

namespace Renatomaldonado\LaravelSqsConsume\Executer;

use Illuminate\Queue\Jobs\SqsJob;
use Illuminate\Queue\SqsQueue;

class QueueSqs extends SqsQueue
{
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
     * Receives one message from a queue and wraps it in a job for that queue's handler.
     *
     * The handler is looked up by the URL name, then by the configured name, so a connection suffix keeps
     * matching unsuffixed keys.
     *
     * @param  string|null  $queue
     * @param  int|null  $waitTime
     * @return \Illuminate\Contracts\Queue\Job|null
     */
    private function executeQueue(?string $queue, ?int $waitTime)
    {
        $url = $this->getQueue($queue);

        $response = $this->sqs->receiveMessage(array_filter([
            'QueueUrl' => $url,
            'AttributeNames' => ['ApproximateReceiveCount'],
            'WaitTimeSeconds' => $waitTime,
            'VisibilityTimeout' => $this->consumerOptions['visibility_timeout'] ?? null,
        ], fn ($value) => $value !== null));

        if (isset($response['Messages']) && count($response['Messages']) > 0) {
            $handlers = $this->container['config']->get('sqs-consumer.handlers');

            $class = $handlers[basename($url)]
                ?? $handlers[basename($queue ?: $this->default)]
                ?? $this->container['config']->get('sqs-consumer.default-handler');

            $response = $this->modifyPayload($response['Messages'][0], $class);

            return new SqsJob($this->container, $this->sqs, $response, $this->connectionName, $url);
        }

        return null;
    }
}
