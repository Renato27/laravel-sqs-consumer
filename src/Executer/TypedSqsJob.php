<?php

namespace Renatomaldonado\LaravelSqsConsume\Executer;

use Closure;
use Illuminate\Queue\Jobs\JobName;
use Illuminate\Queue\Jobs\SqsJob;

class TypedSqsJob extends SqsJob
{
    /**
     * Turns the message data into the DTO the handler asks for.
     *
     * @var \Closure
     */
    protected $payloadResolver;

    /**
     * Sets how the handler's DTO is obtained from the message data.
     *
     * @param  \Closure  $resolver
     * @return $this
     */
    public function setPayloadResolver(Closure $resolver)
    {
        $this->payloadResolver = $resolver;

        return $this;
    }

    /**
     * Runs the handler with the DTO in place of the raw message data.
     *
     * @return void
     */
    public function fire()
    {
        $payload = $this->payload();

        [$class, $method] = JobName::parse($payload['job']);

        ($this->instance = $this->resolve($class))->{$method}($this, ($this->payloadResolver)($payload['data']));
    }
}
