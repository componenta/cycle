<?php
declare(strict_types=1);

namespace Componenta\Cycle\Internal;

use Componenta\Cycle\Internal\Database\SelectCompiler;
use Cycle\Database\Driver\CompilerInterface;
use Cycle\Database\Driver\DriverInterface;
use Cycle\Database\Exception\BuilderException;
use Cycle\Database\Injection\FragmentInterface;
use Cycle\Database\Injection\Parameter;
use Cycle\Database\Query\QueryParameters;
use Cycle\Database\Query\SelectQuery;
use UnexpectedValueException;

/** @internal Counts the source result without changing its projection or grouping. */
final readonly class RowCountQuery implements FragmentInterface
{
    /** @param SelectQuery<array<string, mixed>> $source */
    public function __construct(
        private SelectQuery $source,
        private bool $firstSelectOnly = false,
        private ?int $after = null,
    ) {}

    public function hasRowsAfter(int $offset): bool
    {
        return (new self($this->source, after: $offset))->count() !== 0;
    }

    public function count(): int
    {
        $driver = $this->source->getDriver()
            ?? throw new BuilderException('Unable to build query without associated driver');
        $tokens = $this->getTokens();
        // EXISTS may discard projected fields. Grouping and set operations need their result cardinality.
        $directExistence = $this->after !== null
            && !$tokens['distinct'] && $tokens['groupBy'] === [] && $tokens['having'] === []
            && $tokens['union'] === [] && $tokens['intersect'] === [] && $tokens['except'] === [];

        // PostgreSQL evaluates the target list of an EXISTS subquery with
        // OFFSET. Apply the offset outside the source so unused scalar
        // expressions can be pruned while aggregate and set-returning
        // projections still determine the number of rows.
        $postgresProbe = $directExistence && $driver->getType() === 'Postgres';
        // On SQL Server the window must apply to the combined result, not
        // an individual set-operation arm. The outer probe also avoids
        // requiring ORDER BY expressions in DISTINCT projections.
        $sqlServerProbe = $this->after !== null && !$directExistence && $driver->getType() === 'SQLServer';
        $parameters = new QueryParameters();
        $sql = SelectCompiler::forDriver($driver)->compile(
            $parameters,
            $this->source->getPrefix() ?? '',
            $postgresProbe || $sqlServerProbe ? new self($this->source) : $this,
        );
        $bindings = $parameters->getParameters();
        if ($postgresProbe) {
            // The offset is an integer computed by DataFetcher, not SQL input.
            $sql = "SELECT 1 FROM (\n" . $sql . "\n) AS _componenta_probe LIMIT 1 OFFSET " . $this->after;
        }
        $columns = '';

        if (!$directExistence && in_array($driver->getType(), ['MySQL', 'SQLServer'], true)) {
            // A plain identifier (with an optional AS alias) contributes
            // exactly one column. Stars and SQL fragments require actual
            // metadata; guessing their width would break duplicate aliases.
            $width = self::knownProjectionWidth($this->source->getColumns())
                ?? $this->describeProjection($driver);
            $names = [];
            for ($index = 0; $index < $width; ++$index) {
                $names[] = 'c' . $index;
            }
            $columns = '(' . implode(', ', $names) . ')';
        }

        if ($sqlServerProbe) {
            $sql = "SELECT 1 FROM (\n" . $sql . "\n) AS _componenta_probe" . $columns
                . "\nORDER BY (SELECT NULL) OFFSET ? ROWS FETCH NEXT 1 ROWS ONLY";
            $bindings[] = new Parameter($this->after);
        }

        $aggregate = $driver->getType() === 'SQLServer' ? 'COUNT_BIG(*)' : 'COUNT(*)';
        $statement = $driver->query(
            $directExistence || $sqlServerProbe
                ? "SELECT CASE WHEN EXISTS (\n" . $sql . "\n) THEN 1 ELSE 0 END"
                : "SELECT " . $aggregate . " FROM (\n" . $sql . "\n) AS _componenta_count" . $columns,
            $bindings,
        );
        try {
            $count = $statement->fetchColumn();
            if (is_int($count)) {
                return $count;
            }
            if (is_string($count) && ctype_digit($count)) {
                return (int) $count;
            }
            throw new UnexpectedValueException('The count query did not return an integer.');
        } finally {
            $statement->close();
        }
    }

    /** @param array<array-key, mixed> $columns */
    private static function knownProjectionWidth(array $columns): ?int
    {
        if ($columns === []) {
            return null;
        }
        foreach ($columns as $column) {
            if (!is_string($column) || preg_match(
                '/\A[A-Za-z_][A-Za-z0-9_]*(?:\.[A-Za-z_][A-Za-z0-9_]*)?(?:[ \t]+AS[ \t]+[A-Za-z_][A-Za-z0-9_]*)?\z/i',
                $column,
            ) !== 1) {
                return null;
            }
        }

        return count($columns);
    }

    private function describeProjection(DriverInterface $driver): int
    {
        // Describe every output column, including stars and duplicate names, without reading rows.
        $metadataParameters = new QueryParameters();
        $metadataSql = SelectCompiler::forDriver($driver)->compile(
            $metadataParameters,
            $this->source->getPrefix() ?? '',
            new self($this->source, firstSelectOnly: true),
        );
        if ($driver->getType() === 'SQLServer') {
            $metadataSql = preg_replace('/\\ASELECT(\\s+DISTINCT)?\\s+/i', '$0TOP (0) ', $metadataSql, 1, $replacements);
            if ($metadataSql === null || $metadataSql === '' || $replacements !== 1) {
                throw new BuilderException('Cannot prepare a zero-row SQL Server query.');
            }
        } else {
            $metadataSql .= "\nLIMIT 0";
        }
        $metadata = $driver->query($metadataSql, $metadataParameters->getParameters());
        try {
            return $metadata->columnCount();
        } finally {
            $metadata->close();
        }
    }

    public function getType(): int
    {
        return CompilerInterface::SELECT_QUERY;
    }

    /** @return array<array-key, mixed> */
    public function getTokens(): array
    {
        $tokens = array_replace($this->source->getTokens(), [
            'limit' => $this->after === null ? null : 1,
            'offset' => $this->after,
            'forUpdate' => false,
        ]);
        if ($this->after === null) {
            $tokens['orderBy'] = [];
        } elseif ($this->source->getDriver()?->getType() === 'SQLServer' && $tokens['orderBy'] === []) {
            $tokens['orderBy'] = [[PaginationOrder::fallback($tokens), null]];
        }
        if ($this->firstSelectOnly) {
            // Only the first arm defines the output width; TOP (0) must not leave a UNION arm running.
            $tokens['union'] = $tokens['intersect'] = $tokens['except'] = [];
        }
        return $tokens;
    }
}
