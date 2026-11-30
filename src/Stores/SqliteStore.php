<?php

declare(strict_types=1);

namespace Siberfx\LogBus\Stores;

use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use InvalidArgumentException;
use PDO;
use Siberfx\LogBus\Contracts\LogStore;
use Siberfx\LogBus\Data\LogEntry;
use Siberfx\LogBus\Exceptions\LogBusException;
use Siberfx\LogBus\Query\LogQuery;

/**
 * Stores entries in a dedicated SQLite database through its own PDO connection.
 *
 * The connection is deliberately independent from Laravel's database layer, so
 * writing a log never fires query events (and can never log itself recursively).
 * The database file and table are created on first use.
 */
final class SqliteStore implements LogStore
{
    private const string STORED_DATE_FORMAT = 'Y-m-d H:i:s.u';

    private ?PDO $pdo = null;

    public function __construct(
        private readonly string $database,
        private readonly string $table = 'logs',
        private readonly int $busyTimeout = 5000,
    ) {
        if (preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $table) !== 1) {
            throw new InvalidArgumentException("Invalid log table name [{$table}].");
        }
    }

    public function install(): void
    {
        $this->pdo();
    }

    public function write(array $entries): void
    {
        if ($entries === []) {
            return;
        }

        $pdo = $this->pdo();

        $statement = $pdo->prepare(
            "INSERT INTO \"{$this->table}\" (message, level, level_name, channel, context, extra, logged_at)
             VALUES (?, ?, ?, ?, ?, ?, ?)"
        );

        $pdo->beginTransaction();

        try {
            foreach ($entries as $entry) {
                $statement->execute([
                    $entry->message,
                    $entry->level,
                    $entry->levelName,
                    $entry->channel,
                    $entry->contextJson(),
                    $entry->extraJson(),
                    $entry->loggedAtUtc()->format(self::STORED_DATE_FORMAT),
                ]);
            }

            $pdo->commit();
        } catch (\Throwable $e) {
            $pdo->rollBack();

            throw $e;
        }
    }

    public function search(LogQuery $query): array
    {
        [$where, $bindings] = $this->compileWhere($query);

        $direction = $query->descending ? 'DESC' : 'ASC';
        $sql = "SELECT * FROM \"{$this->table}\"{$where} ORDER BY logged_at {$direction}, id {$direction}";

        if ($query->limit !== null || $query->offset > 0) {
            $sql .= ' LIMIT '.($query->limit ?? -1).' OFFSET '.$query->offset;
        }

        $statement = $this->pdo()->prepare($sql);
        $statement->execute($bindings);

        $timezone = new DateTimeZone(date_default_timezone_get());
        $utc = new DateTimeZone('UTC');

        return array_map(static fn (array $row): LogEntry => new LogEntry(
            message: (string) $row['message'],
            level: (int) $row['level'],
            levelName: (string) $row['level_name'],
            channel: (string) $row['channel'],
            loggedAt: (new DateTimeImmutable((string) $row['logged_at'], $utc))->setTimezone($timezone),
            context: (array) json_decode((string) $row['context'], true),
            extra: (array) json_decode((string) $row['extra'], true),
            id: (string) $row['id'],
        ), $statement->fetchAll(PDO::FETCH_ASSOC));
    }

    public function count(LogQuery $query): int
    {
        [$where, $bindings] = $this->compileWhere($query);

        $statement = $this->pdo()->prepare("SELECT COUNT(*) FROM \"{$this->table}\"{$where}");
        $statement->execute($bindings);

        return (int) $statement->fetchColumn();
    }

    public function prune(DateTimeInterface $before): int
    {
        $statement = $this->pdo()->prepare("DELETE FROM \"{$this->table}\" WHERE logged_at < ?");
        $statement->execute([self::toStoredDate($before)]);

        return $statement->rowCount();
    }

    public function clear(): void
    {
        $this->pdo()->exec("DELETE FROM \"{$this->table}\"");
    }

    /**
     * Close the connection; it is reopened on next use.
     */
    public function disconnect(): void
    {
        $this->pdo = null;
    }

    /**
     * @return array{0: string, 1: list<int|string>}
     */
    private function compileWhere(LogQuery $query): array
    {
        $clauses = [];
        $bindings = [];

        if ($query->levels !== []) {
            $clauses[] = 'level IN ('.implode(', ', array_fill(0, count($query->levels), '?')).')';
            array_push($bindings, ...$query->levels);
        }

        if ($query->minLevel !== null) {
            $clauses[] = 'level >= ?';
            $bindings[] = $query->minLevel;
        }

        if ($query->channel !== null) {
            $clauses[] = 'channel = ?';
            $bindings[] = $query->channel;
        }

        if ($query->search !== null) {
            $clauses[] = "message LIKE ? ESCAPE '\\'";
            $bindings[] = '%'.addcslashes($query->search, '\\%_').'%';
        }

        if ($query->from !== null) {
            $clauses[] = 'logged_at >= ?';
            $bindings[] = self::toStoredDate($query->from);
        }

        if ($query->to !== null) {
            $clauses[] = 'logged_at <= ?';
            $bindings[] = self::toStoredDate($query->to);
        }

        return [$clauses === [] ? '' : ' WHERE '.implode(' AND ', $clauses), $bindings];
    }

    private static function toStoredDate(DateTimeInterface $moment): string
    {
        return DateTimeImmutable::createFromInterface($moment)
            ->setTimezone(new DateTimeZone('UTC'))
            ->format(self::STORED_DATE_FORMAT);
    }

    private function pdo(): PDO
    {
        if ($this->pdo !== null) {
            return $this->pdo;
        }

        if (! extension_loaded('pdo_sqlite')) {
            throw LogBusException::missingDependency('sqlite', 'the pdo_sqlite PHP extension');
        }

        $inMemory = $this->database === ':memory:';

        if (! $inMemory) {
            $directory = dirname($this->database);

            if (! is_dir($directory)) {
                @mkdir($directory, 0755, true);
            }
        }

        $pdo = new PDO('sqlite:'.$this->database, options: [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);

        $pdo->exec('PRAGMA busy_timeout = '.max(0, $this->busyTimeout));

        if (! $inMemory) {
            $pdo->exec('PRAGMA journal_mode = WAL');
            $pdo->exec('PRAGMA synchronous = NORMAL');
        }

        $pdo->exec(
            "CREATE TABLE IF NOT EXISTS \"{$this->table}\" (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                message TEXT NOT NULL,
                level INTEGER NOT NULL,
                level_name TEXT NOT NULL,
                channel TEXT NOT NULL,
                context TEXT NOT NULL DEFAULT '{}',
                extra TEXT NOT NULL DEFAULT '{}',
                logged_at TEXT NOT NULL
            )"
        );

        foreach (['logged_at', 'level', 'channel'] as $column) {
            $pdo->exec("CREATE INDEX IF NOT EXISTS \"{$this->table}_{$column}_index\" ON \"{$this->table}\" ({$column})");
        }

        return $this->pdo = $pdo;
    }
}
