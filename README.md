# Componenta Cycle

Runtime integration for Componenta and Cycle ORM/DBAL. The package provides list and detail queries, filters, typecasts and service factories.

Discovery and console integration live in `componenta/cycle-app`.

## Installation

```bash
composer require componenta/cycle
```

Install `componenta/cycle-app` only when an application needs entity discovery, schema-related console commands, or framework cache integration.

The runtime factories require Config 4.1 and DI 6.1. DI 6.1 requires PHP 8.5.13 or later. Each factory and its `lazy()` entry point receive `Componenta\Config\ContainerValue`. For direct calls, pass `new ContainerValue($services, $config)` with the PSR-11 container and the runtime configuration. Required dependencies use `service()`. Optional UUID and collection factories use `findService()` with local defaults.

The default MySQL connection factory uses `utf8mb4` for the client and connection character sets, including initialization after reconnecting. This does not alter the character set or collation of existing database columns. Applications that require other connection settings can supply their own database configuration.

## Related Packages

| Package | Why it matters here |
|---|---|
| `cycle/orm` and `cycle/database` | Provide the ORM/DBAL layer; this package adds Componenta integration around them. |
| `componenta/di` | Registers factories and typecast services. |
| `componenta/cqrs` | Commonly uses repositories in command handlers and data fetchers in query handlers. |
| `componenta/paginator` | Represents paginated read-side results. |
| `componenta/cycle-app` | Discovers entities, builds ORM configuration, and wires console commands. |

## Reading and writing aggregates

Use the standard `Cycle\ORM\Select\Repository` or a subclass for lookups. Create one `EntityManager` per application operation from the same ORM instance as the repositories. Share that manager within the operation and run it once after staging the changes. When using `with()`, read and write through the returned ORM.

```php
$catalog = $orm->with(schema: $catalogSchema);
$products = $catalog->getRepository(Product::class);
$product = $products->findByPK($id) ?? throw new DomainException('Unknown product');
$product->rename($name);

$operation = new \Cycle\ORM\EntityManager($catalog);
$operation->persist($product)->persist($auditEntry)->run();
```

`DatabaseProviderInterface` supplies connections to DBAL, ORM, the Cycle App schema compiler and migrations. Migrations require a `DatabaseManager` to enumerate databases. Other providers trigger a `LogicException` when the migrator is created or first used through its lazy proxy.

## Data Fetchers

`DataFetcher` is a read-side helper for list/detail projections built on Cycle DBAL. It provides:

- table name derivation with override support
- column selection through query interfaces
- pagination and optional total counts
- sort filters
- field mapping from `snake_case` to `camelCase`
- per-field casters
- explicit value transformations registered in `valueMappers()`
- batch relation helpers for belongs-to, has-many, and many-to-many reads

Fetcher methods transform database rows into arrays or projection objects. Relation loading is batched after rows are collected, so fetchers can avoid N+1 queries.

Relation keys are compared by the database, including its collation and type-affinity rules. Distinct requested keys retain separate result groups even when the database considers them equivalent. Each batch contains at most 500 keys and is reduced further when a compiled projection requires additional bound parameters. Simple projections include column aliases.

Starting at 16 distinct keys, `batchBelongsTo()` and `batchHasMany()` can share an integer binding across a batch on SQLite, MySQL and PostgreSQL. For example, `new Fragment('price * ? AS subtotal', 3)` computes the subtotal for each matching row. Use a single unqualified column, an arithmetic operator (`+`, `-`, `*`, `/` or `%`), a bound integer and an explicit alias. Use trusted SQL fragments and bind the value separately.

The loader preserves batch boundaries and visits groups in lookup order when applying transforms to these expressions. Aggregates, window functions, custom fragment classes and ambiguous column names keep independent comparisons. SQL Server keeps the compound query for arithmetic expressions.

SQLite keeps the lookup column available for index searches. Starting at 64 distinct keys, the loader can bind one payload and one ordinal offset per batch. For integers and UTF-8 strings of up to 128 bytes without NUL bytes, it runs `PRAGMA table_xinfo('json_each')` once per eligible relation on the current connection. If the virtual table is available, `json_each` preserves integer and text values separately. Fixed-width binary keys of 1 to 64 bytes use byte slices of a single BLOB. Other inputs use individually bound `VALUES`. Index the relation key and the local key of each pivot table.

