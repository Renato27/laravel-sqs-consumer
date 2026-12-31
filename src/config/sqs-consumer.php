<?php

return [

    /**
     * Queues array for execute in each job
     */
    'queues' => ['queue-sqs-name-example', 'queue-sqs-name-example-two'],

    /**
     * Queue name => handler class, or just a class that carries the SqsHandler attribute
     */
    'handlers' => [
        'queue-sqs-name-example' => 'your-job',
        'queue-sqs-name-example-two' => 'your-job-two',
    ],

    'default-handler' => 'job-default',

    /**
     * Where messages go when the handler's DTO cannot be built, e.g. 'queue-sqs-name-example' => 'queue-sqs-name-example-dlq'
     */
    'dead-letter-queues' => [],
];
