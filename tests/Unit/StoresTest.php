<?php

declare(strict_types=1);

use Siberfx\LogBus\Data\LogEntry;
use Siberfx\LogBus\Query\LogQuery;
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
