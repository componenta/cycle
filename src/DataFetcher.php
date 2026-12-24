<?php

declare(strict_types=1);

namespace Componenta\Cycle;

use Closure;
use Componenta\Caster\Case\Snake;
use Componenta\Caster\CasterProviderInterface;
use Componenta\Cycle\Filter\OrderFilter;
use Componenta\Cycle\Filter\PaginationFilter;
use Componenta\Cycle\Internal\PaginationMetadataResolver;
use Componenta\Cycle\Internal\PaginationOrder;
use Componenta\Cycle\Internal\ProjectionColumns;
use Componenta\Cycle\Internal\Relation\RelationLoader;
use Componenta\Cycle\Internal\ResultReader;
use Componenta\Cycle\Internal\RowCountQuery;
use Componenta\Cycle\Internal\RowMapper;
use Componenta\Cycle\Query\PaginableInterface;
use Componenta\Cycle\Query\SelectableInterface;
use Componenta\Cycle\Query\SortableInterface;
use Componenta\Stdlib\Paginator;
use Cycle\Database\DatabaseInterface;
use Cycle\Database\Query\SelectQuery;
use InvalidArgumentException;
use LogicException;

abstract class DataFetcher
{
    private ?RelationLoader $relationLoader = null;

    /**
     * Fields to exclude from results
     *
     * @var array<int, string>
     */
    protected array $excluded = [];

    /**
     * Enable automatic snake_case to camelCase conversion
     */
    protected bool $autoMapToCamelCase = true;

    /**
     * Explicit field name mapping
     *
     * @var array<string, string> [db_field => result_field]
     */
    protected array $fieldMapping = [];

    /**
     * Field casters
     *
     * @var array<string, string> [field_name => caster_name]
     */
    protected array $casters = [];

    private readonly RowMapper $rowMapper;

    private ?string $tableName = null;

    public function __construct(
        protected readonly DatabaseInterface $db,
        protected readonly ?CasterProviderInterface $casterProvider = null,
    ) {
        if ($this->casters !== [] && $casterProvider === null) {
            throw new LogicException(static::class . ' declares casters but has no CasterProvider.');
        }
        $this->rowMapper = new RowMapper($casterProvider);
    }

    private function resolveTableName(): string
    {
        $separator = strrpos(static::class, '\\');
        $className = $separator === false ? static::class : substr(static::class, $separator + 1);

        $suffix = 'Fetcher';
        if ($className !== $suffix && str_ends_with($className, $suffix)) {
            $className = substr($className, 0, -strlen($suffix));
        }

        return $this->pluralize($this->camelToSnake($className));
    }

    /**
     * Register value transformations by input column. Called once per fetch.
     * Each closure receives the cast value, the original row and the query.
     *
     * @return array<string, Closure>
     */
    protected function valueMappers(): array
    {
        return [];
    }

    /**
     * Build the output row. Exclusions refer to final names.
     *
     * @param array<string, mixed> $row
     * @param array<string, Closure> $valueMappers
     * @return array<string, mixed>|object
     */
    protected function fetchRow(array $row, ?object $query, array $valueMappers): array|object
    {
        $data = $this->transformData($row, $query, $valueMappers);

        foreach ($this->excluded as $excluded) {
            unset($data[$excluded]);
        }

        return $data;
    }

    /**
     * Apply casters and registered callbacks before naming output fields.
     *
     * @param array<string, mixed> $data
     * @param array<string, Closure> $valueMappers
     * @return array<string, mixed>
     */
    protected function transformData(array $data, ?object $query, array $valueMappers): array
    {
        if ($this->casters !== [] || $valueMappers !== []) {
            $data = $this->rowMapper->values($data, $query, $this->casters, $valueMappers);
        }

        return $this->rowMapper->transform($data, $this->fieldMapping, $this->autoMapToCamelCase, $this->fieldNameMapper());
    }

    /** @return (Closure(string): string)|null Custom naming for unmapped fields and relation names. */
    protected function fieldNameMapper(): ?Closure
    {
        return null;
    }

    final protected function snakeToCamel(string $string): string
    {
        return RowMapper::snakeToCamel($string);
    }

