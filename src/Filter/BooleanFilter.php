<?php

declare(strict_types=1);

namespace Componenta\Cycle\Filter;

use Componenta\Cycle\FilterInterface;
use Componenta\Cycle\Internal\FilterPredicate;
use Componenta\Cycle\Internal\SqlIdentifier;
use Cycle\Database\Query\SelectQuery;

/**
 * Boolean column filter.
 */
final readonly class BooleanFilter implements FilterInterface
{
    /**
     * @param non-empty-string $column
     */
    public function __construct(
        private string $column,
        private bool $value,
    ) {
        SqlIdentifier::assertColumn($this->column);
    }

    public function apply(SelectQuery $query): SelectQuery
    {
        FilterPredicate::groupAlternatives($query);
        return $query->where(
            SqlIdentifier::column($query, $this->column),
            '=',
            $this->value
        );
    }
}
