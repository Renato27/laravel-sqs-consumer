<?php

namespace Renatomaldonado\LaravelSqsConsume\Attributes;

use Attribute;

#[Attribute(Attribute::TARGET_CLASS)]
class SqsHandler
{
    /**
     * Declares the queue a handler consumes and, optionally, where its invalid messages go.
     *
     * @param  string  $queue
     * @param  string|null  $deadLetterQueue
     */
    public function __construct(public readonly string $queue, public readonly ?string $deadLetterQueue = null)
    {
    }
}
