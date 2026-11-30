<?php

declare(strict_types=1);

namespace Siberfx\LogBus\Stores;

use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use MongoDB\BSON\Regex;
use MongoDB\BSON\UTCDateTime;
use MongoDB\Client;
use MongoDB\Collection;
use Siberfx\LogBus\Contracts\LogStore;
use Siberfx\LogBus\Data\LogEntry;
use Siberfx\LogBus\Exceptions\LogBusException;
use Siberfx\LogBus\Query\LogQuery;

/**
 * Stores entries as documents in a MongoDB collection.
 *
 * Talks to MongoDB through the official client directly, independent from any
 * Laravel database connection. The connection is opened on first use.
 */
final class MongoDbStore implements LogStore
{
    private const array TYPE_MAP = ['root' => 'array', 'document' => 'array', 'array' => 'array'];

    private ?Collection $collection = null;

    /**
     * @param  array<string, mixed>  $options  URI options passed to the MongoDB client.
     * @param  array<string, mixed>  $driverOptions  Driver options passed to the MongoDB client.
     */
    public function __construct(
        private readonly string $uri = 'mongodb://127.0.0.1:27017',
        private readonly string $database = 'logs',
        private readonly string $collectionName = 'logs',
        private readonly array $options = [],
        private readonly array $driverOptions = [],
    ) {}

    public function install(): void
    {
        $this->collection()->createIndexes([
            ['key' => ['logged_at' => -1], 'name' => 'logged_at_desc'],
            ['key' => ['level' => 1, 'logged_at' => -1], 'name' => 'level_logged_at'],
            ['key' => ['channel' => 1, 'logged_at' => -1], 'name' => 'channel_logged_at'],
        ]);
    }

    public function write(array $entries): void
    {
        if ($entries === []) {
            return;
        }

        $this->collection()->insertMany(array_map(static fn (LogEntry $entry): array => [
            'message' => $entry->message,
            'level' => $entry->level,
            'level_name' => $entry->levelName,
            'channel' => $entry->channel,
            'context' => $entry->context === [] ? new \stdClass : $entry->context,
            'extra' => $entry->extra === [] ? new \stdClass : $entry->extra,
            'logged_at' => new UTCDateTime($entry->loggedAt),
        ], $entries), ['ordered' => false]);
    }

    public function search(LogQuery $query): array
    {
        $direction = $query->descending ? -1 : 1;

        $options = [
            'sort' => ['logged_at' => $direction, '_id' => $direction],
            'typeMap' => self::TYPE_MAP,
        ];

        if ($query->limit !== null) {
            if ($query->limit === 0) {
                return [];
            }

            $options['limit'] = $query->limit;
        }

        if ($query->offset > 0) {
            $options['skip'] = $query->offset;
        }

        $timezone = new DateTimeZone(date_default_timezone_get());
        $entries = [];

        foreach ($this->collection()->find($this->compileFilter($query), $options) as $document) {
            $loggedAt = $document['logged_at'] ?? null;

            $entries[] = new LogEntry(
                message: (string) ($document['message'] ?? ''),
                level: (int) ($document['level'] ?? 100),
                levelName: (string) ($document['level_name'] ?? 'DEBUG'),
                channel: (string) ($document['channel'] ?? ''),
                loggedAt: $loggedAt instanceof UTCDateTime
                    ? DateTimeImmutable::createFromMutable($loggedAt->toDateTime())->setTimezone($timezone)
                    : new DateTimeImmutable('@0'),
                context: (array) ($document['context'] ?? []),
                extra: (array) ($document['extra'] ?? []),
                id: (string) $document['_id'],
            );
        }

        return $entries;
    }

    public function count(LogQuery $query): int
    {
        return $this->collection()->countDocuments($this->compileFilter($query));
    }

    public function prune(DateTimeInterface $before): int
    {
        return (int) $this->collection()
            ->deleteMany(['logged_at' => ['$lt' => new UTCDateTime($before)]])
            ->getDeletedCount();
    }

    public function clear(): void
    {
        $this->collection()->deleteMany([]);
    }

    /**
     * The underlying MongoDB collection, for anything the query API does not cover.
     */
    public function collection(): Collection
    {
        if ($this->collection !== null) {
            return $this->collection;
        }

        if (! extension_loaded('mongodb')) {
            throw LogBusException::missingDependency('mongodb', 'the mongodb PHP extension');
        }

        if (! class_exists(Client::class)) {
            throw LogBusException::missingDependency('mongodb', 'the mongodb/mongodb package (composer require mongodb/mongodb)');
        }

        return $this->collection = (new Client($this->uri, $this->options, $this->driverOptions))
            ->selectCollection($this->database, $this->collectionName);
    }

    /**
     * @return array<string, mixed>
     */
    private function compileFilter(LogQuery $query): array
    {
        $filter = [];
        $level = [];

        if ($query->levels !== []) {
            $level['$in'] = $query->levels;
        }

        if ($query->minLevel !== null) {
            $level['$gte'] = $query->minLevel;
        }

        if ($level !== []) {
            $filter['level'] = $level;
        }

        if ($query->channel !== null) {
            $filter['channel'] = $query->channel;
        }

        if ($query->search !== null) {
            $filter['message'] = new Regex(preg_quote($query->search), 'i');
        }

        $range = [];

        if ($query->from !== null) {
            $range['$gte'] = new UTCDateTime($query->from);
        }

        if ($query->to !== null) {
            $range['$lte'] = new UTCDateTime($query->to);
        }

        if ($range !== []) {
            $filter['logged_at'] = $range;
        }

        return $filter;
    }
}
