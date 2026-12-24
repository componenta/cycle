<?php

declare(strict_types=1);

namespace Componenta\Cycle\Internal\Relation;

use Componenta\Cycle\Internal\Database\SelectCompiler;
use Closure;
use Componenta\Cycle\Internal\Relation\Dialect\MySQL;
use Cycle\Database\Driver\CompilerInterface;
use Cycle\Database\Driver\DriverInterface;
use Cycle\Database\Injection\Fragment;
use Cycle\Database\Injection\Parameter;
use Cycle\Database\Query\SelectQuery;

/** @internal Independent scalar predicates combined within the driver's parameter budget. */
final readonly class CompoundRelationLookup
{
    private CompilerInterface $compiler;
    private string $prefix;
    private bool $mysql;
    private int $maxParameters;

    /** @var array<array-key, mixed> */
    private array $projection;

    /** @param SelectQuery<array<string, mixed>> $base */
    public function __construct(
        private SelectQuery $base,
        private string $column,
        DriverInterface $driver,
    ) {
        $this->compiler = SelectCompiler::forDriver($driver);
        $this->prefix = $base->getPrefix() ?? '';
        $this->mysql = $driver->getType() === 'MySQL';
        $this->projection = $this->mysql ? MySQL::groupProjection($base, $driver) : $base->getColumns();
        $this->maxParameters = self::parameterLimit($driver);
    }

    public static function parameterLimit(DriverInterface $driver): int
    {
        // Support SQLite's older variable limit and leave room below SQL Server's 2100.
        return match ($driver->getType()) {
            'SQLite' => 999,
            'SQLServer' => 2000,
            default => 65535,
        };
    }

    /**
     * @param iterable<RelationKeys> $batches
     * @return iterable<CompiledRelationQuery>
     */
    public function queries(iterable $batches): iterable
    {
        foreach ($batches as $batch) {
            $arms = [];
            $bindings = [];
            $individual = [];
            $keys = $batch->bindings();
            $first = array_key_first($batch->values);
            $compile = count($keys) > 1 ? $this->template($keys[0]) : null;
            $compile ??= $this->compile(...);
            foreach ($keys as $index => $parameter) {
                $arm = $compile($first + $index, $parameter);
                // Each SELECT can bind its own projection as well as a lookup key.
                if ($arms !== [] && count($bindings) + count($arm->bindings) > $this->maxParameters) {
                    yield new CompiledRelationQuery(implode("\nUNION ALL\n", $arms), $bindings, individual: $individual);
                    $arms = [];
                    $bindings = [];
                    $individual = [];
                }
                $arms[] = $arm->sql;
                array_push($bindings, ...$arm->bindings);
                if ($this->mysql) {
                    // MySQL error 1137 requires retrying the original SELECTs individually.
                    $individual[] = $arm;
                }
            }
            yield new CompiledRelationQuery(implode("\nUNION ALL\n", $arms), $bindings, individual: $individual);
        }
    }

    private function compile(int $ordinal, Parameter $parameter): CompiledRelationQuery
    {
        $arm = (clone $this->base)
            ->columns([new Fragment((string) $ordinal), ...$this->projection])
            ->where($this->column, '=', $parameter);

        return CompiledRelationQuery::compile($arm, $this->compiler, $this->prefix);
    }

    /**
     * Reuse the compiled SELECT only for known compilers and fixed projections.
     * Custom fragments and expanding parameters can change shape between arms.
     *
     * @return (Closure(int, Parameter): CompiledRelationQuery)|null
     */
    private function template(Parameter $first): ?Closure
    {
        if (!SelectCompiler::known($this->compiler)) {
            return null;
        }
        $projectionBindings = [];
        foreach ($this->projection as $field) {
            if (is_string($field)) {
                continue;
            }
            if (!$field instanceof Fragment || ($parameters = RelationJoinPlan::fixedBindings($field)) === null) {
                return null;
            }
            array_push($projectionBindings, ...$parameters);
        }

        $arm = $this->compile(0, $first);
        if ($arm->bindings !== [...$projectionBindings, $first]
            || preg_match('/\A(SELECT\s+)0(?=\s*,)/i', $arm->sql, $match) !== 1) {
            return null;
        }

        // Substitute only the generated ordinal. Every user value stays bound.
        $start = $match[1];
        $end = substr($arm->sql, strlen($match[0]));
        return static fn (int $ordinal, Parameter $parameter): CompiledRelationQuery => new CompiledRelationQuery(
            $start . $ordinal . $end,
            [...$projectionBindings, $parameter],
        );
    }
}
