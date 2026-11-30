<?php

declare(strict_types=1);

namespace Siberfx\LogBus\Tests;

use Closure;
use Orchestra\Testbench\TestCase as Orchestra;
use Siberfx\LogBus\LogBusServiceProvider;

abstract class TestCase extends Orchestra
{
    /** Extra configuration applied before the package boots; see withEnvironment(). */
    public static ?Closure $environment = null;

    protected function tearDown(): void
    {
        self::$environment = null;

        parent::tearDown();
    }

    /**
     * Rebuild the application with the given configuration in place before the package registers.
     */
    public function rebootWith(Closure $environment): void
    {
        self::$environment = $environment;

        $this->refreshApplication();
    }

    protected function getPackageProviders($app): array
    {
        return [LogBusServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        $app['config']->set('logging.default', 'log-bus');
        $app['config']->set('log-bus.store', 'array');
        $app['config']->set('log-bus.fallback', null);
        $app['config']->set('log-bus.last_resort', 'null');
        $app['config']->set('log-bus.queue.enabled', false);

        if (self::$environment !== null) {
            (self::$environment)($app);
        }
    }
}
