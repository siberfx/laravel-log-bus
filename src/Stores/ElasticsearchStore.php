<?php

declare(strict_types=1);

namespace Siberfx\LogBus\Stores;

use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use GuzzleHttp\Client;
use Monolog\Level;
use Siberfx\LogBus\Contracts\LogStore;
use Siberfx\LogBus\Data\LogEntry;
use Siberfx\LogBus\Exceptions\LogBusException;
use Siberfx\LogBus\Query\LogQuery;

/**
 * Stores entries as documents in Elasticsearch or OpenSearch.
 *
 * Speaks the REST API both engines share, so one store serves either, without
 * a vendor client. Entries are written through an alias; when the alias does not
 * exist yet, the index is created with the right mapping and the write retried.
 */
final class ElasticsearchStore implements LogStore
{
    private const string DATE_FORMAT = 'Y-m-d\TH:i:s.v\Z';

    /** Longest message prefix (in characters) that is searchable; keeps the keyword under Lucene's term limit. */
    private const int SEARCHABLE_LENGTH = 8000;

    private const int PAGE_SIZE = 1000;

    private ?Client $http = null;

    private int $sequence = 0;

    /**
     * @param  string|bool  $refresh  Refresh policy for writes: false, true or "wait_for".
     */
    public function __construct(
        private readonly string $url = 'http://127.0.0.1:9200',
        private readonly string $index = 'logs',
        private readonly ?string $username = null,
        private readonly ?string $password = null,
        private readonly ?string $apiKey = null,
        private readonly bool $verify = true,
        private readonly float $timeout = 5.0,
        private readonly float $connectTimeout = 2.0,
        private readonly string|bool $refresh = false,
    ) {}

    public function install(): void
    {
        [$status] = $this->request('HEAD', '/'.$this->index, allowed: [404]);

        if ($status !== 404) {
            return;
        }

        $unindexed = ['type' => 'object', 'enabled' => false];

        [$status, $response] = $this->request('PUT', '/'.$this->index.'-000001', [
            'aliases' => [$this->index => ['is_write_index' => true]],
            'mappings' => [
                'dynamic' => false,
                'properties' => [
                    'message' => ['type' => 'text'],
                    'message_search' => ['type' => 'keyword', 'doc_values' => false],
                    'level' => ['type' => 'integer'],
                    'level_name' => ['type' => 'keyword'],
                    'channel' => ['type' => 'keyword'],
                    'context' => $unindexed,
                    'extra' => $unindexed,
                    'logged_at' => ['type' => 'date'],
                    'sequence' => ['type' => 'long'],
                ],
            ],
        ], allowed: [400]);

        // Another process may have created the index in the meantime; that is fine.
        if ($status === 400 && ($response['error']['type'] ?? null) !== 'resource_already_exists_exception') {
            throw new LogBusException('Could not create index ['.$this->index.']: '.self::reason($response));
        }
    }

    public function write(array $entries): void
    {
        if ($entries === []) {
            return;
        }

        $body = '';

        foreach ($entries as $entry) {
            $body .= "{\"index\":{}}\n".self::encode([
                'message' => $entry->message,
                'message_search' => mb_strtolower(mb_substr($entry->message, 0, self::SEARCHABLE_LENGTH)),
                'level' => $entry->level,
                'level_name' => $entry->levelName,
                'channel' => $entry->channel,
                'context' => (object) $entry->context,
                'extra' => (object) $entry->extra,
                'logged_at' => $entry->loggedAtUtc()->format(self::DATE_FORMAT),
                'sequence' => $this->nextSequence(),
            ])."\n";
        }

        if ($this->bulk($body) === 'missing') {
            $this->install();

            if ($this->bulk($body) === 'missing') {
                throw new LogBusException('Index ['.$this->index.'] is not available.');
            }
        }
    }

