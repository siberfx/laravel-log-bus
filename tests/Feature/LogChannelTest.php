<?php

declare(strict_types=1);

use Illuminate\Console\Events\CommandFinished;
use Illuminate\Contracts\Queue\Job;
use Illuminate\Queue\Events\JobExceptionOccurred;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Support\Facades\Log;
use Monolog\Logger;
use Siberfx\LogBus\Contracts\LogStore;
use Siberfx\LogBus\Facades\LogBus;
use Siberfx\LogBus\Monolog\LogBusHandler;
use Siberfx\LogBus\Query\LogQuery;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\NullOutput;

function handler(): LogBusHandler
{
    return Log::channel('log-bus')->getLogger()->getHandlers()[0];
}

it('registers the log-bus channel without touching the logging config file', function () {
    // The channel is registered the moment the log manager is first resolved.
    app('log');

    expect(config('logging.channels.log-bus'))->toBe(['driver' => 'log-bus'])
        ->and(Log::channel('log-bus')->getLogger())->toBeInstanceOf(Logger::class)
        ->and(handler())->toBeInstanceOf(LogBusHandler::class);
});

it('keeps a log-bus channel the application defined itself', function () {
    withEnvironment(function ($app) {
        $app['config']->set('logging.channels.log-bus', ['driver' => 'log-bus', 'level' => 'error', 'name' => 'custom']);
    });

    expect(config('logging.channels.log-bus'))->toBe(['driver' => 'log-bus', 'level' => 'error', 'name' => 'custom']);

    Log::channel('log-bus')->warning('Below the channel level');
    Log::channel('log-bus')->error('At the channel level');

    $entries = LogBus::query()->get();

    expect($entries)->toHaveCount(1)
        ->and($entries[0]->message)->toBe('At the channel level')
        ->and($entries[0]->channel)->toBe('custom');
});

it('can register the channel under another name', function () {
    withEnvironment(function ($app) {
        $app['config']->set('log-bus.channel.name', 'database');
    });

    Log::channel('database')->error('Named channel');

    expect(config('logging.channels.log-bus'))->toBeNull()
        ->and(LogBus::query()->first()->message)->toBe('Named channel');
});

it('does not register a channel when told not to', function () {
    withEnvironment(function ($app) {
        $app['config']->set('log-bus.channel.register', false);
    });

    app('log');

    expect(config('logging.channels.log-bus'))->toBeNull();
});

it('stores records logged through the default channel', function () {
    Log::error('Payment failed', ['order' => 42]);

    $entry = LogBus::query()->first();

    expect($entry->message)->toBe('Payment failed')
        ->and($entry->levelName)->toBe('ERROR')
        ->and($entry->channel)->toBe('testing')
        ->and($entry->context)->toBe(['order' => 42]);
});

it('never writes a physical log file', function () {
    $file = storage_path('logs/laravel.log');

    if (is_file($file)) {
        unlink($file);
    }

    Log::emergency('Nothing on disk');
    Log::info('Still nothing on disk');
    LogBus::flush();

    expect(is_file($file))->toBeFalse()
        ->and(glob(storage_path('logs/*.log')))->toBe([])
        ->and(LogBus::query()->count())->toBe(2);
});

it('points the emergency logger at stderr instead of a file', function () {
    app('log');

    expect(config('logging.channels.emergency.path'))->toBe('php://stderr');
});

it('leaves the emergency logger alone when told to', function () {
    withEnvironment(function ($app) {
        $app['config']->set('log-bus.channel.emergency_to_stderr', false);
    });

    app('log');

    expect(config('logging.channels.emergency.path'))->not->toBe('php://stderr');
});

it('buffers records until the buffer is full', function () {
    withEnvironment(function ($app) {
        $app['config']->set('log-bus.buffer.size', 3);
    });

    Log::info('one');
    Log::info('two');

    expect(LogBus::query()->count())->toBe(0)
        ->and(handler()->pending())->toBe(2);

    Log::info('three');

    expect(LogBus::query()->count())->toBe(3)
        ->and(handler()->pending())->toBe(0);
});

it('writes immediately once a record reaches the flush level', function () {
    Log::info('buffered');
    Log::warning('still buffered');

    expect(LogBus::query()->count())->toBe(0);

    Log::error('flushes everything');

    expect(LogBus::query()->oldest()->get()->pluck('message')->all())
        ->toBe(['buffered', 'still buffered', 'flushes everything']);
});

