<?php

declare(strict_types=1);

namespace Componenta\Cycle\Internal\Relation;

use Cycle\Database\Injection\Parameter;
use PDO;

/** @internal Keys in a single batch, indexed by the original lookup ordinal. */
final readonly class RelationKeys
{
    private const int BATCH_SIZE = 500;

    /** @param non-empty-array<int, scalar> $values */
    private function __construct(public array $values, private bool $binary) {}

    /**
     * Slice on demand. JSON and PostgreSQL array lookups consume values
     * directly without allocating a Parameter for every key.
     * @param list<scalar> $ids
     * @param positive-int|null $limit Subdivide each original batch at the compound statement's parameter limit.
     * @return iterable<self>
     */
    public static function batches(array $ids, bool $binary, ?int $limit = null): iterable
    {
        $offset = 0;
        while (true) {
            $size = $limit === null ? self::BATCH_SIZE : min($limit, self::BATCH_SIZE - $offset % self::BATCH_SIZE);
            $values = array_slice($ids, $offset, $size, true);
            if ($values === []) {
                return;
            }
            yield new self($values, $binary);
            $offset += $size;
        }
    }

    /** @return non-empty-list<Parameter> Positional parameters in lookup order. */
    public function bindings(): array
    {
        $type = $this->binary ? PDO::PARAM_LOB : Parameter::DETECT_TYPE;
        $bindings = [];
        foreach ($this->values as $id) {
            $bindings[] = new Parameter($id, $type);
        }
        return $bindings;
    }

    /** DBAL flattens the list in order, preserving each key's own binding type. */
    public function parameter(): Parameter
    {
        return new Parameter($this->bindings());
    }

    /** @return list<int|string> */
    public function jsonValues(): array
    {
        $values = [];
        foreach ($this->values as $value) {
            if (is_string($value)) {
                $values[] = $this->binary ? bin2hex($value) : $value;
            } elseif (!$this->binary && is_int($value)) {
                $values[] = $value;
            } else {
                throw new \LogicException('Invalid key for a JSON lookup.');
            }
        }

        return $values;
    }
}
