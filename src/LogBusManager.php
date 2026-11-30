<?php

declare(strict_types=1);

namespace Siberfx\LogBus;

use Closure;
use DateTimeImmutable;
use DateTimeInterface;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Container\Container;
use Monolog\Logger;
use Monolog\Processor\PsrLogMessageProcessor;
use Siberfx\LogBus\Contracts\LogStore;
use Siberfx\LogBus\Data\LogEntry;
use Siberfx\LogBus\Exceptions\LogBusException;
use Siberfx\LogBus\Jobs\WriteLogEntries;
use Siberfx\LogBus\Monolog\LogBusHandler;
use Siberfx\LogBus\Query\LogQuery;
use Siberfx\LogBus\Stores\ArrayStore;
use Siberfx\LogBus\Stores\DynamoDbStore;
use Siberfx\LogBus\Stores\ElasticsearchStore;
use Siberfx\LogBus\Stores\MongoDbStore;
use Siberfx\LogBus\Stores\RedisStore;
use Siberfx\LogBus\Stores\SqliteStore;
use Throwable;

/**
 * The bus: resolves stores, carries log entries to them and reads them back.
 */
class LogBusManager
{
    /** @var array<string, LogStore> */
    protected array $stores = [];

    /** @var array<string, Closure(Container, array<string, mixed>): LogStore> */
    protected array $customCreators = [];

    /** @var array<string, float> Store name => unix time until which it is skipped. */
    protected array $downUntil = [];

    /** @var list<LogBusHandler> */
    protected array $handlers = [];

    /** @var (Closure(list<LogEntry>, array<string, Throwable>): void)|null */
    protected ?Closure $failureCallback = null;

    public function __construct(protected Container $app) {}

    /**
     * Get a store by name (the default store when omitted).
     */
    public function store(?string $name = null): LogStore
    {
        $name ??= $this->getDefaultStore();

        return $this->stores[$name] ??= $this->resolve($name);
    }

    public function getDefaultStore(): string
    {
        return (string) $this->config()->get('log-bus.store', 'mongodb');
    }

    public function getFallbackStore(): ?string
    {
        $fallback = $this->config()->get('log-bus.fallback');

        return is_string($fallback) && $fallback !== '' ? $fallback : null;
    }

    /**
     * The stores records can end up in: the default store followed by the fallback.
     *
     * @return list<string>
     */
    public function activeStores(): array
    {
        return array_values(array_unique(array_filter([
            $this->getDefaultStore(),
            $this->getFallbackStore(),
        ])));
    }

    /**
     * Register a custom store driver.
     *
     * @param  Closure(Container, array<string, mixed>): LogStore  $callback
     */
    public function extend(string $driver, Closure $callback): static
    {
        $this->customCreators[$driver] = $callback;

        return $this;
    }

    /**
     * Forget resolved store instances so they are rebuilt from config on next use.
     */
    public function forgetStores(): static
    {
        $this->stores = [];
        $this->downUntil = [];

        return $this;
    }

    /**
     * Register a callback invoked when no store accepted a batch.
     *
     * It replaces the configured "last_resort" behaviour.
     *
     * @param  (Closure(list<LogEntry>, array<string, Throwable>): void)|null  $callback
     */
    public function onFailure(?Closure $callback): static
    {
        $this->failureCallback = $callback;

        return $this;
    }

    /**
     * Send a batch on its way: to the queue when enabled, otherwise straight to the stores.
     *
     * @param  list<LogEntry>  $entries
     */
    public function dispatch(array $entries): void
    {
        if ($entries === []) {
            return;
        }

        if ($this->config()->get('log-bus.queue.enabled', false)) {
            try {
                $job = (new WriteLogEntries(array_map(
                    static fn (LogEntry $entry): array => $entry->toArray(),
                    $entries,
                )))
                    ->onConnection($this->config()->get('log-bus.queue.connection'))
                    ->onQueue($this->config()->get('log-bus.queue.queue'));

                $this->app->make(Dispatcher::class)->dispatch($job);

                return;
            } catch (Throwable) {
                // The queue is unavailable: write directly instead of losing the batch.
            }
        }

        $this->write($entries);
    }

