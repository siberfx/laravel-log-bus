<?php

declare(strict_types=1);

use Siberfx\LogBus\Data\LogEntry;
use Siberfx\LogBus\Exceptions\LogBusException;
use Siberfx\LogBus\Query\LogQuery;
use Siberfx\LogBus\Stores\DynamoDbStore;
use Siberfx\LogBus\Stores\RedisStore;
use Siberfx\LogBus\Stores\SqliteStore;

/*
 * Every store must behave the same. These tests run against each driver;
 * the MongoDB ones are skipped when no server is reachable.
 */

afterEach(fn () => cleanUpStores());

/**
 * @return list<string>
 */
function messages(array $entries): array
{
    return array_map(static fn (LogEntry $entry): string => $entry->message, $entries);
}

function seeded(string $driver): array
{
    $store = makeStore($driver);

    $store->write([
        entry('Debug note', 'debug', '2026-01-10 08:00:00', 'app'),
        entry('User logged in', 'info', '2026-01-11 09:00:00', 'auth'),
        entry('Disk almost full', 'warning', '2026-01-12 10:00:00', 'app'),
        entry('Payment failed', 'error', '2026-01-13 11:00:00', 'billing'),
        entry('Database is down', 'critical', '2026-01-14 12:00:00', 'app'),
    ]);

    return [$store, new LogQuery($store)];
}

it('can be installed repeatedly', function (string $driver) {
    $store = makeStore($driver);

    $store->install();
    $store->install();

    expect($store->count(new LogQuery($store)))->toBe(0);
})->with('stores');

it('stores and returns entries intact', function (string $driver) {
    $store = makeStore($driver);

    $store->write([entry(
        message: 'Order #42 paid — çok güzel ✓',
        level: 'notice',
        at: '2026-02-03 04:05:06.789',
        channel: 'shop',
        context: ['order' => ['id' => 42, 'total' => 19.5, 'tags' => ['a', 'b']], 'paid' => true, 'note' => null],
    )]);

    $entries = $store->search(new LogQuery($store));

    expect($entries)->toHaveCount(1);

    $entry = $entries[0];

    expect($entry->id)->toBeString()->not->toBeEmpty()
        ->and($entry->message)->toBe('Order #42 paid — çok güzel ✓')
        ->and($entry->level)->toBe(250)
        ->and($entry->levelName)->toBe('NOTICE')
        ->and($entry->channel)->toBe('shop')
        ->and($entry->context)->toBe(['order' => ['id' => 42, 'total' => 19.5, 'tags' => ['a', 'b']], 'paid' => true, 'note' => null])
        ->and($entry->extra)->toBe([])
        ->and($entry->loggedAtUtc()->format('Y-m-d H:i:s.v'))->toBe('2026-02-03 04:05:06.789');
})->with('stores');

it('ignores an empty batch', function (string $driver) {
    $store = makeStore($driver);

    $store->write([]);

    expect($store->count(new LogQuery($store)))->toBe(0);
})->with('stores');

it('returns the newest entries first by default', function (string $driver) {
    [$store, $query] = seeded($driver);

    expect(messages($store->search($query)))->toBe([
        'Database is down', 'Payment failed', 'Disk almost full', 'User logged in', 'Debug note',
    ]);
})->with('stores');

it('can return the oldest entries first', function (string $driver) {
    [$store, $query] = seeded($driver);

    expect(messages($store->search($query->oldest()))[0])->toBe('Debug note');
})->with('stores');

it('keeps the write order for entries logged at the same moment', function (string $driver) {
    $store = makeStore($driver);

    $store->write([entry('first'), entry('second'), entry('third')]);

    expect(messages($store->search((new LogQuery($store))->oldest())))->toBe(['first', 'second', 'third'])
        ->and(messages($store->search(new LogQuery($store))))->toBe(['third', 'second', 'first']);
})->with('stores');

it('filters by exact levels', function (string $driver) {
    [$store, $query] = seeded($driver);

    expect(messages($store->search($query->level('error', 'debug'))))->toBe(['Payment failed', 'Debug note']);
})->with('stores');

it('filters by minimum level', function (string $driver) {
    [$store, $query] = seeded($driver);

    expect(messages($store->search($query->minLevel('warning'))))->toBe(['Database is down', 'Payment failed', 'Disk almost full']);
})->with('stores');

it('filters by channel', function (string $driver) {
    [$store, $query] = seeded($driver);

    expect(messages($store->search($query->channel('app'))))->toBe(['Database is down', 'Disk almost full', 'Debug note']);
})->with('stores');

