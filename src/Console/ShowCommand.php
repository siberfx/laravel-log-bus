<?php

declare(strict_types=1);

namespace Siberfx\LogBus\Console;

use Illuminate\Console\Command;
use Illuminate\Support\Str;
use Siberfx\LogBus\Data\LogEntry;
use Siberfx\LogBus\LogBusManager;

class ShowCommand extends Command
{
    protected $signature = 'log-bus:show
        {--level=* : Only show these levels (e.g. --level=error --level=critical)}
        {--min-level= : Only show records at or above this level}
        {--channel= : Only show records of this channel}
        {--search= : Only show records whose message contains this text}
        {--from= : Only show records logged at or after this moment}
        {--to= : Only show records logged at or before this moment}
        {--limit=20 : The number of records to show}
        {--store= : The store to read from (default: the default store)}
        {--json : Output the records as JSON}';

    protected $description = 'Show the most recent log records stored in the database';

    public function handle(LogBusManager $bus): int
    {
        $query = $bus->query($this->option('store'))->latest()->limit(max(1, (int) $this->option('limit')));

        if ($levels = $this->option('level')) {
            $query->level(...$levels);
        }

        if ($minLevel = $this->option('min-level')) {
            $query->minLevel($minLevel);
        }

        if ($channel = $this->option('channel')) {
            $query->channel($channel);
        }

        if ($search = $this->option('search')) {
            $query->search($search);
        }

        if ($from = $this->option('from')) {
            $query->from($from);
        }

        if ($to = $this->option('to')) {
            $query->to($to);
        }

        $entries = $query->get();

        if ($this->option('json')) {
            $this->line((string) json_encode($entries, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

            return self::SUCCESS;
        }

        if ($entries->isEmpty()) {
            $this->components->info('No log records found.');

            return self::SUCCESS;
        }

        $this->table(
            ['Logged at', 'Channel', 'Level', 'Message', 'Context'],
            $entries->map(static fn (LogEntry $entry): array => [
                $entry->loggedAt->format('Y-m-d H:i:s'),
                $entry->channel,
                $entry->levelName,
                Str::limit($entry->message, 80),
                $entry->context === [] ? '' : Str::limit($entry->contextJson(), 60),
            ])->all(),
        );

        return self::SUCCESS;
    }
}
