<?php

declare(strict_types=1);

namespace Componenta\Cycle\Internal\Relation\Dialect;

use Closure;
use Componenta\Cycle\Internal\Relation\ExactRelationLookup;
use Componenta\Cycle\Internal\Relation\RelationKeys;
use Componenta\Cycle\Internal\Relation\CompiledRelationQuery;
use Componenta\Cycle\Internal\Relation\RelationJoinPlan;
use Cycle\Database\DatabaseInterface;
use Cycle\Database\Driver\DriverInterface;
use Cycle\Database\Injection\Fragment;
use Cycle\Database\Query\QueryParameters;
use Cycle\Database\Query\SelectQuery;

/** @internal Prepared once per lookup. A null strategy uses native scalar predicates. */
abstract readonly class Dialect
{
    /** @param SelectQuery<array<string, mixed>> $base */
    public function __construct(
        protected DatabaseInterface $db,
        protected SelectQuery $base,
        protected RelationJoinPlan $plan,
        protected DriverInterface $driver,
        protected string $prefix,
    ) {}

    /**
     * @param non-empty-list<scalar> $ids
     * @return (Closure(RelationKeys): (CompiledRelationQuery|SelectQuery<array<string, mixed>>))|null
     */
    abstract public function prepare(array $ids, bool $binary): ?Closure;

    /** @return Closure(RelationKeys): CompiledRelationQuery */
    protected function exact(string $kind): Closure
    {
        return fn (RelationKeys $batch): CompiledRelationQuery => ExactRelationLookup::compile(
            $this->base, $this->plan, $batch, $this->driver, $this->prefix, $kind,
        );
    }

    /**
     * Join computed key values while preserving the original pivot joins.
     * @param non-empty-string $ordinal
     * @return SelectQuery<array<string, mixed>>
     */
    protected function lookupQuery(Fragment $keys, string $ordinal, string $value): SelectQuery
    {
        $column = $this->driver->getQueryCompiler()->quoteIdentifier($this->plan->alias . '.' . $this->plan->keyColumn);

        return (clone $this->base)
            ->from([$keys, $this->plan->table])
            ->columns([new Fragment($ordinal), ...$this->plan->columns])
            ->where(new Fragment($column . ' = ' . $value));
    }

    /** Infer the real SQL type without reading a target row. */
    protected function typedSeed(bool $ordinal = false): string
    {
        $columns = $ordinal
            ? [$this->plan->keyColumn . ' AS componenta_value', new Fragment('-1 AS componenta_ordinal')]
            : [$this->plan->keyColumn];
        $seed = $this->db->select($columns)
            ->from($this->plan->keyTable)
            ->where(new Fragment('1 = 0'));
        return $this->driver->getQueryCompiler()->compile(new QueryParameters(), $this->prefix, $seed);
    }

    /** @param non-empty-list<scalar> $ids */
    protected static function uniformKeys(array $ids): bool
    {
        $type = gettype($ids[0]);
        if ($type !== 'integer' && $type !== 'string') {
            return false;
        }
        foreach ($ids as $id) {
            if (gettype($id) !== $type) {
                return false;
            }
        }
        return true;
    }
}