    final protected function camelToSnake(string $string): string
    {
        return (new Snake())->cast($string);
    }

    protected function pluralize(string $word): string
    {
        if (preg_match('/[^aeiou]y$/i', $word)) {
            return substr($word, 0, -1) . 'ies';
        }

        if (preg_match('/(s|x|z|ch|sh)$/i', $word)) {
            return $word . 'es';
        }

        return $word . 's';
    }

    /**
     * Build select query
     *
     * @return SelectQuery<array<string, mixed>>
     */
    protected function select(?object $query): SelectQuery
    {
        $select = $this->db
            ->select($this->getColumns($query))
            ->from($this->getTableName());

        return $this->applyFilters($select, $query);
    }

    /**
     * Fetch and transform results
     *
     * Pipeline:
     * 1. Transform each row via fetchRow()
     * 2. Batch-load relations via loadRelations()
     * 3. Wrap in Paginator if applicable
     *
     * @param iterable<array<string, mixed>> $rows
     * @return list<array<string, mixed>|object>|Paginator<array<string, mixed>|object>
     */
    protected function fetchResults(
        iterable $rows,
        ?object $query = null,
        ?FetchMetadata $metadata = null,
    ): iterable|Paginator {
        if ($metadata === null && $rows instanceof SelectQuery) {
            [$rows, $metadata] = $this->prepareSelect($rows, $query);
        }
        $limit = $offset = null;
        if ($query instanceof PaginableInterface) {
            $limit = $metadata->limit ?? $query->limit;
            $offset = $metadata->offset ?? $query->offset;
            PaginationMetadataResolver::validate($limit, $offset);
        }
        $loadsRelations = $metadata === null
            ? $this->relationColumns($query) !== null
            : $metadata->hiddenColumns !== null;
        $valueMappers = $this->valueMappers();
        if ($valueMappers !== []) {
            RowMapper::validateMappers($valueMappers);
        }

        ['results' => $results, 'rawRows' => $rawRows] = ResultReader::read(
            $rows,
            $query,
            $this->fetchRow(...),
            $valueMappers,
            $loadsRelations,
            $metadata->hiddenColumns ?? [],
        );

        if ($loadsRelations) {
            $this->loadRelations($results, $rawRows, $query);
        }

        return $limit !== null
            ? new Paginator($results, $limit, $offset, $metadata?->totalCount, $metadata?->hasNextPage)
            : $results;
    }

    /**
     * Execute fetch operation
     *
     * @return iterable<array<string, mixed>|object>|Paginator<array<string, mixed>|object>
     */
    protected function doFetch(?object $query = null): iterable|Paginator
    {
        // An override may materialize the selection before calling parent::fetchResults().
        [$select, $metadata] = $this->prepareSelect($this->select($query), $query);

        return $this->fetchResults($select, $query, $metadata);
    }

    /**
     * @param SelectQuery<array<string, mixed>> $source
     * @return array{iterable<array<string, mixed>>, FetchMetadata}
     */
    private function prepareSelect(SelectQuery $source, ?object $query): array
    {
        $select = PaginationOrder::forPage(clone $source);
        $keys = $this->relationColumns($query);
        $hidden = $keys === null ? null : ProjectionColumns::includeKeys($select, $keys);

        $metadata = PaginationMetadataResolver::metadata($select, $query, $hidden, $this->countRows(...));

        return [ResultReader::input($select, $keys ?? []), $metadata];
    }

    /**
     * Apply filters and modifications to select query
     *
     * @param SelectQuery<array<string, mixed>> $select
     * @return SelectQuery<array<string, mixed>>
     */
    protected function applyFilters(SelectQuery $select, ?object $query): SelectQuery
    {
        if ($query !== null) {
            foreach ($this->getFilters($query) as $filter) {
                $select = $filter->apply($select);
            }
        }

        return $select;
    }

    /**
     * Count total rows for pagination
     *
     * @param SelectQuery<array<string, mixed>> $select
     */
    protected function countRows(SelectQuery $select): int
    {
        return (new RowCountQuery($select))->count();
    }

