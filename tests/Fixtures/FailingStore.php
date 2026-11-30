<?php

declare(strict_types=1);

namespace Siberfx\LogBus\Tests\Fixtures;

use DateTimeInterface;
use RuntimeException;
use Siberfx\LogBus\Contracts\LogStore;
use Siberfx\LogBus\Query\LogQuery;

/**
 * A store whose every operation fails, like an unreachable database server.
 */
final class FailingStore implements LogStore
{
    public int $attempts = 0;

    public function install(): void
    {
        throw new RuntimeException('Store is down.');
    }

    public function write(array $entries): void
    {
        $this->attempts++;

        throw new RuntimeException('Store is down.');
    }

    public function search(LogQuery $query): array
    {
        throw new RuntimeException('Store is down.');
    }

    public function count(LogQuery $query): int
    {
        throw new RuntimeException('Store is down.');
    }

    public function prune(DateTimeInterface $before): int
    {
        throw new RuntimeException('Store is down.');
    }

    public function clear(): void
    {
        throw new RuntimeException('Store is down.');
    }
}
