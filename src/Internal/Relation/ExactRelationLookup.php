<?php

declare(strict_types=1);

namespace Componenta\Cycle\Internal\Relation;

use Componenta\Cycle\Internal\Database\SelectCompiler;
use Cycle\Database\Driver\DriverInterface;
use Cycle\Database\Injection\Fragment;
use Cycle\Database\Injection\Parameter;
use Cycle\Database\Query\SelectQuery;

/**
 * Exact lookup-key optimization for explicitly verified, non-collated
 * equality types. The planner owns eligibility; this class never guesses
 * database equality from a PHP value.
 *
 * @internal
 */
final class ExactRelationLookup
{
    /**
     * @param list<scalar> $ids
     * @param array{int, int}|null $bounds
     */
    public static function integerKeys(array $ids, ?array $bounds, bool $canonicalStrings = false): bool
    {
        if ($bounds === null) {
            return false;
        }
        foreach ($ids as $id) {
            if ($canonicalStrings && is_string($id) && (string) (int) $id === $id) {
                $id = (int) $id;
            }
            if (!is_int($id) || $id < $bounds[0] || $id > $bounds[1]) {
                return false;
            }
        }
        return true;
    }

    /** @param list<mixed> $ids */
    public static function binaryKeys(array $ids, ?string $fixedType): bool
    {
        $width = null;
        if ($fixedType !== null) {
            if (preg_match('/\Abinary\((\d+)\)\z/i', $fixedType, $match) !== 1) {
                return false;
            }
            $width = (int) $match[1];
        }
        foreach ($ids as $id) {
            if (!is_string($id) || ($width !== null && strlen($id) !== $width)) {
                return false;
            }
        }
        return true;
    }

    /**
     * Compile one indexed lookup and consume its first column as a lookup
     * key. Hex is injective for arbitrary binary data, including streams,
     * empty keys, NUL bytes and decimal-looking strings.
     *
     * @param SelectQuery<array<string, mixed>> $base
     */
    public static function compile(
        SelectQuery $base,
        RelationJoinPlan $plan,
        RelationKeys $batch,
        DriverInterface $driver,
        string $prefix,
        string $kind,
    ): CompiledRelationQuery {
        $compiler = SelectCompiler::forDriver($driver);
        $column = $plan->alias . '.' . $plan->keyColumn;
        $quoted = $compiler->quoteIdentifier($column);
        $binary = $kind === 'mysql-binary' || $kind === 'pg-bytea';
        $postgres = str_starts_with($kind, 'pg-');
        $group = match ($kind) {
            // ZEROFILL columns can be returned as padded strings. Canonicalize
            // only the technical grouping value, not the related projection.
            'mysql-integer' => 'CAST(' . $quoted . ' AS SIGNED)',
            'mysql-binary' => 'LOWER(HEX(' . $quoted . '))',
            'pg-bytea' => "pg_catalog.encode($quoted, 'hex')",
            default => $quoted,
        };
        if ($group === '') {
            throw new \LogicException('Expected a non-empty lookup column.');
        }
        $query = (clone $base)
            ->from($plan->table)
            ->columns([new Fragment($group), ...$plan->columns]);
        $ordinals = [];
        $values = [];
        foreach ($batch->values as $ordinal => $id) {
            if (!is_string($id) && !is_int($id)) {
                throw new \LogicException('Expected an exact integer or string key.');
            }
            $key = $binary ? bin2hex((string) $id) : $id;
            $ordinals[$key] = $ordinal;
            if ($postgres) {
                // The PostgreSQL array parser consumes one escaping layer
                // before bytea sees its hex input. Values remain bound.
                $values[] = $binary ? '"\\\\x' . $key . '"' : (string) $id;
            }
        }

        if ($postgres) {
            $type = match ($kind) {
                'pg-int2' => 'int2',
                'pg-int4' => 'int4',
                'pg-int8' => 'int8',
                'pg-bytea' => 'bytea',
                default => throw new \LogicException('Invalid PostgreSQL key type.'),
            };
            $query->where(new Fragment(
                "$quoted = ANY(CAST(? AS pg_catalog.$type" . '[]))',
                new Parameter('{' . implode(',', $values) . '}'),
            ));
        } else {
            $query->where($column, 'IN', $batch->parameter());
        }
        return CompiledRelationQuery::compile($query, $compiler, $prefix, $ordinals);
    }
}