it('searches messages case-insensitively', function (string $driver) {
    [$store, $query] = seeded($driver);

    expect(messages($store->search($query->search('DOWN'))))->toBe(['Database is down']);
})->with('stores');

it('treats wildcard characters in a search literally', function (string $driver) {
    $store = makeStore($driver);

    $store->write([entry('100% done'), entry('100 percent done'), entry('file_name.txt'), entry('fileXname.txt'), entry('a.b (c) [d]')]);

    expect(messages($store->search((new LogQuery($store))->search('100%'))))->toBe(['100% done'])
        ->and(messages($store->search((new LogQuery($store))->search('file_name'))))->toBe(['file_name.txt'])
        ->and(messages($store->search((new LogQuery($store))->search('.b (c) [d]'))))->toBe(['a.b (c) [d]'])
        ->and($store->count((new LogQuery($store))->search('.*')))->toBe(0);
})->with('stores');

it('filters by date range, inclusive', function (string $driver) {
    [$store, $query] = seeded($driver);

    $query->between('2026-01-11 09:00:00 UTC', '2026-01-13 11:00:00 UTC');

    expect(messages($store->search($query)))->toBe(['Payment failed', 'Disk almost full', 'User logged in']);
})->with('stores');

it('compares dates across timezones', function (string $driver) {
    [$store, $query] = seeded($driver);

    // 2026-01-14 12:00 UTC is 15:00 in Istanbul.
    $query->from(new DateTimeImmutable('2026-01-14 15:00:00', new DateTimeZone('Europe/Istanbul')));

    expect(messages($store->search($query)))->toBe(['Database is down']);
})->with('stores');

it('combines filters', function (string $driver) {
    [$store, $query] = seeded($driver);

    $query->channel('app')->minLevel('warning')->search('disk')->from('2026-01-01 UTC');

    expect(messages($store->search($query)))->toBe(['Disk almost full'])
        ->and($store->count($query))->toBe(1);
})->with('stores');

it('limits and offsets results', function (string $driver) {
    [$store, $query] = seeded($driver);

    expect(messages($store->search($query->limit(2))))->toBe(['Database is down', 'Payment failed'])
        ->and(messages($store->search($query->limit(2)->offset(2))))->toBe(['Disk almost full', 'User logged in'])
        ->and(messages($store->search($query->limit(null)->offset(3))))->toBe(['User logged in', 'Debug note'])
        ->and($store->search($query->limit(0)->offset(0)))->toBe([]);
})->with('stores');

it('counts matching entries regardless of limit', function (string $driver) {
    [$store, $query] = seeded($driver);

    expect($store->count($query))->toBe(5)
        ->and($store->count($query->minLevel('error')->limit(1)))->toBe(2);
})->with('stores');

it('prunes entries older than a moment', function (string $driver) {
    [$store, $query] = seeded($driver);

    $deleted = $store->prune(new DateTimeImmutable('2026-01-12 10:00:00', new DateTimeZone('UTC')));

    expect($deleted)->toBe(2)
        ->and(messages($store->search($query)))->toBe(['Database is down', 'Payment failed', 'Disk almost full']);
})->with('stores');

it('clears every entry', function (string $driver) {
    [$store, $query] = seeded($driver);

    $store->clear();

    expect($store->count($query))->toBe(0);
})->with('stores');

it('returns dates in the default timezone', function (string $driver) {
    $previous = date_default_timezone_get();
    date_default_timezone_set('Europe/Istanbul');

    try {
        [$store, $query] = seeded($driver);
        $entry = $store->search($query->limit(1))[0];

        expect($entry->loggedAt->format('Y-m-d H:i:s'))->toBe('2026-01-14 15:00:00')
            ->and($entry->loggedAtUtc()->format('Y-m-d H:i:s'))->toBe('2026-01-14 12:00:00');
    } finally {
        date_default_timezone_set($previous);
    }
})->with('stores');

/*
|--------------------------------------------------------------------------
| SQLite specifics
|--------------------------------------------------------------------------
*/

it('creates the sqlite database file and its directory on first use', function () {
    $directory = sys_get_temp_dir().DIRECTORY_SEPARATOR.'log-bus-tests'.DIRECTORY_SEPARATOR.bin2hex(random_bytes(6));
    $path = $directory.DIRECTORY_SEPARATOR.'nested'.DIRECTORY_SEPARATOR.'logs.sqlite';

    $store = new SqliteStore($path);

    expect(is_file($path))->toBeFalse();

    $store->write([entry('Persisted')]);
    $store->disconnect();

    expect(is_file($path))->toBeTrue();

    $reopened = new SqliteStore($path);

    expect(messages($reopened->search(new LogQuery($reopened))))->toBe(['Persisted']);

    $reopened->disconnect();

    foreach ([$path, $path.'-wal', $path.'-shm'] as $file) {
        if (is_file($file)) {
            unlink($file);
        }
    }

    rmdir(dirname($path));
    rmdir($directory);
});

