<?php

declare(strict_types=1);

namespace Componenta\Cycle\Internal\Relation\Dialect;

use Closure;
use Componenta\Cycle\Internal\Relation\ExactRelationLookup;
use Componenta\Cycle\Internal\Relation\RelationKeys;
use Componenta\Cycle\Internal\Relation\RelationJoinPlan;
use Cycle\Database\Driver\DriverInterface;
use Cycle\Database\Injection\Fragment;
use Cycle\Database\Query\SelectQuery;

/** @internal */
final readonly class MySQL extends Dialect
{
    public function prepare(array $ids, bool $binary): ?Closure
    {
        if (count($ids) < 16) {
            return count($ids) > 1 ? $this->predicates(...) : null;
        }
        $lookup = $this->lookup($ids, $binary);
        if ($lookup === null) {
            return null;
        }
        if (isset($lookup['exact'])) {
            return $this->exact($lookup['exact']);
        }

        return fn (RelationKeys $batch): SelectQuery => $this->query($batch, $lookup);
    }

    /**
     * Preserve the original scalar comparison for every requested key.
     * MySQL cannot reopen a temporary table in multiple UNION arms; the
     * derived relation here contains only generated ordinals. Each key
     * retains its own bound parameter and comparison with the real column.
     *
     * @return SelectQuery<array<string, mixed>>
     */
    private function predicates(RelationKeys $batch): SelectQuery
    {
        $compiler = $this->driver->getQueryCompiler();
        $alias = $compiler->quoteIdentifier('_componenta_keys');
        $ordinal = $alias . '.' . $compiler->quoteIdentifier('componenta_ordinal');
        $key = $compiler->quoteIdentifier($this->plan->alias . '.' . $this->plan->keyColumn);
        $arms = [];
        $conditions = [];
        foreach ($batch->values as $index => $_) {
            $arms[] = 'SELECT ' . $index . ' AS componenta_ordinal';
            $conditions[] = '(' . $ordinal . ' = ' . $index . ' AND ' . $key . ' = ?)';
        }
        $keys = new Fragment('(' . implode("\nUNION ALL\n", $arms) . ') AS ' . $alias);

        return (clone $this->base)
            ->from([$keys, $this->plan->table])
            ->columns([new Fragment($ordinal), ...$this->plan->columns])
            ->where(new Fragment(implode(' OR ', $conditions), $batch->parameter()));
    }

    /**
     * MySQL chooses a common type for derived columns. Inspect the real
     * lookup column before selecting a cast. Never use a string-derived
     * comparison for integer keys, or replace the target collation.
     *
     * Capability and column metadata are execution-scoped, not cached
     * across requests or reconnections.
     *
     * @param non-empty-list<scalar> $ids
     * @return array{exact: string}|array{cast: string, json: ?string}|null
     */
    private function lookup(array $ids, bool $binary): ?array
    {
        if (!self::uniformKeys($ids)) {
            return null;
        }
        // SHOW resolves temporary tables on this connection as well as
        // permanent ones. INFORMATION_SCHEMA.COLUMNS does not see them.
        $table = $this->driver->getQueryCompiler()->quoteIdentifier($this->prefix . $this->plan->keyTable);
        $statement = $this->driver->query('SHOW FULL COLUMNS FROM ' . $table);
        $column = null;
        try {
            while (($row = $statement->fetch()) !== false) {
                if (!is_array($row)) {
                    return null;
                }
                $row = array_change_key_case($row, CASE_LOWER);
                if (is_string($row['field']) && strcasecmp($row['field'], $this->plan->keyColumn) === 0) {
                    $column = $row;
                    break;
                }
            }
        } finally {
            $statement->close();
        }
        if ($column === null || !is_string($column['type']) || preg_match('/\A([a-z]+)/i', $column['type'], $matches) !== 1) {
            return null;
        }
        $type = strtolower($matches[1]);

        if (in_array($type, ['binary', 'varbinary', 'tinyblob', 'blob', 'mediumblob', 'longblob'], true)
            && is_string($ids[0])) {
            // Text parameters can undergo connection character-set
            // conversion even when compared to a binary column. Hex or
            // binary casts must not bypass the original text comparison.
            if (!$binary) {
                // Printable ASCII is byte-stable only when both connection
                // encodings preserve it. Never substitute LOB binding for
                // the original text parameters, even on this exact path.
                if (!ExactRelationLookup::binaryKeys($ids, $type === 'binary' ? $column['type'] : null)) {
                    return null;
                }
                foreach ($ids as $id) {
                    if (!is_string($id) || preg_match('/[^\x20-\x7e]/', $id) === 1) {
                        return null;
                    }
                }
                return self::mysqlAsciiConnection($this->driver) ? ['exact' => 'mysql-binary'] : null;
            }
            // BINARY(n) can introduce padding; use exact grouping only
            // for values already at the declared width (or variable types).
            if (ExactRelationLookup::binaryKeys($ids, $type === 'binary' ? $column['type'] : null)) {
                return ['exact' => 'mysql-binary'];
            }
            foreach ($ids as $id) {
                if (!is_string($id) || strlen($id) > 256) {
                    return ['cast' => 'CAST(? AS BINARY)', 'json' => null];
                }
            }
            return ['cast' => 'CAST(? AS BINARY)', 'json' => self::mysqlJsonSupported($this->driver) ? 'binary' : null];
        }
        if ($binary) {
            // An explicit LOB binding must not become a text parameter.
            return null;
        }
        if (in_array($type, ['tinyint', 'smallint', 'mediumint', 'int', 'bigint'], true)) {
            $unsigned = str_contains(strtolower($column['type']), 'unsigned');
            $bounds = match ($type) {
                'tinyint' => $unsigned ? [0, 255] : [-128, 127],
                'smallint' => $unsigned ? [0, 65535] : [-32768, 32767],
                'mediumint' => $unsigned ? [0, 16777215] : [-8388608, 8388607],
                'int' => $unsigned ? [0, 4294967295] : [-2147483648, 2147483647],
                'bigint' => [$unsigned ? 0 : PHP_INT_MIN, PHP_INT_MAX],
            };
            if (ExactRelationLookup::integerKeys($ids, $bounds)) {
                return ['exact' => 'mysql-integer'];
            }
            // MySQL can compare integer columns to text through floating
            // point conversion. Only the <=32-bit integer types and
            // in-range decimal strings have provably exact numeric
            // comparisons; retain SQL ordinals for '01' and '1'.
            if ($type !== 'bigint' && is_string($ids[0])) {
                foreach ($ids as $id) {
                    if (!is_string($id) || preg_match('/\A-?[0-9]+\z/', $id) !== 1) {
                        return null;
                    }
                    $value = (int) $id;
                    if ($value < $bounds[0] || $value > $bounds[1]) {
                        return null;
                    }
                }
                return ['cast' => 'CAST(? AS SIGNED)', 'json' => self::mysqlJsonSupported($this->driver) ? 'integer' : null];
            }
            // Keep direct predicates for values outside the declared range.
            return null;
        }
        if (!is_string($ids[0]) || !in_array($type, ['char', 'varchar', 'tinytext', 'text', 'mediumtext', 'longtext'], true)) {
            return null;
        }
        $collation = $column['collation'];
        // A conversion to a narrower charset can replace input characters
        // with '?'. Retain the original comparison in that case.
        if (!is_string($collation) || !RelationJoinPlan::simpleIdentifier($collation)) {
            return null;
        }
        $charset = str_starts_with($collation, 'utf8mb4_') ? 'utf8mb4'
            : (str_starts_with($collation, 'latin1_') ? 'latin1' : null);
        if ($charset === null) {
            return null;
        }
        foreach ($ids as $id) {
            if (!is_string($id)) {
                return null;
            }
            if ($charset === 'latin1' ? preg_match('/[^\x20-\x7e]/', $id) === 1 : preg_match('//u', $id) !== 1) {
                return null;
            }
        }
        return ['cast' => 'CAST(? AS CHAR CHARACTER SET ' . $charset . ') COLLATE ' . $collation, 'json' => null];
    }

    private static function mysqlAsciiConnection(DriverInterface $driver): bool
    {
        $statement = $driver->query(
            'SELECT @@character_set_client AS client_charset, @@character_set_connection AS connection_charset',
        );
        try {
            $row = $statement->fetch();
        } finally {
            $statement->close();
        }

        if (!is_array($row)) {
            return false;
        }
        $row = array_change_key_case($row, CASE_LOWER);
        $asciiCompatible = ['ascii', 'latin1', 'utf8', 'utf8mb3', 'utf8mb4'];
        return in_array($row['client_charset'], $asciiCompatible, true)
            && in_array($row['connection_charset'], $asciiCompatible, true);
    }

    private static function mysqlJsonSupported(DriverInterface $driver): bool
    {
        $statement = $driver->query('SELECT VERSION() AS server_version');
        try {
            $row = $statement->fetch();
        } finally {
            $statement->close();
        }
        $version = !is_array($row) ? null : array_change_key_case($row, CASE_LOWER)['server_version'];

        return is_string($version) && stripos($version, 'MariaDB') === false
            && preg_match('/\A(\d+\.\d+\.\d+)/', $version, $matches) === 1
            && version_compare($matches[1], '8.0.4', '>=');
    }

    /**
     * @param array{cast: string, json: ?string} $mysql
     * @return SelectQuery<array<string, mixed>>
     */
    private function query(RelationKeys $batch, array $mysql): SelectQuery
    {
        $compiler = $this->driver->getQueryCompiler();
        $alias = $compiler->quoteIdentifier('_componenta_keys');
        $value = $alias . '.' . $compiler->quoteIdentifier('componenta_value');
        $ordinal = $alias . '.' . $compiler->quoteIdentifier('componenta_ordinal');

        if ($mysql['json'] !== null) {
            $binary = $mysql['json'] === 'binary';
            $values = $batch->jsonValues();
            $type = $binary ? 'VARCHAR(512)' : 'BIGINT';
            $keys = new Fragment(
                "JSON_TABLE(?, '$[*]' COLUMNS (componenta_ordinal FOR ORDINALITY,"
                    . " componenta_value $type PATH '$' ERROR ON ERROR)) AS " . $alias,
                json_encode($values, JSON_THROW_ON_ERROR),
            );
            $ordinal = $ordinal . ' - 1 + ' . array_key_first($batch->values);
            if ($binary) {
                $value = 'UNHEX(' . $value . ')';
            }
        } else {
            $arms = [];
            foreach ($batch->values as $index => $_) {
                $arms[] = 'SELECT ' . $mysql['cast'] . ' AS componenta_value, '
                    . $index . ' AS componenta_ordinal';
            }
            $keys = new Fragment(
                '(' . implode("\nUNION ALL\n", $arms) . ') AS ' . $alias,
                $batch->parameter(),
            );
        }

        return $this->lookupQuery($keys, $ordinal, $value);
    }

    /**
     * MySQL does not accept an unqualified star after a preceding SELECT
     * expression. Qualify the existing source rather than introducing an
     * alias that would invalidate a caller's qualified column names.
     * @param SelectQuery<array<string, mixed>> $base
     * @return array<array-key, mixed>
     */
    public static function groupProjection(SelectQuery $base, DriverInterface $driver): array
    {
        $columns = $base->getColumns();
        if (!in_array('*', $columns, true)) {
            return $columns;
        }

        // Relation bases have exactly one named FROM source. A schema-
        // qualified name uses its final component as the table qualifier.
        $source = $base->getTables()[0];
        if (!is_string($source)) {
            throw new \LogicException('A MySQL wildcard lookup requires a named table.');
        }
        $parts = preg_split('/ AS /i', $source, 2);
        $qualifier = $parts[1] ?? null;
        if ($qualifier === null) {
            $separator = strrpos($source, '.');
            $qualifier = $separator === false
                ? ($base->getPrefix() ?? '') . $source
                : substr($source, $separator + 1);
        }
        $star = new Fragment($driver->getQueryCompiler()->quoteIdentifier($qualifier) . '.*');

        return array_map(static fn (mixed $column): mixed => $column === '*' ? $star : $column, $columns);
    }
}
