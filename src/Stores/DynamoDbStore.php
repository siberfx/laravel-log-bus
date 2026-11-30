<?php

declare(strict_types=1);

namespace Siberfx\LogBus\Stores;

use Aws\DynamoDb\DynamoDbClient;
use Aws\DynamoDb\Exception\DynamoDbException;
use Aws\Result;
use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use Monolog\Level;
use Siberfx\LogBus\Contracts\LogStore;
use Siberfx\LogBus\Data\LogEntry;
use Siberfx\LogBus\Exceptions\LogBusException;
use Siberfx\LogBus\Query\LogQuery;

/**
 * Stores entries as items in an Amazon DynamoDB table.
 *
 * Entries are partitioned per day (partition key "day#2026-01-15") and sorted by
 * time within the day, so writes spread over partitions and time ranges are cheap.
 * A single "meta" item remembers which days hold entries. Level, channel and text
 * filters are applied by DynamoDB while reading, which means they consume read
 * capacity for every entry in the time range, not only for the matches.
 */
final class DynamoDbStore implements LogStore
{
    private const string DATE_FORMAT = 'Y-m-d\TH:i:s.u';

    private const string META_PARTITION = 'meta';

    private const string META_SORT = 'days';

    private const int BATCH_SIZE = 25;

    private const int MAX_BATCH_ATTEMPTS = 6;

    private ?DynamoDbClient $client = null;

    private int $sequence = 0;

    /**
     * @param  int|null  $ttlDays  Let DynamoDB expire entries this many days after they were logged (null: never).
     * @param  array<string, mixed>  $options  Extra options passed to the AWS client.
     */
    public function __construct(
        private readonly string $table = 'logs',
        private readonly string $region = 'us-east-1',
        private readonly ?string $key = null,
        private readonly ?string $secret = null,
        private readonly ?string $endpoint = null,
        private readonly ?int $ttlDays = null,
        private readonly array $options = [],
    ) {}

    public function install(): void
    {
        $client = $this->client();

        try {
            $client->describeTable(['TableName' => $this->table]);
        } catch (DynamoDbException $e) {
            if ($e->getAwsErrorCode() !== 'ResourceNotFoundException') {
                throw $e;
            }

            try {
                $client->createTable([
                    'TableName' => $this->table,
                    'BillingMode' => 'PAY_PER_REQUEST',
                    'AttributeDefinitions' => [
                        ['AttributeName' => 'pk', 'AttributeType' => 'S'],
                        ['AttributeName' => 'sk', 'AttributeType' => 'S'],
                    ],
                    'KeySchema' => [
                        ['AttributeName' => 'pk', 'KeyType' => 'HASH'],
                        ['AttributeName' => 'sk', 'KeyType' => 'RANGE'],
                    ],
                ]);
            } catch (DynamoDbException $e) {
                // Another process may be creating the table right now; wait for it below.
                if ($e->getAwsErrorCode() !== 'ResourceInUseException') {
                    throw $e;
                }
            }

            $client->waitUntil('TableExists', [
                'TableName' => $this->table,
                '@waiter' => ['delay' => 1, 'maxAttempts' => 60],
            ]);
        }

        if ($this->ttlDays !== null) {
            try {
                $client->updateTimeToLive([
                    'TableName' => $this->table,
                    'TimeToLiveSpecification' => ['Enabled' => true, 'AttributeName' => 'expires_at'],
                ]);
            } catch (DynamoDbException) {
                // Expiry is already enabled.
            }
        }
    }

