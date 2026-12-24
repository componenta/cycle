<?php

declare(strict_types=1);

namespace Componenta\Cycle\Internal;

use Componenta\Cycle\FetchMetadata;
use Componenta\Cycle\Query\PaginableInterface;
use Componenta\Cycle\Query\RequiresTotalCountInterface;
use Cycle\Database\Query\SelectQuery;

/** @internal Pagination metadata is local to one invocation, including nested fetches. */
final class PaginationMetadataResolver
{
    /**
     * @param SelectQuery<array<string, mixed>> $select
     * @param \Closure(SelectQuery<array<string, mixed>>): int $countRows
     * @param array<string, string>|null $hiddenColumns
     */
    public static function metadata(
        SelectQuery $select,
        ?object $query,
        ?array $hiddenColumns,
        \Closure $countRows,
    ): FetchMetadata {
        $count = $hasNext = $limit = $offset = null;
        if ($query instanceof PaginableInterface) {
            $limit = $query->limit;
            $offset = $query->offset;
            self::validate($limit, $offset);
            if ($query instanceof RequiresTotalCountInterface) {
                $count = $countRows($select);
            } else {
                $hasNext = self::hasNextPage($select, $query);
            }
        }

        return new FetchMetadata($count, $hasNext, $hiddenColumns, $limit, $offset);
    }

    public static function validate(int $limit, int $offset): void
    {
        if ($limit < 1) {
            throw new \InvalidArgumentException('Pagination limit must be positive.');
        }
        if ($offset < 0) {
            throw new \InvalidArgumentException('Pagination offset must be non-negative.');
        }
    }

    /** @param SelectQuery<array<string, mixed>> $select */
    private static function hasNextPage(SelectQuery $select, PaginableInterface $query): bool
    {
        return $query->offset <= PHP_INT_MAX - $query->limit
            && (new RowCountQuery($select))->hasRowsAfter($query->offset + $query->limit);
    }
}
