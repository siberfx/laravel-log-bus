<?php

declare(strict_types=1);

namespace Siberfx\LogBus\Query;

use DateTimeImmutable;
use DateTimeInterface;
use Illuminate\Support\Collection;
use Monolog\Level;
use Monolog\Logger;
use Siberfx\LogBus\Contracts\LogStore;
use Siberfx\LogBus\Data\LogEntry;

/**
 * A fluent, store-agnostic query for reading log entries back.
 */
final class LogQuery
{
    /** @var list<int> Exact Monolog level values to match. */
    public private(set) array $levels = [];

    public private(set) ?int $minLevel = null;

    public private(set) ?string $channel = null;

    public private(set) ?string $search = null;

    public private(set) ?DateTimeImmutable $from = null;

    public private(set) ?DateTimeImmutable $to = null;

    public private(set) ?int $limit = null;

    public private(set) int $offset = 0;

    public private(set) bool $descending = true;

    public function __construct(private readonly LogStore $store) {}

    /**
     * Only entries of exactly these levels, e.g. level('error', 'critical').
     */
    public function level(Level|string|int ...$levels): self
    {
        $this->levels = array_values(array_unique(array_map(
            static fn (Level|string|int $level): int => Logger::toMonologLevel($level)->value,
            $levels,
        )));

        return $this;
    }

    /**
     * Only entries at or above this level, e.g. minLevel('warning').
     */
    public function minLevel(Level|string|int $level): self
    {
        $this->minLevel = Logger::toMonologLevel($level)->value;

        return $this;
    }

    public function channel(string $channel): self
    {
        $this->channel = $channel;

        return $this;
    }

    /**
     * Only entries whose message contains the given text (case-insensitive).
     */
    public function search(string $text): self
    {
        $this->search = $text === '' ? null : $text;

        return $this;
    }

    public function from(DateTimeInterface|string $moment): self
    {
        $this->from = self::moment($moment);

        return $this;
    }

    public function to(DateTimeInterface|string $moment): self
    {
        $this->to = self::moment($moment);

        return $this;
    }

    public function between(DateTimeInterface|string $from, DateTimeInterface|string $to): self
    {
        return $this->from($from)->to($to);
    }

    public function latest(): self
    {
        $this->descending = true;

        return $this;
    }

    public function oldest(): self
    {
        $this->descending = false;

        return $this;
    }

    public function limit(?int $limit): self
    {
        $this->limit = $limit === null ? null : max(0, $limit);

        return $this;
    }

    public function offset(int $offset): self
    {
        $this->offset = max(0, $offset);

        return $this;
    }

    /**
     * @return Collection<int, LogEntry>
     */
    public function get(): Collection
    {
        return new Collection($this->store->search($this));
    }

    public function first(): ?LogEntry
    {
        return (clone $this)->limit(1)->get()->first();
    }

    public function count(): int
    {
        return $this->store->count($this);
    }

    /**
     * Whether the given entry satisfies every filter of this query (used by in-memory stores).
     */
    public function matches(LogEntry $entry): bool
    {
        return ($this->levels === [] || in_array($entry->level, $this->levels, true))
            && ($this->minLevel === null || $entry->level >= $this->minLevel)
            && ($this->channel === null || $entry->channel === $this->channel)
            && ($this->search === null || mb_stripos($entry->message, $this->search) !== false)
            && ($this->from === null || $entry->loggedAt >= $this->from)
            && ($this->to === null || $entry->loggedAt <= $this->to);
    }

    private static function moment(DateTimeInterface|string $moment): DateTimeImmutable
    {
        return $moment instanceof DateTimeInterface
            ? DateTimeImmutable::createFromInterface($moment)
            : new DateTimeImmutable($moment);
    }
}