PostgreSQL uses typed arrays or exact-key lookups. MySQL and SQL Server use verified exact-key lookups or ordinal key tables. SQL Server can use OPENJSON for eligible binary and collated text keys. MySQL uses SQL-side ordinals for verified in-range decimal strings targeting integer types of at most 32 bits, and compatible text collations. For binary-column lookups with text-bound keys, MySQL permits exact-key grouping only when the keys are printable ASCII, the column width is compatible, and the client and connection character sets are verified to preserve those bytes. The original text binding is retained. Other text-bound binary lookups use native scalar comparisons. For small native-comparison fallback batches, MySQL can use a single table reference with individual bound predicates for simple projections; larger batches preserve independent scalar predicates in compound SELECTs. Complex trusted projections retain bounded compound SELECTs. If MySQL reports error 1137 when reopening a temporary table, the loader reads the independent SELECT arms separately before invoking any relation transform; this exceptional path may execute one query per distinct key. Other statement errors propagate unchanged. A single SELECT that itself references the same temporary table twice still cannot bypass the database's limitation. Type and collation metadata are inspected during execution rather than cached across calls.

## Query Contracts

Read query objects can opt into behavior by implementing small contracts:

| Contract | Enables |
|---|---|
| `PaginableInterface` | Limit/offset pagination. |
| `RequiresTotalCountInterface` | Exposes the exact total count in the paginator. |
| `SortableInterface` | Ordered reads. |
| `SelectableInterface` | Explicit selected columns. |
| `SearchableInterface` | Full-text-like filtering through a fetcher-defined search filter. |
| `DateRangeInterface` | Date interval filtering. |
| `ListQueryInterface` | Combines pagination, sorting and a search string. |

`RequiresTotalCountInterface` controls whether the paginator exposes the total. Without it, `totalCount` is null and `hasNextPage` still reports whether another page exists.

## Fetcher Extension Points

Application fetchers usually extend `DataFetcher` and customize it with protected properties and methods:

| API | Purpose |
|---|---|
| `$excluded` | Fields removed from the transformed result. |
| `$autoMapToCamelCase` | Enables automatic `snake_case` to `camelCase` result keys. |
| `$fieldMapping` | Explicit database-field to result-field map. |
| `$casters` | Field-to-caster map resolved through `CasterProviderInterface`. |
| `valueMappers()` | Maps input column names to closures applied after casting. |
| `fieldNameMapper()` | Renames fields and relations even with `$autoMapToCamelCase = false`. Explicit `$fieldMapping` and `resultKey` take priority. |
| `relationColumns()` | Declares relation keys for the current selection. |
| `loadRelations()` | Loads relations after the cursor closes. |

### Transforming values

Key `valueMappers()` by input column names, including SQL aliases. Each closure receives the cast value, the original row without internal keys and the query object or `null`. Missing columns are skipped. A selected SQL NULL still invokes its handler. Changing keys in one handler’s row array does not affect the row passed to the next handler. The fetcher captures `limit` and `offset` before mapping rows.

```php
protected array $fieldMapping = ['total_value' => 'amount'];
protected array $casters = ['total_value' => 'int'];

protected function valueMappers(): array
{
    return [
        'total_value' => $this->adjustTotal(...),
        'title' => static fn (?string $value): ?string => $value === null ? null : trim($value),
    ];
}

private function adjustTotal(int $value, array $row, ?object $query): int
{
    return $value + ($query->increment ?? 0);
}
```

For a `total_value` of `'5'` and an `increment` of 2 the output contains `amount` equal to 7. The handler still sees `'5'` in `$row['total_value']`. If you declare `$casters`, pass a `CasterProviderInterface` to the constructor. Omitting it raises a `LogicException`.

Casters run first, followed by value mappers in registration order. Output names follow the original column order, with explicit `$fieldMapping` entries taking precedence. The last column wins on a name collision. Use output names in `$excluded`. These fields remain available to callbacks and are removed before loading relations. Limit the SQL projection to avoid reading a column.

Table names derived from `HTTPLogFetcher` and `Fetcher` are `http_logs` and `fetchers`. Override `getTableName()` for irregular plurals.

