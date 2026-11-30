<?php

declare(strict_types=1);

use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Log;
use Siberfx\LogBus\Exceptions\LogBusException;
use Siberfx\LogBus\Facades\LogBus;
use Siberfx\LogBus\Jobs\WriteLogEntries;
use Siberfx\LogBus\LogBusManager;
use Siberfx\LogBus\Stores\ArrayStore;
use Siberfx\LogBus\Stores\DynamoDbStore;
use Siberfx\LogBus\Stores\ElasticsearchStore;
use Siberfx\LogBus\Stores\MongoDbStore;
use Siberfx\LogBus\Stores\RedisStore;
use Siberfx\LogBus\Stores\SqliteStore;
use Siberfx\LogBus\Tests\Fixtures\FailingStore;

/**
 * Make the default store one that always fails, with the in-memory store as fallback.
 */
function failingPrimary(?string $fallback = 'array'): FailingStore
{
    $failing = new FailingStore;

    LogBus::extend('failing', fn () => $failing);

    config()->set('log-bus.stores.failing', ['driver' => 'failing']);
    config()->set('log-bus.store', 'failing');
    config()->set('log-bus.fallback', $fallback);

    return $failing;
}

it('is a singleton reachable through the facade, the container and its alias', function () {
    expect(app(LogBusManager::class))->toBe(app('log-bus'))
        ->and(LogBus::getFacadeRoot())->toBe(app(LogBusManager::class));
});

it('ships mongodb as the default store and sqlite as the fallback', function () {
    $defaults = require __DIR__.'/../../config/log-bus.php';

    expect($defaults['store'])->toBe('mongodb')
        ->and($defaults['fallback'])->toBe('sqlite')
        ->and(array_keys($defaults['stores']))->toBe(['mongodb', 'sqlite', 'elasticsearch', 'opensearch', 'redis', 'dynamodb', 'array']);
});

it('resolves the built-in stores', function () {
    expect(LogBus::store())->toBeInstanceOf(ArrayStore::class)
        ->and(LogBus::store('sqlite'))->toBeInstanceOf(SqliteStore::class)
        ->and(LogBus::store('mongodb'))->toBeInstanceOf(MongoDbStore::class)
        ->and(LogBus::store('elasticsearch'))->toBeInstanceOf(ElasticsearchStore::class)
        ->and(LogBus::store('opensearch'))->toBeInstanceOf(ElasticsearchStore::class)
        ->and(LogBus::store('redis'))->toBeInstanceOf(RedisStore::class)
        ->and(LogBus::store('dynamodb'))->toBeInstanceOf(DynamoDbStore::class)
        ->and(LogBus::store('array'))->toBe(LogBus::store());
});

it('lists the stores records can end up in', function () {
    expect(LogBus::activeStores())->toBe(['array']);

    config()->set('log-bus.store', 'mongodb');
    config()->set('log-bus.fallback', 'sqlite');

    expect(LogBus::activeStores())->toBe(['mongodb', 'sqlite']);

    config()->set('log-bus.fallback', 'mongodb');

    expect(LogBus::activeStores())->toBe(['mongodb']);
});

it('fails clearly for a store that is not configured', function () {
    LogBus::store('cassandra');
})->throws(LogBusException::class, 'Log store [cassandra] is not configured');

it('fails clearly for an unknown driver', function () {
    config()->set('log-bus.stores.custom', ['driver' => 'carrier-pigeon']);

    LogBus::store('custom');
})->throws(LogBusException::class, 'driver [carrier-pigeon] is not supported');

it('can be extended with a custom store driver', function () {
    $received = null;
    $store = new ArrayStore;

    LogBus::extend('custom', function ($app, array $config) use (&$received, $store) {
        $received = $config;

        return $store;
    });

    config()->set('log-bus.stores.elsewhere', ['driver' => 'custom', 'option' => 'value']);

    expect(LogBus::store('elsewhere'))->toBe($store)
        ->and($received)->toBe(['driver' => 'custom', 'option' => 'value']);
});

it('rebuilds stores after they are forgotten', function () {
    $first = LogBus::store();

    expect(LogBus::forgetStores()->store())->not->toBe($first);
});

it('writes to the default store', function () {
    LogBus::write([entry('one'), entry('two')]);

    expect(LogBus::query()->count())->toBe(2);
});

it('fails over to the fallback store when the default store is down', function () {
    $failing = failingPrimary();

    Log::error('Saved by the fallback');

    expect($failing->attempts)->toBe(1)
        ->and(LogBus::query('array')->first()->message)->toBe('Saved by the fallback');
});

it('skips a store that just failed until the retry delay has passed', function () {
    $failing = failingPrimary();
    config()->set('log-bus.retry_after', 30);

    LogBus::write([entry('one')]);
    LogBus::write([entry('two')]);
    LogBus::write([entry('three')]);

    expect($failing->attempts)->toBe(1)
        ->and(LogBus::query('array')->count())->toBe(3);
});

