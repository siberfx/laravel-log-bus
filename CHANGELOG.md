# Changelog

All notable changes to `siberfx/laravel-log-bus` are documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/), and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

## [1.1.0] - 2026-11-30

### Added

- Elasticsearch and OpenSearch store (`elasticsearch`, `opensearch`): one store for both engines over their shared REST API, with no vendor client. The index is created with its mapping on first write.
- Redis store (`redis`): works with the `redis` extension or `predis/predis`, writes a batch in one round trip, and can cap itself with `LOG_BUS_REDIS_MAX_ENTRIES`.
- DynamoDB store (`dynamodb`): on-demand table created on first write, records partitioned per day, optional built-in expiry with `LOG_BUS_DYNAMODB_TTL_DAYS`.
- Any of the new engines can be the default store or the fallback.
- "Choosing an engine" guide in the README, describing how each engine stores, searches and expires records.

### Changed

- The test suite runs the same store tests against every engine; CI requires all of them.

## [1.0.0] - 2026-11-30

### Added

- `log-bus` logging channel and driver that store records in a database instead of log files; registered automatically.
- MongoDB store (primary), SQLite store, and an in-memory `array` store for tests.
- Automatic failover from the default store to a fallback store, with a per-process retry delay for failed stores.
- Last resort to `stderr` (never a file) when every store fails, and `LogBus::onFailure()` for a custom handler.
- Laravel's emergency logger is pointed at `stderr` instead of `storage/logs/laravel.log`.
- Buffered batch writes, flushed on buffer size, on a configurable level, and at the end of every request, command and queued job.
- Optional queued writes through the `WriteLogEntries` job.
- Fluent query API: `LogBus::query()` with level, channel, search, date range, sorting and paging.
- Artisan commands: `log-bus:install`, `log-bus:show`, `log-bus:prune`, `log-bus:clear`.
- Custom store drivers through `LogBus::extend()`.
- Support for PHP 8.4+ and Laravel 12.x and 13.x.

[Unreleased]: https://github.com/siberfx/laravel-log-bus/compare/1.1.0...HEAD
[1.1.0]: https://github.com/siberfx/laravel-log-bus/compare/1.0.0...1.1.0
[1.0.0]: https://github.com/siberfx/laravel-log-bus/releases/tag/1.0.0