    public function write(array $entries): void
    {
        if ($entries === []) {
            return;
        }

        $requests = [];
        $days = [];

        foreach ($entries as $entry) {
            $loggedAt = $entry->loggedAtUtc();
            $day = $loggedAt->format('Y-m-d');
            $moment = $loggedAt->format(self::DATE_FORMAT);

            $item = [
                'pk' => ['S' => 'day#'.$day],
                'sk' => ['S' => $moment.'#'.sprintf('%019d', $this->nextSequence()).'#'.bin2hex(random_bytes(3))],
                'message' => ['S' => $entry->message],
                'message_search' => ['S' => mb_strtolower($entry->message)],
                'level' => ['N' => (string) $entry->level],
                'level_name' => ['S' => $entry->levelName],
                'channel' => ['S' => $entry->channel],
                'context' => ['S' => $entry->contextJson()],
                'extra' => ['S' => $entry->extraJson()],
                'logged_at' => ['S' => $moment],
            ];

            if ($this->ttlDays !== null) {
                $item['expires_at'] = ['N' => (string) ($loggedAt->getTimestamp() + $this->ttlDays * 86400)];
            }

            $requests[] = ['PutRequest' => ['Item' => $item]];
            $days[$day] = true;
        }

        try {
            $this->store($requests, array_keys($days));
        } catch (DynamoDbException $e) {
            if ($e->getAwsErrorCode() !== 'ResourceNotFoundException') {
                throw $e;
            }

            $this->install();
            $this->store($requests, array_keys($days));
        }
    }

    public function search(LogQuery $query): array
    {
        if ($query->limit === 0) {
            return [];
        }

        $timezone = new DateTimeZone(date_default_timezone_get());
        $utc = new DateTimeZone('UTC');

        $entries = [];
        $skip = $query->offset;

        foreach ($this->pages($query) as $page) {
            foreach ($page['Items'] ?? [] as $item) {
                if ($skip > 0) {
                    $skip--;

                    continue;
                }

                $level = Level::from((int) ($item['level']['N'] ?? 100));

                $entries[] = new LogEntry(
                    message: (string) ($item['message']['S'] ?? ''),
                    level: $level->value,
                    levelName: $level->getName(),
                    channel: (string) ($item['channel']['S'] ?? ''),
                    loggedAt: (new DateTimeImmutable((string) ($item['logged_at']['S'] ?? 'now'), $utc))->setTimezone($timezone),
                    context: (array) json_decode((string) ($item['context']['S'] ?? '{}'), true),
                    extra: (array) json_decode((string) ($item['extra']['S'] ?? '{}'), true),
                    id: (string) ($item['sk']['S'] ?? ''),
                );

                if ($query->limit !== null && count($entries) >= $query->limit) {
                    return $entries;
                }
            }
        }

        return $entries;
    }

    public function count(LogQuery $query): int
    {
        $total = 0;

        foreach ($this->pages($query, countOnly: true) as $page) {
            $total += (int) ($page['Count'] ?? 0);
        }

        return $total;
    }

    public function prune(DateTimeInterface $before): int
    {
        $cutoff = DateTimeImmutable::createFromInterface($before)->setTimezone(new DateTimeZone('UTC'));
        $cutoffDay = $cutoff->format('Y-m-d');
        $deleted = 0;

        foreach ($this->days() as $day) {
            if ($day > $cutoffDay) {
                continue;
            }

            $deleted += $this->deleteDay($day, $day === $cutoffDay ? $cutoff->format(self::DATE_FORMAT) : null);

            if ($day < $cutoffDay) {
                $this->forgetDay($day);
            }
        }

        return $deleted;
    }

    public function clear(): void
    {
        foreach ($this->days() as $day) {
            $this->deleteDay($day);
        }

        try {
            $this->client()->deleteItem(['TableName' => $this->table, 'Key' => self::metaKey()]);
        } catch (DynamoDbException $e) {
            if ($e->getAwsErrorCode() !== 'ResourceNotFoundException') {
                throw $e;
            }
        }
    }

    /**
     * Delete the table entirely.
     */
    public function destroy(): void
    {
        try {
            $this->client()->deleteTable(['TableName' => $this->table]);
        } catch (DynamoDbException $e) {
            if ($e->getAwsErrorCode() !== 'ResourceNotFoundException') {
                throw $e;
            }
        }
    }

