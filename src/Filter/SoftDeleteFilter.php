<?php

declare(strict_types=1);

namespace Componenta\Cycle\Filter;

use Componenta\Cycle\FilterInterface;
use Componenta\Cycle\Internal\FilterPredicate;
use Componenta\Cycle\Internal\SqlIdentifier;
use Cycle\Database\Query\SelectQuery;

/**
 * Soft delete filter.
 *
 * true  = only active (deleted_at IS NULL)
 * false = only trashed (deleted_at IS NOT NULL)
 */
final readonly class SoftDeleteFilter implements FilterInterface
{
    /**
     * @param non-empty-string $column
     */
    public function __construct(
        private string $column = 'deleted_at',
        private bool $onlyActive = true,
    ) {
        SqlIdentifier::assertColumn($this->column);
    }

    public function apply(SelectQuery $query): SelectQuery
    {
        FilterPredicate::groupAlternatives($query);
        return $this->onlyActive
            ? $query->where(SqlIdentifier::column($query, $this->column), '=', null)
            : $query->where(SqlIdentifier::column($query, $this->column), '!=', null);
    }
}
