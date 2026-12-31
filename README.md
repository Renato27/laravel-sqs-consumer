# laravel-sqs-consumer

A custom SQS connector for Laravel (or Lumen) that supports many jobs e any message types based in library https://github.com/dusterio/laravel-plain-sqs.

But each job will be responsible for one queue sqs. All will be execute, if message in some queue exists it will be processed. 

## Dependencies

* PHP >= 8.1
* Laravel 10, 11, 12 or 13 (Lumen 10 or 11 — Lumen's final release was 11.x)

## Installation via Composer

To install simply run:

```
composer require renatomaldonado/laravel-sqs-consume
```

### Usage in Laravel

```php
// Add in your config/app.php

'providers' => [
    '...',
    'Renatomaldonado\LaravelSqsConsume\Provider\LaravelSQSQueueServiceProvider',
];
```

### Usage in Lumen

```php
// Add in your bootstrap/app.php
$app->register(Renatomaldonado\LaravelSqsConsume\Provider\LumenSQSQueueServiceProvider::class);
```

## Configuration

```php
// Generate standard config file (Laravel only)
php artisan vendor:publish --provider="Renatomaldonado\LaravelSqsConsume\Provider\LaravelSQSQueueServiceProvider" 

// In Lumen, create it manually (see example below) and register it in bootstrap/app.php
$app->configure('sqs-consumer');
```

Edit config/sqs-consumer.php to suit your needs. This config matches SQS queues with handler classes.

```php
return [

    /**
     * Queues array for execute in each job
     */
    'queues' => ['queue-sqs-name-example', 'queue-sqs-name-example-two'],

    'handlers' => [
        'queue-sqs-name-example' => 'your-job',
        'queue-sqs-name-example-two' => 'your-job-two',
    ],

    'default-handler' => 'job-default'
];
```

If queue is not found in 'handlers' array, SQS payload is passed to default handler.

Add sqs-consumer connection to your config/queue.php, eg:
```php
        ...
        'sqs-consumer' => [
            'driver' => 'sqs-consumer',
            'key'    => env('AWS_KEY', ''),
            'secret' => env('AWS_SECRET', ''),
            'prefix' => 'https://sqs.ea-northheast-1.amazonaws.com/123456/',
            'region' => 'ea-northheast-1',
        ],
        ...
```

The queues to consume come from the `queues` list in `config/sqs-consumer.php` or, when it is empty, from the
handlers listed by class name (see below), each queue with its own handler.

Keep your application's default queue connection as it is (do not set `QUEUE_CONNECTION=sqs-consumer`) and run a
worker for this connection:

```
php artisan queue:work sqs-consumer
```

**Do not dispatch Laravel jobs, notifications or queued listeners to a `sqs-consumer` connection.** Every message is
routed to the queue's handler and is never unserialized as a Laravel job. This is deliberate: third parties may
write to these queues.

### Declaring the queue on the handler

A handler may declare its queue with the `SqsHandler` attribute. List the class in `handlers` without a key and leave
`queues` empty (the published file ships example names there, so empty it):

```php
use Renatomaldonado\LaravelSqsConsume\Attributes\SqsHandler;

#[SqsHandler('orders', deadLetterQueue: 'orders-dlq')]
class OrderHandler
{
    // handle() as usual
}
```

```php
// config/sqs-consumer.php
'queues' => [],
'handlers' => [OrderHandler::class, PaymentHandler::class],
```

- Entries with and without a key may be mixed. With `queues` empty and at least one class listed without a key, the
  worker polls the queues of all entries. A non-empty `queues`, or `queues` on the connection, still wins.
- Every connection without its own `queues` polls all of those queues. If you run one connection per queue, set
  `queues` on each.
- Classes are not discovered: list each one. A listed class without the attribute, or two entries for the same queue,
  throw `InvalidArgumentException` when the worker polls; the worker reports it and keeps retrying without consuming.
- The attribute takes a queue name, not a URL.
- `deadLetterQueue` only acts when the handler has a [typed payload](#typed-payloads). An entry in
  `dead-letter-queues` wins over it, and it also applies to a class configured with a key.

### Per-connection options

Optional keys on a `sqs-consumer` connection in `config/queue.php`:

```php
'orders' => [
    'driver' => 'sqs-consumer',
    // key, secret, prefix, region ...
    'wait_time' => 20,             // long poll seconds (WaitTimeSeconds, 0-20)
    'visibility_timeout' => 900,   // seconds a received message stays hidden (0-43200)
    'queues' => ['orders.fifo'],   // overrides sqs-consumer.queues for this connection
    'token' => env('AWS_SESSION_TOKEN'), // for temporary credentials
    'suffix' => '-staging',        // appended to queue names (before .fifo)
    'after_commit' => true,        // Laravel's after_commit option
],
```

`token`, `suffix` and `after_commit` work as in Laravel's `sqs` driver. Leave `key` and `secret` empty to use the
AWS default credential chain. With a `suffix`, handler keys may omit it: a queue configured as `orders` (URL `.../orders-staging`) uses the `orders`
handler, and `orders.fifo` (URL `.../orders-staging.fifo`) uses the `orders.fifo` handler, unless a key with the suffixed
name exists. Always use the unsuffixed name in `queue`, `queues` and `--queue`.

Keep `visibility_timeout` above the worker's `--timeout`, or a slow message becomes visible again and is
processed twice.

### Several queues and `--queue`

The configured list is polled in rotation, so a busy queue cannot starve the others; its order is not a priority.
Only the last queue polled in each pass waits `wait_time` seconds; the others are polled without waiting. The
rotation position lives in the worker process, so `queue:work --once` and `queue:listen` always restart at the
first queue.

`queue:work sqs-consumer` polls the whole list. `queue:work sqs-consumer --queue=orders` polls only that queue, and
`--queue=high,low` polls those two in priority order; each empty queue may then hold the worker for up to `wait_time`
seconds.

The connection's `queue` key is optional and only needed to consume a single queue without a list: either
`'queues' => []` on the connection, or an empty `sqs-consumer.queues` with no handler listed by class name. If you set
it together with a list:

- The list still wins. `--queue` with that same name also polls the list, because Laravel's worker sends that name when
  `--queue` is omitted. Without a `queue` key, the same applies to the name `default`.
- Use a single name. The worker splits `'a,b'` and asks for each name on its own, so only those queues are polled and
  the list is not used.

Run one `queue:work <connection>` per connection to consume queues in parallel. To let SQS move a
message to its dead-letter queue after `maxReceiveCount`, run the worker with `--tries=0`, so Laravel
never deletes a failing message itself.

A released message counts as a new attempt. With the default `--tries=1`, `$job->release()` therefore fails on
redelivery: Laravel deletes the message without calling the handler. Use `--tries=0` or a higher value in workers
whose handlers release.

### Retrying failed jobs

`queue:retry` sends the original data back to the queue, and the handler receives it as it did the first time. Message
attributes are not kept, and JSON is re-encoded, so the body may differ byte for byte.

On a FIFO queue `queue:retry` does not work: Laravel sends no `MessageGroupId`, which SQS requires on a FIFO queue, so
the send fails. The command stops there, and the failed job stays in `failed_jobs`.

### Receiving from SQS

If a third-party application is creating custom-format JSON messages or any message, just add a handler in the config file and
implement a handler class as follows:

```php
use Illuminate\Contracts\Queue\Job as LaravelJob;

class ExempleJob extends Job
{
    protected $data;

    /**
     * @param LaravelJob $job
     * @param $data
     */
    public function handle(LaravelJob $job, $data)
    {
        // This is incoming JSON payload, already decoded to an array
        var_dump($data);

        // Raw JSON payload from SQS, if necessary
        var_dump($job->getRawBody());
    }
}

```

### Typed payloads

A handler may type its second parameter with a class that implements `SqsPayload`. It then receives that object instead
of the raw data.

```php
use Illuminate\Contracts\Queue\Job as LaravelJob;
use Illuminate\Support\Facades\Validator;
use Renatomaldonado\LaravelSqsConsume\Contracts\SqsPayload;

class OrderPayload implements SqsPayload
{
    public function __construct(public int $id)
    {
    }

    public static function fromPayload(mixed $data): static
    {
        $valid = Validator::make(['payload' => $data], [
            'payload' => ['required', 'array'],
            'payload.id' => ['required', 'integer'],
        ])->validate();

        return new static($valid['payload']['id']);
    }
}

class OrderHandler
{
    public function handle(LaravelJob $job, OrderPayload $order)
    {
        // ...
    }
}
```

```php
// config/sqs-consumer.php
'handlers' => ['orders' => OrderHandler::class],
'dead-letter-queues' => ['orders' => 'orders-dlq'], // queue name or full URL
```

The handler must be configured by its class name for the type to be detected.

**What is invalid.** Anything `fromPayload` throws, including a `TypeError` from your constructor. A body that is not
JSON reaches `fromPayload` as a string. Do not do I/O inside it: a database outage would send good messages to the
dead-letter queue.

**With a dead-letter queue**, an invalid message never reaches the handler: it is sent there with its original body and
attributes, a warning is logged, and it is deleted from the source queue. The warning does not include the body or a
stack trace, but its `exception` field has the class, message, file and line of what `fromPayload` threw, so keep
payload values out of exception messages. Failures inside the handler still follow Laravel's normal job flow.

- The message gets a new `MessageId`; the original one is in the `OriginalMessageId` attribute (left out if the message
  already has 100 attributes, the SQS limit).
- If logging or the delete fails after the send, the message is delivered again and the dead-letter queue may get a
  duplicate. If the send fails, the message is not deleted and returns after its visibility timeout.
- `OriginalMessageId` counts toward the SQS message size limit. A message already at the limit cannot be sent and stays
  in the source queue until that queue's redrive policy moves it or its retention period ends.
- A FIFO source needs a FIFO dead-letter queue, and a standard source a standard one. The dead-letter queue must not be
  the source queue.
- The worker needs `sqs:SendMessage` on the dead-letter queue.
- The connection `suffix` also applies to the dead-letter queue name.
- Also set the same queue as the dead-letter queue in the source queue's redrive policy: AWS redrive
  ([StartMessageMoveTask](https://docs.aws.amazon.com/AWSSimpleQueueService/latest/APIReference/API_StartMessageMoveTask.html))
  only accepts queues configured as dead-letter queues of another SQS queue. When redriving these directly sent
  messages, choose a custom destination: the AWS docs do not say whether "redrive to source" works for them.

**Without a dead-letter queue**, the object is built when the job runs, so an invalid message is a normal job failure:
with the worker's default `--tries=1` Laravel fails and deletes it; with `--tries=0` it is released and SQS's redrive
policy applies. A handler's `failed()` method receives the raw data, not the object.

## Testing

`SqsConsumer::fake()` replaces the SQS service of a connection with an in-memory one, so the real worker and handlers
run without network access or AWS credentials. With `OrderHandler` declared for `orders` with the dead-letter queue
`orders-dlq`, and a [typed payload](#typed-payloads) that requires `id`:

```php
use Renatomaldonado\LaravelSqsConsume\Testing\SqsConsumer;

$sqs = SqsConsumer::fake(['orders' => ['{"id":7}', '{"invalid":true}']]);
$this->artisan('queue:work', ['connection' => 'sqs-consumer', '--stop-when-empty' => true]);
$sqs->assertDeleted('orders', 2);
$sqs->assertSentTo('orders-dlq', 1);
```

- Call `fake()` after configuring the connection and before anything resolves it; otherwise it throws `LogicException`.
  For another connection, pass its name as the second argument.
- Bodies are raw strings, and queue names are written without the `suffix`. Each message is delivered once: a released
  message is not delivered again.
- `assertDeleted` also counts jobs Laravel deleted because they failed (the default `--tries=1`), so it does not prove
  the handler succeeded.
- The connection's credentials are not used. Commands the package does not use throw.
- Do not assign the result of `$this->artisan()`, or the command only runs when the variable is destroyed.
- On Laravel 10 to 12 the worker sleeps 3 seconds before stopping; add `'--sleep' => 0` to skip it.
- The worker also stops at its `--memory` limit (128 MB by default), which counts the whole test process, and after a
  poll that rejected 10 invalid messages in a row and found nothing else.