    /**
     * Write a batch to the default store, failing over to the fallback store. Never throws.
     *
     * @param  list<LogEntry>  $entries
     */
    public function write(array $entries): void
    {
        if ($entries === []) {
            return;
        }

        $errors = [];

        foreach ($this->activeStores() as $name) {
            if ($this->isDown($name)) {
                continue;
            }

            try {
                $this->store($name)->write($entries);

                return;
            } catch (Throwable $e) {
                $errors[$name] = $e;
                $this->markDown($name);
            }
        }

        $this->lastResort($entries, $errors);
    }

    /**
     * Start a query against a store (the default store when omitted).
     */
    public function query(?string $store = null): LogQuery
    {
        return new LogQuery($this->store($store));
    }

    /**
     * Delete entries older than the given moment (default: the configured retention).
     *
     * Returns the number of deleted entries, or 0 when retention is disabled.
     */
    public function prune(?DateTimeInterface $before = null, ?string $store = null): int
    {
        if ($before === null) {
            $days = $this->config()->get('log-bus.retention_days');

            if ($days === null || $days === '') {
                return 0;
            }

            $before = new DateTimeImmutable('-'.max(0, (int) $days).' days');
        }

        return $this->store($store)->prune($before);
    }

    public function clear(?string $store = null): void
    {
        $this->store($store)->clear();
    }

    public function install(?string $store = null): void
    {
        $this->store($store)->install();
    }

    /**
     * Write out everything the log channel handlers still hold in memory.
     */
    public function flush(): void
    {
        foreach ($this->handlers as $handler) {
            $handler->flush();
        }
    }

    /**
     * Build the Monolog logger behind the "log-bus" logging channel driver.
     *
     * @param  array<string, mixed>  $config  The logging channel configuration.
     */
    public function createLogger(array $config = []): Logger
    {
        $settings = $this->config();

        $flushLevel = $config['flush_level'] ?? $settings->get('log-bus.buffer.flush_level', 'error');

        $handler = new LogBusHandler(
            bus: $this,
            level: Logger::toMonologLevel($config['level'] ?? $settings->get('log-bus.channel.level', 'debug')),
            bubble: (bool) ($config['bubble'] ?? true),
            bufferSize: (int) ($config['buffer_size'] ?? $settings->get('log-bus.buffer.size', 50)),
            flushLevel: $flushLevel === null || $flushLevel === '' ? null : Logger::toMonologLevel($flushLevel),
        );

        $this->handlers[] = $handler;

        $replace = $config['replace_placeholders'] ?? $settings->get('log-bus.channel.replace_placeholders', true);

        return new Logger(
            (string) ($config['name'] ?? ($this->app->bound('env') ? $this->app->make('env') : 'production')),
            [$handler],
            $replace ? [new PsrLogMessageProcessor] : [],
        );
    }

