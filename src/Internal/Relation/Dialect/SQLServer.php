<?php

declare(strict_types=1);

namespace Componenta\Cycle\Internal\Relation\Dialect;

use Closure;
use Componenta\Cycle\Internal\Relation\ExactRelationLookup;
use Componenta\Cycle\Internal\Relation\RelationKeys;
use Componenta\Cycle\Internal\Relation\RelationJoinPlan;
use Cycle\Database\Injection\Fragment;
use Cycle\Database\Injection\Parameter;
use Cycle\Database\Query\SelectQuery;

/** @internal */
final readonly class SQLServer extends Dialect
{
    public function prepare(array $ids, bool $binary): ?Closure
    {
        if (count($ids) < 16 || !self::uniformKeys($ids)) {
            return null;
        }
        $lookup = $this->lookup($ids, $binary);
        if ($lookup === 'sqlserver-integer') {
            return $this->exact($lookup);
        }
        if ($lookup !== null) {
            return fn (RelationKeys $batch): SelectQuery => $this->jsonQuery($batch, $lookup);
        }
        $seed = $this->typedSeed(true);
        return fn (RelationKeys $batch): SelectQuery => $this->typedQuery($batch, $seed);
    }

    /**
     * Only ordinary tables with a built-in system type qualify. A view,
     * synonym, alias type, unavailable metadata or older compatibility
     * level retains the native comparison path. Do not infer types from
     * the representation returned by PDO_SQLSRV.
     * @param non-empty-list<scalar> $ids
     * @return 'sqlserver-integer'|'sqlserver-json-binary'|array{type: string, collation: string}|null
     */
    private function lookup(array $ids, bool $binary): string|array|null
    {
        $integer = !$binary && ExactRelationLookup::integerKeys($ids, [PHP_INT_MIN, PHP_INT_MAX], true);
        if ($binary) {
            foreach ($ids as $id) {
                if (!is_string($id) || strlen($id) > 32) {
                    return null;
                }
            }
        } elseif (!$integer) {
            // JSON carries text in Unicode. Admit only valid, bounded
            // strings; keep the original binding path for other scalars.
            foreach ($ids as $id) {
                if (!is_string($id) || strlen($id) > 4000 || preg_match('//u', $id) !== 1) {
                    return null;
                }
            }
        }

        $table = $this->driver->getQueryCompiler()->quoteIdentifier($this->prefix . $this->plan->keyTable);
        $statement = $this->driver->query(
            'SELECT t.name AS type_name, c.collation_name, d.compatibility_level'
                . ' FROM sys.columns c JOIN sys.types t ON t.user_type_id = c.user_type_id'
                . ' CROSS JOIN sys.databases d'
                . " WHERE c.object_id = OBJECT_ID(?, 'U') AND c.name = ?"
                . ' AND c.user_type_id = c.system_type_id AND d.database_id = DB_ID()',
            [new Parameter($table), new Parameter($this->plan->keyColumn)],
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
        $type = $row['type_name'];
        if (!is_numeric($row['compatibility_level'])) {
            return null;
        }
        if ($binary) {
            // Binary comparison can treat differently sized values as
            // equal. Retain SQL-side ordinals instead of grouping by bytes.
            return in_array($type, ['binary', 'varbinary'], true)
                && (int) $row['compatibility_level'] >= 130
                ? 'sqlserver-json-binary'
                : null;
        }

        if (!$integer && (int) $row['compatibility_level'] >= 130) {
            $collation = $row['collation_name'];
            if (!is_string($collation) || !RelationJoinPlan::simpleIdentifier($collation)) {
                return null;
            }
            if (in_array($type, ['nvarchar', 'nchar'], true)) {
                return ['type' => 'nvarchar(4000)', 'collation' => $collation];
            }
            // For ANSI text, only admit ASCII input under the tested
            // Windows linguistic collation family. SQL collations and
            // non-ASCII input can have different Unicode/ANSI semantics.
            if (in_array($type, ['varchar', 'char'], true)
                && preg_match('/\ALatin1_General_100_(?:CI|CS)_(?:AI|AS)\z/', $collation) === 1) {
                foreach ($ids as $id) {
                    if (preg_match('/[^\x20-\x7e]/', $id) === 1) {
                        return null;
                    }
                }
                return ['type' => 'varchar(4000)', 'collation' => $collation];
            }
            return null;
        }

        return ExactRelationLookup::integerKeys($ids, match ($type) {
            'tinyint' => [0, 255],
            'smallint' => [-32768, 32767],
            'int' => [-2147483648, 2147483647],
            'bigint' => [PHP_INT_MIN, PHP_INT_MAX],
            default => null,
        }, true) ? 'sqlserver-integer' : null;
    }

    /**
     * @param 'sqlserver-json-binary'|array{type: string, collation: string} $lookup
     * @return SelectQuery<array<string, mixed>>
     */
    private function jsonQuery(RelationKeys $batch, string|array $lookup): SelectQuery
    {
        $values = $batch->jsonValues();
        $keys = new Fragment(
            'OPENJSON(CAST(? AS nvarchar(max))) AS [_componenta_keys]',
            json_encode($values, JSON_THROW_ON_ERROR),
        );
        $ordinal = 'CONVERT(int, [_componenta_keys].[key]) + ' . array_key_first($batch->values);
        $value = $lookup === 'sqlserver-json-binary'
            ? 'CONVERT(varbinary(max), [_componenta_keys].[value], 2)'
            : 'CONVERT(' . $lookup['type'] . ', [_componenta_keys].[value] COLLATE '
                . $lookup['collation'] . ') COLLATE ' . $lookup['collation'];
        return $this->lookupQuery($keys, $ordinal, $value);
    }

    /**
     * @return SelectQuery<array<string, mixed>>
     */
    private function typedQuery(RelationKeys $batch, string $seed): SelectQuery
    {
        $compiler = $this->driver->getQueryCompiler();
        $alias = $compiler->quoteIdentifier('_componenta_keys');
        $value = $alias . '.' . $compiler->quoteIdentifier('componenta_value');
        $ordinal = $alias . '.' . $compiler->quoteIdentifier('componenta_ordinal');

        // A scalar subquery in a 500-row VALUES constructor can exhaust
        // SQL Server's query planner for binary keys. A single empty
        // typed SELECT followed by constant arms avoids that expansion.
        $arms = [$seed];
        foreach ($batch->values as $index => $_) {
            $arms[] = 'SELECT ? AS componenta_value, ' . $index . ' AS componenta_ordinal';
        }
        $keys = new Fragment(
            '(' . implode("\nUNION ALL\n", $arms) . ') AS ' . $alias,
            $batch->parameter(),
        );
        return $this->lookupQuery($keys, $ordinal, $value)
            ->where(new Fragment($ordinal . ' >= 0'));
    }
}
