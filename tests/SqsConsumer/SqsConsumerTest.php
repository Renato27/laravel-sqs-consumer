<?php

namespace SqsConsumer;

use Aws\CommandInterface;
use Aws\Result;
use GuzzleHttp\Promise\Create;
use Illuminate\Container\Container;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionProperty;
use Renatomaldonado\LaravelSqsConsume\Executer\Connector;
use Renatomaldonado\LaravelSqsConsume\Executer\QueueSqs;
use Renatomaldonado\LaravelSqsConsume\Tests\TestCase;
use RuntimeException;

class SqsConsumerTest extends TestCase
{
    private function message(string $messageId = 'bc065409-fe1b-59c2-b17c-0e056cd19d5d'): array
    {
        return [
            'Body' => json_encode([
                'MessageId' => $messageId,
                'TopicArn' => 'arn:aws:sqs',
                'Subject' => 'Subject#action',
                'Message' => '',
            ]),
            'MessageId' => $messageId,
        ];
    }

    private function container(array $config): Container
    {
        $container = new Container();
        $container->instance('config', new \Illuminate\Config\Repository($config));

        return $container;
    }

    public function testWillPopMessageOffQueue()
    {
        $message = $this->message();

        $this->sqsClient->shouldReceive('receiveMessage')->once()->andReturn([
            'Messages' => [$message],
        ]);

        $queue = new QueueSqs($this->sqsClient, 'default_queue');
        $queue->setContainer($this->container([
            'sqs-consumer' => [
                'queues' => [],
                'handlers' => [],
                'default-handler' => 'job-default',
            ],
        ]));

        $job = $queue->pop();

        $this->assertNotNull($job);
        $rawBody = json_decode($job->getRawBody(), true);
        $this->assertSame('bc065409-fe1b-59c2-b17c-0e056cd19d5d', $rawBody['uuid']);
        $this->assertSame('job-default@handle', $rawBody['job']);
    }

    public function testReturnsNullWhenQueueHasNoMessages()
    {
        $this->sqsClient->shouldReceive('receiveMessage')->once()->andReturn([
            'Messages' => [],
        ]);

        $queue = new QueueSqs($this->sqsClient, 'default_queue');
        $queue->setContainer($this->container([
            'sqs-consumer' => [
                'queues' => [],
                'handlers' => [],
                'default-handler' => 'job-default',
            ],
        ]));

        $this->assertNull($queue->pop());
    }

    public function testIteratesConfiguredQueuesUntilMessageIsFound()
    {
        $message = $this->message();

        $this->sqsClient->shouldReceive('receiveMessage')
            ->with(['QueueUrl' => '/queue-one', 'AttributeNames' => ['ApproximateReceiveCount'], 'WaitTimeSeconds' => 0])
            ->once()
            ->andReturn(['Messages' => []]);

        $this->sqsClient->shouldReceive('receiveMessage')
            ->with(['QueueUrl' => '/queue-two', 'AttributeNames' => ['ApproximateReceiveCount']])
            ->once()
            ->andReturn(['Messages' => [$message]]);

        $queue = new QueueSqs($this->sqsClient, 'default_queue');
        $queue->setContainer($this->container([
            'sqs-consumer' => [
                'queues' => ['queue-one', 'queue-two'],
                'handlers' => ['queue-two' => 'queue-two-job'],
                'default-handler' => 'job-default',
            ],
        ]));

        $job = $queue->pop();

        $this->assertNotNull($job);
        $rawBody = json_decode($job->getRawBody(), true);
        $this->assertSame('queue-two-job@handle', $rawBody['job']);
    }

    public function testReturnsNullWhenNoConfiguredQueueHasMessages()
    {
        $this->sqsClient->shouldReceive('receiveMessage')
            ->twice()
            ->andReturn(['Messages' => []]);

        $queue = new QueueSqs($this->sqsClient, 'default_queue');
        $queue->setContainer($this->container([
            'sqs-consumer' => [
                'queues' => ['queue-one', 'queue-two'],
                'handlers' => [],
                'default-handler' => 'job-default',
            ],
        ]));

        $this->assertNull($queue->pop());
    }

    public function testFallsBackToDefaultHandlerForUnmappedQueue()
    {
        $message = $this->message();

        $this->sqsClient->shouldReceive('receiveMessage')->once()->andReturn([
            'Messages' => [$message],
        ]);

        $queue = new QueueSqs($this->sqsClient, 'some-unmapped-queue');
        $queue->setContainer($this->container([
            'sqs-consumer' => [
                'queues' => [],
                'handlers' => ['other-queue' => 'other-job'],
                'default-handler' => 'job-default',
            ],
        ]));

        $job = $queue->pop();
        $rawBody = json_decode($job->getRawBody(), true);

        $this->assertSame('job-default@handle', $rawBody['job']);
    }

