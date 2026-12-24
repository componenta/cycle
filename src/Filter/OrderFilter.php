<?php

declare(strict_types=1);

namespace Componenta\Cycle\Filter;

use Componenta\Cycle\FilterInterface;
use Componenta\Cycle\Internal\SqlIdentifier;
use Componenta\Cycle\Query\SortableInterface;
use Cycle\Database\Query\SelectQuery;

/**
 * Column ordering filter.
 */
final readonly class OrderFilter implements FilterInterface
{
    /** @var array<string, Direction> */
    private array $orderBy;

    /** @param array<array-key, mixed> $orderBy */
    public function __construct(
        array $orderBy,
    ) {
        $validated = [];
        foreach ($orderBy as $column => $direction) {
            if (!is_string($column) || !$direction instanceof Direction) {
                throw new \InvalidArgumentException('Ordering requires column names and Direction values.');
            }
            SqlIdentifier::assertColumn($column);
            $validated[$column] = $direction;
        }
        $this->orderBy = $validated;
    }

    public function apply(SelectQuery $query): SelectQuery
    {
        foreach ($this->orderBy as $column => $direction) {
            $query = $query->orderBy(SqlIdentifier::column($query, $column), $direction->value);
        }

        return $query;
    }

    public static function fromSortable(SortableInterface $sortable): ?self
    {
        if ($sortable->orderBy === null) {
            return null;
        }

        return new self($sortable->orderBy);
    }
}