    /**
     * The underlying AWS client, for anything the query API does not cover.
     */
    public function client(): DynamoDbClient
    {
        if ($this->client !== null) {
            return $this->client;
        }

        if (! class_exists(DynamoDbClient::class)) {
            throw LogBusException::missingDependency('dynamodb', 'the aws/aws-sdk-php package (composer require aws/aws-sdk-php)');
        }

        $config = [
            'region' => $this->region,
            'version' => 'latest',
            'http' => ['connect_timeout' => 2, 'timeout' => 10],
        ];

        if ($this->endpoint !== null && $this->endpoint !== '') {
            $config['endpoint'] = $this->endpoint;
        }

        if ($this->key !== null && $this->key !== '' && $this->secret !== null && $this->secret !== '') {
            $config['credentials'] = ['key' => $this->key, 'secret' => $this->secret];
        }

        return $this->client = new DynamoDbClient(array_replace($config, $this->options));
    }

    /**
     * Register the days first, then write the items, so a reader never misses a day that holds entries.
     *
     * @param  list<array<string, mixed>>  $requests
     * @param  list<string>  $days
     */
    private function store(array $requests, array $days): void
    {
        $this->client()->updateItem([
            'TableName' => $this->table,
            'Key' => self::metaKey(),
            'UpdateExpression' => 'ADD #days :days',
            'ExpressionAttributeNames' => ['#days' => 'days'],
            'ExpressionAttributeValues' => [':days' => ['SS' => $days]],
        ]);

        $this->batchWrite($requests);
    }

    /**
     * @param  list<array<string, mixed>>  $requests
     */
    private function batchWrite(array $requests): void
    {
        foreach (array_chunk($requests, self::BATCH_SIZE) as $chunk) {
            for ($attempt = 1; $chunk !== []; $attempt++) {
                $result = $this->client()->batchWriteItem(['RequestItems' => [$this->table => $chunk]]);

                $chunk = $result['UnprocessedItems'][$this->table] ?? [];

                if ($chunk === []) {
                    break;
                }

                if ($attempt >= self::MAX_BATCH_ATTEMPTS) {
                    throw new LogBusException('DynamoDB table ['.$this->table.'] did not accept every item (throttled).');
                }

                usleep(50_000 * 2 ** ($attempt - 1));
            }
        }
    }

    /**
     * The days that hold entries, oldest first.
     *
     * @return list<string>
     */
    private function days(): array
    {
        try {
            $result = $this->client()->getItem([
                'TableName' => $this->table,
                'Key' => self::metaKey(),
                'ConsistentRead' => true,
            ]);
        } catch (DynamoDbException $e) {
            if ($e->getAwsErrorCode() === 'ResourceNotFoundException') {
                return [];
            }

            throw $e;
        }

        $days = $result['Item']['days']['SS'] ?? [];
        sort($days);

        return array_values($days);
    }

    private function forgetDay(string $day): void
    {
        $this->client()->updateItem([
            'TableName' => $this->table,
            'Key' => self::metaKey(),
            'UpdateExpression' => 'DELETE #days :days',
            'ExpressionAttributeNames' => ['#days' => 'days'],
            'ExpressionAttributeValues' => [':days' => ['SS' => [$day]]],
        ]);
    }

    /**
     * Delete the entries of a day, optionally only those logged before the given moment.
     */
    private function deleteDay(string $day, ?string $before = null): int
    {
        $parameters = [
            'TableName' => $this->table,
            'KeyConditionExpression' => '#pk = :pk'.($before === null ? '' : ' AND #sk < :before'),
            'ExpressionAttributeNames' => ['#pk' => 'pk', '#sk' => 'sk'],
            'ExpressionAttributeValues' => [':pk' => ['S' => 'day#'.$day]],
            'ProjectionExpression' => '#pk, #sk',
            'ConsistentRead' => true,
        ];

        if ($before !== null) {
            $parameters['ExpressionAttributeValues'][':before'] = ['S' => $before];
        }

        $deleted = 0;

        do {
            $result = $this->client()->query($parameters);

            $requests = array_map(
                static fn (array $item): array => ['DeleteRequest' => ['Key' => ['pk' => $item['pk'], 'sk' => $item['sk']]]],
                $result['Items'] ?? [],
            );

            $this->batchWrite($requests);
            $deleted += count($requests);

            $parameters['ExclusiveStartKey'] = $result['LastEvaluatedKey'] ?? null;
        } while ($parameters['ExclusiveStartKey'] !== null);

        return $deleted;
    }

