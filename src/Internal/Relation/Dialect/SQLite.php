<?php

declare(strict_types=1);

namespace Componenta\Cycle\Internal\Relation\Dialect;

use Closure;
use Componenta\Cycle\Internal\Relation\RelationKeys;
use Cycle\Database\Injection\Fragment;
use Cycle\Database\Injection\Parameter;
use Cycle\Database\Query\SelectQuery;
use PDO;

/** @internal */
final readonly class SQLite extends Dialect
{
    private const int BULK_THRESHOLD = 64;
    private const int MAX_BINARY_BYTES = 64;
    private const int MAX_TEXT_BYTES = 128;

    public function prepare(array $ids, bool $binary): Closure
    {
        if (count($ids) >= self::BULK_THRESHOLD) {
            if ($binary) {
                $width = self::binaryWidth($ids);
                if ($width !== null) {
                    return fn (RelationKeys $batch): SelectQuery => $this->query(self::binaryKeys($batch, $width));
                }
            } elseif (self::canEncode($ids) && $this->hasJsonEach()) {
                return fn (RelationKeys $batch): SelectQuery => $this->query(self::jsonKeys($batch));
            }
        }

        return fn (RelationKeys $batch): SelectQuery => $this->query(self::scalarKeys($batch));
    }

    /** @param non-empty-list<scalar> $ids */
    private static function binaryWidth(array $ids): ?int
    {
        $width = is_string($ids[0]) ? strlen($ids[0]) : 0;
        if ($width === 0 || $width > self::MAX_BINARY_BYTES) {
            return null;
        }
        foreach ($ids as $id) {
            if (!is_string($id) || strlen($id) !== $width) {
                return null;
            }
        }
        return $width;
    }

    /** @param non-empty-list<scalar> $ids */
    private static function canEncode(array $ids): bool
    {
        // Keep arbitrary bytes, floats and booleans on their native PDO bindings.
        foreach ($ids as $id) {
            if (is_int($id)) {
                continue;
            }
            if (!is_string($id) || strlen($id) > self::MAX_TEXT_BYTES
                || str_contains($id, "\0") || preg_match('//u', $id) !== 1
            ) {
                return false;
            }
        }
        return true;
    }

    private function hasJsonEach(): bool
    {
        // Check the actual connection. The module can be omitted from SQLite
        // or shadowed by a table of the same name, including a temporary one.
        $statement = $this->driver->query("PRAGMA table_xinfo('json_each')");
        try {
            while (($row = $statement->fetch()) !== false) {
                if (is_array($row) && ($row['name'] ?? null) === 'json'
                    && in_array($row['hidden'] ?? null, [1, '1'], true)
                ) {
                    return true;
                }
            }
            return false;
        } finally {
            $statement->close();
        }
    }

    private static function jsonKeys(RelationKeys $batch): Fragment
    {
        // Both bulk sources expose the same pair as VALUES. Bind the offset
        // separately so full batches can reuse the same prepared statement.
        return new Fragment(
            '(SELECT value AS column1, key + ? AS column2 FROM json_each(?) LIMIT -1) AS "_componenta_keys"',
            array_key_first($batch->values),
            json_encode($batch->jsonValues(), JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
        );
    }

    private static function binaryKeys(RelationKeys $batch, int $width): Fragment
    {
        // substr counts bytes on a BLOB, including NULs. LIMIT -1 keeps the
        // extraction outside the inner loop even when the target has no index.
        $positions = implode('), (', range(0, count($batch->values) - 1));
        return new Fragment(
            '(SELECT substr(?, 1 + column1 * ' . $width . ', ' . $width . ') AS column1, column1 + ? AS column2'
                . ' FROM (VALUES (' . $positions . ')) LIMIT -1) AS "_componenta_keys"',
            new Parameter(implode('', $batch->values), PDO::PARAM_LOB),
            array_key_first($batch->values),
        );
    }

    private static function scalarKeys(RelationKeys $batch): Fragment
    {
        $ordinals = implode('), (?, ', array_keys($batch->values));
        return new Fragment('(VALUES (?, ' . $ordinals . ')) AS "_componenta_keys"', $batch->parameter());
    }

    /** @return SelectQuery<array<string, mixed>> */
    private function query(Fragment $keys): SelectQuery
    {
        // SQLite may otherwise scan an entire BLOB-key table before probing
        // the requested keys. CROSS JOIN keeps them on the outside of
        // the loop and the lookup column's index remains usable.
        $query = $this->db->select([new Fragment('"_componenta_keys"."column2"'), ...$this->plan->columns])
            ->from($keys);
        if ($this->plan->alias === 'p') {
            $query->join('CROSS', $this->plan->keyTable, 'p')
                ->innerJoin($this->plan->tableName, 'r')
                ->on('p.' . $this->plan->pivotForeignKey, 'r.' . $this->plan->relatedKey);
        } else {
            $query->join('CROSS', $this->plan->tableName, 'r');
        }

        return $query->where(new Fragment($this->plan->key . ' = "_componenta_keys"."column1"'));
    }
}
