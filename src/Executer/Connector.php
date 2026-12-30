<?php

namespace Renatomaldonado\LaravelSqsConsume\Executer;

use Illuminate\Queue\Connectors\SqsConnector;
use Illuminate\Support\Arr;

class Connector extends SqsConnector
{
    /**
     * Builds the consumer queue on top of the SQS client Laravel's connector configures (credentials included).
     *
     * `queue` may be omitted: it falls back to `default`, the name Laravel's worker asks for when it is missing.
     *
     * @param  array  $config
     * @return \Illuminate\Contracts\Queue\Queue
     */
    public function connect(array $config)
    {
        $config['queue'] ??= 'default';

        $queue = new QueueSqs(
            parent::connect($config)->getSqs(),
            $config['queue'],
            $config['prefix'] ?? '',
            $config['suffix'] ?? '',
            $config['after_commit'] ?? null
        );

        $queue->setConsumerOptions(Arr::only($config, ['wait_time', 'visibility_timeout', 'queues']));

        return $queue;
    }
}
