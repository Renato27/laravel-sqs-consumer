<?php

namespace SqsConsumer;

use Illuminate\Contracts\Queue\Job;
use LogicException;
use PHPUnit\Framework\ExpectationFailedException;
use Renatomaldonado\LaravelSqsConsume\Attributes\SqsHandler;
use Renatomaldonado\LaravelSqsConsume\Contracts\SqsPayload;
use Renatomaldonado\LaravelSqsConsume\Testing\SqsConsumer;
use Renatomaldonado\LaravelSqsConsume\Tests\TestCase;

class ParcelPayload implements SqsPayload
{
    public function __construct(public int $id)
    {
    }

    public static function fromPayload(mixed $data): static
    {
        return new static($data['id']);
    }
}

#[SqsHandler('orders', deadLetterQueue: 'orders-dlq')]
class ParcelHandler
{
    public static array $handled = [];

    public function handle(Job $job, ParcelPayload $parcel): void
    {
        self::$handled[] = $parcel->id;
    }
}

class ReleasingHandler
{
    public static int $calls = 0;

    public function handle(Job $job, $data): void
    {
        self::$calls++;
        $job->release(60);
    }
}

class SqsConsumerFakeTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        ParcelHandler::$handled = [];
        ReleasingHandler::$calls = 0;
        $this->app['config']->set('cache.default', 'array');
        $this->app['config']->set('sqs-consumer', [
            'queues' => [], 'handlers' => [ParcelHandler::class], 'default-handler' => 'job-default',
        ]);
    }

    private function work(array $options = []): void
    {
        $this->artisan('queue:work', ['connection' => 'sqs-consumer', '--stop-when-empty' => true, '--sleep' => 0] + $options);
    }

    public function testTheReadmeExample()
    {
        $sqs = SqsConsumer::fake(['orders' => ['{"id":7}', '{"invalid":true}']]);
        $this->artisan('queue:work', ['connection' => 'sqs-consumer', '--stop-when-empty' => true]);
        $sqs->assertDeleted('orders', 2);
        $sqs->assertSentTo('orders-dlq', 1);

        $this->assertSame([7], ParcelHandler::$handled);
    }

    public function testQueueNamesAreUsedWithoutTheSuffix()
    {
        $this->app['config']->set('queue.connections.sqs-consumer.suffix', '-staging');
        $sqs = SqsConsumer::fake(['orders' => ['{"id":7}', '{}']]);

        $this->work();

        $sqs->assertDeleted('orders', 2);
        $sqs->assertSentTo('orders-dlq');
        $this->assertSame([7], ParcelHandler::$handled);
    }

    public function testAReleasedMessageIsNotDeletedNorDeliveredAgain()
    {
        $this->app['config']->set('sqs-consumer.handlers', ['orders' => ReleasingHandler::class]);
        $this->app['config']->set('sqs-consumer.queues', ['orders']);
        $sqs = SqsConsumer::fake(['orders' => ['{}']]);

        $this->work();

        $this->assertSame(1, ReleasingHandler::$calls);
        $sqs->assertDeleted('orders', 0);
    }

    public function testAssertDeletedFailsWhenTheCountDiffers()
    {
        $sqs = SqsConsumer::fake(['orders' => ['{"id":7}']]);
        $this->work();

        $this->expectException(ExpectationFailedException::class);
        $this->expectExceptionMessage('deleted from queue [orders]');

        $sqs->assertDeleted('orders', 2);
    }

    public function testAssertSentToFailsWhenTheCountDiffers()
    {
        $sqs = SqsConsumer::fake();

        $this->expectException(ExpectationFailedException::class);
        $this->expectExceptionMessage('sent to queue [orders-dlq]');

        $sqs->assertSentTo('orders-dlq');
    }

    public function testFakingAResolvedConnectionThrows()
    {
        $this->app['queue']->connection('sqs-consumer');

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('fake()');

        SqsConsumer::fake();
    }

    public function testTheConfiguredCredentialsAreNotUsed()
    {
        $this->app['config']->set('queue.connections.sqs-consumer', [
            'driver' => 'sqs-consumer',
            'key' => 'AKIAREALLOOKINGKEY00', 'secret' => 'real-secret', 'token' => 'real-token',
            'credentials' => ['key' => 'AKIAOTHER', 'secret' => 'other'],
            'credential_cache' => ['enabled' => true], 'profile' => 'production',
        ]);

        SqsConsumer::fake();
        $credentials = $this->app['queue']->connection('sqs-consumer')->getSqs()->getCredentials()->wait();

        $this->assertSame('fake', $credentials->getAccessKeyId());
        $this->assertNull($credentials->getSecurityToken());
    }

    public function testAMissingConnectionGetsDefaults()
    {
        $this->app['config']->set('queue.connections.other', null);
        $sqs = SqsConsumer::fake(['orders' => ['{"id":1}']], 'other');

        $this->artisan('queue:work', ['connection' => 'other', '--stop-when-empty' => true, '--sleep' => 0]);

        $sqs->assertDeleted('orders');
    }

    public function testAnUnsupportedCommandThrows()
    {
        SqsConsumer::fake();

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('GetQueueAttributes');

        $this->app['queue']->connection('sqs-consumer')->size('orders');
    }
}
