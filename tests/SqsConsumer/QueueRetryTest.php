<?php

namespace SqsConsumer;

use Aws\CommandInterface;
use Aws\Result;
use GuzzleHttp\Promise\Create;
use Illuminate\Contracts\Queue\Job;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Renatomaldonado\LaravelSqsConsume\Tests\TestCase;
use RuntimeException;

class WakeupMarker
{
    public static int $woke = 0;

    public function __wakeup()
    {
        self::$woke++;
    }
}

class RetryHandler
{
    public static array $received = [];

    public static bool $fail = true;

    public function handle(Job $job, $data): void
    {
        self::$received[] = $data;

        if (self::$fail) {
            throw new RuntimeException('handler failed');
        }
    }
}

class QueueRetryTest extends TestCase
{
    private const URL = 'https://sqs.eu-west-1.amazonaws.com/1';

    private array $messages = [];

    private array $sent = [];

    private bool $sendFails = false;

    protected function setUp(): void
    {
        parent::setUp();
        WakeupMarker::$woke = 0;
        RetryHandler::$received = [];
        RetryHandler::$fail = true;

        Schema::create('failed_jobs', function (Blueprint $table) {
            $table->id();
            $table->string('uuid')->unique();
            $table->text('connection');
            $table->text('queue');
            $table->longText('payload');
            $table->longText('exception');
            $table->timestamp('failed_at')->useCurrent();
        });
    }

    protected function getEnvironmentSetUp($app)
    {
        parent::getEnvironmentSetUp($app);

        $connection = [
            'key' => 'k', 'secret' => 's', 'region' => 'eu-west-1', 'prefix' => self::URL, 'queue' => 'orders',
            'handler' => function (CommandInterface $command) {
                return Create::promiseFor(new Result($this->answer($command)));
            },
        ];
        $app['config']->set('queue.connections.sqs-consumer', ['driver' => 'sqs-consumer'] + $connection);
        $app['config']->set('queue.connections.native', ['driver' => 'sqs'] + $connection);
        $app['config']->set('sqs-consumer', [
            'queues' => [], 'handlers' => ['orders' => RetryHandler::class], 'default-handler' => 'job-default',
        ]);
        $app['config']->set('app.key', 'base64:' . base64_encode(str_repeat('k', 32)));
        $app['config']->set('cache.default', 'array');
        $app['config']->set('database.default', 'testing');
        $app['config']->set('database.connections.testing', ['driver' => 'sqlite', 'database' => ':memory:']);
        $app['config']->set('queue.failed', ['driver' => 'database-uuids', 'database' => 'testing', 'table' => 'failed_jobs']);
    }

    private function answer(CommandInterface $command): array
    {
        if ($command->getName() === 'ReceiveMessage') {
            return $this->messages ? ['Messages' => [array_shift($this->messages)]] : [];
        }

        if ($command->getName() === 'SendMessage') {
            if ($this->sendFails) {
                throw new RuntimeException('send failed');
            }

            $this->sent[] = $command['MessageBody'];
        }

        return [];
    }

    private function consume(string $body): void
    {
        $this->messages[] = [
            'MessageId' => 'id-' . count(RetryHandler::$received), 'ReceiptHandle' => 'r', 'Body' => $body,
            'Attributes' => ['ApproximateReceiveCount' => '1'],
        ];

        $this->artisan('queue:work', ['connection' => 'sqs-consumer', '--once' => true, '--sleep' => 0])->run();
    }

    private function retry(): int
    {
        return $this->artisan('queue:retry', ['id' => ['all']])->run();
    }

    private function failThenRetry(string $body): void
    {
        $this->consume($body);
        $this->assertSame(1, DB::table('failed_jobs')->count());

        $this->assertSame(0, $this->retry());
        $this->assertSame(0, DB::table('failed_jobs')->count());

        RetryHandler::$fail = false;
        $this->consume($this->sent[0]);
    }

    public function testRetryNeverUnserializesAnObjectFromTheMessage()
    {
        $body = json_encode(['command' => serialize(new WakeupMarker())]);

        $this->failThenRetry($body);

        $this->assertSame(0, WakeupMarker::$woke);
        $this->assertSame(json_decode($body, true), RetryHandler::$received[1]);
    }

    /**
     * @dataProvider bodies
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('bodies')]
    public function testTheHandlerGetsTheSameDataOnRetry(string $body)
    {
        $this->failThenRetry($body);

        $this->assertCount(2, RetryHandler::$received);
        $this->assertSame(RetryHandler::$received[0], RetryHandler::$received[1]);
    }

    public static function bodies(): array
    {
        return [
            'array' => ['{"a":1,"b":[1,2]}'],
            'command that is not a job' => ['{"command":"start"}'],
            'nested unicode' => ['{"a":{"name":"café / 日本"}}'],
            'number' => ['5'],
            'true' => ['true'],
            'false' => ['false'],
            'null' => ['null'],
            'plain text' => ['just some text'],
            'json string of digits' => ['"123"'],
            'empty json string' => ['""'],
            'empty array' => ['[]'],
        ];
    }

    public function testABodyShapedLikeThePayloadArrivesIntact()
    {
        $body = '{"job":"Their\\\\Job","data":{"command":"start"},"uuid":"theirs"}';

        $this->failThenRetry($body);

        $this->assertSame($body, $this->sent[0]);
        $this->assertSame(json_decode($body, true), RetryHandler::$received[1]);
    }

    public function testPushRawSendsOtherPayloadsUntouched()
    {
        $payload = '{"job":"a","data":{"b":1},"uuid":"c"}';

        $this->app['queue']->connection('sqs-consumer')->pushRaw($payload, 'orders');

        $this->assertSame([$payload], $this->sent);
    }

    public function testARowOfAnotherDriverIsUntouched()
    {
        $payload = '{"job":"a","data":{"b":1},"uuid":"c"}';
        DB::table('failed_jobs')->insert([
            'uuid' => 'c', 'connection' => 'native', 'queue' => self::URL . '/orders', 'payload' => $payload, 'exception' => '',
        ]);

        $this->retry();

        $this->assertSame([$payload], $this->sent);
    }

    public function testAFailedSendKeepsTheFailedJobRow()
    {
        $this->consume('{"n":1}');
        $this->sendFails = true;

        try {
            $this->retry();
        } catch (RuntimeException $e) {
            $this->assertSame('send failed', $e->getMessage());
        }

        $this->assertSame(1, DB::table('failed_jobs')->count());
    }
}
