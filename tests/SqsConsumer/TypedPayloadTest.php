<?php

namespace SqsConsumer;

use Illuminate\Config\Repository;
use Illuminate\Container\Container;
use Illuminate\Contracts\Queue\Job;
use Illuminate\Queue\Connectors\ConnectorInterface;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Queue\Jobs\SqsJob;
use Illuminate\Queue\WorkerOptions;
use InvalidArgumentException;
use Mockery;
use Renatomaldonado\LaravelSqsConsume\Contracts\SqsPayload;
use Renatomaldonado\LaravelSqsConsume\Executer\QueueSqs;
use Renatomaldonado\LaravelSqsConsume\Tests\TestCase;
use RuntimeException;

class OrderDto implements SqsPayload
{
    public static int $built = 0;

    public static mixed $received = null;

    public function __construct(public int $id)
    {
    }

    public static function fromPayload(mixed $data): static
    {
        self::$built++;
        self::$received = $data;

        if (! is_array($data) || ! isset($data['id'])) {
            throw new InvalidArgumentException('Missing id.');
        }

        return new static($data['id']);
    }
}

class TypedHandler
{
    public static array $handled = [];

    public function handle(Job $job, OrderDto $order): void
    {
        self::$handled[] = $order;
    }
}

class UntypedHandler
{
    public function handle(Job $job, $data): void
    {
    }
}

class TypedPayloadTest extends TestCase
{
    private array $calls = [];

    private array $requests = [];

    protected function setUp(): void
    {
        parent::setUp();
        OrderDto::$built = 0;
        OrderDto::$received = null;
        TypedHandler::$handled = [];
    }

    private function message(string $body, array $extra = []): array
    {
        return $extra + [
            'MessageId' => 'id-1',
            'ReceiptHandle' => 'receipt-1',
            'Body' => $body,
            'Attributes' => ['ApproximateReceiveCount' => '1'],
        ];
    }

    private function mockSqs(array $messages, bool $sendFails = false): void
    {
        $this->sqsClient->shouldReceive('receiveMessage')->andReturnUsing(function (array $args) use (&$messages) {
            $this->requests[] = $args;

            return ['Messages' => $messages ? [array_shift($messages)] : []];
        });
        $this->sqsClient->shouldReceive('sendMessage')->andReturnUsing(function (array $args) use ($sendFails) {
            $this->calls[] = ['send', $args];

            if ($sendFails) {
                throw new RuntimeException('send failed');
            }
        });
        $this->sqsClient->shouldReceive('deleteMessage')->andReturnUsing(function (array $args) {
            $this->calls[] = ['delete', $args];
        });
    }

    private function queue(
        array $deadLetters = ['orders' => 'orders-dlq'],
        string $handler = TypedHandler::class,
        string $name = 'orders',
        string $suffix = ''
    ): QueueSqs {
        $container = new Container();
        $container->instance('config', new Repository([
            'sqs-consumer' => [
                'queues' => [],
                'handlers' => [$name => $handler],
                'default-handler' => 'job-default',
                'dead-letter-queues' => $deadLetters,
            ],
        ]));
        $container->instance('log', new class($this->calls) {
            public function __construct(private array &$calls)
            {
            }

            public function warning(string $message, array $context = []): void
            {
                $this->calls[] = ['log', $context, $message];
            }
        });

        $queue = new QueueSqs($this->sqsClient, $name, '', $suffix);
        $queue->setContainer($container);

        return $queue;
    }

    private function sequence(): array
    {
        return array_column($this->calls, 0);
    }

    public function testTheHandlerReceivesTheDtoBuiltOnce()
    {
        $this->mockSqs([$this->message('{"id":7}')]);

        $this->queue()->pop()->fire();

        $this->assertSame(7, TypedHandler::$handled[0]->id);
        $this->assertSame(1, OrderDto::$built);
        $this->assertSame([], $this->calls);
    }