    protected function resolve(string $name): LogStore
    {
        $config = $this->config()->get("log-bus.stores.{$name}");

        if (! is_array($config)) {
            throw LogBusException::storeNotConfigured($name);
        }

        $driver = (string) ($config['driver'] ?? $name);

        if (isset($this->customCreators[$driver])) {
            return $this->customCreators[$driver]($this->app, $config);
        }

        return match ($driver) {
            'mongodb' => new MongoDbStore(
                uri: (string) ($config['uri'] ?? 'mongodb://127.0.0.1:27017'),
                database: (string) ($config['database'] ?? 'logs'),
                collectionName: (string) ($config['collection'] ?? 'logs'),
                options: (array) ($config['options'] ?? []),
                driverOptions: (array) ($config['driver_options'] ?? []),
            ),
            'sqlite' => new SqliteStore(
                database: (string) ($config['database'] ?? $this->app->databasePath('log-bus.sqlite')),
                table: (string) ($config['table'] ?? 'logs'),
                busyTimeout: (int) ($config['busy_timeout'] ?? 5000),
            ),
            'redis' => new RedisStore(
                host: (string) ($config['host'] ?? '127.0.0.1'),
                port: (int) ($config['port'] ?? 6379),
                username: self::optional($config['username'] ?? null),
                password: self::optional($config['password'] ?? null),
                database: (int) ($config['database'] ?? 0),
                prefix: (string) ($config['prefix'] ?? 'log-bus'),
                scheme: (string) ($config['scheme'] ?? 'tcp'),
                timeout: (float) ($config['timeout'] ?? 2.0),
                clientName: self::optional($config['client'] ?? null),
                maxEntries: self::optional($config['max_entries'] ?? null) === null ? null : (int) $config['max_entries'],
            ),
            'elasticsearch', 'opensearch' => new ElasticsearchStore(
                url: (string) ($config['url'] ?? 'http://127.0.0.1:9200'),
                index: (string) ($config['index'] ?? 'logs'),
                username: self::optional($config['username'] ?? null),
                password: self::optional($config['password'] ?? null),
                apiKey: self::optional($config['api_key'] ?? null),
                verify: (bool) ($config['verify'] ?? true),
                timeout: (float) ($config['timeout'] ?? 5.0),
                connectTimeout: (float) ($config['connect_timeout'] ?? 2.0),
                refresh: $config['refresh'] ?? false,
            ),
            'dynamodb' => new DynamoDbStore(
                table: (string) ($config['table'] ?? 'logs'),
                region: (string) ($config['region'] ?? 'us-east-1'),
                key: self::optional($config['key'] ?? null),
                secret: self::optional($config['secret'] ?? null),
                endpoint: self::optional($config['endpoint'] ?? null),
                ttlDays: self::optional($config['ttl_days'] ?? null) === null ? null : (int) $config['ttl_days'],
                options: (array) ($config['options'] ?? []),
            ),
            'array' => new ArrayStore,
            default => throw LogBusException::driverNotSupported($driver),
        };
    }

    /**
     * Treat empty configuration values (unset environment variables) as absent.
     */
    protected static function optional(mixed $value): ?string
    {
        return $value === null || $value === '' ? null : (string) $value;
    }

    protected function isDown(string $name): bool
    {
        return isset($this->downUntil[$name]) && $this->downUntil[$name] > microtime(true);
    }

    protected function markDown(string $name): void
    {
        $seconds = (int) $this->config()->get('log-bus.retry_after', 30);

        if ($seconds > 0) {
            $this->downUntil[$name] = microtime(true) + $seconds;
        }
    }

    /**
     * @param  list<LogEntry>  $entries
     * @param  array<string, Throwable>  $errors
     */
    protected function lastResort(array $entries, array $errors): void
    {
        try {
            if ($this->failureCallback !== null) {
                ($this->failureCallback)($entries, $errors);

                return;
            }

            if ($this->config()->get('log-bus.last_resort', 'stderr') !== 'stderr') {
                return;
            }

            $lines = '';

            foreach ($errors as $store => $error) {
                $lines .= sprintf("[log-bus] store [%s] failed: %s\n", $store, $error->getMessage());
            }

            foreach ($entries as $entry) {
                $lines .= sprintf(
                    "[%s] %s.%s: %s %s\n",
                    $entry->loggedAt->format(LogEntry::DATE_FORMAT),
                    $entry->channel,
                    $entry->levelName,
                    $entry->message,
                    $entry->contextJson(),
                );
            }

            @file_put_contents('php://stderr', $lines);
        } catch (Throwable) {
            // Logging must never take the application down.
        }
    }

    protected function config(): Repository
    {
        return $this->app->make('config');
    }
}
