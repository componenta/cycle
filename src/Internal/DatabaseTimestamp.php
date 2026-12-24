<?php

declare(strict_types=1);

namespace Componenta\Cycle\Internal;

/** @internal Shared storage and comparison format for instants. */
final class DatabaseTimestamp
{
    public static function format(\DateTimeInterface $value, bool $includeZeroFraction = false): string
    {
        $utc = \DateTimeImmutable::createFromInterface($value)->setTimezone(new \DateTimeZone('UTC'));

        return $utc->format($includeZeroFraction || $utc->format('u') !== '000000' ? 'Y-m-d H:i:s.u' : 'Y-m-d H:i:s');
    }
}
