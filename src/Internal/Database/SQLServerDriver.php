<?php

declare(strict_types=1);

namespace Componenta\Cycle\Internal\Database;

use Cycle\Database\Config\DriverConfig;
use Cycle\Database\Driver\SQLServer\SQLServerCompiler;
use Cycle\Database\Driver\SQLServer\SQLServerDriver as NativeDriver;

/** @internal */
final class SQLServerDriver extends NativeDriver
{
    public static function create(DriverConfig $config): static
    {
        $driver = parent::create($config);
        $driver->queryCompiler = self::compiler();
        return $driver;
    }

    public static function compiler(): OrderedCompiler
    {
        return new class('[]') extends SQLServerCompiler implements OrderedCompiler {
            use SelectBindings;
        };
    }
}
