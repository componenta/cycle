<?php

declare(strict_types=1);

namespace Componenta\Cycle\Internal;

use Cycle\Database\Query\SelectQuery;

/** @internal Combine a filter with the whole existing predicate using AND. */
final class FilterPredicate
{
    /** @param SelectQuery<array<string, mixed>> $query */
    public static function groupAlternatives(SelectQuery $query): void
    {
        /** @var list<array{string, mixed}> $conditions */
        $conditions = $query->getTokens()['where'];
        $depth = 0;
        foreach ($conditions as [$operator, $condition]) {
            if ($depth === 0 && ($operator === 'OR' || $operator === 'OR NOT')) {
                $query->wrapWhere();
                return;
            }
            if ($condition === '(') {
                ++$depth;
            } elseif ($condition === ')') {
                --$depth;
            }
        }
    }
}
