<?php

declare(strict_types=1);

namespace Siberfx\LogBus\Data;

use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use Illuminate\Contracts\Support\Arrayable;
use JsonSerializable;
use Monolog\Formatter\NormalizerFormatter;
use Monolog\Logger;
use Monolog\LogRecord;

/**
 * An immutable log record as it travels over the bus and lives in a store.
 *
 * @implements Arrayable<string, mixed>
 */
final readonly class LogEntry implements Arrayable, JsonSerializable
{
    public const string DATE_FORMAT = 'Y-m-d\TH:i:s.uP';

    private const int JSON_FLAGS = JSON_PARTIAL_OUTPUT_ON_ERROR
        | JSON_INVALID_UTF8_SUBSTITUTE
        | JSON_UNESCAPED_UNICODE
        | JSON_UNESCAPED_SLASHES
        | JSON_PRESERVE_ZERO_FRACTION;

    /**
     * @param  array<array-key, mixed>  $context
     * @param  array<array-key, mixed>  $extra
     */
    public function __construct(
        public string $message,
        public int $level,
        public string $levelName,
        public string $channel,
        public DateTimeImmutable $loggedAt,
        public array $context = [],
        public array $extra = [],
        public ?string $id = null,
    ) {}

    /**
     * Build an entry from a Monolog record, reducing context and extra to plain, storable data.
     */
    public static function fromRecord(LogRecord $record): self
    {
        return new self(
            message: mb_scrub($record->message),
            level: $record->level->value,
            levelName: $record->level->getName(),
            channel: $record->channel,
            loggedAt: DateTimeImmutable::createFromInterface($record->datetime),
            context: self::normalize($record->context),
            extra: self::normalize($record->extra),
        );
    }

    /**
     * Rebuild an entry from its array form (see toArray()).
     *
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        $level = Logger::toMonologLevel($data['level'] ?? $data['level_name'] ?? 'debug');
        $loggedAt = $data['logged_at'] ?? 'now';

        return new self(
            message: (string) ($data['message'] ?? ''),
            level: $level->value,
            levelName: $level->getName(),
            channel: (string) ($data['channel'] ?? ''),
            loggedAt: $loggedAt instanceof DateTimeInterface
                ? DateTimeImmutable::createFromInterface($loggedAt)
                : new DateTimeImmutable((string) $loggedAt),
            context: (array) ($data['context'] ?? []),
            extra: (array) ($data['extra'] ?? []),
            id: isset($data['id']) ? (string) $data['id'] : null,
        );
    }

    /**
     * The moment the record was logged, expressed in UTC.
     */
    public function loggedAtUtc(): DateTimeImmutable
    {
        return $this->loggedAt->setTimezone(new DateTimeZone('UTC'));
    }

    public function contextJson(): string
    {
        return self::encode($this->context);
    }

    public function extraJson(): string
    {
        return self::encode($this->extra);
    }

    /**
     * @return array{id: ?string, message: string, level: int, level_name: string, channel: string, context: array<array-key, mixed>, extra: array<array-key, mixed>, logged_at: string}
     */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'message' => $this->message,
            'level' => $this->level,
            'level_name' => $this->levelName,
            'channel' => $this->channel,
            'context' => $this->context,
            'extra' => $this->extra,
            'logged_at' => $this->loggedAt->format(self::DATE_FORMAT),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function jsonSerialize(): array
    {
        return $this->toArray();
    }

    /**
     * @param  array<array-key, mixed>  $data
     */
    private static function encode(array $data): string
    {
        $json = json_encode($data === [] ? new \stdClass : $data, self::JSON_FLAGS);

        return $json === false ? '{}' : $json;
    }

    /**
     * Turn arbitrary values (objects, exceptions, resources, broken UTF-8) into plain arrays and scalars.
     *
     * @param  array<array-key, mixed>  $data
     * @return array<array-key, mixed>
     */
    private static function normalize(array $data): array
    {
        if ($data === []) {
            return [];
        }

        $normalized = (new NormalizerFormatter(self::DATE_FORMAT))->normalizeValue($data);
        $json = json_encode($normalized, self::JSON_FLAGS);

        if ($json === false) {
            return [];
        }

        $decoded = json_decode($json, true);

        return is_array($decoded) ? $decoded : [];
    }
}
