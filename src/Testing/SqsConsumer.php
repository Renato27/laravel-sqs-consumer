<?php

namespace Renatomaldonado\LaravelSqsConsume\Testing;

use Aws\CommandInterface;
use Aws\Result;
use GuzzleHttp\Promise\Create;
use LogicException;
use PHPUnit\Framework\Assert;

class SqsConsumer
{
    /**
     * Raw bodies still to be delivered, by queue URL name.
     *
     * @var array
     */
    private $pending = [];

    /**
     * Number of deleted messages, by queue URL name.
     *
     * @var array
     */
    private $deleted = [];

    /**
     * Number of sent messages, by queue URL name.
     *
     * @var array
     */
    private $sent = [];

    /**
     * Messages delivered so far, which makes each id and receipt handle unique.
     *
     * @var int
     */
    private $delivered = 0;

    /**
     * Keeps the name of the faked connection; instances are made by fake().
     *
     * @param  string  $connection
     */
    private function __construct(private string $connection)
    {
    }

    /**
     * Replaces the connection's SQS service with an in-memory one holding the given raw message bodies.
     *
     * It must run before the connection is first resolved, otherwise the real client stays in use.
     *
     * @param  array  $messages
     * @param  string  $connection
     * @return self
     *
     * @throws \LogicException
     */
    public static function fake(array $messages = [], string $connection = 'sqs-consumer'): self
    {
        if (app('queue')->connected($connection)) {
            throw new LogicException("Queue connection [{$connection}] is already resolved: call SqsConsumer::fake() first.");
        }

        $fake = new self($connection);
        $config = config("queue.connections.{$connection}") ?? [];

        unset($config['token'], $config['profile'], $config['credentials'], $config['credential_cache'], $config['http_handler'], $config['transport_sharing']);

        config(["queue.connections.{$connection}" => array_merge($config, [
            'driver' => ($config['driver'] ?? null) ?: 'sqs-consumer',
            'region' => ($config['region'] ?? null) ?: 'us-east-1',
            'prefix' => ($config['prefix'] ?? null) ?: 'https://sqs.us-east-1.amazonaws.com/000000000000',
            'key' => 'fake',
            'secret' => 'fake',
            'handler' => $fake,
        ])]);

        foreach ($messages as $queue => $bodies) {
            $fake->pending[$fake->name($queue)] = array_values($bodies);
        }

        return $fake;
    }

    /**
     * Asserts how many messages were deleted from a queue.
     *
     * @param  string  $queue
     * @param  int  $times
     * @return void
     */
    public function assertDeleted(string $queue, int $times = 1): void
    {
        $count = $this->deleted[$this->name($queue)] ?? 0;

        Assert::assertSame($times, $count, "Expected {$times} message(s) deleted from queue [{$queue}], got {$count}.");
    }

    /**
     * Asserts how many messages were sent to a queue.
     *
     * @param  string  $queue
     * @param  int  $times
     * @return void
     */
    public function assertSentTo(string $queue, int $times = 1): void
    {
        $count = $this->sent[$this->name($queue)] ?? 0;

        Assert::assertSame($times, $count, "Expected {$times} message(s) sent to queue [{$queue}], got {$count}.");
    }

    /**
     * Answers an SQS command as the AWS SDK's HTTP handler.
     *
     * @param  \Aws\CommandInterface  $command
     * @return \GuzzleHttp\Promise\PromiseInterface
     *
     * @throws \LogicException
     */
    public function __invoke(CommandInterface $command)
    {
        $queue = basename($command['QueueUrl'] ?? '');

        $result = match ($command->getName()) {
            'ReceiveMessage' => $this->receive($queue),
            'DeleteMessage' => $this->count($this->deleted, $queue),
            'SendMessage' => $this->count($this->sent, $queue) + [
                'MessageId' => 'fake-sent-' . $this->sent[$queue],
                'MD5OfMessageBody' => md5($command['MessageBody']),
            ],
            'ChangeMessageVisibility' => [],
            default => throw new LogicException("SqsConsumer::fake() does not support the {$command->getName()} command."),
        };

        return Create::promiseFor(new Result($result));
    }

    /**
     * Gets the URL name the connection gives a queue, prefix and suffix applied.
     *
     * @param  string  $queue
     * @return string
     */
    private function name(string $queue)
    {
        return basename(app('queue')->connection($this->connection)->getQueue($queue));
    }

    /**
     * Delivers the next pending message of a queue, once.
     *
     * @param  string  $queue
     * @return array
     */
    private function receive(string $queue)
    {
        if (empty($this->pending[$queue])) {
            return [];
        }

        $body = array_shift($this->pending[$queue]);
        $id = ++$this->delivered;

        return ['Messages' => [[
            'MessageId' => "fake-message-{$id}",
            'ReceiptHandle' => "fake-receipt-{$id}",
            'Body' => $body,
            'MD5OfBody' => md5($body),
            'Attributes' => ['ApproximateReceiveCount' => '1'],
        ]]];
    }

    /**
     * Adds one to a queue's counter.
     *
     * @param  array  $counter
     * @param  string  $queue
     * @return array
     */
    private function count(array &$counter, string $queue)
    {
        $counter[$queue] = ($counter[$queue] ?? 0) + 1;

        return [];
    }
}
