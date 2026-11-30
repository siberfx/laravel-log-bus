<?php

declare(strict_types=1);

namespace Siberfx\LogBus\Console;

use DateTimeImmutable;
use Illuminate\Console\Command;
use Siberfx\LogBus\LogBusManager;
use Throwable;

class PruneCommand extends Command
{
    protected $signature = 'log-bus:prune
        {--days= : Delete records older than this many days (default: log-bus.retention_days)}
        {--store=* : Only prune the given store(s) instead of the default and fallback store}';

    protected $description = 'Delete log records older than the retention period';

    public function handle(LogBusManager $bus): int
    {
        $days = $this->option('days') ?? config('log-bus.retention_days');

        if ($days === null || $days === '') {
            $this->components->info('Retention is disabled; nothing was pruned.');

            return self::SUCCESS;
        }

        if (! is_numeric($days) || (int) $days < 0) {
            $this->components->error('The --days option must be a positive number.');

            return self::INVALID;
        }

        $before = new DateTimeImmutable('-'.(int) $days.' days');
        $status = self::SUCCESS;

        foreach ($this->option('store') ?: $bus->activeStores() as $store) {
            try {
                $deleted = $bus->prune($before, $store);
                $this->components->twoColumnDetail("Store [{$store}]", "{$deleted} deleted");
            } catch (Throwable $e) {
                $status = self::FAILURE;
                $this->components->twoColumnDetail("Store [{$store}]", '<fg=red;options=bold>FAILED</>');
                $this->components->warn($e->getMessage());
            }
        }

        return $status;
    }
}
