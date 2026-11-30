<?php

declare(strict_types=1);

namespace Siberfx\LogBus\Stores;

use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use Monolog\Level;
use Predis\Client;
use Siberfx\LogBus\Contracts\LogStore;
use Siberfx\LogBus\Data\LogEntry;
use Siberfx\LogBus\Exceptions\LogBusException;
use Siberfx\LogBus\Query\LogQuery;

/**
 * Stores entries in Redis: a sorted set ordered by time plus a hash holding the entries.
 *
 * Works with the phpredis extension or the predis/predis package, through its own
 * connection. Time ranges use the sorted set; every other filter is applied while
 * reading, so Redis suits recent logs and fallback duty better than long-term search.
 */
final class RedisStore implements LogStore
{
    private const int CHUNK = 500;

    private const string JSON_DATE_FORMAT = 'Y-m-d\TH:i:s.u\Z';

    private const string WRITE_SCRIPT = <<<'LUA'
        local max = tonumber(ARGV[1])
        for i = 2, #ARGV, 2 do
            local id = string.format('%016d', redis.call('INCR', KEYS[3]))
            redis.call('ZADD', KEYS[1], ARGV[i], id)
            redis.call('HSET', KEYS[2], id, ARGV[i + 1])
        end
        if max > 0 then
            local excess = redis.call('ZCARD', KEYS[1]) - max
            while excess > 0 do
                local n = math.min(excess, 1000)
                local ids = redis.call('ZRANGE', KEYS[1], 0, n - 1)
                redis.call('HDEL', KEYS[2], unpack(ids))
                redis.call('ZREMRANGEBYRANK', KEYS[1], 0, n - 1)
                excess = excess - n
            end
        end
        return (#ARGV - 1) / 2
        LUA;

    private const string PRUNE_SCRIPT = <<<'LUA'
        local total = 0
        while true do
            local ids = redis.call('ZRANGEBYSCORE', KEYS[1], '-inf', '(' .. ARGV[1], 'LIMIT', 0, 1000)
            if #ids == 0 then break end
            redis.call('HDEL', KEYS[2], unpack(ids))
            redis.call('ZREM', KEYS[1], unpack(ids))
            total = total + #ids
        end
        return total
        LUA;

    /** @var \Redis|Client|null */
    private ?object $client = null;

    /**
     * @param  string|null  $client  "phpredis", "predis" or null to pick whichever is installed.
     * @param  int|null  $maxEntries  Keep at most this many entries, dropping the oldest (null: unlimited).
     */
    public function __construct(
        private readonly string $host = '127.0.0.1',
        private readonly int $port = 6379,
        private readonly ?string $username = null,
        private readonly ?string $password = null,
        private readonly int $database = 0,
        private readonly string $prefix = 'log-bus',
        private readonly string $scheme = 'tcp',
        private readonly float $timeout = 2.0,
        private readonly ?string $clientName = null,
        private readonly ?int $maxEntries = null,
    ) {}

    public function install(): void
    {
        $this->command('PING');
    }

    public function write(array $entries): void
    {
        if ($entries === []) {
            return;
        }

        $arguments = [(string) max(0, (int) $this->maxEntries)];

        foreach ($entries as $entry) {
            $arguments[] = self::score($entry->loggedAt);
            $arguments[] = (string) json_encode([
                'message' => $entry->message,
                'level' => $entry->level,
                'channel' => $entry->channel,
                'context' => $entry->context,
                'extra' => $entry->extra,
                'logged_at' => $entry->loggedAtUtc()->format(self::JSON_DATE_FORMAT),
            ], JSON_PARTIAL_OUTPUT_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION);
        }

        $this->command('EVAL', self::WRITE_SCRIPT, '3', $this->key('index'), $this->key('entries'), $this->key('sequence'), ...$arguments);
    }

    public function search(LogQuery $query): array
    {
        if ($query->limit === 0) {
            return [];
        }

        $entries = [];
        $skip = $query->offset;

        foreach ($this->matching($query) as $entry) {
            if ($skip > 0) {
                $skip--;

                continue;
            }

            $entries[] = $entry;

            if ($query->limit !== null && count($entries) >= $query->limit) {
                break;
            }
        }

        return $entries;
    }

    public function count(LogQuery $query): int
    {
        if ($query->levels === [] && $query->minLevel === null && $query->channel === null && $query->search === null) {
            [$min, $max] = self::range($query);

            return (int) $this->command('ZCOUNT', $this->key('index'), $min, $max);
        }

        $total = 0;

        foreach ($this->matching($query) as $ignored) {
            $total++;
        }

        return $total;
    }

    public function prune(DateTimeInterface $before): int
    {
        return (int) $this->command('EVAL', self::PRUNE_SCRIPT, '2', $this->key('index'), $this->key('entries'), self::score($before));
    }

    public function clear(): void
    {
        $this->command('DEL', $this->key('index'), $this->key('entries'));
    }

    /**
     * Remove every key this store created, including its id sequence.
     */
    public function destroy(): void
    {
        $this->command('DEL', $this->key('index'), $this->key('entries'), $this->key('sequence'));
    }

    /**
     * Close the connection; it is reopened on next use.
     */
    public function disconnect(): void
    {
        $this->client = null;
    }

    /**
     * Walk the entries in the query's time range and direction, yielding those that match.
     *
     * @return \Generator<int, LogEntry>
     */
    private function matching(LogQuery $query): \Generator
    {
        [$min, $max] = self::range($query);

        $timezone = new DateTimeZone(date_default_timezone_get());
        $utc = new DateTimeZone('UTC');
        $cursor = 0;

        while (true) {
            $ids = $query->descending
                ? $this->command('ZREVRANGEBYSCORE', $this->key('index'), $max, $min, 'LIMIT', (string) $cursor, (string) self::CHUNK)
                : $this->command('ZRANGEBYSCORE', $this->key('index'), $min, $max, 'LIMIT', (string) $cursor, (string) self::CHUNK);

            if (! is_array($ids) || $ids === []) {
                return;
            }

            $cursor += count($ids);
            $rows = (array) $this->command('HMGET', $this->key('entries'), ...$ids);

            foreach (array_values($ids) as $position => $id) {
                $data = is_string($rows[$position] ?? null) ? json_decode($rows[$position], true) : null;

                if (! is_array($data)) {
                    continue;
                }

                $level = Level::from((int) ($data['level'] ?? 100));

                $entry = new LogEntry(
                    message: (string) ($data['message'] ?? ''),
                    level: $level->value,
                    levelName: $level->getName(),
                    channel: (string) ($data['channel'] ?? ''),
                    loggedAt: (new DateTimeImmutable(rtrim((string) ($data['logged_at'] ?? 'now'), 'Z'), $utc))->setTimezone($timezone),
                    context: (array) ($data['context'] ?? []),
                    extra: (array) ($data['extra'] ?? []),
                    id: (string) $id,
                );

                if ($query->matches($entry)) {
                    yield $entry;
                }
            }

            if (count($ids) < self::CHUNK) {
                return;
            }
        }
    }

    /**
     * @return array{0: string, 1: string}
     */
    private static function range(LogQuery $query): array
    {
        return [
            $query->from === null ? '-inf' : self::score($query->from),
            $query->to === null ? '+inf' : self::score($query->to),
        ];
    }

    /**
     * Microseconds since the epoch: the sorted set score of an entry.
     */
    private static function score(DateTimeInterface $moment): string
    {
        return (string) ((int) $moment->format('U') * 1_000_000 + (int) $moment->format('u'));
    }

    /**
     * Keys share a hash tag so they live in the same Redis Cluster slot.
     */
    private function key(string $name): string
    {
        return '{'.$this->prefix.'}:'.$name;
    }

    private function command(string $name, string ...$arguments): mixed
    {
        $client = $this->client();

        if ($client instanceof \Redis) {
            $client->clearLastError();
            $reply = $client->rawCommand($name, ...$arguments);

            if (($error = $client->getLastError()) !== null) {
                throw new LogBusException("Redis command [{$name}] failed: {$error}");
            }

            return $reply;
        }

        $failed = false;
        $reply = $client->executeRaw([$name, ...$arguments], $failed);

        if ($failed) {
            throw new LogBusException("Redis command [{$name}] failed: ".(is_string($reply) ? $reply : 'unknown error'));
        }

        return $reply;
    }

    /**
     * @return \Redis|Client
     */
    private function client(): object
    {
        if ($this->client !== null) {
            return $this->client;
        }

        $name = $this->clientName ?? (extension_loaded('redis') ? 'phpredis' : 'predis');

        if ($name === 'phpredis') {
            if (! extension_loaded('redis')) {
                throw LogBusException::missingDependency('redis', 'the redis PHP extension (or set the client to "predis")');
            }

            $client = new \Redis;
            $client->connect(($this->scheme === 'tls' ? 'tls://' : '').$this->host, $this->port, $this->timeout);
            $client->setOption(\Redis::OPT_READ_TIMEOUT, $this->timeout);

            if ($this->password !== null && $this->password !== '') {
                $client->auth($this->username !== null && $this->username !== '' ? [$this->username, $this->password] : $this->password);
            }

            if ($this->database !== 0) {
                $client->select($this->database);
            }

            return $this->client = $client;
        }

        if (! class_exists(Client::class)) {
            throw LogBusException::missingDependency('redis', 'the redis PHP extension or the predis/predis package');
        }

        return $this->client = new Client(array_filter([
            'scheme' => $this->scheme,
            'host' => $this->host,
            'port' => $this->port,
            'username' => $this->username,
            'password' => $this->password,
            'database' => $this->database,
            'timeout' => $this->timeout,
            'read_write_timeout' => $this->timeout,
        ], static fn (mixed $value): bool => $value !== null && $value !== ''));
    }
}