Standard filters include `PaginationFilter`, `OrderFilter`, `SearchFilter`, `DateRangeFilter`, `DateTimeFilter`, `ComparisonFilter`, `BetweenFilter`, `InFilter`, `NotInFilter`, `NullFilter`, `NotNullFilter`, `BooleanFilter`, and `SoftDeleteFilter`.

Predicate filters apply to the entire preceding `WHERE`. After `where(...)->orWhere(...)`, `SoftDeleteFilter` excludes deleted rows from both branches using `SelectQuery::wrapWhere()`. Parenthesize any `OR` written inside a raw SQL fragment. The supported minimum versions are `cycle/database` 2.23.5 and `cycle/orm` 2.15.0.

## Typecasts And Factories

The package includes framework typecasts and factory services used to configure Cycle ORM integration. These are runtime pieces and can be wired manually or through the Componenta DI config provider.

Built-in typecasts are `UuidTypecast`, `EnumTypecast`, and `CarbonTypecast`.

`ORMFactory` validates `ConfigKey::TYPECAST_HANDLERS` before looking up any services. Omit the key or pass `[]` to use only the built-in handlers. An explicit `null`, a malformed list or a class that does not implement `Cycle\ORM\Parser\TypecastInterface` raises `InvalidArgumentException`.

`ConfigProvider` registers database configuration, the database manager, ORM, schema, migrations and the Spiral factory. The application operation creates its own `EntityManager`. Use `componenta/cycle-app` for schema discovery from attributes.

## Performance Notes

`DataFetcher` resolves `valueMappers()` once per `fetchResults()` call and visits only registered fields during value conversion. Default names use a bounded cache. Custom naming runs for each row and relation selection is read from the current query.

Requested totals use an aggregate over the unpaginated selection. Without a total, a limited query checks for one result after the page: ordinary selections use EXISTS, while DISTINCT, grouping and set operations retain their result cardinality in a limited count query. MySQL and SQL Server describe the output width before derived-table counts, assigning unique column aliases for stars and duplicate names. The page query selects only the requested rows. Page fields pass through unchanged to row transformation. The fetcher closes its statements before loading relations, including when reading or transforming a row fails.

On SQLite, MySQL, PostgreSQL and SQL Server the default configuration extends the Cycle compilers to keep bindings in SQL order. For `SELECT x - ? FROM (SELECT ? AS x) AS items WHERE x > ?`, bind the values in SELECT, FROM, WHERE order. Query compilation caching is disabled. When an application supplies a standard DBAL driver to `DataFetcher`, pages, counts and batched relations use the same binding order, including for nested queries in `WHERE`, with or without the driver cache. To filter on a derived table with a connection prefix, declare its alias with `SubQuery`. The filters leave that alias unprefixed.

Pagination tests use SQLite in memory by default. To run the same public-contract tests on another supported database, set `CYCLE_TEST_DB_DRIVER`, `CYCLE_TEST_DB_NAME` and the required `CYCLE_TEST_DB_HOST`, `CYCLE_TEST_DB_PORT`, `CYCLE_TEST_DB_USER`, `CYCLE_TEST_DB_PASSWORD` or `CYCLE_TEST_DB_SCHEMA` variables, then run `tests/DataFetcherPaginationTest.php`. These tests select literal rows and do not create or modify tables.

`tests/DataFetcherCursorTest.php` uses the same MySQL connection variables to verify unbuffered reads, query caching, relation loading and recovery after row-conversion exceptions. It is skipped when a MySQL test connection has not been configured.

## Boundaries

`componenta/cycle` contains runtime database behavior. Filesystem scanning, attribute discovery, schema console commands, and compile integration belong to `componenta/cycle-app`.

Application-specific typecast handlers are opt-in: set `ConfigKey::ROOT => [ConfigKey::TYPECAST_HANDLERS => [CustomTypecast::class]]` in the application configuration. The default chain includes UUID, Carbon, enum and Cycle's native typecast. Projects that previously relied on the implicit `App\\Cycle\\Typecast` handlers must register their own classes explicitly. Use role-local handler instances for handlers with mutable rules.

### Dynamic field selection and sorting

Override `selectableColumns(): array` and `sortableColumns(): array` with independent maps from public names to permitted database columns. Both default to `[]`. A `SelectableInterface` query requires a non-empty projection map even when `columns` is null. An omitted column list selects all mapped fields. Without that interface or a selection map, the default remains `*`. Every requested sort field requires its own permission. Unlisted names raise `InvalidArgumentException`.

