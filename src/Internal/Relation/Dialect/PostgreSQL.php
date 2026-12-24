<?php

declare(strict_types=1);

namespace Componenta\Cycle\Internal\Relation\Dialect;

use Closure;
use Componenta\Cycle\Internal\Relation\ExactRelationLookup;
use Componenta\Cycle\Internal\Relation\RelationKeys;
use Cycle\Database\Injection\Fragment;
use Cycle\Database\Query\SelectQuery;

/** @internal */
final readonly class PostgreSQL extends Dialect
{
    public function prepare(array $ids, bool $binary): ?Closure
    {
        if (count($ids) < 16) {
            return null;
        }
        // An array constructor can erase a domain type, changing operator
        // resolution. Only optimize supported built-in scalar types, including
        // when a temporary table shadows the original source. Inspect the type
        // of the actual scalar subquery, not a cached catalog table name.
        $seed = $this->typedSeed();
        $statement = $this->driver->query(
            'SELECT t.typname, EXISTS (SELECT 1 FROM pg_catalog.pg_operator o'
                . ' JOIN pg_catalog.pg_namespace ns ON ns.oid = o.oprnamespace'
                . " WHERE ns.nspname = 'pg_catalog' AND o.oprname = '='"
                . ' AND o.oprleft = t.oid AND o.oprright = t.oid'
                . ' AND pg_catalog.pg_operator_is_visible(o.oid)) AS native_equality'
                . ' FROM pg_catalog.pg_type t'
                . ' JOIN pg_catalog.pg_namespace n ON n.oid = t.typnamespace'
                . " WHERE n.nspname = 'pg_catalog' AND t.oid = pg_catalog.pg_typeof((" . $seed . '))::oid',
        );
        try {
            $row = $statement->fetch();
        } finally {
            $statement->close();
        }

        if (!is_array($row)) {
            return null;
        }
        $row = array_change_key_case($row, CASE_LOWER);
        if (!in_array($row['typname'], [
            'int2', 'int4', 'int8', 'text', 'varchar', 'bpchar', 'bytea', 'uuid',
        ], true)) {
            return null;
        }
        $type = $row['typname'];
        $native = in_array($row['native_equality'], [true, 1, '1', 't'], true);
        $exact = null;
        if (in_array($type, ['int2', 'int4', 'int8', 'bytea'], true)) {
            // A shadowed equality operator cannot be reduced to PHP identity.
            if (!$native) {
                return null;
            }
            if ($type === 'bytea' && $binary) {
                $exact = 'pg-bytea';
            } elseif (!$binary && ExactRelationLookup::integerKeys($ids, match ($type) {
                'int2' => [-32768, 32767],
                'int4' => [-2147483648, 2147483647],
                'int8' => [PHP_INT_MIN, PHP_INT_MAX],
                default => null,
            })) {
                $exact = 'pg-' . $type;
            }
        }

        return $exact === null
            ? fn (RelationKeys $batch): SelectQuery => $this->query($batch, $seed)
            : $this->exact($exact);
    }

    /**
     * @return SelectQuery<array<string, mixed>>
     */
    private function query(RelationKeys $batch, string $seed): SelectQuery
    {
        // The first array slot is a typed SQL NULL. WITH ORDINALITY
        // associates every remaining value with its exact input position,
        // even when distinct inputs compare equal in the database.
        $placeholders = implode(', ', array_fill(0, count($batch->values), '?'));
        $keys = new Fragment(
            'pg_catalog.unnest(ARRAY[(' . $seed . '), ' . $placeholders
                . ']) WITH ORDINALITY AS "_componenta_keys"("value", "ordinal")',
            $batch->parameter(),
        );
        $first = array_key_first($batch->values);
        return (clone $this->base)
            ->from([$keys, $this->plan->table])
            ->columns([new Fragment('"_componenta_keys"."ordinal" - 2 + ' . $first), ...$this->plan->columns])
            ->where(new Fragment($this->plan->key . ' = "_componenta_keys"."value"'))
            ->where(new Fragment('"_componenta_keys"."ordinal" > 1'));
    }
}