it('retries a failed store on every write when the retry delay is zero', function () {
    $failing = failingPrimary();
    config()->set('log-bus.retry_after', 0);

    LogBus::write([entry('one')]);
    LogBus::write([entry('two')]);

    expect($failing->attempts)->toBe(2)
        ->and(LogBus::query('array')->count())->toBe(2);
});

it('never throws when every store is down', function () {
    failingPrimary(fallback: null);

    Log::error('Nowhere to go');
    LogBus::write([entry('Still nowhere to go')]);

    expect(true)->toBeTrue();
});

it('hands the batch and the errors to the failure callback when every store is down', function () {
    failingPrimary(fallback: null);

    $captured = null;

    LogBus::onFailure(function (array $entries, array $errors) use (&$captured) {
        $captured = [$entries, $errors];
    });

    LogBus::write([entry('Lost')]);

    expect($captured[0][0]->message)->toBe('Lost')
        ->and($captured[1]['failing'])->toBeInstanceOf(RuntimeException::class)
        ->and($captured[1]['failing']->getMessage())->toBe('Store is down.');
});

it('survives a failure callback that throws', function () {
    failingPrimary(fallback: null);

    LogBus::onFailure(fn () => throw new RuntimeException('Callback is broken too'));

    LogBus::write([entry('Lost')]);

    expect(true)->toBeTrue();
});

it('falls back when the mongodb server is unreachable', function () {
    config()->set('log-bus.stores.mongodb.uri', 'mongodb://127.0.0.1:1');
    config()->set('log-bus.stores.mongodb.options', ['serverSelectionTimeoutMS' => 200, 'connectTimeoutMS' => 200]);
    config()->set('log-bus.store', 'mongodb');
    config()->set('log-bus.fallback', 'array');

    Log::error('MongoDB is unreachable');

    expect(LogBus::query('array')->first()->message)->toBe('MongoDB is unreachable');
})->skip(fn () => ! extension_loaded('mongodb'), 'The mongodb extension is not loaded.');

it('falls back when a store server is unreachable', function (string $store, array $config) {
    config()->set("log-bus.stores.{$store}", $config + config("log-bus.stores.{$store}"));
    config()->set('log-bus.store', $store);
    config()->set('log-bus.fallback', 'array');

    Log::error("{$store} is unreachable");

    expect(LogBus::query('array')->first()->message)->toBe("{$store} is unreachable");
})->with([
    'elasticsearch' => ['elasticsearch', ['url' => 'http://127.0.0.1:1', 'connect_timeout' => 0.3, 'timeout' => 0.5]],
    'opensearch' => ['opensearch', ['url' => 'http://127.0.0.1:1', 'connect_timeout' => 0.3, 'timeout' => 0.5]],
    'redis (phpredis)' => ['redis', ['client' => 'phpredis', 'port' => 1, 'timeout' => 0.3]],
    'redis (predis)' => ['redis', ['client' => 'predis', 'port' => 1, 'timeout' => 0.3]],
    'dynamodb' => ['dynamodb', [
        'endpoint' => 'http://127.0.0.1:1',
        'key' => 'local',
        'secret' => 'local',
        'options' => ['retries' => 0, 'http' => ['connect_timeout' => 0.3, 'timeout' => 0.5]],
    ]],
]);

it('treats empty store options from the environment as absent', function () {
    config()->set('log-bus.stores.redis', ['driver' => 'redis', 'username' => '', 'password' => '', 'client' => '', 'max_entries' => '']);
    config()->set('log-bus.stores.dynamodb', ['driver' => 'dynamodb', 'key' => '', 'secret' => '', 'endpoint' => '', 'ttl_days' => '']);

    $property = fn (object $store, string $name) => (new ReflectionProperty($store, $name))->getValue($store);

    expect($property(LogBus::store('redis'), 'password'))->toBeNull()
        ->and($property(LogBus::store('redis'), 'clientName'))->toBeNull()
        ->and($property(LogBus::store('redis'), 'maxEntries'))->toBeNull()
        ->and($property(LogBus::store('dynamodb'), 'endpoint'))->toBeNull()
        ->and($property(LogBus::store('dynamodb'), 'ttlDays'))->toBeNull();
});

it('logs end to end into sqlite', function () {
    $path = sys_get_temp_dir().DIRECTORY_SEPARATOR.'log-bus-tests'.DIRECTORY_SEPARATOR.bin2hex(random_bytes(6)).'.sqlite';

    config()->set('log-bus.stores.sqlite.database', $path);
    config()->set('log-bus.store', 'sqlite');

    Log::error('Into sqlite', ['key' => 'value']);

    $entry = LogBus::query()->first();

    expect($entry->message)->toBe('Into sqlite')
        ->and($entry->context)->toBe(['key' => 'value'])
        ->and(is_file($path))->toBeTrue();

    LogBus::store()->disconnect();

    foreach ([$path, $path.'-wal', $path.'-shm'] as $file) {
        if (is_file($file)) {
            unlink($file);
        }
    }
});