it('supports a custom sqlite table name', function () {
    $store = new SqliteStore(':memory:', 'application_logs');

    $store->write([entry('Custom table')]);

    expect($store->count(new LogQuery($store)))->toBe(1);
});

it('rejects unsafe sqlite table names', function (string $table) {
    new SqliteStore(':memory:', $table);
})->with(['logs; DROP TABLE logs', 'my-logs', '1logs', '', 'lo"gs'])->throws(InvalidArgumentException::class);

it('rolls back the whole batch when a sqlite write fails', function () {
    $store = new SqliteStore(':memory:');
    $store->write([entry('Kept')]);

    // Make the database refuse one specific row, so the second insert of the batch fails.
    (new ReflectionProperty(SqliteStore::class, 'pdo'))->getValue($store)->exec(
        "CREATE TRIGGER refuse BEFORE INSERT ON logs WHEN NEW.message = 'refuse' BEGIN SELECT RAISE(ABORT, 'refused'); END"
    );

    expect(fn () => $store->write([entry('Lost'), entry('refuse')]))->toThrow(PDOException::class)
        ->and(messages($store->search(new LogQuery($store))))->toBe(['Kept']);
});

/*
|--------------------------------------------------------------------------
| Redis specifics
|--------------------------------------------------------------------------
*/

it('keeps only the newest redis entries when a maximum is set', function (string $client) {
    if (! redisAvailable($client)) {
        skipOrFail("No Redis server (or no {$client} client) available.");
    }

    $store = new RedisStore(
        host: redisHost(),
        port: redisPort(),
        prefix: 'log-bus-tests-'.bin2hex(random_bytes(6)),
        clientName: $client,
        maxEntries: 3,
    );

    try {
        $store->write([
            entry('one', at: '2026-01-10 08:00:00'),
            entry('two', at: '2026-01-11 08:00:00'),
            entry('three', at: '2026-01-12 08:00:00'),
            entry('four', at: '2026-01-13 08:00:00'),
        ]);
        $store->write([entry('five', at: '2026-01-14 08:00:00')]);

        expect(messages($store->search(new LogQuery($store))))->toBe(['five', 'four', 'three']);
    } finally {
        $store->destroy();
    }
})->with(['phpredis', 'predis']);

it('reads more redis entries than fit in one chunk', function () {
    $store = makeStore('redis-phpredis');

    $store->write(array_map(
        static fn (int $i): LogEntry => entry("entry {$i}", $i % 2 === 0 ? 'error' : 'info'),
        range(1, 1200),
    ));

    $errors = (new LogQuery($store))->level('error');

    expect($store->count(new LogQuery($store)))->toBe(1200)
        ->and($store->count($errors))->toBe(600)
        ->and(messages($store->search($errors->oldest()->offset(598))))->toBe(['entry 1198', 'entry 1200']);
});

it('fails clearly when the requested redis client is missing', function () {
    (new RedisStore(clientName: 'phpredis'))->install();
})->skip(fn () => extension_loaded('redis'), 'The redis extension is loaded.')
    ->throws(LogBusException::class);

/*
|--------------------------------------------------------------------------
| Elasticsearch / OpenSearch specifics
|--------------------------------------------------------------------------
*/

it('creates the search index with its mapping on first write', function (string $engine) {
    $store = makeStore($engine);
    $index = (new ReflectionProperty($store, 'index'))->getValue($store);

    $store->write([entry('Created on demand')]);

    [, $mapping] = $store->request('GET', "/{$index}/_mapping");
    $properties = $mapping["{$index}-000001"]['mappings']['properties'];

    expect($properties['channel']['type'])->toBe('keyword')
        ->and($properties['logged_at']['type'])->toBe('date')
        ->and($properties['context']['enabled'])->toBeFalse()
        ->and(messages($store->search(new LogQuery($store))))->toBe(['Created on demand']);
})->with(['elasticsearch', 'opensearch']);

