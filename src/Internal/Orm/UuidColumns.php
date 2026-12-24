<?php

declare(strict_types=1);

namespace Componenta\Cycle\Internal\Orm;

use Componenta\Cycle\Typecast\UuidTypecast;
use Cycle\Database\Injection\Expression;
use Cycle\ORM\FactoryInterface;
use Cycle\ORM\Parser\TypecastInterface;
use Cycle\ORM\Relation;
use Cycle\ORM\SchemaInterface;

/** @internal Root queries and relation loaders can be built in either order. */
final class UuidColumns
{
    /** @var array<string, array<string, array<string, true>>> */
    private array $tables = [];

    /** @var array<string, array<string, true>> */
    private array $roles = [];
    /** @var array<string, array<string, string>> Parent role to relation name to target role. */
    private array $relations = [];
    /** @var array<string, array<string, array<string, true>>> Possible targets for each parent column. */
    private array $targets = [];
    /** @var array<string, TypecastInterface> */
    private array $prepared = [];
    /** @var array<string, list<UuidTypecast>> */
    private array $collecting = [];

    public function register(
        FactoryInterface $factory,
        SchemaInterface $schema,
        UuidDatabase $database,
        string $table,
        string $role,
    ): void {
        if (isset($this->tables[$table][$role])) {
            return;
        }
        $rules = $schema->define($role, SchemaInterface::TYPECAST);
        $fields = $schema->define($role, SchemaInterface::COLUMNS);
        $columns = [];
        if (is_array($rules) && is_array($fields) && in_array('uuid', $rules, true)) {
            // The first SELECT can precede mapper creation. Let Cycle assign
            // rules once, then hand the same chain to its typecast provider.
            $this->collecting[$role] = [];
            try {
                $handler = $factory->typecast($schema, $database, $role);
                if ($handler !== null) {
                    $this->prepared[$role] = $handler;
                }
                // An instance supplied directly in a schema bypasses the DI factory.
                $types = $schema->define($role, SchemaInterface::TYPECAST_HANDLER);
                foreach (is_array($types) ? $types : [$types] as $type) {
                    if ($type instanceof UuidTypecast) {
                        $this->observe($role, $type);
                    }
                }
                foreach ($this->collecting[$role] as $binary) {
                    foreach ($binary->fields() as $field) {
                        $column = $fields[$field] ?? $field;
                        if (is_string($column)) {
                            $columns[$column] = true;
                        }
                    }
                }
            } finally {
                unset($this->collecting[$role]);
            }
        }
        $this->tables[$table][$role] = $columns;
        $this->roles[$role] = $columns;

        $relations = $schema->define($role, SchemaInterface::RELATIONS);
        foreach (is_array($relations) ? $relations : [] as $name => $relation) {
            if (!is_string($name) || !is_array($relation) || !is_string($relation[Relation::TARGET] ?? null)) {
                continue;
            }
            $target = $this->relations[$role][$name] = $relation[Relation::TARGET];
            $mapping = $relation[Relation::SCHEMA] ?? null;
            if (!is_array($mapping)) {
                continue;
            }
            foreach ((array) ($mapping[Relation::INNER_KEY] ?? []) as $field) {
                if (!is_string($field)) {
                    continue;
                }
                $column = is_array($fields) ? ($fields[$field] ?? $field) : $field;
                if (is_string($column)) {
                    $this->targets[$role][$column][$target] = true;
                }
            }
        }
    }

    public function observe(string $role, UuidTypecast $handler): void
    {
        if (isset($this->collecting[$role])) {
            $this->collecting[$role][] = $handler;
        }
    }

    public function takeTypecast(string $role): ?TypecastInterface
    {
        $handler = $this->prepared[$role] ?? null;
        unset($this->prepared[$role]);
        return $handler;
    }

    /**
     * Resolve aliases in this query only. A join is named after its parent's
     * actual alias, not necessarily its role. A custom alias can be resolved
     * by the parent column when exactly one related role uses this table.
     *
     * @param array<string, string> $parents
     * @param array<array{string, mixed}> $on
     */
    public function role(string $table, string $alias, array $parents, array $on): ?string
    {
        $roles = $this->tables[$table] ?? [];
        if ($on === [] && isset($this->roles[$alias])) {
            // Select::from() changes only the physical table.
            return $alias;
        }
        foreach ($parents ?: $this->relations as $parent => $role) {
            $relations = is_array($role) ? $role : ($this->relations[$role] ?? []);
            foreach ($relations as $name => $target) {
                $path = $parent . '_' . $name;
                if (($alias === $path || $alias === 'l_' . $path) && isset($roles[$target])) {
                    return $target;
                }
            }
        }
        foreach ($on as [, $condition]) {
            if (!is_array($condition) || ($condition[1] ?? null) !== '=' || !(($condition[2] ?? null) instanceof Expression)) {
                continue;
            }
            $reference = $condition[2]->getTokens()['expression'];
            if (!is_string($reference) || !str_contains($reference, '.')) {
                continue;
            }
            [$parent, $key] = explode('.', $reference, 2);
            if (isset($parents[$parent])) {
                $matches = array_intersect_key($roles, $this->targets[$parents[$parent]][$key] ?? []);
                if (count($matches) === 1) {
                    return array_key_first($matches);
                }
            }
        }
        return isset($roles[$alias]) ? $alias : null;
    }

    /** @return array<string, true> */
    public function fields(string $table, ?string $role): array
    {
        if ($role !== null) {
            return $this->roles[$role];
        }
        $roles = $this->tables[$table] ?? [];

        // A relation alias need not be a role name. Only use shared columns
        // when multiple representations of the same table are in use.
        $columns = reset($roles);
        if ($columns === false || count($roles) === 1) {
            return $columns ?: [];
        }
        return array_intersect_key($columns, ...array_values($roles));
    }
}