it('writes every record immediately with a buffer size of one', function () {
    withEnvironment(function ($app) {
        $app['config']->set('log-bus.buffer.size', 1);
    });

    Log::debug('immediate');

    expect(LogBus::query()->count())->toBe(1);
});

it('can disable the flush level', function () {
    withEnvironment(function ($app) {
        $app['config']->set('log-bus.buffer.flush_level', null);
    });

    Log::emergency('buffered anyway');

    expect(LogBus::query()->count())->toBe(0);

    LogBus::flush();

    expect(LogBus::query()->count())->toBe(1);
});

it('flushes buffered records when the application terminates', function () {
    Log::info('written at the end of the request');

    expect(LogBus::query()->count())->toBe(0);

    $this->app->terminate();

    expect(LogBus::query()->count())->toBe(1);
});

it('flushes buffered records after a queued job and after a command', function (string $event) {
    Log::info('written after '.$event);

    expect(LogBus::query()->count())->toBe(0);

    event(match ($event) {
        'job' => new JobProcessed('sync', Mockery::mock(Job::class)),
        'failed job' => new JobExceptionOccurred('sync', Mockery::mock(Job::class), new Exception),
        'command' => new CommandFinished(
            'inspire',
            new ArrayInput([]),
            new NullOutput,
            0,
        ),
    });

    expect(LogBus::query()->count())->toBe(1);
})->with(['job', 'failed job', 'command']);

it('flushes when the handler is closed or reset', function () {
    Log::info('one');
    handler()->close();

    expect(LogBus::query()->count())->toBe(1);

    Log::info('two');
    handler()->reset();

    expect(LogBus::query()->count())->toBe(2);
});

it('respects the configured channel level', function () {
    withEnvironment(function ($app) {
        $app['config']->set('log-bus.channel.level', 'warning');
    });

    Log::info('ignored');
    Log::warning('kept');
    LogBus::flush();

    expect(LogBus::query()->get()->pluck('message')->all())->toBe(['kept']);
});

it('replaces placeholders in the message', function () {
    Log::error('User {id} failed to log in', ['id' => 7]);

    expect(LogBus::query()->first()->message)->toBe('User 7 failed to log in');
});

it('can leave placeholders untouched', function () {
    withEnvironment(function ($app) {
        $app['config']->set('log-bus.channel.replace_placeholders', false);
    });

    Log::error('User {id} failed to log in', ['id' => 7]);

    expect(LogBus::query()->first()->message)->toBe('User {id} failed to log in');
});

it('stores exceptions passed in the context', function () {
    Log::error('Unhandled', ['exception' => new LogicException('Broken invariant')]);

    $exception = LogBus::query()->first()->context['exception'];

    expect($exception['class'])->toBe(LogicException::class)
        ->and($exception['message'])->toBe('Broken invariant')
        ->and($exception['file'])->toContain('LogChannelTest.php');
});

it('stores shared context', function () {
    Log::shareContext(['request_id' => 'abc-123']);
    Log::error('With shared context');

    expect(LogBus::query()->first()->context)->toBe(['request_id' => 'abc-123']);
});

it('works as part of a stack channel', function () {
    withEnvironment(function ($app) {
        $app['config']->set('logging.channels.stack', ['driver' => 'stack', 'channels' => ['log-bus']]);
    });

    Log::channel('stack')->error('Through a stack');

    expect(LogBus::query()->first()->message)->toBe('Through a stack');
});

it('keeps logging while a store logs during a write', function () {
    LogBus::extend('chatty', fn () => new class implements LogStore
    {
        public array $batches = [];

        public function install(): void {}

        public function write(array $entries): void
        {
            $this->batches[] = array_map(fn ($entry) => $entry->message, $entries);

            if (count($this->batches) === 1) {
                Log::error('logged by the store itself');
            }
        }

        public function search(LogQuery $query): array
        {
            return [];
        }

        public function count(LogQuery $query): int
        {
            return 0;
        }

        public function prune(DateTimeInterface $before): int
        {
            return 0;
        }

        public function clear(): void {}
    });

    config()->set('log-bus.stores.chatty', ['driver' => 'chatty']);
    config()->set('log-bus.store', 'chatty');

    Log::error('from the application');

    expect(LogBus::store()->batches)->toBe([['from the application'], ['logged by the store itself']]);
});
