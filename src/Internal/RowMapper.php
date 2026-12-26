<?php

declare(strict_types=1);

namespace Componenta\Cycle\Internal;

use Closure;
use Componenta\Caster\CasterProviderInterface;
use InvalidArgumentException;
use RuntimeException;
use TypeError;

/**
 * Maps rows with the default field policy and resolves registered casters.
 *
 * Dispatch of overridable protected hooks stays in DataFetcher.
 *
 * @internal
 */
final class RowMapper
{
    private const int MAX_CACHED_NAMES = 128;
    private const int MAX_CACHED_NAME_BYTES = 128;

    /** @var array<string, string> Pure default conversions, bounded for persistent workers. */
    private array $names = [];

    public function __construct(private readonly ?CasterProviderInterface $casterProvider) {}

    /** @param array<array-key, mixed> $mappers */
    public static function validateMappers(array $mappers): void
    {
        foreach ($mappers as $field => $mapper) {
            if (!is_string($field) || $field === '' || !$mapper instanceof Closure) {
                throw new InvalidArgumentException('Value mappers must map input column names to closures.');
            }
        }
    }

    /**
     * Only visit configured columns. Preserve absent fields, SQL NULL and
     * the unmodified input seen by every value mapper.
     *
     * @param array<string, mixed> $row
     * @param array<string, string> $casters
     * @param array<string, Closure> $mappers
     * @return array<string, mixed>
     */
    public function values(array $row, ?object $query, array $casters, array $mappers): array
    {
        $referenced = [];
        foreach ($row as $key => $value) {
            if (\ReflectionReference::fromArrayElement($row, $key) !== null) {
                $referenced[$key] = $value;
            }
        }
        if ($referenced !== []) {
            $row = array_replace($row, $referenced);
        }
        $values = $row;
        foreach ($casters as $key => $name) {
            if (array_key_exists($key, $row)) {
                $values[$key] = $this->cast($key, $name, $row[$key]);
            }
        }
        foreach ($mappers as $key => $mapper) {
            if (array_key_exists($key, $row)) {
                // A by-reference callback can mutate only its copy of the input.
                $input = $row;
                $values[$key] = $mapper($values[$key], $input, $query);
            }
        }

        return $values;
    }

    /**
     * Project in input order so the final occurrence of a name wins.
     *
     * @param array<array-key, mixed> $data
     * @param array<string, string> $fieldMapping
     * @param (Closure(string): string)|null $namer
     * @return array<string, mixed>
     */
    public function transform(array $data, array $fieldMapping, bool $autoMap, ?Closure $namer): array
    {
        // Never reuse a default name for a custom or disabled naming policy.
        $names = $autoMap && $namer === null ? $this->names : [];
        $transformed = [];
        foreach ($data as $key => $value) {
            if (!is_string($key)) {
                throw new TypeError('Database field names must be strings.');
            }
            $mappedKey = $fieldMapping[$key] ?? $names[$key] ?? ($namer !== null
                ? $namer($key)
                : ($autoMap ? $this->rememberName($key) : $key));
            $transformed[$mappedKey] = $value;
        }
        return $transformed;
    }

    private function rememberName(string $key): string
    {
        $name = self::snakeToCamel($key);
        if (count($this->names) < self::MAX_CACHED_NAMES && strlen($key) <= self::MAX_CACHED_NAME_BYTES) {
            $this->names[$key] = $name;
        }

        return $name;
    }

    public static function snakeToCamel(string $string): string
    {
        return lcfirst(str_replace('_', '', ucwords($string, '_')));
    }

    private function cast(string $field, string $casterName, mixed $value): mixed
    {
        if ($this->casterProvider === null) {
            throw new RuntimeException(sprintf(
                'Caster "%s" is registered for field "%s", but CasterProvider is not provided',
                $casterName,
                $field,
            ));
        }

        $caster = $this->casterProvider->provide($casterName);
        if ($caster === null) {
            throw new RuntimeException(sprintf(
                'Caster "%s" for field "%s" cannot be resolved from CasterProvider',
                $casterName,
                $field,
            ));
        }

        return $caster->cast($value);
    }
}
