<?php

declare(strict_types=1);

namespace Componenta\Cycle\Internal\Orm;

use Componenta\Identity\Uuid;
use Cycle\Database\StatementInterface;

/**
 * Cycle indexes numeric result rows before the mapper can cast them.
 * Both the parser and the identity map need the same scalar UUID key.
 * @implements \IteratorAggregate<mixed, mixed>
 * @internal
 */
final readonly class UuidStatement implements StatementInterface, \IteratorAggregate
{
    /**
     * @param StatementInterface<array<string, mixed>> $statement
     * @param list<int> $positions
     */
    public function __construct(private StatementInterface $statement, private array $positions) {}

    /** @return array<array-key, mixed> */
    public function fetchAll(int $mode = self::FETCH_ASSOC): array
    {
        $rows = $this->statement->fetchAll($mode);
        if ($mode === self::FETCH_NUM) {
            foreach ($rows as &$row) {
                if (is_array($row)) {
                    self::normalize($row, $this->positions);
                }
            }
        }
        return $rows;
    }

    public function fetch(int $mode = self::FETCH_ASSOC): mixed
    {
        $row = $this->statement->fetch($mode);
        if ($mode === self::FETCH_NUM && is_array($row)) {
            self::normalize($row, $this->positions);
        }
        return $row;
    }

    /**
     * @param array<array-key, mixed> $row
     * @param list<int> $positions
     */
    public static function normalize(array &$row, array $positions): void
    {
        foreach ($positions as $position) {
            $value = $row[$position] ?? null;
            if (is_resource($value)) {
                $value = stream_get_contents($value, 17);
                if (!is_string($value) || strlen($value) !== 16) {
                    throw new \InvalidArgumentException('Expected a 16-byte binary UUID.');
                }
            }
            if (is_string($value) && strlen($value) === 16) {
                $row[$position] = Uuid::fromBytes($value)->toString();
            }
        }
    }

    public function getIterator(): \Traversable { return $this->statement; }
    public function getQueryString(): string { return $this->statement->getQueryString(); }
    public function rowCount(): int { return $this->statement->rowCount(); }
    public function columnCount(): int { return $this->statement->columnCount(); }
    public function close(): void { $this->statement->close(); }
    public function fetchColumn(?int $columnNumber = null): mixed
    {
        return $this->statement->fetchColumn($columnNumber);
    }
}