For example, with `['identifier' => 'id', 'title' => 'title']`, requesting `['identifier']` selects `id`. Use `$fieldMapping` to change the output key. Built-in filters accept simple or table-qualified column names. Use the query builder or a custom filter for trusted SQL expressions. The caller remains responsible for row authorization and tenant scoping.

ORM stores UUIDs as 16 bytes. SQLite, PostgreSQL and SQL Server use LOB parameters. When constructing `UuidTypecast` manually for these drivers, set `binaryLob: true`. **Before upgrading SQLite**, check storage types and key collisions using the [migration example](docs/sqlite-uuid.md). Convert existing TEXT bytes along with every reference.

SQL Server certificates are verified by default. For local test servers with a self-signed certificate, `DB_TRUST_SERVER_CERTIFICATE=true` is an explicit opt-in; do not use it as a production default. The SQL Server pagination regression tests accept `CYCLE_TEST_DB_TRUST_SERVER_CERTIFICATE` as the corresponding test-only setting.

### Configuring a fetcher and migrating to the current API

Return `null` from `relationColumns()` to skip relation loading. Otherwise list the raw keys required for this request, or return `[]` for custom queries that already provide all keys. A missing column raises an exception. SQL NULL is allowed. Simple selections add missing keys privately and strip them before `fetchRow()`. An explicitly requested, allowed key remains public. Include the keys yourself in joins, DISTINCT, grouped or set queries. The output name determines the key. For example, `alt_id AS owner_id` loads the owner by `alt_id` even if the table also has an `owner_id` column. Keys can also use a `SubQuery` alias, an alias after an expression such as `COALESCE(alt_id, 7) owner_id`, or an explicit alias followed by a trailing `/* … */` comment. Duplicate key names raise an exception. For a join, list columns explicitly or select `root.*` from the root table.

An arithmetic expression such as `alt_id + 0 owner_id` supplies the same relation key as `alt_id + 0 AS owner_id`, including in a DISTINCT query. A selected field named `_componenta_key_0` remains visible when the fetcher adds a private key.

When a wildcard or SQL expression is combined with other columns, duplicate relation keys are also checked while reading each row. `root.*, id AS owner_id` is valid when `root.*` has no `owner_id`. With `PDO::CASE_UPPER`, declare keys in the case returned by the driver. Private keys are stripped before name mapping.

```php
protected function relationColumns(?object $query): ?array
{
    return $this->wantsRelation($query, 'owner') ? ['owner_id'] : null;
}

protected function loadRelations(array &$results, array $rows, ?object $query): void
{
    $this->batchBelongsTo($results, $rows, 'owner_id', 'owners', ['id', 'name']);
}
```

- `doFetch()` returns a list or a `Paginator`. Overrides of `fetchResults(iterable $rows, ?object $query = null, ?FetchMetadata $metadata = null)` must forward the metadata object as the third argument when delegating, including after materializing the query. A separate SQL selection gets its own check. With only an array and no count or hint, a full page is the only indication that more rows may exist.
- Replace discovery by method prefix with explicit closures in `valueMappers()`. Overrides of `transformData(array $data, ?object $query, array $valueMappers)` and `fetchRow(array $row, ?object $query, array $valueMappers)` must forward the third argument to the parent. When calling either directly for one row, pass `$this->valueMappers()`. Use `applyFilters()` in custom `select()` implementations.
- `batchBelongsTo()` uses an explicit `resultKey` first, then a custom `fieldNameMapper()`. Otherwise `team_lead_id` yields `teamLead` with automatic conversion enabled and `team_lead` with it disabled. Batch helpers attach relations by key to arrays and `ArrayAccess` instances, or by property to `stdClass` and objects with declared writable properties. Build a new projection in `loadRelations()` for immutable objects.
- Add search and date predicates in `getFilters()`. Sorting and pagination are enabled by default. `new DateFilter(null)` omits the predicate. `new DateFilter([])` and an empty date list match no rows. `SoftDeleteFilter` uses the physical column `deleted_at`.
- The `carbon` rule accepts `DateTimeInterface` values on write, including `DateTime`, `DateTimeImmutable` and both Carbon variants. It stores instants in UTC and leaves the input object unchanged. Strings must contain a complete absolute date or an `@` Unix timestamp. Input without a timezone is interpreted as UTC. Nonzero fractions use six digits. Invalid dates raise an exception. Both `DateRangeFilter` bounds are inclusive. By default the filter converts them to UTC and preserves microseconds. An explicit `format` uses the supplied format and the input timezone. Check column precision and the database session timezone. Convert existing local wall times to UTC using their original timezone before switching.

