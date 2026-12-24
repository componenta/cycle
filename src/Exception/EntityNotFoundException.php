<?php

declare(strict_types=1);

namespace Componenta\Cycle\Exception;

use RuntimeException;

/**
 * Exception thrown when entity is not found.
 */
class EntityNotFoundException extends RuntimeException
{
    public function __construct(
        public readonly string $role,
        public readonly mixed $id,
    ) {
        $label = match (true) {
            is_array($id) => json_encode($id, JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_UNICODE) ?: 'array',
            is_scalar($id), $id instanceof \Stringable => (string) $id,
            default => get_debug_type($id),
        };
        parent::__construct(
            sprintf('Entity [%s] with id [%s] not found', $role, $label)
        );
    }
}
