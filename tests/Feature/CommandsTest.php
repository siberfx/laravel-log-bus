<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Artisan;
use Siberfx\LogBus\Facades\LogBus;
use Siberfx\LogBus\Tests\Fixtures\FailingStore;

function useFailingStore(string $name = 'failing'): void
{
    LogBus::extend('failing', fn () => new FailingStore);
    config()->set("log-bus.stores.{$name}", ['driver' => 'failing']);
}

/*
|--------------------------------------------------------------------------
| log-bus:install
|--------------------------------------------------------------------------
*/

it('prepares the active stores', function () {
    $this->artisan('log-bus:install', ['--no-publish' => true])
        ->expectsOutputToContain('Store [array]')
        ->assertSuccessful();
});

it('publishes the configuration file', function () {
    $published = config_path('log-bus.php');
    @unlink($published);

    try {
        $this->artisan('log-bus:install')->assertSuccessful();

        expect(is_file($published))->toBeTrue()
            ->and(file_get_contents($published))->toBe(file_get_contents(__DIR__.'/../../config/log-bus.php'));
    } finally {
        @unlink($published);
    }
});

it('fails when a store without fallback cannot be prepared', function () {
    useFailingStore();
    config()->set('log-bus.store', 'failing');

    $this->artisan('log-bus:install', ['--no-publish' => true])
        ->expectsOutputToContain('Store is down.')
        ->assertFailed();
});

it('succeeds when the default store is down but the fallback is ready', function () {
    useFailingStore();
    config()->set('log-bus.store', 'failing');
    config()->set('log-bus.fallback', 'array');

    $this->artisan('log-bus:install', ['--no-publish' => true])
        ->expectsOutputToContain('Store is down.')
        ->assertSuccessful();
});

it('prepares only the requested stores', function () {
    useFailingStore();
    config()->set('log-bus.store', 'failing');

    $this->artisan('log-bus:install', ['--no-publish' => true, '--store' => ['array']])->assertSuccessful();
});

it('writes the log channel to the env file', function (string $before, string $after) {
    $directory = sys_get_temp_dir().DIRECTORY_SEPARATOR.'log-bus-tests'.DIRECTORY_SEPARATOR.bin2hex(random_bytes(6));
    mkdir($directory, 0755, true);
    file_put_contents($directory.DIRECTORY_SEPARATOR.'.env', $before);

    $this->app->useEnvironmentPath($directory);

    try {
        $this->artisan('log-bus:install', ['--no-publish' => true, '--set-channel' => true])->assertSuccessful();

        expect(file_get_contents($directory.DIRECTORY_SEPARATOR.'.env'))->toBe($after);
    } finally {
        unlink($directory.DIRECTORY_SEPARATOR.'.env');
        rmdir($directory);
    }
})->with([
    'replaces an existing value' => ["APP_NAME=Laravel\nLOG_CHANNEL=stack\nLOG_LEVEL=debug\n", "APP_NAME=Laravel\nLOG_CHANNEL=log-bus\nLOG_LEVEL=debug\n"],
    'appends a missing value' => ["APP_NAME=Laravel\n", "APP_NAME=Laravel\n\nLOG_CHANNEL=log-bus\n"],
]);

it('explains what to do when the env file is missing', function () {
    $this->app->useEnvironmentPath(sys_get_temp_dir().DIRECTORY_SEPARATOR.'log-bus-tests'.DIRECTORY_SEPARATOR.'missing');

    $this->artisan('log-bus:install', ['--no-publish' => true, '--set-channel' => true])
        ->expectsOutputToContain('Set LOG_CHANNEL=log-bus yourself')
        ->assertSuccessful();
});

/*
|--------------------------------------------------------------------------
| log-bus:prune
|--------------------------------------------------------------------------
*/

it('prunes records older than the configured retention', function () {
    config()->set('log-bus.retention_days', 7);

    LogBus::write([entry('old', at: 'now -8 days'), entry('recent', at: 'now -6 days')]);

    $this->artisan('log-bus:prune')
        ->expectsOutputToContain('1 deleted')
        ->assertSuccessful();

    expect(LogBus::query()->get()->pluck('message')->all())->toBe(['recent']);
});

