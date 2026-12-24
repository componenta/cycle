<?php

declare(strict_types=1);

namespace Componenta\Cycle\Filter;

use Componenta\Cycle\FilterInterface;
use Componenta\Cycle\Internal\FilterPredicate;
use Componenta\Cycle\Internal\SqlIdentifier;
use Cycle\Database\Injection\Fragment;
use Cycle\Database\Query\SelectQuery;

/**
 * Search across multiple columns (OR condition).
 */
final readonly class SearchFilter implements FilterInterface
{
    /** @var list<string> */
    private array $columns;

    /** @param array<array-key, mixed> $columns */
    public function __construct(
        array $columns,
        private string $value,
        private LikeMode $mode = LikeMode::Contains,
    ) {
        if ($columns === [] || !array_is_list($columns)) {
            throw new \InvalidArgumentException('At least one column required');
        }

        $validated = [];
        foreach ($columns as $column) {
            if (!is_string($column)) {
                throw new \InvalidArgumentException('Search columns must be strings.');
            }
            SqlIdentifier::assertColumn($column);
            $validated[] = $column;
        }
        $this->columns = $validated;

        if ($this->value === '') {
            throw new \InvalidArgumentException('Value cannot be empty string');
        }
    }

    public function apply(SelectQuery $query): SelectQuery
    {
        FilterPredicate::groupAlternatives($query);
        $pattern = $this->mode->pattern($this->value);

        // Apply the database's own case folding to both operands. PHP and
        // SQL may implement different Unicode case mappings; SQLite's
        // built-in LOWER, for example, is ASCII-only.
        $columns = $this->columns;

        return $query->where(static function (SelectQuery $q) use ($columns, $pattern): void {
            foreach ($columns as $i => $column) {
                $expr = SqlIdentifier::expression($q, $column, 'LOWER(%s)');
                $value = new Fragment('LOWER(?)', $pattern);

                if ($i === 0) {
                    $q->where($expr, 'like', $value);
                } else {
                    $q->orWhere($expr, 'like', $value);
                }
            }
        });
    }
}
