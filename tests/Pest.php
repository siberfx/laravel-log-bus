<?php

declare(strict_types=1);

use Illuminate\Foundation\Application;
use MongoDB\Client;
use Siberfx\LogBus\Contracts\LogStore;
use Siberfx\LogBus\Data\LogEntry;
use Siberfx\LogBus\Stores\ArrayStore;
use Siberfx\LogBus\Stores\MongoDbStore;
use Siberfx\LogBus\Stores\SqliteStore;
use Siberfx\LogBus\Tests\TestCase;

uses(TestCase::class)->in('Feature');

/*
|--------------------------------------------------------------------------
| Helpers
|--------------------------------------------------------------------------
*/

/**
 * Build a log entry with sensible defaults.
 *
 * @param  array<array-key, mixed>  $context
 */
function entry(
    string $message = 'Something happened',
    string $level = 'info',
    string $at = '2026-01-15 12:00:00',
    string $channel = 'testing',
    array $context = [],
): LogEntry {
    return LogEntry::fromArray([
        'message' => $message,
        'level' => $level,
        'channel' => $channel,
        'context' => $context,
        'logged_at' => new DateTimeImmutable($at, new DateTimeZone('UTC')),
    ]);
}

/**
 * Rebuild the test application with extra configuration applied before the package registers.
 *
 * @param  Closure(Application): void  $environment
 */
function withEnvironment(Closure $environment): void
{
    test()->rebootWith($environment);
}

function mongoUri(): string
{
    return (string) (getenv('LOG_BUS_MONGODB_URI') ?: 'mongodb://127.0.0.1:27017');
}

function mongoDatabase(): string
{
    return (string) (getenv('LOG_BUS_MONGODB_DATABASE') ?: 'log_bus_package_tests');
}

/**
 * Whether a MongoDB server is reachable for the integration tests.
 */
function mongoAvailable(): bool
{
    static $available = null;

    if ($available !== null) {
        return $available;
    }

    if (! extension_loaded('mongodb') || ! class_exists(Client::class)) {
        return $available = false;
    }

    try {
        (new Client(mongoUri(), ['serverSelectionTimeoutMS' => 1000, 'connectTimeoutMS' => 1000]))
            ->selectDatabase('admin')
            ->command(['ping' => 1]);

        return $available = true;
    } catch (Throwable) {
        return $available = false;
    }
}

/**
 * Create a fresh, empty store for the given driver. Cleaned up by cleanUpStores().
 */
function makeStore(string $driver): LogStore
{
    $unique = 'logs_'.bin2hex(random_bytes(6));

    switch ($driver) {
        case 'array':
            return new ArrayStore;

        case 'sqlite-memory':
            return new SqliteStore(':memory:');

        case 'sqlite-file':
            $path = sys_get_temp_dir().DIRECTORY_SEPARATOR.'log-bus-tests'.DIRECTORY_SEPARATOR.$unique.'.sqlite';
            $store = new SqliteStore($path);
            $GLOBALS['__log_bus_cleanup'][] = static function () use ($store, $path): void {
                $store->disconnect();

                foreach ([$path, $path.'-wal', $path.'-shm'] as $file) {
                    if (is_file($file)) {
                        @unlink($file);
                    }
                }
            };

            return $store;

        case 'mongodb':
            if (! mongoAvailable()) {
                test()->markTestSkipped('No MongoDB server available at '.mongoUri());
            }

            $store = new MongoDbStore(mongoUri(), mongoDatabase(), $unique, ['serverSelectionTimeoutMS' => 2000]);
            $GLOBALS['__log_bus_cleanup'][] = static fn () => $store->collection()->drop();

            return $store;
    }

    throw new InvalidArgumentException("Unknown test store driver [{$driver}].");
}

function cleanUpStores(): void
{
    foreach ($GLOBALS['__log_bus_cleanup'] ?? [] as $cleanup) {
        try {
            $cleanup();
        } catch (Throwable) {
            // Best effort.
        }
    }

    $GLOBALS['__log_bus_cleanup'] = [];
}

/*
|--------------------------------------------------------------------------
| Datasets
|--------------------------------------------------------------------------
*/

dataset('stores', ['array', 'sqlite-memory', 'sqlite-file', 'mongodb']);
