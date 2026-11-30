<?php

declare(strict_types=1);

namespace Siberfx\LogBus\Contracts;

use DateTimeInterface;
use Siberfx\LogBus\Data\LogEntry;
use Siberfx\LogBus\Query\LogQuery;

interface LogStore
{
    /**
     * Prepare the store (schema, indexes). Must be safe to call repeatedly.
     */
    public function install(): void;

    /**
     * Persist a batch of log entries.
     *
     * @param  list<LogEntry>  $entries
     */
    public function write(array $entries): void;

    /**
     * Return the entries matching the given query.
     *
     * @return list<LogEntry>
     */
    public function search(LogQuery $query): array;

    /**
     * Count the entries matching the given query (limit and offset are ignored).
     */
    public function count(LogQuery $query): int;

    /**
     * Delete every entry logged before the given moment and return how many were removed.
     */
    public function prune(DateTimeInterface $before): int;

    /**
     * Delete every entry.
     */
    public function clear(): void;
}
