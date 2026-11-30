<?php

declare(strict_types=1);

namespace Siberfx\LogBus\Stores;

use DateTimeInterface;
use DateTimeZone;
use Siberfx\LogBus\Contracts\LogStore;
use Siberfx\LogBus\Data\LogEntry;
use Siberfx\LogBus\Query\LogQuery;

/**
 * Keeps entries in memory for the lifetime of the process. Meant for tests.
 */
final class ArrayStore implements LogStore
{
    /** @var list<LogEntry> */
    private array $entries = [];

    private int $sequence = 0;

    public function install(): void {}

    public function write(array $entries): void
    {
        foreach ($entries as $entry) {
            $this->entries[] = new LogEntry(
                message: $entry->message,
                level: $entry->level,
                levelName: $entry->levelName,
                channel: $entry->channel,
                loggedAt: $entry->loggedAt,
                context: $entry->context,
                extra: $entry->extra,
                id: (string) ++$this->sequence,
            );
        }
    }

    public function search(LogQuery $query): array
    {
        $matches = $this->matching($query);

        usort($matches, static function (LogEntry $a, LogEntry $b) use ($query): int {
            $order = [$a->loggedAt, (int) $a->id] <=> [$b->loggedAt, (int) $b->id];

            return $query->descending ? -$order : $order;
        });

        $timezone = new DateTimeZone(date_default_timezone_get());

        return array_map(static fn (LogEntry $entry): LogEntry => new LogEntry(
            message: $entry->message,
            level: $entry->level,
            levelName: $entry->levelName,
            channel: $entry->channel,
            loggedAt: $entry->loggedAt->setTimezone($timezone),
            context: $entry->context,
            extra: $entry->extra,
            id: $entry->id,
        ), array_slice($matches, $query->offset, $query->limit));
    }

    public function count(LogQuery $query): int
    {
        return count($this->matching($query));
    }

    public function prune(DateTimeInterface $before): int
    {
        $total = count($this->entries);

        $this->entries = array_values(array_filter(
            $this->entries,
            static fn (LogEntry $entry): bool => $entry->loggedAt >= $before,
        ));

        return $total - count($this->entries);
    }

    public function clear(): void
    {
        $this->entries = [];
    }

    /**
     * Every entry currently held, in the order it was written.
     *
     * @return list<LogEntry>
     */
    public function all(): array
    {
        return $this->entries;
    }

    /**
     * @return list<LogEntry>
     */
    private function matching(LogQuery $query): array
    {
        return array_values(array_filter($this->entries, $query->matches(...)));
    }
}
