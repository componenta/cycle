<?php

declare(strict_types=1);

namespace Componenta\Cycle;

use Cycle\Database\Query\SelectQuery;

/**
 * Interface for applying filter conditions to SELECT queries.
 */
interface FilterInterface
{
    /**
     * @param SelectQuery<array<string, mixed>> $query
     * @return SelectQuery<array<string, mixed>>
     */
    public function apply(SelectQuery $query): SelectQuery;
}
