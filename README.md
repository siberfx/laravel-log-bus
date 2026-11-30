# Laravel Log Bus

[![Latest Version on Packagist](https://img.shields.io/packagist/v/siberfx/laravel-log-bus.svg?style=flat-square)](https://packagist.org/packages/siberfx/laravel-log-bus)
[![Tests](https://img.shields.io/github/actions/workflow/status/siberfx/laravel-log-bus/tests.yml?branch=main&label=tests&style=flat-square)](https://github.com/siberfx/laravel-log-bus/actions/workflows/tests.yml)
[![Total Downloads](https://img.shields.io/packagist/dt/siberfx/laravel-log-bus.svg?style=flat-square)](https://packagist.org/packages/siberfx/laravel-log-bus)
[![PHP Version](https://img.shields.io/badge/php-%5E8.4-777BB4?style=flat-square&logo=php&logoColor=white)](https://www.php.net)
[![Laravel Version](https://img.shields.io/badge/laravel-12.x%20%7C%2013.x-FF2D20?style=flat-square&logo=laravel&logoColor=white)](https://laravel.com)
[![License](https://img.shields.io/github/license/siberfx/laravel-log-bus.svg?style=flat-square)](LICENSE.md)

Store every Laravel log record in a **database** instead of physical log files.

Log Bus is a logging channel for Laravel. Records travel over the bus into **MongoDB** (the primary store) or **SQLite**, with automatic failover between them, so `storage/logs` stays empty and your logs become something you can query.

```php
Log::error('Payment failed', ['order' => 42]);          // goes to the database, not to a file

LogBus::query()->minLevel('error')->search('payment')->latest()->limit(20)->get();
```

- No log files: records go to MongoDB or SQLite, and if every store is down they go to `stderr`, never to disk.
- Automatic failover: when the default store is unreachable, the fallback store takes the records.
- One environment variable to enable: the channel registers itself, nothing to add to `config/logging.php`.
- Batched writes, with optional queueing, flushed at the end of every request, command and queued job.
- A fluent query API and artisan commands to read, prune and clear logs.
- Self-contained stores: they use their own connections, so logging never fires query events or logs itself.
- Bring your own store with a single `extend()` call.

## Requirements

| | Version |
|---|---|
| PHP | 8.4 or higher |
| Laravel | 12.x, 13.x |
| MongoDB store | `ext-mongodb` and `mongodb/mongodb` (^1.21 or ^2.0) |
| SQLite store | `ext-pdo_sqlite` |

## Installation

```bash
composer require siberfx/laravel-log-bus
```

For the MongoDB store, also install the official client:

```bash
composer require mongodb/mongodb
```

Then run the installer. It publishes `config/log-bus.php`, prepares the stores (indexes, table) and points `LOG_CHANNEL` at the bus:

```bash
php artisan log-bus:install --set-channel
```

That is all. The relevant `.env` values:

```dotenv
LOG_CHANNEL=log-bus

LOG_BUS_STORE=mongodb
LOG_BUS_FALLBACK=sqlite

LOG_BUS_MONGODB_URI=mongodb://127.0.0.1:27017
LOG_BUS_MONGODB_DATABASE=logs
LOG_BUS_MONGODB_COLLECTION=logs
```

### SQLite only

No MongoDB? Use SQLite as the only store. The database file and table are created on first use.

```dotenv
LOG_CHANNEL=log-bus
LOG_BUS_STORE=sqlite
LOG_BUS_FALLBACK=
```

By default the file is `database/log-bus.sqlite`; change it with `LOG_BUS_SQLITE_DATABASE`.

## How it works

```
Log::error() ─► log-bus channel ─► buffer ─► bus ─► default store (MongoDB)
                                              │           │ fails
                                              │           ▼
                                              │     fallback store (SQLite)
                                              │           │ fails
                                              │           ▼
                                              └──── last resort (stderr)
```

1. The `log-bus` channel collects records in memory.
2. The buffer is written in one batch when it is full, when a record at or above the flush level (`error` by default) arrives, and at the end of every request, artisan command and queued job.
3. The bus writes the batch to the default store. If that fails, it writes to the fallback store, and skips the failed store for `retry_after` seconds so a dead server does not slow down every write.
4. If no store accepts the batch, it is printed to `stderr` (or passed to your own callback). Logging never throws and never takes your application down.

Laravel's emergency logger, which normally writes `storage/logs/laravel.log` when a channel cannot be built, is pointed at `stderr` as well.

## Using the channel

Log exactly as you always do:

```php
use Illuminate\Support\Facades\Log;

Log::info('User {id} logged in', ['id' => $user->id]);
Log::error('Payment failed', ['order' => 42, 'exception' => $e]);
Log::channel('log-bus')->warning('Disk almost full');
```

Exceptions, objects and dates in the context are reduced to plain data before they are stored.

### In a stack

The channel can be combined with others, for example to keep Slack notifications:

```php
// config/logging.php
'stack' => [
    'driver' => 'stack',
    'channels' => ['log-bus', 'slack'],
],
```

### Customising the channel

The channel is registered for you. To override its options, define it yourself in `config/logging.php`:

```php
'log-bus' => [
    'driver' => 'log-bus',
    'level' => 'warning',        // minimum level to store
    'name' => 'my-app',          // stored as the record's channel (default: the environment name)
    'buffer_size' => 100,
    'flush_level' => 'critical',
],
```

## Reading logs

### Query API

```php
use Siberfx\LogBus\Facades\LogBus;

$entries = LogBus::query()
    ->minLevel('warning')                 // this level and above
    ->channel('production')
    ->search('payment')                   // case-insensitive, matches the message
    ->between('2026-01-01', now())
    ->latest()
    ->limit(50)
    ->get();                              // Collection of LogEntry

foreach ($entries as $entry) {
    $entry->id;          // string
    $entry->message;     // string
    $entry->level;       // 400
    $entry->levelName;   // "ERROR"
    $entry->channel;     // string
    $entry->context;     // array
    $entry->extra;       // array
    $entry->loggedAt;    // DateTimeImmutable, in your app timezone
}
```

| Method | Description |
|---|---|
| `level('error', 'critical')` | Only exactly these levels |
| `minLevel('warning')` | This level and above |
| `channel('production')` | Only this channel |
| `search('text')` | Message contains the text (case-insensitive) |
| `from($date)`, `to($date)`, `between($from, $to)` | Date range, inclusive; strings or `DateTimeInterface` |
| `latest()`, `oldest()` | Sort direction (newest first by default) |
| `limit(50)`, `offset(100)` | Paging |
| `get()`, `first()`, `count()` | Run the query |

Query another store by name: `LogBus::query('sqlite')`.

### Artisan

```bash
php artisan log-bus:show                                  # the 20 most recent records
php artisan log-bus:show --min-level=error --limit=50
php artisan log-bus:show --level=error --level=critical --channel=production
php artisan log-bus:show --search="payment" --from="-1 hour"
php artisan log-bus:show --store=sqlite --json
```

## Pruning old logs

Records older than `retention_days` (30 by default) are removed by the prune command. Schedule it:

```php
// routes/console.php
use Illuminate\Support\Facades\Schedule;

Schedule::command('log-bus:prune')->daily();
```

```bash
php artisan log-bus:prune            # use the configured retention
php artisan log-bus:prune --days=7   # override it
php artisan log-bus:clear            # delete everything from the default store
```

Set `LOG_BUS_RETENTION_DAYS=` (empty) to keep records forever.

## Commands

| Command | Description |
|---|---|
| `log-bus:install` | Publish the config and prepare the stores. `--set-channel` writes `LOG_CHANNEL` to `.env`; `--store=` limits it to given stores; `--no-publish` skips the config file. |
| `log-bus:show` | Show recent records, with filters. |
| `log-bus:prune` | Delete records older than the retention period. |
| `log-bus:clear` | Delete every record from a store (asks for confirmation in production). |

## Configuration

Publish the file with `php artisan vendor:publish --tag=log-bus-config`. Every option is documented inside it; the most used ones are available as environment variables:

| Variable | Default | Description |
|---|---|---|
| `LOG_BUS_STORE` | `mongodb` | The default store |
| `LOG_BUS_FALLBACK` | `sqlite` | Store used when the default one fails; empty to disable |
| `LOG_BUS_LAST_RESORT` | `stderr` | When every store failed: `stderr` or `null` (drop) |
| `LOG_BUS_RETRY_AFTER` | `30` | Seconds a failed store is skipped within the same process |
| `LOG_BUS_LEVEL` | `LOG_LEVEL` | Minimum level stored |
| `LOG_BUS_BUFFER_SIZE` | `50` | Records per batch; `1` writes every record immediately |
| `LOG_BUS_FLUSH_LEVEL` | `error` | Records at or above this level are written immediately |
| `LOG_BUS_QUEUE` | `false` | Write batches from a queued job |
| `LOG_BUS_QUEUE_CONNECTION` | default | Queue connection for that job |
| `LOG_BUS_QUEUE_NAME` | default | Queue name for that job |
| `LOG_BUS_RETENTION_DAYS` | `30` | Age after which `log-bus:prune` deletes records |
| `LOG_BUS_MONGODB_URI` | `mongodb://127.0.0.1:27017` | MongoDB connection string |
| `LOG_BUS_MONGODB_DATABASE` | `logs` | MongoDB database |
| `LOG_BUS_MONGODB_COLLECTION` | `logs` | MongoDB collection |
| `LOG_BUS_SQLITE_DATABASE` | `database/log-bus.sqlite` | SQLite database file |
| `LOG_BUS_SQLITE_TABLE` | `logs` | SQLite table |

### Queueing writes

With `LOG_BUS_QUEUE=true`, batches are handed to the `WriteLogEntries` job instead of being written during the request. If the queue itself is unavailable, the batch is written directly.

### Handling total failure

To be notified when no store accepted a batch, register a callback (for example in a service provider). It replaces the `last_resort` behaviour:

```php
LogBus::onFailure(function (array $entries, array $errors) {
    // $entries: list of LogEntry, $errors: store name => Throwable
});
```

## Stored format

Both stores hold the same fields:

| Field | Type | Example |
|---|---|---|
| `message` | string | `Payment failed` |
| `level` | integer | `400` |
| `level_name` | string | `ERROR` |
| `channel` | string | `production` |
| `context` | document / JSON | `{"order": 42}` |
| `extra` | document / JSON | `{}` |
| `logged_at` | date (UTC) | `2026-01-15T12:00:00.000Z` |

MongoDB stores `logged_at` as a native date with millisecond precision; SQLite stores it as UTC text with microsecond precision. `log-bus:install` creates indexes on `logged_at`, `level` and `channel`.

## Custom stores

Implement `Siberfx\LogBus\Contracts\LogStore` and register a driver:

```php
use Siberfx\LogBus\Facades\LogBus;

// In a service provider's boot() method
LogBus::extend('elasticsearch', fn ($app, array $config) => new ElasticsearchStore($config));
```

```php
// config/log-bus.php
'store' => 'elastic',

'stores' => [
    'elastic' => ['driver' => 'elasticsearch', 'host' => 'localhost:9200'],
],
```

## Testing your application

Use the in-memory `array` store in your tests and assert against it:

```php
config(['log-bus.store' => 'array', 'log-bus.fallback' => null]);

Log::error('Payment failed');

expect(LogBus::query()->search('Payment failed')->count())->toBe(1);
```

## Testing the package

```bash
composer test
```

The suite is written in [Pest](https://pestphp.com). MongoDB tests run against `LOG_BUS_MONGODB_URI` (default `mongodb://127.0.0.1:27017`) and are skipped when no server is reachable.

## Changelog

See [CHANGELOG.md](CHANGELOG.md).

## Credits

- [Selim Görmüş (siberfx)](https://siberfx.com)

## License

The MIT License (MIT). See [LICENSE.md](LICENSE.md).
