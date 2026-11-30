<?php

declare(strict_types=1);

namespace Siberfx\LogBus;

use Illuminate\Console\Events\CommandFinished;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Log\LogManager;
use Illuminate\Queue\Events\JobExceptionOccurred;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Support\ServiceProvider;
use Siberfx\LogBus\Console\ClearCommand;
use Siberfx\LogBus\Console\InstallCommand;
use Siberfx\LogBus\Console\PruneCommand;
use Siberfx\LogBus\Console\ShowCommand;

class LogBusServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/log-bus.php', 'log-bus');

        $this->app->singleton(LogBusManager::class, static fn (Application $app): LogBusManager => new LogBusManager($app));
        $this->app->alias(LogBusManager::class, 'log-bus');

        $this->registerLogChannel();
    }

    public function boot(): void
    {
        if ($this->app->runningInConsole()) {
            $this->publishes([
                __DIR__.'/../config/log-bus.php' => $this->app->configPath('log-bus.php'),
            ], 'log-bus-config');

            $this->commands([
                InstallCommand::class,
                PruneCommand::class,
                ShowCommand::class,
                ClearCommand::class,
            ]);
        }

        $this->registerFlushing();
    }

    /**
     * Make the "log-bus" logging driver and channel available without touching config/logging.php.
     */
    protected function registerLogChannel(): void
    {
        // Done the moment the log manager is first resolved: late enough for the
        // application's configuration to be final, early enough for the first record.
        $this->callAfterResolving('log', static function (LogManager $log, Application $app): void {
            $config = $app->make('config');

            if ($config->get('log-bus.channel.register', true)) {
                $channel = (string) $config->get('log-bus.channel.name', 'log-bus');

                if (! $config->has("logging.channels.{$channel}")) {
                    $config->set("logging.channels.{$channel}", ['driver' => 'log-bus']);
                }
            }

            if ($config->get('log-bus.channel.emergency_to_stderr', true)) {
                $config->set('logging.channels.emergency.path', 'php://stderr');
            }

            // LogManager rebinds this closure to itself, so it must not rely on $this.
            $log->extend('log-bus', function (Application $app, array $config) {
                return $app->make(LogBusManager::class)->createLogger($config);
            });
        });
    }

    /**
     * Flush buffered records at the end of every request, command and queued job.
     */
    protected function registerFlushing(): void
    {
        $flush = function (): void {
            if ($this->app->resolved(LogBusManager::class)) {
                $this->app->make(LogBusManager::class)->flush();
            }
        };

        $this->app->terminating($flush);

        $events = $this->app->make(Dispatcher::class);

        foreach ([JobProcessed::class, JobExceptionOccurred::class, CommandFinished::class] as $event) {
            $events->listen($event, $flush);
        }
    }
}
