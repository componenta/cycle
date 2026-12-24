<?php

declare(strict_types=1);

namespace Componenta\Cycle\Internal\Database;

use Cycle\Database\Config\DriverConfig;
use Cycle\Database\Driver\MySQL\MySQLCompiler;
use Cycle\Database\Driver\MySQL\MySQLDriver as NativeDriver;

/** @internal */
final class MySQLDriver extends NativeDriver
{
    public static function create(DriverConfig $config): static
    {
        $driver = parent::create($config);
        $driver->queryCompiler = self::compiler();
        return $driver;
    }

    public static function compiler(): OrderedCompiler
    {
        return new class('``') extends MySQLCompiler implements OrderedCompiler {
            use SelectBindings;
        };
    }
}