Calendar filters support `DATE`, `YEAR`, `MONTH` and `DAY` on SQLite, MySQL, PostgreSQL and SQL Server. For numeric parts use a numeric PHP date format, for example `Y`, `m` or `j`. `DateFilter` validates ISO calendar dates, uses an exclusive next-midnight upper bound for date ranges, and treats an empty specific-date list as matching no rows. Date extraction follows the database's date/time semantics; column functions can require expression indexes for efficient filtering.

`SearchFilter` applies the database's own `LOWER` function to both the selected columns and the bound pattern. Case folding depends on the database and collation (SQLite's built-in `LOWER` handles ASCII only). LIKE wildcards (`%`, `_`) retain their SQL meaning, including in `LikeMode::Exact`. Use application-specific search infrastructure for Unicode case folding or literal wildcard escaping when required.

When an additional handler needs Componenta DI services or the current ORM role, also include its class in `ConfigKey::BINDINGS`. A configured factory then receives the usual container and context (`database`, `schema`, `role`) and must create a fresh handler for each role. An application can replace the factory registered under `UuidTypecast::class` with a compatible Cycle typecast implementation without subclassing the final default class.

On SQLite, `DateFilter` range boundaries use date-only ISO strings, so both date-only and consistently formatted ISO datetime values remain comparable without applying a function to the indexed column. The lazy ghost factory round-trips actual dynamic properties of `stdClass` and classes explicitly allowing dynamic properties. Dynamic relation references must be resolved before assignment because a missing dynamic property cannot be a lazy property. Ordinary declared properties and unresolved declared relations retain their existing behavior.

For roles using the default `uuid` rule, `findByPK($uuid)` accepts a `UuidInterface` object. Declare the rule on both primary and foreign keys. The ORM converts values for persistence, lookups and relation loading. This includes both bounds of `BETWEEN` and `NOT BETWEEN` and UUID filters in `JOIN … ON`. For direct DBAL queries, obtain the binding with `$orm->getMapper($role)->uncast(['id' => $uuid])['id']`. The handler that accepts the `uuid` rule for each role controls its storage format. Roles can read the same table with different handlers. Lookup results are independent of the order in which the application accesses aliases of the same connection.

`Select::from()` keeps the role’s UUID rule. Nested joins follow their parent alias. A custom relation alias is resolved when the parent column and table identify one target role. `HAVING` also converts UUIDs. SQL fragments inside `IN` and `NOT IN` lists retain their own bindings.

For a database that returns binary key columns as PHP strings (such as SQL Server), override `DataFetcher::isBinaryRelationKey(string $column): bool` to return `true` for the relevant raw root-row columns. This selects binary-safe lookup handling. The ordinary parameterized path uses `PDO::PARAM_LOB`; verified database-specific paths may encode the bytes in a bound array or JSON parameter without changing their meaning. PostgreSQL's seekable `bytea` streams are detected automatically. Do not mark text or numeric keys as binary. SQLite keys must be bound using the same storage representation as the written values (text or BLOB).

```php
protected function isBinaryRelationKey(string $column): bool
{
    return in_array($column, ['id', 'owner_id'], true);
}
```

## Running tests

Use `CYCLE_TEST_DB_*` to select a dedicated disposable database for server tests and benchmarks. A conflicting table name fails creation. Cleanup only drops tables created by the current fixture.

Install development dependencies with `composer install` and run `composer test`. The test suite uses Pest 4, with PHPUnit's strict assertions and test doubles where necessary. To run a focused set, use `composer test -- --filter 'pagination'`. SQLite is the default integration database; the CI matrix also runs the applicable tests on MySQL, PostgreSQL and SQL Server and verifies the lowest resolvable dependencies. The test configuration fails on warnings, risky tests and deprecations.