    public function search(LogQuery $query): array
    {
        if ($query->limit === 0) {
            return [];
        }

        $direction = $query->descending ? 'desc' : 'asc';
        $timezone = new DateTimeZone(date_default_timezone_get());

        $entries = [];
        $skip = $query->offset;
        $after = null;

        while (true) {
            $body = [
                'query' => self::compileQuery($query),
                'sort' => [['logged_at' => $direction], ['sequence' => $direction]],
                'size' => self::PAGE_SIZE,
                'track_total_hits' => false,
            ];

            if ($after !== null) {
                $body['search_after'] = $after;
            }

            [$status, $response] = $this->request('POST', '/'.$this->index.'/_search', $body, allowed: [404]);

            $hits = $status === 404 ? [] : ($response['hits']['hits'] ?? []);

            foreach ($hits as $hit) {
                $after = $hit['sort'] ?? null;

                if ($skip > 0) {
                    $skip--;

                    continue;
                }

                $source = $hit['_source'] ?? [];
                $level = Level::from((int) ($source['level'] ?? 100));

                $entries[] = new LogEntry(
                    message: (string) ($source['message'] ?? ''),
                    level: $level->value,
                    levelName: $level->getName(),
                    channel: (string) ($source['channel'] ?? ''),
                    loggedAt: (new DateTimeImmutable((string) ($source['logged_at'] ?? 'now')))->setTimezone($timezone),
                    context: (array) ($source['context'] ?? []),
                    extra: (array) ($source['extra'] ?? []),
                    id: (string) ($hit['_id'] ?? ''),
                );

                if ($query->limit !== null && count($entries) >= $query->limit) {
                    return $entries;
                }
            }

            if (count($hits) < self::PAGE_SIZE || $after === null) {
                return $entries;
            }
        }
    }

    public function count(LogQuery $query): int
    {
        [$status, $response] = $this->request('POST', '/'.$this->index.'/_count', ['query' => self::compileQuery($query)], allowed: [404]);

        return $status === 404 ? 0 : (int) ($response['count'] ?? 0);
    }

    public function prune(DateTimeInterface $before): int
    {
        return $this->deleteByQuery(['range' => ['logged_at' => ['lt' => self::date($before)]]]);
    }

    public function clear(): void
    {
        $this->deleteByQuery(['match_all' => (object) []]);
    }

    /**
     * Delete the index and its alias entirely.
     */
    public function destroy(): void
    {
        $this->request('DELETE', '/'.$this->index.'-000001', allowed: [404]);
    }

    /**
     * Send a request to the cluster and return its status code and decoded body.
     *
     * @param  array<string, mixed>|string|null  $body
     * @param  array<string, string>  $query
     * @param  list<int>  $allowed  Error status codes the caller handles itself.
     * @return array{0: int, 1: array<string, mixed>}
     */
    public function request(string $method, string $path, array|string|null $body = null, array $query = [], array $allowed = []): array
    {
        $options = ['query' => $query];

        if ($body !== null) {
            $options['body'] = is_array($body) ? self::encode($body) : $body;
            $options['headers'] = ['Content-Type' => is_array($body) ? 'application/json' : 'application/x-ndjson'];
        }

        $response = $this->http()->request($method, $path, $options);

        $status = $response->getStatusCode();
        $decoded = json_decode((string) $response->getBody(), true);
        $decoded = is_array($decoded) ? $decoded : [];

        if ($status >= 400 && ! in_array($status, $allowed, true)) {
            throw new LogBusException("Request [{$method} {$path}] failed with status {$status}: ".self::reason($decoded));
        }

        return [$status, $decoded];
    }