    public function testAnInvalidMessageIsSentToTheDeadLetterQueueAsReceivedAndDeleted()
    {
        $this->mockSqs([$this->message('{ "nope": 10.0 }', ['MessageAttributes' => [
            'tenant' => ['DataType' => 'String', 'StringValue' => 'a', 'StringListValues' => []],
            'blob' => ['DataType' => 'Binary', 'BinaryValue' => 'b'],
        ]])]);

        $this->assertNull($this->queue()->pop());

        $this->assertSame([
            'QueueUrl' => '/orders-dlq',
            'MessageBody' => '{ "nope": 10.0 }',
            'MessageAttributes' => [
                'tenant' => ['DataType' => 'String', 'StringValue' => 'a'],
                'blob' => ['DataType' => 'Binary', 'BinaryValue' => 'b'],
                'OriginalMessageId' => ['DataType' => 'String', 'StringValue' => 'id-1'],
            ],
        ], $this->calls[0][1]);
        $this->assertSame(['QueueUrl' => '/orders', 'ReceiptHandle' => 'receipt-1'], end($this->calls)[1]);
        $this->assertSame([], TypedHandler::$handled);
    }

    public function testTheMessageIsDeletedOnlyAfterItWasSent()
    {
        $this->mockSqs([$this->message('{}')]);

        $this->queue()->pop();

        $this->assertSame(['send', 'log', 'delete'], $this->sequence());
    }

    public function testAFailedSendEscapesAndKeepsTheMessage()
    {
        $this->mockSqs([$this->message('{}')], true);

        try {
            $this->queue()->pop();
            $this->fail('The send error must reach the worker.');
        } catch (RuntimeException $e) {
            $this->assertSame('send failed', $e->getMessage());
        }

        $this->assertSame(['send'], $this->sequence());
    }

    public function testAFifoDeadLetterQueueGetsTheGroupAndDeduplicationIds()
    {
        $this->mockSqs([$this->message('{}', ['Attributes' => ['ApproximateReceiveCount' => '1', 'MessageGroupId' => 'g1']])]);

        $this->queue(['orders.fifo' => 'orders-dlq.fifo'], TypedHandler::class, 'orders.fifo')->pop();

        $this->assertSame('g1', $this->calls[0][1]['MessageGroupId']);
        $this->assertSame('id-1', $this->calls[0][1]['MessageDeduplicationId']);
    }

    public function testAStandardDeadLetterQueueGetsNoDeduplicationId()
    {
        $this->mockSqs([$this->message('{}')]);

        $this->queue()->pop();

        $this->assertArrayNotHasKey('MessageDeduplicationId', $this->calls[0][1]);
        $this->assertArrayNotHasKey('MessageGroupId', $this->calls[0][1]);
    }

    public function testAMessageWithAHundredAttributesIsStillSentWithoutTheOriginalId()
    {
        $attributes = [];

        foreach (range(1, 100) as $i) {
            $attributes["a$i"] = ['DataType' => 'String', 'StringValue' => 'v'];
        }

        $this->mockSqs([$this->message('{}', ['MessageAttributes' => $attributes])]);

        $this->queue()->pop();

        $this->assertSame($attributes, $this->calls[0][1]['MessageAttributes']);
    }

    public function testANonJsonBodyReachesTheDtoAsAString()
    {
        $this->mockSqs([$this->message('plain text')]);

        $this->queue()->pop();

        $this->assertSame('plain text', OrderDto::$received);
        $this->assertSame('plain text', $this->calls[0][1]['MessageBody']);
    }

    public function testATypeErrorFromTheDtoCountsAsInvalid()
    {
        $this->mockSqs([$this->message('{"id":"seven"}')]);

        $this->assertNull($this->queue()->pop());

        $this->assertSame(['send', 'log', 'delete'], $this->sequence());
    }

    public function testWithoutADeadLetterQueueTheFailureHappensWhenTheJobFires()
    {
        $this->mockSqs([$this->message('{}')]);

        $job = $this->queue([])->pop();

        $this->assertSame(0, OrderDto::$built);
        $this->assertSame(['ApproximateReceiveCount'], $this->requests[0]['AttributeNames']);
        $this->assertArrayNotHasKey('MessageAttributeNames', $this->requests[0]);

        try {
            $job->fire();
            $this->fail('An invalid payload must fail the job.');
        } catch (InvalidArgumentException $e) {
            $this->assertSame([], $this->calls);
        }
    }

    public function testAnEmptyDeadLetterQueueNameMeansNone()
    {
        $this->mockSqs([$this->message('{}')]);

        $this->assertNotNull($this->queue(['orders' => ''])->pop());
        $this->assertSame([], $this->calls);
    }

