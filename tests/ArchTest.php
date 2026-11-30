<?php

declare(strict_types=1);

use Siberfx\LogBus\Contracts\LogStore;

arch('the package uses strict types')
    ->expect('Siberfx\LogBus')
    ->toUseStrictTypes();

arch('the package has no debugging leftovers')
    ->expect(['dd', 'dump', 'ray', 'var_dump', 'print_r'])
    ->not->toBeUsed();

arch('stores implement the store contract')
    ->expect('Siberfx\LogBus\Stores')
    ->toImplement(LogStore::class)
    ->toBeFinal();

arch('stores stay independent from the laravel database layer')
    ->expect('Siberfx\LogBus\Stores')
    ->not->toUse(['Illuminate\Database', 'Illuminate\Support\Facades\DB']);

arch('contracts are interfaces')
    ->expect('Siberfx\LogBus\Contracts')
    ->toBeInterfaces();