it('logs end to end into mongodb', function () {
    if (! mongoAvailable()) {
        skipOrFail('No MongoDB server available at '.mongoUri());
    }

    config()->set('log-bus.stores.mongodb', [
        'driver' => 'mongodb',
        'uri' => mongoUri(),
        'database' => mongoDatabase(),
        'collection' => 'logs_'.bin2hex(random_bytes(6)),
        'options' => ['serverSelectionTimeoutMS' => 2000],
    ]);
    config()->set('log-bus.store', 'mongodb');

    try {
        LogBus::install();
        Log::error('Into mongodb', ['key' => 'value']);

        $entry = LogBus::query()->first();

        expect($entry->message)->toBe('Into mongodb')
            ->and($entry->context)->toBe(['key' => 'value'])
            ->and(iterator_count(LogBus::store()->collection()->listIndexes()))->toBe(4);
    } finally {
        LogBus::store()->collection()->drop();
    }
});

it('queries through the fluent api', function () {
    LogBus::write([
        entry('Debug note', 'debug', '2026-01-10 08:00:00'),
        entry('Payment failed', 'error', '2026-01-13 11:00:00', 'billing'),
        entry('Database is down', 'critical', '2026-01-14 12:00:00'),
    ]);

    expect(LogBus::query()->minLevel('error')->get()->pluck('message')->all())->toBe(['Database is down', 'Payment failed'])
        ->and(LogBus::query()->channel('billing')->count())->toBe(1)
        ->and(LogBus::query()->oldest()->first()->message)->toBe('Debug note')
        ->and(LogBus::query()->search('nothing like this')->first())->toBeNull();
});

it('prunes by the configured retention', function () {
    config()->set('log-bus.retention_days', 7);

    LogBus::write([
        entry('old', at: 'now -8 days'),
        entry('recent', at: 'now -6 days'),
    ]);

    expect(LogBus::prune())->toBe(1)
        ->and(LogBus::query()->get()->pluck('message')->all())->toBe(['recent']);
});

it('does not prune when retention is disabled', function () {
    config()->set('log-bus.retention_days', null);

    LogBus::write([entry('ancient', at: '2001-01-01 00:00:00')]);

    expect(LogBus::prune())->toBe(0)
        ->and(LogBus::query()->count())->toBe(1);
});

it('prunes before an explicit moment', function () {
    LogBus::write([entry('old', at: '2026-01-01 00:00:00'), entry('new', at: '2026-06-01 00:00:00')]);

    expect(LogBus::prune(new DateTimeImmutable('2026-03-01 00:00:00 UTC')))->toBe(1);
});

it('clears a store', function () {
    LogBus::write([entry()]);
    LogBus::clear();

    expect(LogBus::query()->count())->toBe(0);
});

it('dispatches a queued job when queueing is enabled', function () {
    Bus::fake();
    config()->set('log-bus.queue', ['enabled' => true, 'connection' => 'redis', 'queue' => 'logs']);

    Log::error('Queued', ['order' => 42]);

    Bus::assertDispatched(WriteLogEntries::class, function (WriteLogEntries $job) {
        return $job->connection === 'redis'
            && $job->queue === 'logs'
            && count($job->entries) === 1
            && $job->entries[0]['message'] === 'Queued'
            && $job->entries[0]['context'] === ['order' => 42];
    });

    expect(LogBus::query()->count())->toBe(0);
});

it('writes queued entries when the job runs', function () {
    config()->set('log-bus.queue.enabled', true);
    config()->set('queue.default', 'sync');

    Log::error('Through the queue', ['order' => 42]);

    $entry = LogBus::query()->first();

    expect($entry->message)->toBe('Through the queue')
        ->and($entry->levelName)->toBe('ERROR')
        ->and($entry->context)->toBe(['order' => 42]);
});

it('keeps the queued job payload serializable', function () {
    $job = new WriteLogEntries([entry('Serializable', context: ['a' => ['b' => 1]])->toArray()]);

    $restored = unserialize(serialize($job));
    $restored->handle(app(LogBusManager::class));

    expect(LogBus::query()->first()->context)->toBe(['a' => ['b' => 1]]);
});

it('writes directly when the queue is unavailable', function () {
    config()->set('log-bus.queue.enabled', true);

    $this->app->bind(Dispatcher::class, fn () => throw new RuntimeException('Queue is down'));

    Log::error('Written directly');

    expect(LogBus::query()->first()->message)->toBe('Written directly');
});
