<?php

declare(strict_types=1);

use Monolog\Level;
use Monolog\LogRecord;
use Siberfx\LogBus\Data\LogEntry;

function record(string $message = 'Hello', Level $level = Level::Info, array $context = [], array $extra = []): LogRecord
{
    return new LogRecord(
        datetime: new DateTimeImmutable('2026-03-01 10:20:30.123456', new DateTimeZone('UTC')),
        channel: 'app',
        level: $level,
        message: $message,
        context: $context,
        extra: $extra,
    );
}

it('is built from a monolog record', function () {
    $entry = LogEntry::fromRecord(record('Order paid', Level::Warning, ['order' => 42], ['ip' => '127.0.0.1']));

    expect($entry->message)->toBe('Order paid')
        ->and($entry->level)->toBe(300)
        ->and($entry->levelName)->toBe('WARNING')
        ->and($entry->channel)->toBe('app')
        ->and($entry->context)->toBe(['order' => 42])
        ->and($entry->extra)->toBe(['ip' => '127.0.0.1'])
        ->and($entry->id)->toBeNull()
        ->and($entry->loggedAt->format('Y-m-d H:i:s.u'))->toBe('2026-03-01 10:20:30.123456');
});

it('reduces exceptions in the context to plain data', function () {
    $entry = LogEntry::fromRecord(record(context: ['exception' => new RuntimeException('Boom', 7)]));

    expect($entry->context['exception'])->toBeArray()
        ->and($entry->context['exception']['class'])->toBe(RuntimeException::class)
        ->and($entry->context['exception']['message'])->toBe('Boom')
        ->and($entry->context['exception']['code'])->toBe(7);
});

it('reduces objects, dates and resources to plain data', function () {
    $resource = fopen('php://memory', 'r');

    $entry = LogEntry::fromRecord(record(context: [
        'object' => new ArrayObject(['a' => 1]),
        'date' => new DateTimeImmutable('2026-01-01 00:00:00', new DateTimeZone('UTC')),
        'resource' => $resource,
        'nested' => ['list' => [1, 2, 3], 'float' => 1.5, 'null' => null, 'bool' => true],
    ]));

    fclose($resource);

    expect(json_encode($entry->context))->toBeString()
        ->and($entry->context['date'])->toStartWith('2026-01-01T00:00:00')
        ->and($entry->context['resource'])->toBeString()
        ->and($entry->context['nested'])->toBe(['list' => [1, 2, 3], 'float' => 1.5, 'null' => null, 'bool' => true]);
});

it('survives invalid utf-8 in the message and context', function () {
    $entry = LogEntry::fromRecord(record("Broken \xB1\x31 bytes", context: ['value' => "\xB1\x31"]));

    expect(mb_check_encoding($entry->message, 'UTF-8'))->toBeTrue()
        ->and(mb_check_encoding($entry->context['value'], 'UTF-8'))->toBeTrue()
        ->and(json_decode($entry->contextJson(), true))->toBeArray();
});

it('round-trips through its array form', function () {
    $entry = LogEntry::fromRecord(record('Round trip', Level::Error, ['user' => ['id' => 1]]));

    $copy = LogEntry::fromArray($entry->toArray());

    expect($copy->toArray())->toBe($entry->toArray())
        ->and($copy->loggedAt == $entry->loggedAt)->toBeTrue();
});

it('accepts level names and numbers in its array form', function () {
    expect(LogEntry::fromArray(['message' => 'a', 'level' => 'critical'])->level)->toBe(500)
        ->and(LogEntry::fromArray(['message' => 'a', 'level' => 400])->levelName)->toBe('ERROR')
        ->and(LogEntry::fromArray(['message' => 'a'])->levelName)->toBe('DEBUG');
});

it('encodes an empty context as a json object', function () {
    expect(entry()->contextJson())->toBe('{}')
        ->and(entry(context: ['a' => 'ü/x'])->contextJson())->toBe('{"a":"ü/x"}');
});

it('serializes to json', function () {
    $decoded = json_decode(json_encode(entry('As JSON', 'notice')), true);

    expect($decoded)->toMatchArray(['message' => 'As JSON', 'level' => 250, 'level_name' => 'NOTICE', 'channel' => 'testing'])
        ->and($decoded['logged_at'])->toBe('2026-01-15T12:00:00.000000+00:00');
});

it('exposes the logged moment in utc', function () {
    $entry = LogEntry::fromArray(['message' => 'a', 'logged_at' => '2026-01-15T14:00:00+02:00']);

    expect($entry->loggedAtUtc()->format('Y-m-d H:i:s'))->toBe('2026-01-15 12:00:00');
});