it('stores contexts whose shape changes between entries', function (string $engine) {
    $store = makeStore($engine);

    $store->write([
        entry('first', context: ['user' => 42]),
        entry('second', context: ['user' => ['id' => 42]]),
        entry('third', context: ['user' => 'forty-two', 'list' => [1, 'two']]),
        entry('fourth', context: ['only', 'a', 'list']),
    ]);

    $contexts = array_map(fn ($entry) => $entry->context, $store->search((new LogQuery($store))->oldest()));

    expect($contexts)->toBe([
        ['user' => 42],
        ['user' => ['id' => 42]],
        ['user' => 'forty-two', 'list' => [1, 'two']],
        ['only', 'a', 'list'],
    ]);
})->with(['elasticsearch', 'opensearch']);

it('pages through more search results than one request returns', function (string $engine) {
    $store = makeStore($engine);

    $store->write(array_map(static fn (int $i): LogEntry => entry("entry {$i}"), range(1, 1100)));

    $entries = $store->search((new LogQuery($store))->oldest());

    expect($entries)->toHaveCount(1100)
        ->and($entries[1099]->message)->toBe('entry 1100')
        ->and(messages($store->search((new LogQuery($store))->oldest()->offset(1098)->limit(5))))->toBe(['entry 1099', 'entry 1100']);
})->with(['elasticsearch', 'opensearch']);

it('reads from a search index that does not exist yet', function (string $engine) {
    $store = makeStore($engine);

    expect($store->search(new LogQuery($store)))->toBe([])
        ->and($store->count(new LogQuery($store)))->toBe(0)
        ->and($store->prune(new DateTimeImmutable))->toBe(0);

    $store->clear();
})->with(['elasticsearch', 'opensearch']);

/*
|--------------------------------------------------------------------------
| DynamoDB specifics
|--------------------------------------------------------------------------
*/

it('creates the dynamodb table on first write', function () {
    $store = makeStore('dynamodb');
    $table = (new ReflectionProperty($store, 'table'))->getValue($store);

    $store->write([entry('Created on demand')]);

    $description = $store->client()->describeTable(['TableName' => $table])['Table'];

    expect($description['KeySchema'])->toBe([
        ['AttributeName' => 'pk', 'KeyType' => 'HASH'],
        ['AttributeName' => 'sk', 'KeyType' => 'RANGE'],
    ])->and(messages($store->search(new LogQuery($store))))->toBe(['Created on demand']);
});

it('writes more dynamodb items than fit in one batch', function () {
    $store = makeStore('dynamodb');

    $store->write(array_map(
        static fn (int $i): LogEntry => entry("entry {$i}", $i % 2 === 0 ? 'error' : 'info'),
        range(1, 60),
    ));

    expect($store->count(new LogQuery($store)))->toBe(60)
        ->and($store->count((new LogQuery($store))->level('error')))->toBe(30)
        ->and(messages($store->search((new LogQuery($store))->oldest()->offset(58))))->toBe(['entry 59', 'entry 60']);
});

it('forgets dynamodb days that were pruned completely', function () {
    $store = makeStore('dynamodb');

    $store->write([
        entry('old', at: '2026-01-10 08:00:00'),
        entry('same day, earlier', at: '2026-01-12 08:00:00'),
        entry('same day, later', at: '2026-01-12 20:00:00'),
    ]);

    $days = fn () => (new ReflectionMethod($store, 'days'))->invoke($store);

    expect($days())->toBe(['2026-01-10', '2026-01-12'])
        ->and($store->prune(new DateTimeImmutable('2026-01-12 12:00:00', new DateTimeZone('UTC'))))->toBe(2)
        ->and($days())->toBe(['2026-01-12'])
        ->and(messages($store->search(new LogQuery($store))))->toBe(['same day, later']);
});

it('stamps dynamodb items with an expiry when a ttl is set', function () {
    if (! dynamoAvailable()) {
        skipOrFail('No DynamoDB endpoint available at '.dynamoEndpoint());
    }

    $table = 'logs_'.bin2hex(random_bytes(6));
    $store = new DynamoDbStore($table, 'us-east-1', 'local', 'local', dynamoEndpoint(), ttlDays: 7);

    try {
        $store->write([entry('Expiring', at: '2026-01-10 00:00:00')]);

        $items = $store->client()->query([
            'TableName' => $table,
            'KeyConditionExpression' => 'pk = :pk',
            'ExpressionAttributeValues' => [':pk' => ['S' => 'day#2026-01-10']],
        ])['Items'];

        expect($items)->toHaveCount(1)
            ->and((int) $items[0]['expires_at']['N'])->toBe(strtotime('2026-01-17 00:00:00 UTC'));
    } finally {
        $store->destroy();
    }
});
