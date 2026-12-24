<?php

declare(strict_types=1);

namespace Componenta\Cycle\Internal\Database;

use Cycle\Database\Driver\CompilerCache;
use Cycle\Database\Driver\CompilerInterface;
use Cycle\Database\Driver\DriverInterface;
use Cycle\Database\Query\QueryParameters;
use Cycle\Database\Query\SelectQuery;
use Cycle\Database\StatementInterface;

/** @internal Use the same parameter ordering with a native, application-supplied DBAL connection. */
final class SelectCompiler
{
    /** @return class-string<SQLiteDriver|MySQLDriver|PostgresDriver|SQLServerDriver>|null */
    private static function dialect(CompilerInterface $compiler): ?string
    {
        return match ($compiler::class) {
            \Cycle\Database\Driver\SQLite\SQLiteCompiler::class => SQLiteDriver::class,
            \Cycle\Database\Driver\MySQL\MySQLCompiler::class => MySQLDriver::class,
            \Cycle\Database\Driver\Postgres\PostgresCompiler::class => PostgresDriver::class,
            \Cycle\Database\Driver\SQLServer\SQLServerCompiler::class => SQLServerDriver::class,
            default => null,
        };
    }

    public static function known(CompilerInterface $compiler): bool
    {
        return $compiler instanceof OrderedCompiler || self::dialect($compiler) !== null;
    }

    /** @param SelectQuery<array<string, mixed>> $query */
    public static function needsOrdering(SelectQuery $query): bool
    {
        // A nested SELECT can occur in any clause. Use the same compiler as
        // the count query without trying to infer its bindings from the root.
        $compiler = $query->getDriver()?->getQueryCompiler();
        return $compiler !== null && !$compiler instanceof OrderedCompiler
            && ($compiler instanceof CompilerCache || self::dialect($compiler) !== null);
    }

    public static function forDriver(DriverInterface $driver): CompilerInterface
    {
        $compiler = $driver->getQueryCompiler();
        if ($compiler instanceof OrderedCompiler) {
            return $compiler;
        }
        $dialect = self::dialect($compiler);
        if ($dialect !== null) {
            return $dialect::compiler();
        }
        if ($compiler instanceof CompilerCache) {
            return match ($driver->getType()) {
                'SQLite' => SQLiteDriver::compiler(),
                'MySQL' => MySQLDriver::compiler(),
                'Postgres' => PostgresDriver::compiler(),
                default => $compiler,
            };
        }
        return $compiler;
    }

    /**
     * @param SelectQuery<array<string, mixed>> $query
     * @return StatementInterface<array<string, mixed>>
     */
    public static function run(SelectQuery $query): StatementInterface
    {
        $driver = $query->getDriver();
        if ($driver === null || !self::needsOrdering($query)) {
            return $query->run();
        }
        $compiler = self::forDriver($driver);
        if (!$compiler instanceof OrderedCompiler) {
            return $query->run();
        }
        $params = new QueryParameters();
        $sql = $compiler->compile($params, $query->getPrefix() ?? '', $query);
        if ($sql === '') {
            throw new \LogicException('The SELECT compiler returned an empty statement.');
        }
        return $driver->query($sql, $params->getParameters());
    }
}
