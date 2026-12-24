<?php

declare(strict_types=1);

namespace Componenta\Cycle\Internal\Relation;

use Componenta\Cycle\Internal\Database\SelectCompiler;
use Componenta\Cycle\Internal\Relation\Dialect\MySQL;
use Componenta\Cycle\Internal\Relation\Dialect\PostgreSQL;
use Componenta\Cycle\Internal\Relation\Dialect\SQLite;
use Componenta\Cycle\Internal\Relation\Dialect\SQLServer;
use Cycle\Database\DatabaseInterface;
use Cycle\Database\Query\SelectQuery;

/** Builds bounded, parameterized SQL for native database equality. @internal */
final readonly class RelationQueryPlanner
{
    // Small projections cost less as independent SELECTs. This also avoids
    // MySQL's small ordinal join, which can reverse duplicate matches.
    private const int MIN_PROJECTED_KEYS = 16;

    public function __construct(private DatabaseInterface $db) {}

    /**
     * Each returned statement projects the original lookup ordinal first.
     *
     * @param SelectQuery<array<string, mixed>> $base
     * @param list<scalar> $ids
     * @return iterable<CompiledRelationQuery>
     */
    public function queries(
        SelectQuery $base,
        string $column,
        array $ids,
        bool $binary,
        ?RelationJoinPlan $plan,
    ): iterable {
        if ($ids === []) {
            return;
        }
        $driver = $base->getDriver() ?? throw new \LogicException('A relation query must have a database driver.');
        $compiler = SelectCompiler::forDriver($driver);
        $prefix = $base->getPrefix() ?? '';
        $prepare = null;
        $projection = $plan->projectionBindings ?? [];
        $limit = null;
        if ($projection !== []) {
            // Preserve the boundaries at which callbacks may modify the next query.
            $capacity = intdiv(CompoundRelationLookup::parameterLimit($driver), 1 + count($projection));
            if (count($ids) < self::MIN_PROJECTED_KEYS || $capacity < 2 || !SelectCompiler::known($compiler)) {
                $plan = null;
            } else {
                $limit = $capacity;
            }
        }
        if ($plan !== null) {
            $dialect = match ($driver->getType()) {
                'SQLite' => SQLite::class,
                'Postgres' => PostgreSQL::class,
                'MySQL' => MySQL::class,
                'SQLServer' => $projection === [] ? SQLServer::class : null,
                default => null,
            };
            if ($dialect !== null) {
                $prepare = (new $dialect($this->db, $base, $plan, $driver, $prefix))->prepare($ids, $binary);
            }
        }

        if ($prepare === null) {
            // A heterogeneous VALUES table may coerce or reject keys.
            // Compare each parameter against the original column instead.
            yield from (new CompoundRelationLookup($base, $column, $driver))->queries(RelationKeys::batches($ids, $binary));
            return;
        }

        foreach (RelationKeys::batches($ids, $binary, $limit) as $batch) {
            $query = $prepare($batch);
            yield $query instanceof CompiledRelationQuery
                ? $query
                : CompiledRelationQuery::compile($query, $compiler, $prefix);
        }
    }
}
