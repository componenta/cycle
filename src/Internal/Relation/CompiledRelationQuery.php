<?php

declare(strict_types=1);

namespace Componenta\Cycle\Internal\Relation;

use Cycle\Database\Driver\CompilerInterface;
use Cycle\Database\Query\QueryParameters;
use Cycle\Database\Query\SelectQuery;

/** @internal A compiled batch, with optional exact-key mapping and MySQL retry statements. */
final readonly class CompiledRelationQuery
{
    /**
     * @param array<array-key, mixed> $bindings
     * @param array<array-key, int>|null $ordinals
     * @param list<self> $individual
     */
    public function __construct(
        public string $sql,
        public array $bindings,
        public ?array $ordinals = null,
        public array $individual = [],
    ) {}

    /**
     * @param SelectQuery<array<string, mixed>> $query
     * @param array<array-key, int>|null $ordinals
     */
    public static function compile(
        SelectQuery $query,
        CompilerInterface $compiler,
        string $prefix,
        ?array $ordinals = null,
    ): self {
        $parameters = new QueryParameters();
        $sql = $compiler->compile($parameters, $prefix, $query);

        return new self($sql, $parameters->getParameters(), $ordinals);
    }
}
