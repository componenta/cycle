<?php

declare(strict_types=1);

namespace Componenta\Cycle\Internal\Relation;

use Cycle\Database\Injection\Fragment;
use Cycle\Database\Injection\Parameter;
use PDO;

/** @internal A simple projection that can be joined to a relation of lookup keys. */
final readonly class RelationJoinPlan
{
    /**
     * @param list<string|Fragment> $columns
     * @param list<Parameter> $projectionBindings
     */
    private function __construct(
        public string $tableName,
        public array $columns,
        public string $keyColumn,
        public string $alias,
        public string $keyTable,
        public ?string $pivotForeignKey,
        public ?string $relatedKey,
        public array $projectionBindings,
    ) {
        $this->table = $tableName . ' AS r';
        $this->key = '"' . $alias . '"."' . $keyColumn . '"';
    }

    public string $table;
    public string $key;

    /**
     * Complex trusted projections use the portable compound-query path.
     * @param array<array-key, mixed> $columns
     */
    public static function forTable(
        string $table,
        array $columns,
        string $column,
        string $alias = 'r',
        ?string $keyTable = null,
        ?string $pivotForeignKey = null,
        ?string $relatedKey = null,
    ): ?self {
        if ($keyTable !== null && (!self::simpleIdentifier($keyTable) || !self::simpleIdentifier($pivotForeignKey ?? '') || !self::simpleIdentifier($relatedKey ?? ''))) {
            return null;
        }
        if (!self::simpleIdentifier($table) || !self::simpleIdentifier($column) || !array_is_list($columns)) {
            return null;
        }
        $qualified = [];
        $bindings = [];
        foreach ($columns as $field) {
            if ($field === '*') {
                $qualified[] = 'r.*';
            } elseif (is_string($field) && self::simpleIdentifier($field)) {
                $qualified[] = 'r.' . $field;
            } elseif (is_string($field) && preg_match(
                '/\A([A-Za-z_][A-Za-z0-9_]*)[ \t]+AS[ \t]+([A-Za-z_][A-Za-z0-9_]*)\z/i',
                $field,
                $aliasParts,
            ) === 1) {
                $qualified[] = 'r.' . $aliasParts[1] . ' AS ' . $aliasParts[2];
            } elseif ($keyTable === null && $field instanceof Fragment
                && ($binding = self::arithmeticBinding($field)) !== null
            ) {
                $qualified[] = $field;
                $bindings[] = $binding;
            } else {
                return null;
            }
        }
        return new self(
            $table, $qualified, $column, $alias, $keyTable ?? $table, $pivotForeignKey, $relatedKey, $bindings,
        );
    }

    /** @return list<Parameter>|null Null for custom or expanding fragments. */
    public static function fixedBindings(Fragment $field): ?array
    {
        if ($field::class !== Fragment::class) {
            return null;
        }
        $parameters = $field->getTokens()['parameters'];
        if (!is_array($parameters) || !array_is_list($parameters)) {
            return null;
        }
        foreach ($parameters as $parameter) {
            if (!$parameter instanceof Parameter || $parameter::class !== Parameter::class || $parameter->isArray()) {
                return null;
            }
        }
        return $parameters;
    }

    private static function arithmeticBinding(Fragment $field): ?Parameter
    {
        // A per-row expression can share its parameter across keys. Aggregates,
        // windows, subqueries and custom fragments need independent SELECTs.
        $bindings = self::fixedBindings($field);
        if ($bindings === null || count($bindings) !== 1
            || $bindings[0]->getType() !== PDO::PARAM_INT || !is_int($bindings[0]->getValue())
        ) {
            return null;
        }
        if (preg_match(
            '~\A([a-z_][a-z0-9_]*)[ \t]*[+*/%-][ \t]*\?[ \t]+AS[ \t]+[a-z_][a-z0-9_]*\z~i',
            (string) $field,
            $parts,
        ) !== 1) {
            return null;
        }
        // Keep the original fragment, including identifier and alias spelling.
        // Never introduce an ambiguous reference to a lookup source column.
        if (in_array(strtolower($parts[1]), [
            'column1', 'column2', 'rowid', '_rowid_', 'oid',
            'value', 'ordinal', 'componenta_value', 'componenta_ordinal',
        ], true)) {
            return null;
        }
        return $bindings[0];
    }

    public static function simpleIdentifier(string $name): bool
    {
        return preg_match('/\A[A-Za-z_][A-Za-z0-9_]*\z/', $name) === 1;
    }
}