    public function testLongPollsAndHidesTheMessageWhenConfigured()
    {
        $this->sqsClient->shouldReceive('receiveMessage')
            ->with([
                'QueueUrl' => '/default_queue',
                'AttributeNames' => ['ApproximateReceiveCount'],
                'WaitTimeSeconds' => 20,
                'VisibilityTimeout' => 900,
            ])
            ->once()
            ->andReturn(['Messages' => []]);

        $queue = new QueueSqs($this->sqsClient, 'default_queue');
        $queue->setConsumerOptions(['wait_time' => 20, 'visibility_timeout' => 900]);
        $queue->setContainer($this->container([
            'sqs-consumer' => ['queues' => [], 'handlers' => [], 'default-handler' => 'job-default'],
        ]));

        $this->assertNull($queue->pop());
    }

    public function testConnectionQueuesOverrideTheGlobalList()
    {
        $this->sqsClient->shouldReceive('receiveMessage')
            ->with(['QueueUrl' => '/own-queue', 'AttributeNames' => ['ApproximateReceiveCount']])
            ->once()
            ->andReturn(['Messages' => [$this->message()]]);

        $queue = new QueueSqs($this->sqsClient, 'default_queue');
        $queue->setConsumerOptions(['queues' => ['own-queue']]);
        $queue->setContainer($this->container([
            'sqs-consumer' => [
                'queues' => ['global-queue'],
                'handlers' => ['own-queue' => 'own-job'],
                'default-handler' => 'job-default',
            ],
        ]));

        $rawBody = json_decode($queue->pop()->getRawBody(), true);

        $this->assertSame('own-job@handle', $rawBody['job']);
    }

    public function testConnectorPassesTheConsumerOptions()
    {
        $queue = (new Connector())->connect([
            'key' => 'k', 'secret' => 's', 'region' => 'eu-west-1', 'queue' => 'q',
            'wait_time' => 20, 'visibility_timeout' => 900, 'queues' => ['a', 'b'],
        ]);

        $this->assertSame(['wait_time' => 20, 'visibility_timeout' => 900, 'queues' => ['a', 'b']], $queue->getConsumerOptions());
    }

    private function queue(array $queues, array $options = [], array $handlers = [], string $default = 'default_queue'): QueueSqs
    {
        $queue = new QueueSqs($this->sqsClient, $default);
        $queue->setConsumerOptions($options);
        $queue->setContainer($this->container([
            'sqs-consumer' => ['queues' => $queues, 'handlers' => $handlers, 'default-handler' => 'job-default'],
        ]));

        return $queue;
    }

    private function recordReceives(array &$calls, array $full = [], array $broken = []): void
    {
        $this->sqsClient->shouldReceive('receiveMessage')->andReturnUsing(
            function (array $args) use (&$calls, $full, $broken) {
                $calls[] = [$args['QueueUrl'], $args['WaitTimeSeconds'] ?? null];

                if (in_array($args['QueueUrl'], $broken)) {
                    throw new RuntimeException('broken queue');
                }

                return ['Messages' => in_array($args['QueueUrl'], $full) ? [$this->message()] : []];
            }
        );
    }

    public function testTheConnectionDefaultQueueNamePollsTheConfiguredList()
    {
        $calls = [];
        $this->recordReceives($calls);

        $this->queue(['one', 'two'])->pop('default_queue');

        $this->assertSame(['/one', '/two'], array_column($calls, 0));
    }

    public function testAnotherQueueNamePollsOnlyThatQueue()
    {
        $calls = [];
        $this->recordReceives($calls);

        $this->queue(['one', 'two'], ['wait_time' => 20])->pop('high');

        $this->assertSame([['/high', 20]], $calls);
    }

    public function testBusyQueuesTakeTurns()
    {
        $calls = [];
        $this->recordReceives($calls, ['/one', '/two']);
        $queue = $this->queue([5 => 'one', 9 => 'two']);

        $queue->pop();
        $queue->pop();
        $queue->pop();

        $this->assertSame(['/one', '/two', '/one'], array_column($calls, 0));
    }

    public function testAThrowingQueueIsNotRetriedFirst()
    {
        $calls = [];
        $this->recordReceives($calls, ['/two'], ['/one']);
        $queue = $this->queue(['one', 'two']);

        try {
            $queue->pop();
            $this->fail('The receive error must reach the worker.');
        } catch (RuntimeException $e) {
            $this->assertSame('broken queue', $e->getMessage());
        }

        $this->assertNotNull($queue->pop());
        $this->assertSame(['/one', '/two'], array_column($calls, 0));
    }

    public function testOnlyTheLastPollOfASweepWaitsAndIdleSweepsShiftTheStart()
    {
        $calls = [];
        $this->recordReceives($calls);
        $queue = $this->queue(['one', 'two'], ['wait_time' => 20]);

        $queue->pop();
        $queue->pop();

        $this->assertSame([['/one', 0], ['/two', 20], ['/two', 0], ['/one', 20]], $calls);
    }

