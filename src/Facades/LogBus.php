<?php

declare(strict_types=1);

namespace Siberfx\LogBus\Facades;

use Illuminate\Support\Facades\Facade;
use Siberfx\LogBus\LogBusManager;

/**
 * @method static \Siberfx\LogBus\Contracts\LogStore store(?string $name = null)
 * @method static string getDefaultStore()
 * @method static ?string getFallbackStore()
 * @method static list<string> activeStores()
 * @method static \Siberfx\LogBus\LogBusManager extend(string $driver, \Closure $callback)
 * @method static \Siberfx\LogBus\LogBusManager forgetStores()
 * @method static \Siberfx\LogBus\LogBusManager onFailure(?\Closure $callback)
 * @method static void dispatch(array $entries)
 * @method static void write(array $entries)
 * @method static \Siberfx\LogBus\Query\LogQuery query(?string $store = null)
 * @method static int prune(?\DateTimeInterface $before = null, ?string $store = null)
 * @method static void clear(?string $store = null)
 * @method static void install(?string $store = null)
 * @method static void flush()
 * @method static \Monolog\Logger createLogger(array $config = [])
 *
 * @see LogBusManager
 */
class LogBus extends Facade
{
    protected static function getFacadeAccessor(): string
    {
        return LogBusManager::class;
    }
}
