<?php

declare(strict_types=1);

namespace Componenta\Cycle\Internal\Orm;

use Componenta\Identity\RfcUuidInterface;
use Componenta\Identity\Uuid;
use Componenta\Identity\UuidInterface;
use Cycle\Database\Injection\Parameter;

/** @internal Binary storage shared by mapper writes and relation predicates. */
final class BinaryUuid
{
    public static function usesLob(string $driver): bool
    {
        return in_array($driver, ['SQLite', 'Postgres', 'SQLServer'], true);
    }

    public static function value(UuidInterface $uuid, bool $lob): Parameter|string
    {
        $bytes = $uuid instanceof RfcUuidInterface ? $uuid->bytes : Uuid::fromString($uuid->toString())->bytes;
        return $lob ? new Parameter($bytes, \PDO::PARAM_LOB) : $bytes;
    }
}