    /**
     * Raw root keys needed by loadRelations(). Return null to skip relation
     * loading, or an empty list for custom queries that already select their keys.
     *
     * @return list<string>|null
     */
    protected function relationColumns(?object $query): ?array
    {
        return null;
    }

    /**
     * Load batch relations after all rows have been transformed.
     *
     * Return the required keys from relationColumns() to enable this hook.
     * Called once per fetch operation with all rows, eliminating N+1 queries.
     *
     * @param list<array<string, mixed>|object> $results Transformed result rows (by reference)
     * @param list<array<string, mixed>>        $rows    Raw database rows (parallel index to $results)
     * @param object|null              $query   Query object
     */
    protected function loadRelations(array &$results, array $rows, ?object $query): void
    {
        // No-op by default; override in child classes.
    }

    /**
     * Check if a specific relation is requested via $query->with.
     *
     * Accepts a public optional with property containing a comma-separated
     * string (e.g. "tags,category") or an array of relation names.
     */
    protected function wantsRelation(?object $query, string $name): bool
    {
        return isset($this->requestedRelations($query)[$name]);
    }

    /**
     * Returns requested relation names as a set parsed from $query->with.
     *
     * @return array<string, true>
     */
    protected function requestedRelations(?object $query): array
    {
        if ($query === null || !property_exists($query, 'with')) {
            return [];
        }

        $with = $query->with ?? null;

        if ($with === null || $with === '') {
            return [];
        }

        if (!is_string($with) && !is_array($with)) {
            throw new InvalidArgumentException('Relations must be a list or comma-separated names.');
        }
        $relations = is_array($with) ? $with : explode(',', $with);

        $set = [];
        foreach ($relations as $relation) {
            if (!is_string($relation)) {
                throw new InvalidArgumentException('Relation names must be strings.');
            }
            $relation = trim($relation);
            if ($relation !== '') {
                $set[$relation] = true;
            }
        }

        return $set;
    }

    /**
     * Batch load belongsTo relation (N->1).
     *
     * Collects unique foreign key values from raw rows, executes bounded
     * parameterized queries using database equality, and attaches the related data to each result.
     *
     * @param list<array<string, mixed>|object> $results Transformed results (by reference)
     * @param list<array<string, mixed>>  $rows       Raw database rows
     * @param string             $foreignKey Column name in raw rows (e.g. 'user_id')
     * @param string             $table      Related table name (e.g. 'users')
     * @param array<array-key, mixed> $columns    Columns to select from related table
     * @param string|null        $resultKey  Key in result array (default: foreignKey without '_id' suffix)
     * @param string             $tableKey   Primary key column in related table
     * @param Closure|null       $transform  Transform function for each related row
     */
    protected function batchBelongsTo(
        array &$results,
        array $rows,
        string $foreignKey,
        string $table,
        array $columns = ['*'],
        ?string $resultKey = null,
        string $tableKey = 'id',
        ?Closure $transform = null,
    ): void {
        $key = $resultKey;
        if ($key === null) {
            $name = str_ends_with($foreignKey, '_id') ? substr($foreignKey, 0, -3) : $foreignKey;
            $namer = $this->fieldNameMapper();
            $key = $namer !== null ? $namer($name) : ($this->autoMapToCamelCase ? $this->snakeToCamel($name) : $name);
        }

        $this->relationLoader()->belongsTo(
            $results, $rows, $foreignKey, $table, $columns, $key, $tableKey, $transform,
            $this->isBinaryRelationKey($foreignKey),
        );
    }

    /**
     * Batch load hasMany relation (1->N).
     *
     * Collects unique local key values, executes bounded parameterized queries
     * on the related table using database equality, groups results, and attaches arrays to each result.
     *
     * @param list<array<string, mixed>|object> $results Transformed results (by reference)
     * @param list<array<string, mixed>>  $rows       Raw database rows
     * @param string             $resultKey  Key in result array to attach relation
     * @param string             $table      Related table name
     * @param string             $foreignKey FK column in related table (e.g. 'post_id')
     * @param string             $localKey   Local column in raw rows (default: 'id')
     * @param array<array-key, mixed> $columns    Columns to select from related table
     * @param Closure|null       $transform  Transform function for each related row
     */
    protected function batchHasMany(
        array &$results,
        array $rows,
        string $resultKey,
        string $table,
        string $foreignKey,
        string $localKey = 'id',
        array $columns = ['*'],
        ?Closure $transform = null,
    ): void {
        $this->relationLoader()->hasMany(
            $results, $rows, $resultKey, $table, $foreignKey, $localKey, $columns, $transform,
            $this->isBinaryRelationKey($localKey),
        );
    }