    public function testASingleQueueListKeepsTheConfiguredWaitTime()
    {
        $calls = [];
        $this->recordReceives($calls);

        $this->queue(['one'], ['wait_time' => 20])->pop();
        $this->queue(['one'])->pop();

        $this->assertSame([['/one', 20], ['/one', null]], $calls);
    }

    /**
     * @dataProvider suffixedQueues
     */
    #[DataProvider('suffixedQueues')]
    public function testASuffixedQueueFindsTheUnsuffixedHandler(string $name, string $url, array $list)
    {
        $calls = [];
        $this->recordReceives($calls, [$url]);

        $queue = new QueueSqs($this->sqsClient, $name, '', '-staging');
        $queue->setContainer($this->container([
            'sqs-consumer' => ['queues' => $list, 'handlers' => [$name => 'orders-job'], 'default-handler' => 'job-default'],
        ]));

        $this->assertSame('orders-job@handle', json_decode($queue->pop()->getRawBody(), true)['job']);
    }

    public static function suffixedQueues(): array
    {
        return [
            'standard' => ['orders', '/orders-staging', []],
            'fifo' => ['orders.fifo', '/orders-staging.fifo', []],
            'listed' => ['orders', '/orders-staging', ['orders']],
        ];
    }

    public function testAHandlerForTheSuffixedNameWins()
    {
        $calls = [];
        $this->recordReceives($calls, ['/orders-staging']);

        $queue = new QueueSqs($this->sqsClient, 'orders', '', '-staging');
        $queue->setContainer($this->container([
            'sqs-consumer' => [
                'queues' => [],
                'handlers' => ['orders' => 'orders-job', 'orders-staging' => 'staging-job'],
                'default-handler' => 'job-default',
            ],
        ]));

        $this->assertSame('staging-job@handle', json_decode($queue->pop()->getRawBody(), true)['job']);
    }

    private function connect(array $config): QueueSqs
    {
        return (new Connector())->connect($config + ['region' => 'eu-west-1', 'queue' => 'q']);
    }

    public function testConnectorKeepsTheLaravelConnectionOptions()
    {
        $queue = $this->connect([
            'key' => 'k', 'secret' => 's', 'token' => 't',
            'prefix' => 'https://sqs.eu-west-1.amazonaws.com/1', 'suffix' => '-staging', 'after_commit' => true,
        ]);

        $this->assertSame('t', $queue->getSqs()->getCredentials()->wait()->getSecurityToken());
        $this->assertSame('https://sqs.eu-west-1.amazonaws.com/1/q-staging', $queue->getQueue(null));

        $afterCommit = new ReflectionProperty($queue, 'dispatchAfterCommit');
        $this->assertTrue($afterCommit->getValue($queue));
    }

    public function testEmptyKeyAndSecretFallBackToTheDefaultCredentialChain()
    {
        $previous = [getenv('AWS_ACCESS_KEY_ID'), getenv('AWS_SECRET_ACCESS_KEY')];
        putenv('AWS_ACCESS_KEY_ID=from-env');
        putenv('AWS_SECRET_ACCESS_KEY=from-env-secret');

        try {
            $credentials = $this->connect(['key' => '', 'secret' => ''])->getSqs()->getCredentials()->wait();

            $this->assertSame('from-env', $credentials->getAccessKeyId());
        } finally {
            putenv($previous[0] === false ? 'AWS_ACCESS_KEY_ID' : "AWS_ACCESS_KEY_ID={$previous[0]}");
            putenv($previous[1] === false ? 'AWS_SECRET_ACCESS_KEY' : "AWS_SECRET_ACCESS_KEY={$previous[1]}");
        }
    }

    private function polledByTheWorkCommand(array $connection, array $options = []): array
    {
        $polled = [];
        $this->app['config']->set('sqs-consumer', [
            'queues' => ['one', 'two'], 'handlers' => [], 'default-handler' => 'job-default',
        ]);
        $this->app['config']->set('queue.connections.sqs-consumer', $connection + [
            'driver' => 'sqs-consumer', 'key' => 'k', 'secret' => 's', 'region' => 'eu-west-1',
            'prefix' => 'https://sqs.eu-west-1.amazonaws.com/1',
            'handler' => function (CommandInterface $command) use (&$polled) {
                $polled[] = basename($command['QueueUrl']);

                return Create::promiseFor(new Result([]));
            },
        ]);

        $this->artisan('queue:work', ['connection' => 'sqs-consumer', '--once' => true, '--sleep' => 0] + $options)->run();

        return $polled;
    }

    public function testAConnectionWithoutAQueuePollsTheList()
    {
        $this->assertSame(['one', 'two'], $this->polledByTheWorkCommand([]));
    }

    public function testAConnectionWithoutAQueueHonoursTheQueueOption()
    {
        $this->assertSame(['one'], $this->polledByTheWorkCommand([], ['--queue' => 'one']));
    }

    public function testAConnectionWithAQueueStillPollsTheList()
    {
        $this->assertSame(['one', 'two'], $this->polledByTheWorkCommand(['queue' => 'one']));
    }
}
