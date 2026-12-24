<?php

declare(strict_types=1);

namespace Componenta\Cycle\Typecast;

use Componenta\Cycle\Internal\Orm\BinaryUuid;
use Componenta\Identity\Uuid;
use Componenta\Identity\UuidFactoryInterface;
use Componenta\Identity\UuidInterface;
use Cycle\ORM\Parser\CastableInterface;
use Cycle\ORM\Parser\UncastableInterface;

/**
 * Typecast for UUID handling (binary storage).
 */
final class UuidTypecast implements CastableInterface, UncastableInterface
{
    /** @var list<string> */
    private array $rules = [];

    public function __construct(
        private readonly UuidFactoryInterface $factory,
        private readonly bool $binaryLob = false,
    ) {}

    /**
     * @internal Fields assigned by Cycle after earlier handlers have claimed their rules.
     * @return list<string>
     */
    public function fields(): array
    {
        return $this->rules;
    }

    public function setRules(array $rules): array
    {
        foreach ($rules as $column => $rule) {
            if ($rule === 'uuid') {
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
            if (isset($data[$column]) && !$data[$column] instanceof UuidInterface) {
                $value = $data[$column];

                // PDO PostgreSQL may return bytea as a stream.
                if (is_resource($value) && get_resource_type($value) === 'stream') {
                    $value = stream_get_contents($value, 37);
                    // Reject excess bytes instead of parsing a truncated stream.
                    if ($value === false || strlen($value) > 36) {
                        throw new \InvalidArgumentException('Invalid database UUID stream length.');
                    }
                }
                if (!is_string($value)) {
                    throw new \InvalidArgumentException('A database UUID must be a string or readable stream.');
                }

                if (strlen($value) === 16) {
                    $data[$column] = $this->factory->fromBytes($value);
                } elseif (strlen($value) === 34 && str_starts_with($value, '\\x')) {
                    $hex = substr($value, 2);
                    $bytes = ctype_xdigit($hex) ? hex2bin($hex) : false;
                    if ($bytes === false) {
                        throw new \InvalidArgumentException('Invalid hexadecimal database UUID.');
                    }
                    $data[$column] = $this->factory->fromBytes($bytes);
                } else {
                    // Parse with the canonical parser, then use the injected
                    // factory just as for the other database representations.
                    $data[$column] = $this->factory->fromBytes(Uuid::fromString($value)->bytes);
                }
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
            if (isset($data[$column]) && $data[$column] instanceof UuidInterface) {
                $data[$column] = BinaryUuid::value($data[$column], $this->binaryLob);
            }
        }

        return $data;
    }
}
