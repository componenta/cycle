# Componenta Cycle

Runtime integration between Componenta framework libraries and Cycle ORM/DBAL. The package provides repository base classes, data fetcher helpers, query filter contracts, typecasts, config provider factories, and database-oriented read models.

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
| `componenta/di` | Registers repositories, factories, and typecast services. |
| `componenta/cqrs` | Commonly uses repositories in command handlers and data fetchers in query handlers. |
| `componenta/paginator` | Represents paginated read-side results. |
| `componenta/cycle-app` | Discovers entities, builds ORM configuration, and wires console commands. |

## Repository Layer

`Repository` extends Cycle ORM repositories and gives application repositories a common framework base without forcing domain code to depend on the application runtime.

Use repositories for aggregate persistence and identity-based lookups. Keep business transitions in aggregates and handlers; repositories should not become policy or workflow services.

## Data Fetchers

`DataFetcher` is a read-side helper for list/detail projections built on Cycle DBAL. It provides:

- table name derivation with override support
- column selection through query interfaces
- pagination and optional total counts
- sort filters
- field mapping from `snake_case` to `camelCase`
- per-field casters
- mapper methods named as `map{FieldName}`
- batch relation helpers for belongs-to, has-many, and many-to-many reads

Fetcher methods transform database rows into arrays or projection objects. Relation loading is batched after rows are collected, so fetchers can avoid N+1 queries.

Relation keys are compared by the database, including its collation and type-affinity rules. Distinct requested keys retain separate result groups even when the database considers them equivalent. Each batch contains at most 500 keys and is reduced further when a compiled projection requires additional bound parameters. Simple projections (including column aliases) use indexed VALUES lookups on SQLite, typed arrays or exact-key lookups on PostgreSQL, and verified exact-key lookups or ordinal key tables on MySQL and SQL Server. SQL Server can use OPENJSON for eligible binary and collated text keys. MySQL uses SQL-side ordinals for verified in-range decimal strings targeting integer types of at most 32 bits, and compatible text collations. For binary-column lookups with text-bound keys, MySQL permits exact-key grouping only when the keys are printable ASCII, the column width is compatible, and the client and connection character sets are verified to preserve those bytes. The original text binding is retained. Other text-bound binary lookups use native scalar comparisons. For small native-comparison fallback batches, MySQL can use a single table reference with individual bound predicates for simple projections; larger batches preserve independent scalar predicates in compound SELECTs. Complex trusted projections retain bounded compound SELECTs. If MySQL reports error 1137 when reopening a temporary table, the loader reads the independent SELECT arms separately before invoking any relation transform; this exceptional path may execute one query per distinct key. Other statement errors propagate unchanged. A single SELECT that itself references the same temporary table twice still cannot bypass the database's limitation. Type and collation metadata are inspected during execution rather than cached across calls.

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
| `ListQueryInterface` | Common marker for list query objects. |

`RequiresTotalCountInterface` controls whether the paginator exposes the total. Without it, `totalCount` is null and `hasNextPage` still reports whether another page exists.

## Fetcher Extension Points

Application fetchers usually extend `DataFetcher` and customize it with protected properties and methods:

| API | Purpose |
|---|---|
| `$excluded` | Fields removed from the transformed result. |
| `$autoMapToCamelCase` | Enables automatic `snake_case` to `camelCase` result keys. |
| `$fieldMapping` | Explicit database-field to result-field map. |
| `$casters` | Field-to-caster map resolved through `CasterProviderInterface`. |
| `map{FieldName}()` | Per-field mapper method called after caster conversion. |
| `loadRelations()` | Optional relation-loading hook for batched belongs-to, has-many, and many-to-many reads. |

Standard filters include `PaginationFilter`, `OrderFilter`, `SearchFilter`, `DateRangeFilter`, `DateTimeFilter`, `ComparisonFilter`, `BetweenFilter`, `InFilter`, `NotInFilter`, `NullFilter`, `NotNullFilter`, `BooleanFilter`, and `SoftDeleteFilter`.

## Typecasts And Factories

The package includes framework typecasts and factory services used to configure Cycle ORM integration. These are runtime pieces and can be wired manually or through the Componenta DI config provider.

Built-in typecasts are `UuidTypecast`, `EnumTypecast`, and `CarbonTypecast`.

`ConfigProvider` registers Cycle DBAL/ORM factories for database configuration, database manager, ORM, schema, entity manager, migrations, and the default core factory. The main config keys live in `ConfigKey`.

## Performance Notes

`DataFetcher` caches mapper-method names per instance and reads the current relation selection from the query. Requested totals use an aggregate over the unpaginated selection. Without a total, a limited query checks for one result after the page: ordinary selections use EXISTS, while DISTINCT, grouping and set operations retain their result cardinality in a limited count query. MySQL and SQL Server describe the output width before derived-table counts, assigning unique column aliases for stars and duplicate names. The page query selects only the requested rows. Page fields pass through unchanged to row transformation. The fetcher closes its statements before loading relations, including when reading or transforming a row fails.

The default database configuration uses the native SQL compiler. Query compilation caching is disabled because the upstream cache can change parameter binding for compound queries.

Pagination tests use SQLite in memory by default. To run the same public-contract tests on another supported database, set `CYCLE_TEST_DB_DRIVER`, `CYCLE_TEST_DB_NAME` and the required `CYCLE_TEST_DB_HOST`, `CYCLE_TEST_DB_PORT`, `CYCLE_TEST_DB_USER`, `CYCLE_TEST_DB_PASSWORD` or `CYCLE_TEST_DB_SCHEMA` variables, then run `tests/DataFetcherPaginationTest.php`. These tests select literal rows and do not create or modify tables.

