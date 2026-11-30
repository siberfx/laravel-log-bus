<?php

declare(strict_types=1);

namespace Siberfx\LogBus\Console;

use Illuminate\Console\Command;
use Siberfx\LogBus\LogBusManager;

class ClearCommand extends Command
{
    protected $signature = 'log-bus:clear
        {--store= : The store to clear (default: the default store)}
        {--force : Do not ask for confirmation in production}';

    protected $description = 'Delete every log record from a store';

    public function handle(LogBusManager $bus): int
    {
        $store = $this->option('store') ?? $bus->getDefaultStore();

        if ($this->laravel->environment('production') && ! $this->option('force')) {
            $this->components->warn('Application In Production');

            if (! $this->components->confirm("Delete every log record from store [{$store}]?")) {
                $this->components->warn('Command cancelled.');

                return self::FAILURE;
            }
        }

        $bus->clear($store);

        $this->components->info("Store [{$store}] cleared.");

        return self::SUCCESS;
    }
}
