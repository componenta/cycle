<?php

declare(strict_types=1);

namespace Componenta\Cycle\Internal;

use Componenta\Cycle\Internal\Database\SelectCompiler;
use Closure;
use Cycle\Database\Query\SelectQuery;
use Cycle\Database\StatementInterface;
use Generator;

/**
 * Owns the lifetime of a statement opened for a fetch operation.
 *
 * @implements \IteratorAggregate<int, array<string, mixed>>
 * @internal
 */
final class ResultReader implements \IteratorAggregate
{
    /**
     * @param SelectQuery<array<string, mixed>> $select
     * @param list<string> $checkNames
     */
    private function __construct(
        private readonly SelectQuery $select,
        private readonly array $checkNames,
    ) {}

    /**
     * @param iterable<array<string, mixed>> $rows
     * @param Closure(array<string, mixed>, ?object, array<string, Closure>): (array<string, mixed>|object) $fetchRow
     * @param array<string, Closure> $valueMappers
     * @param array<string, string> $hidden
     * @return array{results: list<array<string, mixed>|object>, rawRows: list<array<string, mixed>>}
     */
    public static function read(
        iterable $rows,
        ?object $query,
        Closure $fetchRow,
        array $valueMappers,
        bool $collectRawRows,
        array $hidden,
    ): array {
        $results = [];
        $rawRows = [];
        // Keep ownership in this frame, even when an exception trace retains
        // every argument passed to fetchResults().
        $checkNames = [];
        if ($rows instanceof self) {
            $checkNames = $rows->checkNames;
            $rows = $rows->select;
        }
        $statement = $rows instanceof SelectQuery ? SelectCompiler::run($rows) : null;
        if ($statement !== null) {
            $rows = self::rows($statement, $checkNames);
        }

        try {
            foreach ($rows as $row) {
                if ($collectRawRows) {
                    $raw = $row;
                    foreach ($hidden as $alias => $key) {
                        if (!array_key_exists($alias, $row)) {
                            $alias = strtoupper($alias);
                        }
                        // Opaque SQL may already have returned this key, including an explicit NULL.
                        if (array_key_exists($alias, $row)) {
                            if (!array_key_exists($key, $raw)) {
                                $raw[$key] = $row[$alias];
                            }
                            unset($row[$alias], $raw[$alias]);
                        }
                    }
                    $rawRows[] = $raw;
                }
                $results[] = $fetchRow($row, $query, $valueMappers);
            }
        } finally {
            $statement?->close();
        }

        return ['results' => $results, 'rawRows' => $rawRows];
    }

    /**
     * Preserve ordering even when a fetcher materializes a native DBAL query
     * before handing the input to the default mapper.
     * @param SelectQuery<array<string, mixed>> $query
     * @param list<string> $keys
     * @return iterable<array<string, mixed>>
     */
    public static function input(SelectQuery $query, array $keys): iterable
    {
        // Wildcards and SQL expressions can produce duplicate keys even
        // when their spelling in the projection is different.
        if ($keys !== [] && count($query->getColumns()) > 1) {
            foreach ($query->getColumns() as $column) {
                if (!is_string($column) || $column === '*' || str_ends_with($column, '.*')) {
                    return new self($query, $keys);
                }
            }
        }
        return SelectCompiler::needsOrdering($query) ? new self($query, []) : $query;
    }

    /** @return Generator<int, array<string, mixed>> */
    public function getIterator(): Generator
    {
        $statement = SelectCompiler::run($this->select);
        try {
            yield from self::rows($statement, $this->checkNames);
        } finally {
            $statement->close();
        }
    }

    /**
     * @param StatementInterface<array<string, mixed>> $statement
     * @param list<string> $checkNames
     * @return Generator<int, array<string, mixed>>
     */
    private static function rows(StatementInterface $statement, array $checkNames): Generator
    {
        $mode = $checkNames === [] ? StatementInterface::FETCH_ASSOC : \PDO::FETCH_NAMED;
        while (($row = $statement->fetch($mode)) !== false) {
            self::checkRow($row);
            if ($checkNames !== []) {
                foreach ($row as $name => $value) {
                    if (is_array($value)) {
                        if (in_array($name, $checkNames, true)) {
                            throw new \InvalidArgumentException("Ambiguous relation key '$name' in projection.");
                        }
                        // Preserve FETCH_ASSOC's last-column behavior for unrelated fields.
                        $row[$name] = end($value);
                    }
                }
            }
            yield $row;
        }
    }

    /** @phpstan-assert array<string, mixed> $row */
    public static function checkRow(mixed $row): void
    {
        if (!is_array($row)) {
            throw new \UnexpectedValueException('Expected an associative database row.');
        }
        foreach ($row as $name => $_) {
            if (!is_string($name)) {
                throw new \UnexpectedValueException('Database columns must have string names.');
            }
        }
    }
}