    /**
     * Query the days in the query's time range and direction, yielding every result page.
     *
     * @return \Generator<int, Result<string, mixed>>
     */
    private function pages(LogQuery $query, bool $countOnly = false): \Generator
    {
        $utc = new DateTimeZone('UTC');
        $from = $query->from?->setTimezone($utc);
        $to = $query->to?->setTimezone($utc);

        $days = array_values(array_filter(
            $this->days(),
            static fn (string $day): bool => ($from === null || $day >= $from->format('Y-m-d'))
                && ($to === null || $day <= $to->format('Y-m-d')),
        ));

        if ($query->descending) {
            $days = array_reverse($days);
        }

        $names = ['#pk' => 'pk'];
        $values = [];
        $condition = '#pk = :pk';

        if ($from !== null || $to !== null) {
            $names['#sk'] = 'sk';
        }

        if ($from !== null && $to !== null) {
            $condition .= ' AND #sk BETWEEN :from AND :to';
        } elseif ($from !== null) {
            $condition .= ' AND #sk >= :from';
        } elseif ($to !== null) {
            $condition .= ' AND #sk <= :to';
        }

        if ($from !== null) {
            $values[':from'] = ['S' => $from->format(self::DATE_FORMAT)];
        }

        if ($to !== null) {
            // "~" sorts after every character used in a sort key, so the bound includes its own moment.
            $values[':to'] = ['S' => $to->format(self::DATE_FORMAT).'#~'];
        }

        $filters = [];

        if ($query->levels !== []) {
            $names['#level'] = 'level';
            $placeholders = [];

            foreach ($query->levels as $index => $level) {
                $placeholders[] = ":level{$index}";
                $values[":level{$index}"] = ['N' => (string) $level];
            }

            $filters[] = '#level IN ('.implode(', ', $placeholders).')';
        }

        if ($query->minLevel !== null) {
            $names['#level'] = 'level';
            $values[':minLevel'] = ['N' => (string) $query->minLevel];
            $filters[] = '#level >= :minLevel';
        }

        if ($query->channel !== null) {
            $names['#channel'] = 'channel';
            $values[':channel'] = ['S' => $query->channel];
            $filters[] = '#channel = :channel';
        }

        if ($query->search !== null) {
            $names['#search'] = 'message_search';
            $values[':search'] = ['S' => mb_strtolower($query->search)];
            $filters[] = 'contains(#search, :search)';
        }

        foreach ($days as $day) {
            $parameters = [
                'TableName' => $this->table,
                'KeyConditionExpression' => $condition,
                'ExpressionAttributeNames' => $names,
                'ExpressionAttributeValues' => [':pk' => ['S' => 'day#'.$day]] + $values,
                'ScanIndexForward' => ! $query->descending,
                'ConsistentRead' => true,
            ];

            if ($filters !== []) {
                $parameters['FilterExpression'] = implode(' AND ', $filters);
            }

            if ($countOnly) {
                $parameters['Select'] = 'COUNT';
            }

            do {
                $result = $this->client()->query($parameters);

                yield $result;

                $parameters['ExclusiveStartKey'] = $result['LastEvaluatedKey'] ?? null;
            } while ($parameters['ExclusiveStartKey'] !== null);
        }
    }

    /**
     * @return array{pk: array{S: string}, sk: array{S: string}}
     */
    private static function metaKey(): array
    {
        return ['pk' => ['S' => self::META_PARTITION], 'sk' => ['S' => self::META_SORT]];
    }

    /**
     * A number that only grows within this process: keeps the write order of entries logged at the same moment.
     */
    private function nextSequence(): int
    {
        return $this->sequence = max($this->sequence + 1, (int) (microtime(true) * 1_000_000) * 1000);
    }
}
