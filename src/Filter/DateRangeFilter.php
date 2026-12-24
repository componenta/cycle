<?php

declare(strict_types=1);

namespace Componenta\Cycle\Filter;

use Componenta\Cycle\FilterInterface;
use Componenta\Cycle\Internal\DatabaseTimestamp;
use Componenta\Cycle\Internal\FilterPredicate;
use Componenta\Cycle\Internal\SqlIdentifier;
use Cycle\Database\Query\SelectQuery;

/**
 * Date range filter with from/to boundaries.
 */
final readonly class DateRangeFilter implements FilterInterface
{
    /**
     * @param non-empty-string $column
     */
    public function __construct(
        private string $column,
        private ?\DateTimeInterface $from = null,
        private ?\DateTimeInterface $to = null,
        private ?string $format = null,
    ) {
        SqlIdentifier::assertColumn($this->column);

        if ($this->from === null && $this->to === null) {
            throw new \InvalidArgumentException('At least one of from/to must be provided');
        }
    }

    public function apply(SelectQuery $query): SelectQuery
    {
        FilterPredicate::groupAlternatives($query);
        $column = SqlIdentifier::column($query, $this->column);
        if ($this->from !== null) {
            $lower = $this->format === null
                ? DatabaseTimestamp::format($this->from)
                : $this->from->format($this->format);
            $query->where($column, '>=', $lower);
        }

        if ($this->to !== null) {
            // SQLite compares ISO strings lexically. At an exact second both
            // the short value and its .000000 spelling must be included.
            $upper = $this->format === null
                ? DatabaseTimestamp::format($this->to, $query->getDriver()?->getType() === 'SQLite')
                : $this->to->format($this->format);
            $query->where($column, '<=', $upper);
        }

        return $query;
    }
}
