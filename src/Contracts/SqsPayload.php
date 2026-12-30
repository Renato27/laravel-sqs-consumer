<?php

namespace Renatomaldonado\LaravelSqsConsume\Contracts;

interface SqsPayload
{
    /**
     * Builds the payload from the decoded message data, throwing when the message is invalid.
     *
     * @param  mixed  $data
     * @return static
     */
    public static function fromPayload(mixed $data): static;
}
