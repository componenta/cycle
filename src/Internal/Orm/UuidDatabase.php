<?php

declare(strict_types=1);

namespace Componenta\Cycle\Internal\Orm;

use Cycle\Database\DatabaseInterface;
use Cycle\Database\Driver\DriverInterface;
use Cycle\Database\Driver\MySQL\Query\MySQLSelectQuery;
use Cycle\Database\Driver\Postgres\Query\PostgresSelectQuery;
use Cycle\Database\Driver\SQLite\Query\SQLiteSelectQuery;
use Cycle\Database\Driver\SQLServer\Query\SQLServerSelectQuery;
use Cycle\Database\Query\DeleteQuery;
use Cycle\Database\Query\InsertQuery;
use Cycle\Database\Query\SelectQuery;
use Cycle\Database\Query\UpdateQuery;
use Cycle\Database\StatementInterface;
use Cycle\Database\TableInterface;

/** @internal ORM queries share the application's drivers, transactions and prefix. */
final readonly class UuidDatabase implements DatabaseInterface
{
    public function __construct(private DatabaseInterface $db, public UuidColumns $columns) {}

    /**
     * @param array<array-key, mixed>|string $columns
     * @return SelectQuery<array<string, mixed>>
     */
    public function select(mixed $columns = '*'): SelectQuery
    {
        $query = match ($this->getType()) {
            'SQLite' => new class extends SQLiteSelectQuery { use UuidSelect; },
            'MySQL' => new class extends MySQLSelectQuery { use UuidSelect; },
            'Postgres' => new class extends PostgresSelectQuery { use UuidSelect; },
            'SQLServer' => new class extends SQLServerSelectQuery { use UuidSelect; },
            default => null,
        };
        if ($query === null) {
            return $this->db->select(is_array($columns) ? $columns : (func_get_args() ?: ['*']));
        }
        $query->configureUuids($this->columns, BinaryUuid::usesLob($this->getType()));
        $select = $query->withDriver($this->getDriver(self::READ), $this->getPrefix());

        return $select->columns(is_array($columns) ? $columns : (func_get_args() ?: ['*']));
    }

    /** @param array<array-key, mixed> $arguments */
    public function __call(string $method, array $arguments): mixed
    {
        // DBAL exposes additional methods (including cursor) outside DatabaseInterface.
        $result = $this->db->{$method}(...$arguments);
        if ($method === 'withoutCache' && $result instanceof DatabaseInterface) {
            return new self($result, $this->columns);
        }
        $query = $arguments['query'] ?? $arguments[0] ?? null;
        $mode = $arguments['mode'] ?? $arguments[2] ?? StatementInterface::FETCH_ASSOC;
        if ($method === 'cursor' && $mode === StatementInterface::FETCH_NUM && is_iterable($result)
            && is_object($query) && method_exists($query, 'uuidPositions')
        ) {
            /** @var list<int> $positions */
            $positions = $query->uuidPositions();
            return $this->cursorRows($result, $positions);
        }
        return $result;
    }

    /**
     * @param iterable<mixed> $rows
     * @param list<int> $positions
     * @return \Generator<mixed, mixed>
     */
    private function cursorRows(iterable $rows, array $positions): \Generator
    {
        foreach ($rows as $key => $row) {
            if (is_array($row)) {
                UuidStatement::normalize($row, $positions);
            }
            yield $key => $row;
        }
    }

    public function getName(): string { return $this->db->getName(); }
    public function getType(): string { return $this->db->getType(); }
    public function getDriver(int $type = self::WRITE): DriverInterface { return $this->db->getDriver($type); }
    public function getPrefix(): string { return $this->db->getPrefix(); }
    public function hasTable(string $name): bool { return $this->db->hasTable($name); }
    public function getTables(): array { return $this->db->getTables(); }
    public function table(string $name): TableInterface { return $this->db->table($name); }
    public function begin(?string $isolationLevel = null): bool { return $this->db->begin($isolationLevel); }
    public function commit(): bool { return $this->db->commit(); }
    public function rollback(): bool { return $this->db->rollback(); }

    public function withPrefix(string $prefix, bool $add = true): DatabaseInterface
    {
        return new self($this->db->withPrefix($prefix, $add), $this->columns);
    }

    /** @param array<array-key, mixed> $parameters */
    public function execute(string $query, array $parameters = []): int
    {
        return $this->db->execute($query, $parameters);
    }

    /**
     * @param array<array-key, mixed> $parameters
     * @return StatementInterface<array<string, mixed>>
     */
    public function query(string $query, array $parameters = []): StatementInterface
    {
        return $this->db->query($query, $parameters);
    }

    public function insert(string $table = ''): InsertQuery
    {
        return $table === '' ? $this->db->insert() : $this->db->insert($table);
    }

    /**
     * @param array<array-key, mixed> $values
     * @param array<array-key, mixed> $where
     */
    public function update(string $table = '', array $values = [], array $where = []): UpdateQuery
    {
        return $this->db->update($table, $values, $where);
    }

    /** @param array<array-key, mixed> $where */
    public function delete(string $table = '', array $where = []): DeleteQuery
    {
        return $this->db->delete($table, $where);
    }

    public function transaction(callable $callback, ?string $isolationLevel = null): mixed
    {
        return $this->db->transaction(fn () => $callback($this), $isolationLevel);
    }
}
