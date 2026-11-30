<?php

declare(strict_types=1);

use Aws\DynamoDb\DynamoDbClient;
use Illuminate\Foundation\Application;
use MongoDB\Client;
use Siberfx\LogBus\Contracts\LogStore;
use Siberfx\LogBus\Data\LogEntry;
use Siberfx\LogBus\Stores\ArrayStore;
use Siberfx\LogBus\Stores\DynamoDbStore;
use Siberfx\LogBus\Stores\ElasticsearchStore;
use Siberfx\LogBus\Stores\MongoDbStore;
use Siberfx\LogBus\Stores\RedisStore;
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

/**
 * Skip the current test because a store server is unavailable, or fail it when
 * LOG_BUS_TEST_REQUIRE_STORES is set (on CI, where every store must be tested).
 */
function skipOrFail(string $reason): never
{
    if (filter_var(getenv('LOG_BUS_TEST_REQUIRE_STORES'), FILTER_VALIDATE_BOOLEAN)) {
        test()->fail($reason);
    }

    test()->markTestSkipped($reason);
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

function redisHost(): string
{
    return (string) (getenv('LOG_BUS_TEST_REDIS_HOST') ?: '127.0.0.1');
}

function redisPort(): int
{
    return (int) (getenv('LOG_BUS_TEST_REDIS_PORT') ?: 6379);
}

/**
 * Whether a Redis server is reachable with the given client ("phpredis" or "predis").
 */
function redisAvailable(string $client): bool
{
    static $available = [];

    if (isset($available[$client])) {
        return $available[$client];
    }

    if ($client === 'phpredis' ? ! extension_loaded('redis') : ! class_exists(Predis\Client::class)) {
        return $available[$client] = false;
    }

    try {
        (new RedisStore(host: redisHost(), port: redisPort(), timeout: 1.0, clientName: $client))->install();

        return $available[$client] = true;
    } catch (Throwable) {
        return $available[$client] = false;
    }
}

function searchUrl(string $engine): string
{
    return $engine === 'opensearch'
        ? (string) (getenv('LOG_BUS_TEST_OPENSEARCH_URL') ?: 'http://127.0.0.1:9201')
        : (string) (getenv('LOG_BUS_TEST_ELASTICSEARCH_URL') ?: 'http://127.0.0.1:9200');
}

/**
 * Whether an Elasticsearch or OpenSearch server is reachable for the integration tests.
 */
function searchAvailable(string $engine): bool
{
    static $available = [];

    if (isset($available[$engine])) {
        return $available[$engine];
    }

    try {
        (new ElasticsearchStore(url: searchUrl($engine), timeout: 2.0, connectTimeout: 1.0))->request('GET', '/');

        return $available[$engine] = true;
    } catch (Throwable) {
        return $available[$engine] = false;
    }
}

function dynamoEndpoint(): string
{
    return (string) (getenv('LOG_BUS_TEST_DYNAMODB_ENDPOINT') ?: 'http://127.0.0.1:8000');
}

/**
 * Whether a DynamoDB endpoint (DynamoDB Local) is reachable for the integration tests.
 */
function dynamoAvailable(): bool
{
    static $available = null;

    if ($available !== null) {
        return $available;
    }

    if (! class_exists(DynamoDbClient::class)) {
        return $available = false;
    }

    $parts = parse_url(dynamoEndpoint());
    set_error_handler(static fn (): bool => true);

    try {
        $socket = fsockopen($parts['host'] ?? '127.0.0.1', $parts['port'] ?? 8000, $code, $message, 1.0);
    } finally {
        restore_error_handler();
    }

    if ($socket === false) {
        return $available = false;
    }

    fclose($socket);

    return $available = true;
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
                skipOrFail('No MongoDB server available at '.mongoUri());
            }

            $store = new MongoDbStore(mongoUri(), mongoDatabase(), $unique, ['serverSelectionTimeoutMS' => 2000]);
            $GLOBALS['__log_bus_cleanup'][] = static fn () => $store->collection()->drop();

            return $store;
    }

    if ($driver === 'redis-phpredis' || $driver === 'redis-predis') {
        $client = substr($driver, 6);

        if (! redisAvailable($client)) {
            skipOrFail("No Redis server (or no {$client} client) available at ".redisHost().':'.redisPort());
        }

        $store = new RedisStore(host: redisHost(), port: redisPort(), prefix: 'log-bus-tests-'.$unique, clientName: $client);
        $GLOBALS['__log_bus_cleanup'][] = static fn () => $store->destroy();

        return $store;
    }

    if ($driver === 'elasticsearch' || $driver === 'opensearch') {
        $url = searchUrl($driver);

        if (! searchAvailable($driver)) {
            skipOrFail("No {$driver} server available at {$url}");
        }

        $store = new ElasticsearchStore(url: $url, index: $unique, refresh: true);
        $GLOBALS['__log_bus_cleanup'][] = static fn () => $store->destroy();

        return $store;
    }

    if ($driver === 'dynamodb') {
        if (! dynamoAvailable()) {
            skipOrFail('No DynamoDB endpoint available at '.dynamoEndpoint());
        }

        $store = new DynamoDbStore(table: $unique, region: 'us-east-1', key: 'local', secret: 'local', endpoint: dynamoEndpoint());
        $GLOBALS['__log_bus_cleanup'][] = static fn () => $store->destroy();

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

dataset('stores', [
    'array',
    'sqlite-memory',
    'sqlite-file',
    'mongodb',
    'redis-phpredis',
    'redis-predis',
    'elasticsearch',
    'opensearch',
    'dynamodb',
]);
