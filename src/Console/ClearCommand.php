<?php

declare(strict_types=1);

namespace Siberfx\LogBus\Console;

use Illuminate\Console\Command;
use Illuminate\Console\ConfirmableTrait;
use Siberfx\LogBus\LogBusManager;

class ClearCommand extends Command
{
    use ConfirmableTrait;

    protected $signature = 'log-bus:clear
        {--store= : The store to clear (default: the default store)}
        {--force : Do not ask for confirmation in production}';

    protected $description = 'Delete every log record from a store';

    public function handle(LogBusManager $bus): int
    {
        if (! $this->confirmToProceed()) {
            return self::FAILURE;
        }

        $store = $this->option('store') ?? $bus->getDefaultStore();

        $bus->clear($store);

        $this->components->info("Store [{$store}] cleared.");

        return self::SUCCESS;
    }
}