`tests/DataFetcherCursorTest.php` uses the same MySQL connection variables to verify unbuffered reads, query caching, relation loading and recovery after row-conversion exceptions. It is skipped when a MySQL test connection has not been configured.

## Boundaries

`componenta/cycle` contains runtime database behavior. Filesystem scanning, attribute discovery, schema console commands, and compile integration belong to `componenta/cycle-app`.

Application-specific typecast handlers are opt-in: set `ConfigKey::ROOT => [ConfigKey::TYPECAST_HANDLERS => [CustomTypecast::class]]` in the application configuration. The default chain includes UUID, Carbon, enum and Cycle's native typecast. Projects that previously relied on the implicit `App\\Cycle\\Typecast` handlers must register their own classes explicitly. Use role-local handler instances for handlers with mutable rules.

### Dynamic field selection and sorting

When request data controls field names, override `selectableColumns()` and `sortableColumns()` to return maps from permitted public names to trusted database column names. An explicit selection map also controls the default projection; a null map retains the legacy trusted-query behavior. Built-in column filters accept only simple or table-qualified identifiers; trusted SQL expressions belong in explicit query builder calls or custom filters. Row-level authorization and tenant scoping remain the caller's responsibility. Do not pass untrusted column names directly into a fetcher without an allowlist.

UUID typecasts use binary storage; the default ORM factory binds PostgreSQL `bytea` and SQL Server binary values as LOB parameters and restores binary strings, hexadecimal `bytea` text and PDO streams. Manually constructed `UuidTypecast` instances keep raw binary output unless `binaryLob: true` is supplied.

SQL Server certificates are verified by default. For local test servers with a self-signed certificate, `DB_TRUST_SERVER_CERTIFICATE=true` is an explicit opt-in; do not use it as a production default. The SQL Server pagination regression tests accept `CYCLE_TEST_DB_TRUST_SERVER_CERTIFICATE` as the corresponding test-only setting.

### Fetcher internals and compatibility

`DataFetcher` orchestrates projection reads. Row transformation, statement lifetime, pagination, field admission and batched relations are owned by internal implementations. The protected extension methods (including `fetchRow`, `transformData`, `mapField`, `fetchResults`, `countRows`, `getColumns`, `getFilters`, and the batch-relation helpers) keep their established signatures and override behavior. Internal classes are not extension points. The default pagination path stores no execution context; an isolated, scoped hint is retained only for custom `fetchResults` overrides that materialize rows before delegating to the base implementation.

Calendar filters support `DATE`, `YEAR`, `MONTH` and `DAY` on SQLite, MySQL, PostgreSQL and SQL Server. For numeric parts use a numeric PHP date format, for example `Y`, `m` or `j`. `DateFilter` validates ISO calendar dates, uses an exclusive next-midnight upper bound for date ranges, and treats an empty specific-date list as matching no rows. Date extraction follows the database's date/time semantics; column functions can require expression indexes for efficient filtering.

`SearchFilter` applies the database's own `LOWER` function to both the selected columns and the bound pattern. Case folding depends on the database and collation (SQLite's built-in `LOWER` handles ASCII only). LIKE wildcards (`%`, `_`) retain their SQL meaning, including in `LikeMode::Exact`. Use application-specific search infrastructure for Unicode case folding or literal wildcard escaping when required.

When an additional handler needs Componenta DI services or the current ORM role, also include its class in `ConfigKey::BINDINGS`. A configured factory then receives the usual container and context (`database`, `schema`, `role`) and must create a fresh handler for each role. An application can replace the factory registered under `UuidTypecast::class` with a compatible Cycle typecast implementation without subclassing the final default class.

On SQLite, `DateFilter` range boundaries use date-only ISO strings, so both date-only and consistently formatted ISO datetime values remain comparable without applying a function to the indexed column. The lazy ghost factory round-trips actual dynamic properties of `stdClass` and classes explicitly allowing dynamic properties. Dynamic relation references must be resolved before assignment because a missing dynamic property cannot be a lazy property. Ordinary declared properties and unresolved declared relations retain their existing behavior.

For raw ORM query criteria targeting binary UUID columns, use the role mapper's `uncast()` to encode the criterion, as Cycle's selectors accept database values. The mapper automatically handles UUID conversion in entity persistence commands.

For a database that returns binary key columns as PHP strings (such as SQL Server), override `DataFetcher::isBinaryRelationKey(string $column): bool` to return `true` for the relevant raw root-row columns. This selects binary-safe lookup handling. The ordinary parameterized path uses `PDO::PARAM_LOB`; verified database-specific paths may encode the bytes in a bound array or JSON parameter without changing their meaning. PostgreSQL's seekable `bytea` streams are detected automatically. Do not mark text or numeric keys as binary. SQLite keys must be bound using the same storage representation as the written values (text or BLOB).

```php
protected function isBinaryRelationKey(string $column): bool
{
    return in_array($column, ['id', 'owner_id'], true);
}
```

## Running tests

Install development dependencies with `composer install` and run `composer test`. The test suite uses Pest 4, with PHPUnit's strict assertions and test doubles where necessary. To run a focused set, use `composer test -- --filter 'pagination'`. SQLite is the default integration database; the CI matrix also runs the applicable tests on MySQL, PostgreSQL and SQL Server and verifies the lowest resolvable dependencies. The test configuration fails on warnings, risky tests and deprecations.
