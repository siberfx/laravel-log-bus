<?php

declare(strict_types=1);

use Monolog\Level;
use Siberfx\LogBus\Query\LogQuery;
use Siberfx\LogBus\Stores\ArrayStore;

function query(): LogQuery
{
    return new LogQuery(new ArrayStore);
}

it('starts without filters, newest first', function () {
    $query = query();

    expect($query->levels)->toBe([])
        ->and($query->minLevel)->toBeNull()
        ->and($query->channel)->toBeNull()
        ->and($query->search)->toBeNull()
        ->and($query->from)->toBeNull()
        ->and($query->to)->toBeNull()
        ->and($query->limit)->toBeNull()
        ->and($query->offset)->toBe(0)
        ->and($query->descending)->toBeTrue();
});

it('accepts levels as names, numbers and enums', function () {
    expect(query()->level('error', 500, Level::Alert, 'ERROR')->levels)->toBe([400, 500, 550])
        ->and(query()->minLevel('warning')->minLevel)->toBe(300);
});

it('rejects unknown levels', function () {
    query()->level('loud');
})->throws(InvalidArgumentException::class);

it('accepts dates as strings and objects', function () {
    $query = query()->between('2026-01-01 00:00:00', new DateTime('2026-01-31 23:59:59'));

    expect($query->from)->toBeInstanceOf(DateTimeImmutable::class)
        ->and($query->from->format('Y-m-d'))->toBe('2026-01-01')
        ->and($query->to->format('Y-m-d H:i:s'))->toBe('2026-01-31 23:59:59');
});

it('never goes below zero for limit and offset', function () {
    $query = query()->limit(-5)->offset(-3);

    expect($query->limit)->toBe(0)
        ->and($query->offset)->toBe(0)
        ->and(query()->limit(10)->limit(null)->limit)->toBeNull();
});

it('switches the sort direction', function () {
    expect(query()->oldest()->descending)->toBeFalse()
        ->and(query()->oldest()->latest()->descending)->toBeTrue();
});

it('treats an empty search as no search', function () {
    expect(query()->search('')->search)->toBeNull();
});

it('cannot be changed from the outside', function () {
    query()->limit = 5;
})->throws(Error::class);

it('tells whether an entry matches', function () {
    $entry = entry('Payment failed for order 42', 'error', '2026-01-15 12:00:00', 'billing');

    expect(query()->matches($entry))->toBeTrue()
        ->and(query()->level('error')->matches($entry))->toBeTrue()
        ->and(query()->level('info')->matches($entry))->toBeFalse()
        ->and(query()->minLevel('warning')->matches($entry))->toBeTrue()
        ->and(query()->minLevel('critical')->matches($entry))->toBeFalse()
        ->and(query()->channel('billing')->matches($entry))->toBeTrue()
        ->and(query()->channel('auth')->matches($entry))->toBeFalse()
        ->and(query()->search('PAYMENT FAILED')->matches($entry))->toBeTrue()
        ->and(query()->search('refund')->matches($entry))->toBeFalse()
        ->and(query()->from('2026-01-15 12:00:00 UTC')->matches($entry))->toBeTrue()
        ->and(query()->from('2026-01-15 12:00:01 UTC')->matches($entry))->toBeFalse()
        ->and(query()->to('2026-01-15 11:59:59 UTC')->matches($entry))->toBeFalse();
});