    public function testAnUntypedHandlerKeepsTheRequestAndThePlainJob()
    {
        $this->mockSqs([$this->message('{}')]);

        $job = $this->queue(['orders' => 'orders-dlq'], UntypedHandler::class)->pop();

        $this->assertSame(SqsJob::class, get_class($job));
        $this->assertSame([['QueueUrl' => '/orders', 'AttributeNames' => ['ApproximateReceiveCount']]], $this->requests);
    }

    public function testATypedQueueWithADeadLetterQueueAsksForTheAttributes()
    {
        $this->mockSqs([]);

        $this->queue()->pop();

        $this->assertSame([[
            'QueueUrl' => '/orders',
            'AttributeNames' => ['ApproximateReceiveCount', 'MessageGroupId'],
            'MessageAttributeNames' => ['All'],
        ]], $this->requests);
    }

    public function testTheNextValidMessageIsReturnedByTheSamePop()
    {
        $this->mockSqs([$this->message('{}'), $this->message('{"id":2}', ['MessageId' => 'id-2'])]);

        $queue = $this->queue()->setConsumerOptions(['wait_time' => 20]);

        $this->assertSame('id-2', $queue->pop()->getJobId());
        $this->assertSame([20, 0], array_column($this->requests, 'WaitTimeSeconds'));
    }

    public function testAPopRejectsAtMostTenMessages()
    {
        $this->mockSqs(array_fill(0, 12, $this->message('{}')));

        $this->assertNull($this->queue()->pop());

        $this->assertCount(10, $this->requests);
        $this->assertCount(30, $this->calls);
    }

    public function testTheSuffixAppliesToTheLookupAndTheDeadLetterQueue()
    {
        $this->mockSqs([$this->message('{}')]);

        $this->queue(suffix: '-staging')->pop();

        $this->assertSame('/orders-dlq-staging', $this->calls[0][1]['QueueUrl']);
    }

    public function testTheRejectionIsLoggedWithoutTheBody()
    {
        $ignoreArgs = ini_set('zend.exception_ignore_args', '0');
        $this->mockSqs([$this->message('SECRET99 plain text body'), $this->message('{"secret":"do-not-log"}')]);

        try {
            $this->queue()->pop();
        } finally {
            ini_set('zend.exception_ignore_args', $ignoreArgs);
        }

        $logs = array_values(array_filter($this->calls, fn ($call) => $call[0] === 'log'));
        $this->assertCount(2, $logs);

        foreach ($logs as [, $context, $text]) {
            $this->assertSame(['queue', 'dead_letter_queue', 'message_id', 'exception'], array_keys($context));
            $this->assertSame(['/orders', '/orders-dlq', 'id-1'], array_slice(array_values($context), 0, 3));

            $written = $text . implode(' ', array_map('strval', $context));
            $this->assertStringNotContainsString('do-not-log', $written);
            $this->assertStringNotContainsString('SECRET99', $written);
            $this->assertStringContainsString('InvalidArgumentException: Missing id. at ' . __FILE__ . ':', $context['exception']);
        }
    }

    public function testTheWorkerStillDeadLettersAMessageReceivedTooManyTimes()
    {
        $this->mockSqs([$this->message('{}', ['Attributes' => ['ApproximateReceiveCount' => '5']])]);
        $this->app['config']->set('cache.default', 'array');
        $this->app['config']->set('sqs-consumer', [
            'queues' => [],
            'handlers' => ['orders' => TypedHandler::class],
            'default-handler' => 'job-default',
            'dead-letter-queues' => ['orders' => 'orders-dlq'],
        ]);

        $connector = Mockery::mock(ConnectorInterface::class);
        $connector->shouldReceive('connect')->andReturn(new QueueSqs($this->sqsClient, 'orders'));
        $this->app['queue']->extend('sqs-consumer', fn () => $connector);

        $failed = 0;
        $this->app['events']->listen(JobFailed::class, function () use (&$failed) {
            $failed++;
        });

        $this->app->make('queue.worker')->runNextJob('sqs-consumer', 'orders', new WorkerOptions(sleep: 0, maxTries: 1));

        $this->assertSame(['send', 'delete'], $this->sequence());
        $this->assertSame(0, $failed);
        $this->assertSame([], TypedHandler::$handled);
    }
}
