<?php

declare(strict_types=1);

namespace Componenta\Cycle\Internal\Relation;

use InvalidArgumentException;

/** @internal Maps root rows to distinct typed parameters, leaving equality to the database. */
final readonly class RelationIndex
{
    /**
     * @param list<scalar> $ids
     * @param array<int, int> $ordinals Root row index to lookup ordinal, excluding null keys.
     * @param array<int, true> $shared Ordinals requiring independent streams for belongs-to transforms.
     */
    private function __construct(
        public array $ids,
        public array $ordinals,
        public bool $binary,
        public array $shared,
    ) {}

    /** @param list<array<string, mixed>> $rows */
    public static function fromRows(array $rows, string $column, bool $binary, bool $trackShared = false): self
    {
        $ids = [];
        $ordinals = [];
        $shared = [];
        $seen = [];

        foreach ($rows as $index => $row) {
            $id = $row[$column] ?? null;
            if ($id === null) {
                if (!array_key_exists($column, $row)) {
                    throw new InvalidArgumentException("Relation key '$column' is missing from the root projection.");
                }
                continue;
            }

            // Keep integer and text keys distinct even for strings such as "1".
            // Binary64 avoids rounding floats through serialize_precision.
            if (is_int($id)) {
                $identity = $id;
            } elseif (is_string($id)) {
                $identity = 's:' . $id;
            } elseif (is_resource($id)) {
                $id = self::streamKey($id);
                $identity = 's:' . $id;
                $binary = true;
            } elseif (is_float($id)) {
                $identity = 'f:' . pack('E', $id);
            } elseif (is_bool($id)) {
                $identity = $id ? 'b:1' : 'b:0';
            } elseif (gettype($id) === 'resource (closed)') {
                throw new InvalidArgumentException('A relation key stream was closed during row transformation.');
            } else {
                throw new InvalidArgumentException('A relation key must be a scalar or a seekable stream.');
            }

            $ordinal = $seen[$identity] ?? null;
            if ($ordinal === null) {
                $ordinal = $seen[$identity] = count($ids);
                $ids[] = $id;
            } elseif ($trackShared) {
                $shared[$ordinal] = true;
            }
            $ordinals[$index] = $ordinal;
        }

        // A stream encountered late also makes the earlier keys binary.
        if ($binary) {
            foreach ($ids as $id) {
                if (!is_string($id)) {
                    throw new InvalidArgumentException('A binary relation key must be a string or a seekable stream.');
                }
            }
        }

        return new self($ids, $ordinals, $binary, $shared);
    }

    /**
     * Read the complete stream, even after the row mapper consumed it.
     * Restore the cursor so the related-row transform sees the original value.
     *
     * @param resource $stream
     */
    private static function streamKey($stream): string
    {
        if (get_resource_type($stream) !== 'stream' || !stream_get_meta_data($stream)['seekable']) {
            throw new InvalidArgumentException('A binary relation key must be a seekable stream.');
        }

        $position = ftell($stream);
        if ($position === false) {
            throw new InvalidArgumentException('Unable to determine the binary relation key stream position.');
        }

        try {
            $bytes = stream_get_contents($stream, -1, 0);
            if ($bytes === false) {
                throw new InvalidArgumentException('Unable to read the binary relation key.');
            }
            return $bytes;
        } finally {
            if (fseek($stream, $position) !== 0) {
                throw new InvalidArgumentException('Unable to restore the binary relation key stream position.');
            }
        }
    }
}
