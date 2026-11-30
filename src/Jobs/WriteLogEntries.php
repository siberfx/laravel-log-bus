<?php

declare(strict_types=1);

namespace Siberfx\LogBus\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Queue\InteractsWithQueue;
use Siberfx\LogBus\Data\LogEntry;
use Siberfx\LogBus\LogBusManager;

/**
 * Writes a batch of log entries to the stores from a queue worker.
 */
class WriteLogEntries implements ShouldQueue
{
    use InteractsWithQueue;
    use Queueable;

    /**
     * @param  list<array<string, mixed>>  $entries  Entries in their array form (LogEntry::toArray()).
     */
    public function __construct(public array $entries) {}

    public function handle(LogBusManager $bus): void
    {
        $bus->write(array_map(LogEntry::fromArray(...), $this->entries));
    }
}