it('prunes with an explicit number of days', function () {
    LogBus::write([entry('old', at: 'now -3 days'), entry('recent', at: 'now -1 day')]);

    $this->artisan('log-bus:prune', ['--days' => 2])->assertSuccessful();

    expect(LogBus::query()->get()->pluck('message')->all())->toBe(['recent']);
});

it('prunes nothing when retention is disabled', function () {
    config()->set('log-bus.retention_days', null);

    LogBus::write([entry('ancient', at: '2001-01-01 00:00:00')]);

    $this->artisan('log-bus:prune')
        ->expectsOutputToContain('Retention is disabled')
        ->assertSuccessful();

    expect(LogBus::query()->count())->toBe(1);
});

it('rejects an invalid number of days', function (string $days) {
    LogBus::write([entry('kept', at: 'now -100 days')]);

    $this->artisan('log-bus:prune', ['--days' => $days])->assertExitCode(2);

    expect(LogBus::query()->count())->toBe(1);
})->with(['abc', '-1']);

it('reports stores that could not be pruned', function () {
    useFailingStore();
    config()->set('log-bus.fallback', 'failing');

    $this->artisan('log-bus:prune', ['--days' => 1])
        ->expectsOutputToContain('Store is down.')
        ->assertFailed();
});

/*
|--------------------------------------------------------------------------
| log-bus:show
|--------------------------------------------------------------------------
*/

it('shows recent records', function () {
    LogBus::write([
        entry('Payment failed', 'error', '2026-01-13 11:00:00', 'billing', ['order' => 42]),
        entry('User logged in', 'info', '2026-01-11 09:00:00', 'auth'),
    ]);

    Artisan::call('log-bus:show');
    $output = Artisan::output();

    expect($output)->toContain('Payment failed')
        ->toContain('billing')
        ->toContain('ERROR')
        ->toContain('{"order":42}')
        ->toContain('2026-01-13 11:00:00')
        ->toContain('User logged in');
});

it('filters shown records', function (array $options, array $expected) {
    LogBus::write([
        entry('Debug note', 'debug', '2026-01-10 08:00:00', 'app'),
        entry('User logged in', 'info', '2026-01-11 09:00:00', 'auth'),
        entry('Payment failed', 'error', '2026-01-13 11:00:00', 'billing'),
        entry('Database is down', 'critical', '2026-01-14 12:00:00', 'app'),
    ]);

    Artisan::call('log-bus:show', $options + ['--json' => true]);

    expect(array_column(json_decode(Artisan::output(), true), 'message'))->toBe($expected);
})->with([
    'by level' => [['--level' => ['error', 'debug']], ['Payment failed', 'Debug note']],
    'by minimum level' => [['--min-level' => 'error'], ['Database is down', 'Payment failed']],
    'by channel' => [['--channel' => 'app'], ['Database is down', 'Debug note']],
    'by search' => [['--search' => 'logged'], ['User logged in']],
    'by date range' => [['--from' => '2026-01-11 00:00:00', '--to' => '2026-01-13 23:59:59'], ['Payment failed', 'User logged in']],
    'by limit' => [['--limit' => 1], ['Database is down']],
    'from another store' => [['--store' => 'array', '--limit' => 2], ['Database is down', 'Payment failed']],
]);

it('says so when there is nothing to show', function () {
    $this->artisan('log-bus:show')
        ->expectsOutputToContain('No log records found.')
        ->assertSuccessful();
});

/*
|--------------------------------------------------------------------------
| log-bus:clear
|--------------------------------------------------------------------------
*/

it('clears the default store', function () {
    LogBus::write([entry()]);

    $this->artisan('log-bus:clear')
        ->expectsOutputToContain('Store [array] cleared.')
        ->assertSuccessful();

    expect(LogBus::query()->count())->toBe(0);
});

it('asks for confirmation before clearing in production', function () {
    $this->app['env'] = 'production';

    LogBus::write([entry()]);

    $this->artisan('log-bus:clear')
        ->expectsConfirmation('Delete every log record from store [array]?', 'no')
        ->assertFailed();

    expect(LogBus::query()->count())->toBe(1);

    $this->artisan('log-bus:clear')
        ->expectsConfirmation('Delete every log record from store [array]?', 'yes')
        ->assertSuccessful();

    expect(LogBus::query()->count())->toBe(0);

    LogBus::write([entry()]);

    $this->artisan('log-bus:clear', ['--force' => true])->assertSuccessful();

    expect(LogBus::query()->count())->toBe(0);
});
