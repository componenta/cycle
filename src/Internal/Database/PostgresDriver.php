<?php

declare(strict_types=1);

namespace Componenta\Cycle\Internal\Database;

use Cycle\Database\Config\DriverConfig;
use Cycle\Database\Driver\Postgres\PostgresCompiler;
use Cycle\Database\Driver\Postgres\PostgresDriver as NativeDriver;

/** @internal */
final class PostgresDriver extends NativeDriver
{
    public static function create(DriverConfig $config): static
    {
        $driver = parent::create($config);
        $driver->queryCompiler = self::compiler();
        return $driver;
    }

    public static function compiler(): OrderedCompiler
    {
        return new class('""') extends PostgresCompiler implements OrderedCompiler {
            use SelectBindings;
        };
    }
}
