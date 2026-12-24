<?php

declare(strict_types=1);

namespace Componenta\Cycle\Internal\Orm;

use Componenta\Cycle\Internal\InValues;
use Componenta\Identity\Uuid;
use Componenta\Identity\UuidInterface;
use Cycle\Database\Injection\FragmentInterface;
use Cycle\Database\Injection\Parameter;
use Cycle\Database\StatementInterface;

/** @internal Cycle constructs relation predicates after the mapper's write typecasts. */
trait UuidSelect
{
    private UuidColumns $uuidTables;
    private bool $binaryLob;

    public function configureUuids(UuidColumns $tables, bool $binaryLob): void
    {
        $this->uuidTables = $tables;
        $this->binaryLob = $binaryLob;
    }

    /** @return array<string, true> */
    private function uuidColumns(): array
    {
        $tokens = parent::getTokens();
        $tables = [];
        foreach ($this->getTables() as $table) {
            $tables[] = [$table, []];
        }
        /** @var array<array{outer: mixed, on: array<array{string, mixed}>}> $joins */
        $joins = $tokens['join'];
        foreach ($joins as $join) {
            $tables[] = [$join['outer'], $join['on']];
        }

        $columns = [];
        $parents = [];
        foreach ($tables as [$table, $on]) {
            if (!is_string($table)) {
                continue;
            }
            $parts = explode(' AS ', $table, 2);
            $alias = $parts[1] ?? $parts[0];
            $role = $this->uuidTables->role($parts[0], $alias, $parents, $on);
            if ($role !== null) {
                $parents[$alias] = $role;
            }
            foreach ($this->uuidTables->fields($parts[0], $role) as $column => $_) {
                $columns[$alias . '.' . $column] = true;
            }
        }

        return $columns;
    }

    /** @return array<array-key, mixed> */
    public function getTokens(): array
    {
        $tokens = parent::getTokens();
        $columns = $this->uuidColumns();
        foreach (['where', 'having'] as $clause) {
            /** @var list<array{string, mixed}> $conditions */
            $conditions = $tokens[$clause];
            $tokens[$clause] = $this->binaryConditions($conditions, $columns);
        }
        /** @var list<array{on: list<array{string, mixed}>}> $joins */
        $joins = $tokens['join'];
        foreach ($joins as $i => $join) {
            $joins[$i]['on'] = $this->binaryConditions($join['on'], $columns);
        }
        $tokens['join'] = $joins;
        return $tokens;
    }

    /**
     * @param list<array{string, mixed}> $conditions
     * @param array<string, true> $columns
     * @return list<array{string, mixed}>
     */
    private function binaryConditions(array $conditions, array $columns): array
    {
        foreach ($conditions as $i => $token) {
            $condition = $token[1];
            if (!is_array($condition) || !is_string($condition[0] ?? null) || !isset($columns[$condition[0]])) {
                continue;
            }
            // BETWEEN and NOT BETWEEN carry two independent operands.
            foreach ([2, 3] as $position) {
                if (($condition[$position] ?? null) instanceof Parameter) {
                    $condition[$position] = $this->binaryParameter($condition[$position]);
                }
            }
            $conditions[$i][1] = $condition;
        }
        return $conditions;
    }

    private function binaryParameter(mixed $value): Parameter
    {
        $parameter = $value instanceof Parameter ? $value : new Parameter($value);
        $raw = $parameter->getValue();
        if (is_array($raw)) {
            foreach ($raw as $index => $item) {
                if (!$item instanceof FragmentInterface) {
                    $raw[$index] = $this->binaryParameter($item);
                }
            }
            return InValues::parameter($raw);
        }
        if (is_string($raw) && strlen($raw) === 36) {
            $raw = Uuid::fromString($raw);
        }
        if ($raw instanceof UuidInterface) {
            $encoded = BinaryUuid::value($raw, $this->binaryLob);
            return $encoded instanceof Parameter ? $encoded : new Parameter($encoded);
        }
        if ($this->binaryLob && is_string($raw) && strlen($raw) === 16 && $parameter->getType() !== \PDO::PARAM_LOB) {
            return new Parameter($raw, \PDO::PARAM_LOB);
        }
        return $parameter;
    }

    /** @return list<int> */
    public function uuidPositions(): array
    {
        $fields = $this->uuidColumns();
        $positions = [];
        foreach ($this->getColumns() as $position => $column) {
            if (is_string($column) && isset($fields[explode(' AS ', $column, 2)[0]])) {
                $positions[] = $position;
            }
        }

        return $positions;
    }

    /** @return StatementInterface<array<string, mixed>> */
    public function run(): StatementInterface
    {
        $positions = $this->uuidPositions();
        $statement = parent::run();
        return $positions === [] ? $statement : new UuidStatement($statement, $positions);
    }
}
