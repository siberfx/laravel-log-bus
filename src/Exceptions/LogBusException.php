<?php

declare(strict_types=1);

namespace Siberfx\LogBus\Exceptions;

use RuntimeException;

class LogBusException extends RuntimeException
{
    public static function storeNotConfigured(string $name): self
    {
        return new self("Log store [{$name}] is not configured. Add it to the [stores] array of config/log-bus.php.");
    }

    public static function driverNotSupported(string $driver): self
    {
        return new self("Log store driver [{$driver}] is not supported. Register it with LogBus::extend().");
    }

    public static function missingDependency(string $store, string $requirement): self
    {
        return new self("The [{$store}] log store requires {$requirement}.");
    }
}
