<?php

namespace Renatomaldonado\LaravelSqsConsume\Provider;

use Renatomaldonado\LaravelSqsConsume\Executer\Connector;
use Renatomaldonado\LaravelSqsConsume\Executer\QueueSqs;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Queue\Events\JobRetryRequested;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\ServiceProvider;

class LaravelSQSQueueServiceProvider extends ServiceProvider
{
    /**
     * Bootstrap any application services.
     *
     * @return void
     */
    public function boot()
    {
        $this->publishes([
            __DIR__.'/../config/sqs-consumer.php' => config_path('sqs-consumer.php')
        ], 'config');

        Queue::after(fn (JobProcessed $event) => static::deleteProcessedJob($event));
        Event::listen(JobRetryRequested::class, fn (JobRetryRequested $event) => static::restoreRawBody($event));
    }

    /**
     * Delete a raw SQS message once its handler returned, unless the handler released it back to the
     * queue (or already deleted it): a released message must come back after its delay. Only jobs of
     * connections using the `sqs-consumer` driver are touched.
     *
     * @param \Illuminate\Queue\Events\JobProcessed $event
     * @return void
     */
    public static function deleteProcessedJob(JobProcessed $event)
    {
        if (config("queue.connections.{$event->connectionName}.driver") !== 'sqs-consumer') {
            return;
        }

        if (! $event->job->isReleased() && ! $event->job->isDeleted()) {
            $event->job->delete();
        }
    }

    /**
     * Swaps a failed message's stored envelope, in memory, for its original body before `queue:retry` reads it:
     * Laravel unserializes or decrypts `data.command`, and here `data` is whatever a third party sent.
     *
     * A string that is valid JSON, or empty, was a JSON string in the message, so it is encoded again.
     *
     * @param \Illuminate\Queue\Events\JobRetryRequested $event
     * @return void
     */
    public static function restoreRawBody(JobRetryRequested $event)
    {
        if (config("queue.connections.{$event->job->connection}.driver") !== 'sqs-consumer') {
            return;
        }

        $payload = json_decode($event->job->payload, true);

        if (! is_array($payload) || count($payload) !== 3 || ! Arr::has($payload, ['job', 'data', 'uuid'])) {
            return;
        }

        $data = $payload['data'];

        if (! is_string($data) || $data === '' || json_decode($data) !== null) {
            $data = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }

        $event->job->payload = json_encode([QueueSqs::RETRY_BODY_KEY => $data]);
    }

    /**
     * @return void
     */
    public function register()
    {
        $this->app->resolving('queue', function ($manager) {
            $manager->extend('sqs-consumer', function () {
                return new Connector();
            });
        });
    }
}
