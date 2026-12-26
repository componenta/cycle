<?php

declare(strict_types=1);

namespace Componenta\Cycle\Tests;

use Carbon\CarbonImmutable;
use Componenta\Cycle\Typecast\CarbonTypecast;

it('casts an iso timestamp and restores its database value', function (): void {
    $typecast = new CarbonTypecast();
    $typecast->setRules(['created_at' => 'carbon']);

    $record = $typecast->cast(['created_at' => '2026-09-13T12:30:00+00:00']);

    expect($record['created_at'])->toBeInstanceOf(CarbonImmutable::class);
    expect($record['created_at']->format(DATE_ATOM))->toBe('2026-09-13T12:30:00+00:00');
    expect($typecast->uncast($record))->toBe(['created_at' => '2026-09-13 12:30:00']);
});

it('persists instants in UTC with microseconds independently of the PHP timezone', function (): void {
    $previous = date_default_timezone_get();
    date_default_timezone_set('Pacific/Auckland');
    try {
        $typecast = new CarbonTypecast();
        $typecast->setRules(['at' => 'carbon']);
        $instant = $typecast->cast(['at' => '2026-03-15T01:23:34.125000+03:00']);
        $stored = $typecast->uncast($instant);
        expect($stored)->toBe(['at' => '2026-03-14 22:23:34.125000'])
            ->and($typecast->cast($stored)['at']->format('Y-m-d H:i:s.uP'))->toBe('2026-03-14 22:23:34.125000+00:00');
    } finally {
        date_default_timezone_set($previous);
    }
});

it('rejects empty or invalid stored dates without normalizing them', function (string $input): void {
    $cast = new CarbonTypecast();
    $cast->setRules(['at' => 'carbon']);
    expect(fn () => $cast->cast(['at' => $input]))->toThrow(\InvalidArgumentException::class);
})->with(['', '  ', '2026-02-30 00:00:00', 'tomorrow', 'next Monday', '12:30:00']);

it('preserves microseconds on writes from every supported date object without mutating it', function (string $class): void {
    $typecast = new CarbonTypecast();
    $typecast->setRules(['at' => 'carbon']);
    $instant = new $class('2026-03-15 01:23:34.125001+03:00');

    $stored = $typecast->uncast(['at' => $instant]);

    expect($stored['at'])->toBe('2026-03-14 22:23:34.125001')
        ->and($instant->format('Y-m-d H:i:s.uP'))->toBe('2026-03-15 01:23:34.125001+03:00');
})->with([CarbonImmutable::class, \Carbon\Carbon::class, \DateTimeImmutable::class, \DateTime::class]);
