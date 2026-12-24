<?php

declare(strict_types=1);

namespace Componenta\Cycle\Internal\Relation;

use ArrayAccess;
use Closure;
use Componenta\Cycle\Internal\ResultReader;
use Cycle\Database\DatabaseInterface;
use Cycle\Database\Driver\DriverInterface;
use Cycle\Database\Exception\StatementException;
use Cycle\Database\Query\SelectQuery;
use InvalidArgumentException;
use PDO;
use stdClass;

/**
 * Loads related rows in bounded queries and attaches them to projections.
 *
 * @internal
 */
final readonly class RelationLoader
{
    private RelationQueryPlanner $planner;

    public function __construct(private DatabaseInterface $db)
    {
        $this->planner = new RelationQueryPlanner($db);
    }

    /**
     * @param list<array<string, mixed>|object> $results
     * @param list<array<string, mixed>> $rows
     * @param array<array-key, mixed> $columns
     * @param (Closure(array<string, mixed>): mixed)|null $transform
     */
    public function belongsTo(
        array &$results,
        array $rows,
        string $foreignKey,
        string $table,
        array $columns,
        string $key,
        string $tableKey = 'id',
        ?Closure $transform = null,
        bool $binaryKey = false,
    ): void {
        if ($results === []) {
            return;
        }

        $lookup = RelationIndex::fromRows($rows, $foreignKey, $binaryKey, trackShared: $transform !== null);
        $columns = self::includeKey($columns, $tableKey);
        $groups = $this->match(
            $this->db->select($columns)->from($table),
            $tableKey,
            $lookup,
            RelationJoinPlan::forTable($table, $columns, $tableKey),
        );

        foreach ($results as $index => &$result) {
            $ordinal = $lookup->ordinals[$index] ?? null;
            $matches = $ordinal === null ? [] : ($groups[$ordinal] ?? []);
            // A belongs-to key identifies at most one row; preserve the
            // historical last-row behavior if the target is not unique.
            $related = $matches === [] ? null : $matches[array_key_last($matches)];
            if ($related !== null && $transform !== null) {
                if (isset($lookup->shared[$ordinal])) {
                    $related = self::copyStreams($related);
                }
                $related = $transform($related);
            }
            if (is_array($result)) {
                $result[$key] = $related;
            } else {
                self::attachToObject($result, $key, $related);
            }
        }
    }

    /**
     * @param list<array<string, mixed>|object> $results
     * @param list<array<string, mixed>> $rows
     * @param array<array-key, mixed> $columns
     * @param (Closure(array<string, mixed>): mixed)|null $transform
     */
    public function hasMany(
        array &$results,
        array $rows,
        string $resultKey,
        string $table,
        string $foreignKey,
        string $localKey = 'id',
        array $columns = ['*'],
        ?Closure $transform = null,
        bool $binaryKey = false,
    ): void {
        if ($results === []) {
            return;
        }

        $lookup = RelationIndex::fromRows($rows, $localKey, $binaryKey);
        $columns = self::includeKey($columns, $foreignKey);
        $groups = $this->match(
            $this->db->select($columns)->from($table),
            $foreignKey,
            $lookup,
            RelationJoinPlan::forTable($table, $columns, $foreignKey),
            $transform,
        );
        self::attachMany($results, $resultKey, $lookup->ordinals, $groups);
    }

    /**
     * @param list<array<string, mixed>|object> $results
     * @param list<array<string, mixed>> $rows
     * @param array<array-key, mixed> $columns
     * @param (Closure(array<string, mixed>): mixed)|null $transform
     */
    public function belongsToMany(
        array &$results,
        array $rows,
        string $resultKey,
        string $relatedTable,
        string $pivotTable,
        string $pivotLocalKey,
        string $pivotForeignKey,
        string $localKey = 'id',
        string $relatedKey = 'id',
        array $columns = ['*'],
        ?Closure $transform = null,
        bool $binaryKey = false,
    ): void {
        if ($results === []) {
            return;
        }

        $lookup = RelationIndex::fromRows($rows, $localKey, $binaryKey);
        $projection = [];
        foreach ($columns as $key => $field) {
            if (!is_string($field)) {
                throw new InvalidArgumentException('Many-to-many columns must be names.');
            }
            $projection[$key] = 'r.' . $field;
        }
        $base = $this->db->select($projection)
            ->from("$relatedTable AS r")
            ->innerJoin($pivotTable, 'p')
            ->on("p.$pivotForeignKey", "r.$relatedKey");

        $plan = RelationJoinPlan::forTable(
            $relatedTable, $columns, $pivotLocalKey, 'p', $pivotTable, $pivotForeignKey, $relatedKey,
        );
        $groups = $this->match($base, "p.$pivotLocalKey", $lookup, $plan, $transform);
        self::attachMany($results, $resultKey, $lookup->ordinals, $groups);
    }

    /**
     * Group rows by the requested key ordinal. PDO consumes the first
     * projected column, so it cannot collide with a related field name.
     *
     * @param SelectQuery<array<string, mixed>> $base
     * @param (Closure(array<string, mixed>): mixed)|null $transform
     * @return ($transform is null ? array<array-key, list<array<string, mixed>>> : array<array-key, list<mixed>>)
     */
    private function match(
        SelectQuery $base,
        string $column,
        RelationIndex $lookup,
        ?RelationJoinPlan $plan,
        ?Closure $transform = null,
    ): array {
        if ($lookup->ids === []) {
            return [];
        }
        $driver = $base->getDriver() ?? throw new \LogicException('A relation query must have a database driver.');
        $groups = [];
        $individual = false;
        $inKeyOrder = $transform !== null && ($plan->projectionBindings ?? []) !== [];
        foreach ($this->planner->queries($base, $column, $lookup->ids, $lookup->binary, $plan) as $batch) {
            self::readGroups($driver, $batch, $groups, $transform, $individual, $inKeyOrder);
        }
        return $groups;
    }

    /**
     * Keep raw rows scoped to one batch. In particular, a transformed
     * batch must not remain alive while the next statement is being read.
     *
     * @param array<array-key, list<mixed>> $groups
     * @param (Closure(array<string, mixed>): mixed)|null $transform
     */
    private static function readGroups(
        DriverInterface $driver,
        CompiledRelationQuery $batch,
        array &$groups,
        ?Closure $transform,
        bool &$individual,
        bool $inKeyOrder,
    ): void {
        $matches = self::readBatch($driver, $batch, $individual);
        $ordinals = $batch->ordinals;
        if ($ordinals !== null) {
            $indexed = [];
            foreach ($matches as $key => $rows) {
                $ordinal = $ordinals[$key] ?? throw new \UnexpectedValueException('An exact relation lookup returned an unrequested key.');
                $indexed[$ordinal] = $rows;
            }
            $matches = $indexed;
        }
        if ($transform === null) {
            // Each batch owns a disjoint range of absolute lookup ordinals.
            $groups += $matches;
            return;
        }
        if ($inKeyOrder) {
            // A joined projection must visit keys in the same order as the
            // independent SELECT arms, regardless of the database scan order.
            ksort($matches, SORT_NUMERIC);
        }
        foreach ($matches as $ordinal => $rows) {
            $groups[$ordinal] = array_map($transform, $rows);
        }
    }

    /**
     * MySQL rejects compound SELECTs that reopen a temporary table. Retry
     * only its documented server error 1137 and only if this batch contains
     * multiple independent SELECT arms. Keep this decision execution-local.
     * No application callback runs until all rows in the batch are read.
     *
     * @return array<array-key, list<array<string, mixed>>>
     */
    private static function readBatch(DriverInterface $driver, CompiledRelationQuery $batch, bool &$individual): array
    {
        $arms = $batch->individual;
        if (!$individual || count($arms) < 2) {
            try {
                return self::fetchGroups($driver, $batch);
            } catch (StatementException $exception) {
                $cause = $exception->getPrevious();
                if (count($arms) < 2 || $driver->getType() !== 'MySQL'
                    || !$cause instanceof \PDOException
                    || !in_array($cause->errorInfo[1] ?? null, [1137, '1137'], true)) {
                    throw $exception;
                }
                $individual = true;
            }
        }

        $matches = [];
        foreach ($arms as $arm) {
            foreach (self::fetchGroups($driver, $arm) as $ordinal => $rows) {
                $matches[$ordinal] = $rows;
            }
        }

        return $matches;
    }

    /**
     * Close every cursor before invoking application transforms.
     * @return array<array-key, list<array<string, mixed>>>
     */
    private static function fetchGroups(DriverInterface $driver, CompiledRelationQuery $batch): array
    {
        if ($batch->sql === '') {
            throw new \LogicException('Empty relation query.');
        }
        $statement = $driver->query($batch->sql, $batch->bindings);
        try {
            $groups = $statement->fetchAll(PDO::FETCH_GROUP | PDO::FETCH_ASSOC);
            self::checkGroups($groups);

            return $groups;
        } finally {
            $statement->close();
        }
    }

    /**
     * @param array<array-key, mixed> $groups
     * @phpstan-assert array<array-key, list<array<string, mixed>>> $groups
     */
    private static function checkGroups(array $groups): void
    {
        foreach ($groups as $rows) {
            if (!is_array($rows) || !array_is_list($rows)) {
                throw new \UnexpectedValueException('Expected grouped relation rows.');
            }
            foreach ($rows as $row) {
                ResultReader::checkRow($row);
            }
        }
    }

    /**
     * @param array<array-key, mixed> $columns
     * @return array<array-key, mixed>
     */
    private static function includeKey(array $columns, string $key): array
    {
        if ($columns !== ['*'] && !in_array($key, $columns, true)) {
            $columns[] = $key;
        }
        return $columns;
    }

    /**
     * @param list<array<string, mixed>|object> $results
     * @param array<int, int> $ordinals
     * @param array<array-key, list<mixed>> $groups
     */
    private static function attachMany(
        array &$results,
        string $key,
        array $ordinals,
        array $groups,
    ): void {
        foreach ($results as $index => &$result) {
            $ordinal = $ordinals[$index] ?? null;
            $related = $ordinal === null ? [] : ($groups[$ordinal] ?? []);
            if (is_array($result)) {
                $result[$key] = $related;
            } else {
                self::attachToObject($result, $key, $related);
            }
        }
    }

    private static function attachToObject(object $result, string $key, mixed $value): void
    {
        if ($result instanceof ArrayAccess) {
            $result[$key] = $value;
            return;
        }
        if (!$result instanceof stdClass && !property_exists($result, $key)) {
            throw new InvalidArgumentException(sprintf('Declare a writable relation property %s::$%s.', $result::class, $key));
        }
        $result->{$key} = $value;
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private static function copyStreams(array $row): array
    {
        foreach ($row as $column => $value) {
            if (!is_resource($value) || get_resource_type($value) !== 'stream') {
                continue;
            }
            $position = ftell($value);
            if ($position === false || !stream_get_meta_data($value)['seekable']) {
                throw new InvalidArgumentException('A shared relation stream must be seekable.');
            }

            // Large values spill to disk instead of duplicating PHP strings.
            $copy = fopen('php://temp', 'w+b');
            if ($copy === false) {
                throw new \RuntimeException('Unable to create a temporary relation stream.');
            }

            try {
                try {
                    if (fseek($value, 0) !== 0 || stream_copy_to_stream($value, $copy) === false
                        || fseek($copy, $position) !== 0
                    ) {
                        throw new \RuntimeException('Unable to copy a shared relation stream.');
                    }
                } finally {
                    if (fseek($value, $position) !== 0) {
                        throw new \RuntimeException('Unable to restore a shared relation stream position.');
                    }
                }
            } catch (\Throwable $error) {
                fclose($copy);
                throw $error;
            }

            $row[$column] = $copy;
        }

        return $row;
    }
}
