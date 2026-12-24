<?php

declare(strict_types=1);

namespace Componenta\Cycle\Internal\Database;

use Cycle\Database\Driver\Quoter;
use Cycle\Database\Injection\Fragment;
use Cycle\Database\Injection\FragmentInterface;
use Cycle\Database\Injection\Parameter;
use Cycle\Database\Query\QueryParameters;

/**
 * DBAL visits FROM before SELECT to register table aliases. Keep that traversal
 * but append the source bindings after the projection, in placeholder order.
 * @internal
 */
trait SelectBindings
{
    /** @param array<string, mixed> $tokens */
    protected function selectQuery(QueryParameters $params, Quoter $q, array $tokens): string
    {
        /** @var list<string|FragmentInterface> $tables */
        $tables = $tokens['from'];
        if ($this->sourceBindings === [] && !array_any($tables, static fn ($table) => $table instanceof FragmentInterface)) {
            return parent::selectQuery($params, $q, $tokens);
        }

        $source = new QueryParameters();
        foreach ($tables as $i => $table) {
            if ($table instanceof FragmentInterface) {
                $tables[$i] = new Fragment($this->name($source, $q, $table, true));
            }
        }
        $tokens['from'] = $tables;
        $bindings = $source->getParameters();
        if ($bindings === [] && $this->sourceBindings === []) {
            return parent::selectQuery($params, $q, $tokens);
        }

        // The parent compiler retains ownership of quoting, dialect-specific
        // pagination and set operations. Nested SELECTs have their own frame.
        $previous = $this->sourceBindings;
        $this->sourceBindings = $bindings;
        try {
            return parent::selectQuery($params, $q, $tokens);
        } finally {
            $this->sourceBindings = $previous;
        }
    }

    /** @var array<array-key, mixed> */
    private array $sourceBindings = [];

    /** @param array<array-key, mixed> $columns */
    protected function columns(QueryParameters $params, Quoter $q, array $columns, int $maxLength = 180): string
    {
        $bindings = $this->sourceBindings;
        $this->sourceBindings = [];
        $sql = parent::columns($params, $q, $columns, $maxLength);
        if ($bindings !== []) {
            // DBAL has already flattened array parameters, including raw scalars.
            $params->push(new Parameter($bindings));
        }
        return $sql;
    }
}