    /**
     * Batch load belongsToMany relation (N->N via pivot table).
     *
     * Executes bounded JOIN queries between the related table and pivot table,
     * groups results by the local key, and attaches arrays to each result.
     *
     * @param list<array<string, mixed>|object> $results Transformed results (by reference)
     * @param list<array<string, mixed>>  $rows            Raw database rows
     * @param string             $resultKey       Key in result array to attach relation
     * @param string             $relatedTable    Related entity table (e.g. 'tags')
     * @param string             $pivotTable      Pivot table name (e.g. 'post_tags')
     * @param string             $pivotLocalKey   FK in pivot pointing to local entity (e.g. 'post_id')
     * @param string             $pivotForeignKey FK in pivot pointing to related entity (e.g. 'tag_id')
     * @param string             $localKey        Local PK column in raw rows (default: 'id')
     * @param string             $relatedKey      Related PK column (default: 'id')
     * @param array<array-key, mixed> $columns         Columns to select from related table
     * @param Closure|null       $transform       Transform function for each related row
     */
    protected function batchBelongsToMany(
        array &$results,
        array $rows,
        string $resultKey,
        string $relatedTable,
        string $pivotTable,
        string $pivotLocalKey,
        string $pivotForeignKey,
        string $localKey = 'id',
        string $relatedKey = 'id',
        array $columns = ['*'],
        ?Closure $transform = null,
    ): void {
        $this->relationLoader()->belongsToMany(
            $results, $rows, $resultKey, $relatedTable, $pivotTable, $pivotLocalKey,
            $pivotForeignKey, $localKey, $relatedKey, $columns, $transform,
            $this->isBinaryRelationKey($localKey),
        );
    }

    /**
     * Opt in to binary parameter binding for a key in the raw root row.
     *
     * A driver can return binary columns as plain PHP strings, which are
     * indistinguishable from text. Stream-backed keys are detected separately
     * by the loader. Do not enable this for ordinary text or numeric columns.
     */
    protected function isBinaryRelationKey(string $column): bool
    {
        return false;
    }

    private function relationLoader(): RelationLoader
    {
        return $this->relationLoader ??= new RelationLoader($this->db);
    }

    /**
     * Get apply strategies for query
     *
     * @return iterable<int, FilterInterface>
     */
    protected function getFilters(?object $query): iterable
    {
        if ($query instanceof PaginableInterface) {
            yield new PaginationFilter($query->limit, $query->offset);
        }

        if ($query instanceof SortableInterface && $query->orderBy !== null) {
            yield new OrderFilter(ProjectionColumns::order($query->orderBy, $this->sortableColumns()));
        }
    }

    /**
     * Get columns to select
     *
     * @return list<string>
     */
    protected function getColumns(?object $query): array
    {
        $allowed = $this->selectableColumns();
        if ($allowed === [] && !$query instanceof SelectableInterface) {
            return ['*'];
        }

        return ProjectionColumns::select(
            $query instanceof SelectableInterface ? $query->columns : null,
            $allowed,
        );
    }

    /**
     * Public names mapped to database columns. A selectable query always
     * needs a non-empty projection, even when it omits its column list.
     *
     * @return array<string, string>
     */
    protected function selectableColumns(): array
    {
        return [];
    }

    /** @return array<string, string> */
    protected function sortableColumns(): array
    {
        return [];
    }

    /**
     * Get database table name
     *
     * Default implementation derives table name from class name:
     * - ListingFetcher -> listings
     * - UserFetcher -> users
     * - ProductCategoryFetcher -> product_categories
     */
    protected function getTableName(): string
    {
        return $this->tableName ??= $this->resolveTableName();
    }
}