    /**
     * @return 'ok'|'missing'
     */
    private function bulk(string $body): string
    {
        [$status, $response] = $this->request('POST', '/'.$this->index.'/_bulk', $body, [
            'require_alias' => 'true',
            'refresh' => is_bool($this->refresh) ? ($this->refresh ? 'true' : 'false') : $this->refresh,
        ], allowed: [404]);

        if ($status === 404) {
            return 'missing';
        }

        if (! ($response['errors'] ?? false)) {
            return 'ok';
        }

        foreach ($response['items'] ?? [] as $item) {
            $error = $item['index']['error'] ?? null;

            if ($error === null) {
                continue;
            }

            if (($error['type'] ?? null) === 'index_not_found_exception') {
                return 'missing';
            }

            throw new LogBusException('Writing to index ['.$this->index.'] failed: '.($error['reason'] ?? $error['type'] ?? 'unknown error'));
        }

        return 'ok';
    }

    /**
     * @param  array<string, mixed>  $query
     */
    private function deleteByQuery(array $query): int
    {
        [$status, $response] = $this->request(
            'POST',
            '/'.$this->index.'/_delete_by_query',
            ['query' => $query],
            ['refresh' => 'true', 'conflicts' => 'proceed'],
            allowed: [404],
        );

        return $status === 404 ? 0 : (int) ($response['deleted'] ?? 0);
    }

    /**
     * @return array<string, mixed>
     */
    private static function compileQuery(LogQuery $query): array
    {
        $filters = [];

        if ($query->levels !== []) {
            $filters[] = ['terms' => ['level' => $query->levels]];
        }

        if ($query->minLevel !== null) {
            $filters[] = ['range' => ['level' => ['gte' => $query->minLevel]]];
        }

        if ($query->channel !== null) {
            $filters[] = ['term' => ['channel' => $query->channel]];
        }

        if ($query->search !== null) {
            $needle = addcslashes(mb_strtolower(mb_substr($query->search, 0, self::SEARCHABLE_LENGTH)), '\\*?');

            $filters[] = ['wildcard' => ['message_search' => ['value' => '*'.$needle.'*']]];
        }

        $range = [];

        if ($query->from !== null) {
            $range['gte'] = self::date($query->from);
        }

        if ($query->to !== null) {
            $range['lte'] = self::date($query->to);
        }

        if ($range !== []) {
            $filters[] = ['range' => ['logged_at' => $range]];
        }

        return $filters === [] ? ['match_all' => (object) []] : ['bool' => ['filter' => $filters]];
    }

    private static function date(DateTimeInterface $moment): string
    {
        return DateTimeImmutable::createFromInterface($moment)
            ->setTimezone(new DateTimeZone('UTC'))
            ->format(self::DATE_FORMAT);
    }

    /**
     * A number that only grows within this process: keeps the write order of entries logged at the same moment.
     */
    private function nextSequence(): int
    {
        return $this->sequence = max($this->sequence + 1, (int) (microtime(true) * 1_000_000) * 1000);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private static function encode(array $data): string
    {
        return (string) json_encode($data, JSON_PARTIAL_OUTPUT_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION);
    }

    /**
     * @param  array<string, mixed>  $response
     */
    private static function reason(array $response): string
    {
        $error = $response['error'] ?? null;

        return is_array($error) ? (string) ($error['reason'] ?? $error['type'] ?? 'unknown error') : (string) ($error ?? 'unknown error');
    }

    private function http(): Client
    {
        if ($this->http !== null) {
            return $this->http;
        }

        if (! class_exists(Client::class)) {
            throw LogBusException::missingDependency('elasticsearch', 'the guzzlehttp/guzzle package');
        }

        $options = [
            'base_uri' => rtrim($this->url, '/'),
            'http_errors' => false,
            'verify' => $this->verify,
            'timeout' => $this->timeout,
            'connect_timeout' => $this->connectTimeout,
            'headers' => ['Accept' => 'application/json'],
        ];

        if ($this->apiKey !== null && $this->apiKey !== '') {
            $options['headers']['Authorization'] = 'ApiKey '.$this->apiKey;
        } elseif ($this->username !== null && $this->username !== '') {
            $options['auth'] = [$this->username, (string) $this->password];
        }

        return $this->http = new Client($options);
    }
}
