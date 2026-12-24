<?php

declare(strict_types=1);

namespace Componenta\Cycle\Typecast;

use Carbon\CarbonImmutable;
use Componenta\Cycle\Internal\DatabaseTimestamp;
use Cycle\ORM\Parser\CastableInterface;
use Cycle\ORM\Parser\UncastableInterface;

/**
 * Typecast for Carbon datetime handling.
 */
final class CarbonTypecast implements CastableInterface, UncastableInterface
{
    /** @var list<string> */
    private array $rules = [];

    public function setRules(array $rules): array
    {
        foreach ($rules as $column => $rule) {
            if ($rule === 'carbon') {
                $this->rules[] = $column;
                unset($rules[$column]);
            }
        }

        return $rules;
    }

    /**
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    public function cast(array $data): array
    {
        foreach ($this->rules as $column) {
            if (isset($data[$column]) && !$data[$column] instanceof CarbonImmutable) {
                $value = $data[$column];
                if (!is_string($value) && !is_int($value) && !is_float($value) && !$value instanceof \DateTimeInterface) {
                    throw new \InvalidArgumentException('Unsupported Carbon timestamp.');
                }
                if (is_string($value) && (trim($value) === '' || date_parse($value)['warning_count'] > 0)) {
                    throw new \InvalidArgumentException('Invalid stored Carbon timestamp.');
                }
                $data[$column] = CarbonImmutable::parse($value, 'UTC')->utc();
            }
        }

        return $data;
    }

    /**
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    public function uncast(array $data): array
    {
        foreach ($this->rules as $column) {
            if (($data[$column] ?? null) instanceof \DateTimeInterface) {
                $data[$column] = DatabaseTimestamp::format($data[$column]);
            }
        }

        return $data;
    }
}
