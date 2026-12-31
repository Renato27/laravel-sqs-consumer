<?php

namespace SqsConsumer;

use Aws\CommandInterface;
use Aws\Result;
use GuzzleHttp\Promise\Create;
use Illuminate\Contracts\Queue\Job;
use InvalidArgumentException;
use Renatomaldonado\LaravelSqsConsume\Attributes\SqsHandler;
use Renatomaldonado\LaravelSqsConsume\Contracts\SqsPayload;
use Renatomaldonado\LaravelSqsConsume\Tests\TestCase;

class InvoicePayload implements SqsPayload
{
    public static function fromPayload(mixed $data): static
    {
        throw new InvalidArgumentException('Always invalid.');
    }
}

#[SqsHandler('invoices', deadLetterQueue: 'invoices-dlq')]
class InvoiceHandler
{
    public function handle(Job $job, InvoicePayload $invoice): void
    {
    }
}

#[SqsHandler('refunds')]
class RefundHandler
{
    public function handle(Job $job, $data): void
    {
    }
}

#[SqsHandler('refunds')]
class OtherRefundHandler
{
}

class UnmarkedHandler
{
}

class SqsHandlerAttributeTest extends TestCase
{
    private array $commands = [];

    private array $messages = [];

    private function queue(array $config, array $connection = [])
    {
        $this->app['config']->set('sqs-consumer', $config + ['default-handler' => 'job-default']);
        $this->app['config']->set('queue.connections.sqs-consumer', $connection + [
            'driver' => 'sqs-consumer', 'key' => 'k', 'secret' => 's', 'region' => 'eu-west-1',
            'prefix' => 'https://sqs.eu-west-1.amazonaws.com/1',
            'handler' => function (CommandInterface $command) {
                $queue = basename($command['QueueUrl']);
                $this->commands[] = [$command->getName(), $queue];
                $message = $command->getName() === 'ReceiveMessage' && ! empty($this->messages[$queue]) ? array_shift($this->messages[$queue]) : null;

                return Create::promiseFor(new Result($message ? ['Messages' => [$message]] : []));
            },
        ]);

        return $this->app['queue']->connection('sqs-consumer');
    }

    private function message(string $queue): void
    {
        $this->messages[$queue][] = [
            'MessageId' => 'id-1', 'ReceiptHandle' => 'r-1', 'Body' => '{}',
            'Attributes' => ['ApproximateReceiveCount' => '1'],
        ];
    }

    private function polled(): array
    {
        return array_column(array_filter($this->commands, fn ($command) => $command[0] === 'ReceiveMessage'), 1);
    }

    private function sentTo(): array
    {
        return array_column(array_filter($this->commands, fn ($command) => $command[0] === 'SendMessage'), 1);
    }

    private function handlerOf(Job $job): string
    {
        return json_decode($job->getRawBody(), true)['job'];
    }

    public function testAListedClassHandlesTheQueueOfItsAttribute()
    {
        $this->message('refunds');

        $job = $this->queue(['handlers' => [RefundHandler::class]])->pop('refunds');

        $this->assertSame(RefundHandler::class . '@handle', $this->handlerOf($job));
    }

    public function testTheQueueListComesFromTheAttributes()
    {
        $this->queue(['handlers' => [InvoiceHandler::class, RefundHandler::class]])->pop();

        $this->assertSame(['invoices', 'refunds'], $this->polled());
    }

    public function testAnEmptyQueuesConfigAlsoUsesTheAttributes()
    {
        $this->queue(['queues' => [], 'handlers' => [RefundHandler::class]])->pop();

        $this->assertSame(['refunds'], $this->polled());
    }

    public function testTheQueuesConfigWins()
    {
        $this->queue(['queues' => ['only'], 'handlers' => [RefundHandler::class]])->pop();

        $this->assertSame(['only'], $this->polled());
    }

    public function testAMixedConfigPollsBothKinds()
    {
        $this->queue(['handlers' => ['legacy' => 'job-legacy', RefundHandler::class]])->pop();

        $this->assertSame(['legacy', 'refunds'], $this->polled());
    }

    public function testStringKeysAlonePollTheConnectionQueue()
    {
        $this->queue(['handlers' => ['legacy' => 'job-legacy']], ['queue' => 'main'])->pop();

        $this->assertSame(['main'], $this->polled());
    }

    public function testAnEmptyConnectionListIsHonoured()
    {
        $this->queue(['handlers' => [RefundHandler::class]], ['queues' => [], 'queue' => 'main'])->pop();

        $this->assertSame(['main'], $this->polled());
    }

    public function testTheAttributeNamesTheDeadLetterQueue()
    {
        $this->message('invoices');

        $this->queue(['handlers' => [InvoiceHandler::class]])->pop('invoices');

        $this->assertSame(['invoices-dlq'], $this->sentTo());
    }

    public function testTheDeadLetterConfigWinsOverTheAttribute()
    {
        $this->message('invoices');

        $this->queue([
            'handlers' => [InvoiceHandler::class],
            'dead-letter-queues' => ['invoices' => 'configured-dlq'],
        ])->pop('invoices');

        $this->assertSame(['configured-dlq'], $this->sentTo());
    }

    public function testAnEmptyDeadLetterConfigKeepsTheAttributeQueue()
    {
        $this->message('invoices');

        $this->queue(['handlers' => [InvoiceHandler::class], 'dead-letter-queues' => ['invoices' => '']])->pop('invoices');

        $this->assertSame(['invoices-dlq'], $this->sentTo());
    }

    public function testAStringKeyedClassKeepsItsDeclaredDeadLetterQueue()
    {
        $this->message('legacy');

        $this->queue(['handlers' => ['legacy' => InvoiceHandler::class]])->pop('legacy');

        $this->assertSame(['invoices-dlq'], $this->sentTo());
    }

    public function testTheSuffixAppliesToAttributeQueues()
    {
        $this->message('invoices-staging');

        $this->queue(['handlers' => [InvoiceHandler::class]], ['suffix' => '-staging'])->pop();

        $this->assertSame('invoices-staging', $this->polled()[0]);
        $this->assertSame(['invoices-dlq-staging'], $this->sentTo());
    }

    /**
     * @dataProvider brokenHandlers
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('brokenHandlers')]
    public function testABrokenHandlerListThrows(array $handlers, string $named)
    {
        $queue = $this->queue(['handlers' => $handlers]);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage($named);

        $queue->pop();
    }

    public static function brokenHandlers(): array
    {
        return [
            'no attribute' => [[UnmarkedHandler::class], UnmarkedHandler::class],
            'no class' => [['App\\Missing'], 'App\\Missing'],
            'two classes' => [[RefundHandler::class, OtherRefundHandler::class], 'refunds'],
            'string key first' => [['refunds' => 'job', RefundHandler::class], 'refunds'],
            'string key last' => [[0 => RefundHandler::class, 'refunds' => 'job'], 'refunds'],
        ];
    }
}
