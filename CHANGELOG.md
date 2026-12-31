# Changelog

All notable changes to this project will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.0.0/),
and this project adheres to [Semantic Versioning](https://semver.org/).

## [3.1.0] - 2026-12-31

### Added

- `#[SqsHandler('queue', deadLetterQueue: '...')]`: a handler declares its queue and is listed in `handlers` without a
  key. A purely numeric queue name used as a `handlers` key becomes an integer key in PHP and is now read as a listed
  class.
- `SqsConsumer::fake()` with `assertDeleted()` and `assertSentTo()`, to test handlers through the real worker without
  SQS.

## [3.0.1] - 2026-12-31

### Security

- `queue:retry` could unserialize an object supplied in a message, because Laravel reads `data.command` of a failed
  job's payload and `data` is the message body. A body with a `command` key could also make the command fail. All
  versions up to 3.0.0 are affected. Upgrading also covers the failed jobs already stored.

### Fixed

- `queue:retry` sends the original data back to the queue instead of the internal `{job, data, uuid}` envelope.
- The dead-letter warning no longer includes a stack trace, which could contain the start of a message body. Its
  `exception` context is now a string with the class, message, file and line.

## [3.0.0] - 2026-12-30

### Changed

Check these before upgrading:

- The order of the `queues` list is no longer a strict priority: the queues are polled in rotation.
- `--queue` used to be ignored when a list was configured and now takes effect: a worker started with, for example,
  `--queue=default` polls only that queue (unless it is the connection's own `queue` value).
- A connection whose `queue` value is comma-separated (`'a,b'`) no longer uses the `queues` list: the worker asks for
  each name on its own.
- `suffix` used to be ignored and now changes the queue URLs.
- An empty `key`/`secret` is no longer used as static credentials; the AWS default credential chain applies.

### Fixed

- `--queue` is honoured when a `queues` list is configured.
- A busy queue no longer starves the ones listed after it. With several queues only the last poll of a pass long
  polls.
- The connection options `token`, `suffix`, `after_commit` and Laravel's credential providers are no longer dropped.
- With a `suffix`, handlers keyed by the unsuffixed queue name are still found.
- README no longer advises making `sqs-consumer` the default queue connection.

### Added

- The connection's `queue` key is optional: without it the worker polls the `queues` list.
- Typed payloads: a handler may type its second parameter with an `SqsPayload` class; with `dead-letter-queues`
  configured, messages that cannot be built are moved to that queue without reaching the handler.

## [2.1.1] - 2026-11-26

### Fixed

- The after-job listener no longer makes Laravel build the service provider through the container: every processed job (sync, redis, ...) threw `BindingResolutionException` for `$app`. It is now a closure.
- The listener only deletes jobs of connections using the `sqs-consumer` driver; jobs of other connections are left alone. The Lumen provider now shares this listener (it also honours released/deleted jobs).

## [2.1.0] - 2026-11-26

### Fixed

- A message the handler released (`$job->release($delay)`) is no longer deleted by the after-job listener; it comes back after its delay. Already-deleted jobs are not deleted twice.

### Added

- Per-connection consumer options, all optional and backwards compatible:
  - `wait_time`: long polling (`WaitTimeSeconds`) instead of short polling.
  - `visibility_timeout`: how long a received message stays hidden (`VisibilityTimeout`), for handlers slower
    than the queue default.
  - `queues`: overrides the global `sqs-consumer.queues` list, so each queue can get its own connection and
    `queue:work` process.

## [2.0.0] - 2026-07-21

### Changed

- **Breaking:** raised minimum PHP version to `^8.1` (was `>=7.1.3`).
- **Breaking:** dropped support for Laravel/Lumen 7, 8 and 9. This package now
  requires Laravel/Lumen 10, 11, 12 or 13.
- Bumped dev dependencies to match: PHPUnit `^9.6|^10.5|^11.5|^12.0`,
  Orchestra Testbench `^8.0|^9.0|^10.0|^11.0`, added Mockery `^1.6`.

### Fixed

- Service providers now register the `sqs-consumer` connector via
  `Container::resolving('queue', ...)` instead of resolving `queue` eagerly
  (Lumen provider) or waiting for `booted()` (Laravel provider). This fixes a
  `Target class [queue] does not exist` error on recent Laravel versions,
  where the queue service provider is deferred.
- `QueueSqs::executeQueue()` no longer requires a non-nullable queue name,
  fixing a `TypeError` that occurred whenever `sqs-consumer.queues` was empty
  and the connection's default queue was polled directly.

### Removed

- Dead code path in `QueueSqs::executeQueue()` that branched on the host
  framework's version but returned identical behavior on both sides.

### Testing

- Replaced PHPUnit's `getMockBuilder()->addMethods()` (removed in PHPUnit 12)
  with Mockery for mocking the AWS SQS client.
- Added coverage for multi-queue iteration, handler-to-queue mapping,
  default-handler fallback, and empty-queue/no-message scenarios.
- Added a GitHub Actions workflow running the suite across PHP 8.1-8.4 and
  Laravel 10-13.

## [1.0.1] - previous release

- See git history prior to this changelog.
