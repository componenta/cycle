<?php

declare(strict_types=1);

namespace Componenta\Cycle\Filter;

use Componenta\Cycle\FilterInterface;
use Componenta\Cycle\Internal\FilterPredicate;
use Componenta\Cycle\Internal\SqlIdentifier;
use Cycle\Database\Query\SelectQuery;

/**
 * LIKE condition with pattern wrapping.
 */
final readonly class LikeFilter implements FilterInterface
{
    /**
     * @param non-empty-string $column
     */
    public function __construct(
        private string $column,
        private string $value,
        private LikeMode $mode = LikeMode::Contains,
    ) {
        SqlIdentifier::assertColumn($this->column);

        if ($this->value === '') {
            throw new \InvalidArgumentException('Value cannot be empty string');
        }
    }

    public function apply(SelectQuery $query): SelectQuery
    {
        FilterPredicate::groupAlternatives($query);
        return $query->where(
            SqlIdentifier::column($query, $this->column),
            'like',
            $this->mode->pattern($this->value),
        );
    }
}
