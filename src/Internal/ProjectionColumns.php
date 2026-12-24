<?php

declare(strict_types=1);

namespace Componenta\Cycle\Internal;

use Componenta\Cycle\Filter\Direction;
use Cycle\Database\Injection\Expression;
use Cycle\Database\Injection\Fragment;
use Cycle\Database\Injection\SubQuery;
use Cycle\Database\Query\SelectQuery;
use InvalidArgumentException;

/**
 * Resolves caller-supplied projection and ordering fields to trusted columns.
 *
 * @internal
 */
final class ProjectionColumns
{
    /**
     * @param array<array-key, mixed>|null $requested
     * @param array<string, mixed> $allowed
     * @return list<string>
     */
    public static function select(?array $requested, array $allowed): array
    {
        if ($requested === null) {
            if ($allowed === []) {
                throw new InvalidArgumentException('At least one selectable column is required.');
            }
            $requested = array_keys($allowed);
        }
        if ($requested === [] || !array_is_list($requested)) {
            throw new InvalidArgumentException('Selected columns must be a non-empty list.');
        }

        $columns = [];
        foreach ($requested as $column) {
            if (!is_string($column)) {
                throw new InvalidArgumentException('Selected columns must be strings.');
            }
            $columns[] = self::resolve($column, $allowed);
        }
        return $columns;
    }

    /**
     * @param array<array-key, Direction> $requested
     * @param array<string, mixed> $allowed
     * @return array<string, Direction>
     */
    public static function order(array $requested, array $allowed): array
    {
        $order = [];
        foreach ($requested as $column => $direction) {
            if (!is_string($column)) {
                throw new InvalidArgumentException('Ordering requires named columns.');
            }
            $order[self::resolve($column, $allowed)] = $direction;
        }
        return $order;
    }

    /**
     * Add missing keys only to ordinary projections. Changing the columns of a
     * DISTINCT, grouped or set query could change which rows belong to a page.
     *
     * @param SelectQuery<array<string, mixed>> $select
     * @param list<string> $keys
     * @return array<string, string> Private output alias to relation key.
     */
    public static function includeKeys(SelectQuery $select, array $keys): array
    {
        if ($keys === []) {
            return [];
        }
        $columns = $select->getColumns();
        $table = $select->getTables()[0] ?? null;
        $root = $table instanceof SubQuery
            ? $table->getTokens()['alias']
            : (is_string($table) ? preg_replace('/^.+\s+AS\s+/i', '', $table) : null);
        $tokens = $select->getTokens();
        $multiple = $tokens['join'] || count($select->getTables()) > 1;
        $wildcard = $columns === [];
        $outputs = [];
        foreach ($columns as $column) {
            if (is_string($column) && ($column === '*' || str_ends_with($column, '.*'))) {
                if ($multiple && (!is_string($root) || $column !== $root . '.*')) {
                    throw new InvalidArgumentException('Select unambiguous relation keys in joined queries.');
                }
                $wildcard = true;
                continue;
            }

            // An explicit output name is the key used by the associative result,
            // even when the underlying column has a different name.
            $name = self::outputName($column);
            if ($name !== null) {
                $outputs[$name] = ($outputs[$name] ?? 0) + 1;
            }
        }

        $missing = [];
        foreach ($keys as $key) {
            SqlIdentifier::assertColumn($key);
            if (str_contains($key, '.')) {
                throw new InvalidArgumentException('Relation keys must be unqualified root columns.');
            }
            $count = $outputs[$key] ?? 0;
            if ($count > 1) {
                throw new InvalidArgumentException("Ambiguous relation key '$key' in projection.");
            }
            if ($count === 0 && !$wildcard) {
                $missing[$key] = true;
            }
        }
        if ($missing === []) {
            return [];
        }

        if ($multiple || $tokens['distinct'] || $tokens['groupBy'] || $tokens['having']
            || $tokens['union'] || $tokens['intersect'] || $tokens['except']
        ) {
            throw new InvalidArgumentException('Select relation keys explicitly in joins, grouped, distinct or set queries.');
        }
        $hidden = [];
        $reserved = array_change_key_case($outputs + array_fill_keys($keys, 1));
        $suffix = 0;
        foreach ($missing as $key => $_) {
            do {
                $alias = '_componenta_key_' . $suffix++;
            } while (isset($reserved[$alias]));
            // SQLite may interpret an unknown double-quoted identifier as a string.
            if ($select->getDriver()?->getType() === 'SQLite') {
                if (!is_string($root) || $root === '') {
                    throw new InvalidArgumentException('Select relation keys explicitly for an unnamed source.');
                }
                $qualified = $root . '.' . $key;
                $columns[] = $table instanceof SubQuery
                    ? SqlIdentifier::expression($select, $qualified, '%s AS ' . $alias)
                    : $qualified . ' AS ' . $alias;
            } else {
                $columns[] = $key . ' AS ' . $alias;
            }
            $hidden[$alias] = $key;
        }
        $select->columns($columns);

        return $hidden;
    }

    private static function outputName(mixed $column): ?string
    {
        if ($column instanceof SubQuery) {
            $alias = $column->getTokens()['alias'];
            return is_string($alias) ? $alias : null;
        }
        $sql = match (true) {
            $column instanceof Fragment => $column->getTokens()['fragment'],
            $column instanceof Expression => $column->getTokens()['expression'],
            default => $column,
        };
        if (!is_string($sql)) {
            return null;
        }
        // A block comment can separate the expression and its alias or follow it.
        $comment = '/\*(?:[^*]|\*(?!/))*\*/';
        $sql = preg_replace('~(?:' . $comment . '\s*)+\z~', '', $sql) ?? $sql;
        // Require an operand before the separator so "a + b" doesn't declare b.
        $separator = '(?:\s|' . $comment . ')+';
        $alias = '["\x60\[]?([\p{L}_][\p{L}\p{N}_]*)["\x60\]]?';
        if (preg_match('~[\p{L}\p{N}_?)\x27"\x60\]]' . $separator . $alias . '\s*\z~u', $sql, $match)) {
            return $match[1];
        }
        $dot = strrpos($sql, '.');
        return trim($dot === false ? $sql : substr($sql, $dot + 1), '"`[] ');
    }

    /** @param array<string, mixed> $allowed */
    private static function resolve(string $column, array $allowed): string
    {
        if (!isset($allowed[$column]) || !is_string($allowed[$column])) {
            throw new InvalidArgumentException('Column is not available for this query.');
        }

        $column = $allowed[$column];
        SqlIdentifier::assertColumn($column);

        return $column;
    }
}
