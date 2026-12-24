<?php
declare(strict_types=1);

namespace Componenta\Cycle\Tests;

use Componenta\Cycle\DataFetcher;
use Componenta\Cycle\FetchMetadata;
use Componenta\Cycle\Query\PaginableInterface;
use Componenta\Cycle\Query\RequiresTotalCountInterface;
use Componenta\Cycle\Tests\Support\DatabaseFixture;
use Componenta\Stdlib\Paginator;
use Cycle\Database\DatabaseInterface;
use Cycle\Database\Injection\Fragment;
use Cycle\Database\Query\SelectQuery;
use PHPUnit\Framework\Assert;

require_once __DIR__ . '/Support/DatabaseFixture.php';

function dataFetcherPaginationDriverRows(DatabaseInterface $db, array $rows): array
{
    if ($db->getType() !== 'SQLServer') {
        return $rows;
    }

    return array_map(
        static fn (array $row): array => array_map(
            static fn (mixed $value): mixed => is_int($value) ? (string) $value : $value,
            $row,
        ),
        $rows,
    );
}

it('preserves result transformations with and without totals', function (int $offset, array $expected, bool $hasNext, bool $materialize): void {
    $db = DatabaseFixture::database();
    $source = $db->select('id')->from(new Fragment('(SELECT 1 AS id UNION ALL SELECT 2) AS items'))->orderBy('id');
    $fetcher = new ResultTransformingPaginationFetcher($db, $source, $materialize);

    foreach ([new CountedPage(1, $offset), new Page(1, $offset), new CountedPage(1, $offset)] as $query) {
        $page = $fetcher($query);
        expect($page->results)->toBe($expected);
        expect($page->hasNextPage)->toBe($hasNext);
        expect($page->totalCount)->toBe($query instanceof CountedPage ? 2 : null);
    }
})->with(static function (): iterable {
    foreach ([false, true] as $materialize) {
        $prefix = $materialize ? 'materialized ' : 'query ';
        yield $prefix . 'first page' => [0, [['label' => 'item 1']], true, $materialize];
        yield $prefix . 'last full page' => [1, [['label' => 'item 2']], false, $materialize];
        yield $prefix . 'past the end' => [2, [], false, $materialize];
    }
});

it('nested fetches preserve outer pagination', function (bool $throw): void {
    $db = DatabaseFixture::database();
    $source = $db->select('id')->from(new Fragment('(SELECT 1 AS id UNION ALL SELECT 2) AS items'))->orderBy('id');
    $fetcher = new ResultTransformingPaginationFetcher($db, $source, true);
    $outerQuery = new Page(1, 1);
    $failure = new \RuntimeException('nested result failed');
    $fetcher->beforeResults = static function (object $query) use ($fetcher, $outerQuery, $failure, $throw): void {
        if ($query !== $outerQuery) {
            if ($throw) {
                throw $failure;
            }
            return;
        }
        try {
            $nested = $fetcher(new Page(1, 0));
            expect($throw)->toBeFalse();
            expect($nested->results)->toBe([['label' => 'item 1']]);
            expect($nested->hasNextPage)->toBeTrue();
        } catch (\RuntimeException $caught) {
            expect($throw)->toBeTrue();
            expect($caught)->toBe($failure);
        }
    };

    $page = $fetcher($outerQuery);
    expect($page->results)->toBe([['label' => 'item 2']]);
    expect($page->hasNextPage)->toBeFalse();
    $fetcher->beforeResults = null;
    expect($fetcher(new Page(1, 0))->hasNextPage)->toBeTrue();
    expect($fetcher($outerQuery)->hasNextPage)->toBeFalse();
})->with(static function (): iterable {
    yield 'successful nested call' => [false];
    yield 'failing nested call' => [true];
});

it('concurrent fetches keep their own pagination', function (): void {
    $db = DatabaseFixture::database();
    $source = $db->select('id')->from(new Fragment('(SELECT 1 AS id UNION ALL SELECT 2) AS items'))->orderBy('id');
    $fetcher = new ResultTransformingPaginationFetcher($db, $source, true);
    $fetcher->beforeResults = static function (): void { \Fiber::suspend(); };
    $last = new \Fiber(static fn (): Paginator => $fetcher(new Page(1, 1)));
    $first = new \Fiber(static fn (): Paginator => $fetcher(new Page(1, 0)));

    $last->start();
    $first->start();
    $last->resume();
    $first->resume();

    expect($last->getReturn()->results)->toBe([['label' => 'item 2']]);
    expect($last->getReturn()->hasNextPage)->toBeFalse();
    expect($first->getReturn()->results)->toBe([['label' => 'item 1']]);
    expect($first->getReturn()->hasNextPage)->toBeTrue();
});

it('keeps pagination local to each select with a shared page object', function (bool $clone): void {
    $db = DatabaseFixture::database();
    $source = $db->select('id')->from(new Fragment('(SELECT 1 AS id UNION ALL SELECT 2 AS id) AS items'))->orderBy('id');
    $single = $db->select('id')->from(new Fragment('(SELECT 9 AS id) AS single_item'))->limit(1)->offset(0);
    $fetcher = new ResultTransformingPaginationFetcher($db, $source, true);
    $query = new Page(1);

    $expected = dataFetcherPaginationDriverRows($db, [['id' => 9]]);
    $fetcher->beforeResults = static function (object $current) use ($fetcher, $single, $query, $expected, $clone): void {
        expect($current)->toBe($query);
        $inner = $clone ? clone $fetcher : $fetcher;
        $page = $inner->fetchDirect($single, $query);
        expect($page->results)->toBe($expected);
        expect($page->hasNextPage)->toBeFalse();
    };

    $fiber = new \Fiber(static fn (): Paginator => $fetcher($query));
    $fiber->start();
    $page = $fiber->getReturn();

    expect($page->results)->toBe([['label' => 'item 1']]);
    expect($page->hasNextPage)->toBeTrue();
})->with(['same fetcher' => [false], 'clone' => [true]]);

it('total count counts distinct result rows', function (bool $join, int $limit, int $offset, array $expected): void {
    $db = DatabaseFixture::database();
    $select = $db->select('category')->from(new Fragment(
        "(SELECT 'one' AS category UNION ALL SELECT 'one' UNION ALL SELECT 'two') AS items",
    ))->distinct()->orderBy('category');
    if ($join) {
        $select->innerJoin($db->select('flag')->from(new Fragment('(SELECT 1 AS flag) AS marker')), 'marker')
            ->on('marker.flag', '=', 'marker.flag');
    }
    $fetcher = new PaginationFetcher($db, $select);

    $page = $fetcher(new CountedPage($limit, $offset));
    expect($page->results)->toBe($expected);
    expect($page->totalCount)->toBe(2);
})->with(static function (): iterable {
    yield 'all distinct rows' => [false, 10, 0, [['category' => 'one'], ['category' => 'two']]];
    yield 'with a join' => [true, 10, 0, [['category' => 'one'], ['category' => 'two']]];
    yield 'second page' => [false, 1, 1, [['category' => 'two']]];
    yield 'past the end' => [false, 1, 4, []];
});

it('total count preserves grouping having and bound parameters', function (): void {
    $db = DatabaseFixture::database();
    $select = $db->select('category', new Fragment('COUNT(*) AS quantity'))->from(new Fragment(
        "(SELECT 'one' AS category UNION ALL SELECT 'one' UNION ALL SELECT 'two') AS items",
    ))->where('category', '!=', 'excluded')->groupBy('category')->having(new Fragment('COUNT(*)'), '>', 1);
    $fetcher = new PaginationFetcher($db, $select);

    $page = $fetcher(new CountedPage());
    Assert::assertSame(dataFetcherPaginationDriverRows($db, [['category' => 'one', 'quantity' => 2]]), $page->results);
    expect($page->totalCount)->toBe(1);
    $select->having(new Fragment('COUNT(*)'), '>', 3);
    $empty = $fetcher(new CountedPage());
    expect($empty->results)->toBe([]);
    expect($empty->totalCount)->toBe(0);
});

it('total count preserves all selected fields', function (): void {
    $db = DatabaseFixture::database();
    $fetcher = new PaginationFetcher($db, $db->select('id', '_row_count')
        ->from(new Fragment('(SELECT 1 AS id, 73 AS _row_count) AS items')));

    Assert::assertSame(dataFetcherPaginationDriverRows($db, [['id' => 1, '_row_count' => 73]]), $fetcher(new Page())->results);
    $page = $fetcher(new CountedPage());
    Assert::assertSame(dataFetcherPaginationDriverRows($db, [['id' => 1, '_row_count' => 73]]), $page->results);
    expect($page->totalCount)->toBe(1);
});

it('total count accepts duplicate output column names', function (array $columns): void {
    $db = DatabaseFixture::database();
    $source = $db->select($columns)->from(new Fragment('(SELECT 1 AS id) AS a, (SELECT 2 AS id) AS b'));
    // PDO does not guarantee which duplicate name survives associative fetching.
    $expected = $source->fetchAll();
    expect($expected)->toHaveCount(1);
    expect(array_keys($expected[0]))->toBe(['id']);
    Assert::assertContains($expected[0]['id'], [$db->getType() === 'SQLServer' ? '1' : 1, $db->getType() === 'SQLServer' ? '2' : 2]);
    $fetcher = new PaginationFetcher($db, $source);

    expect($fetcher(new Page())->results)->toBe($expected);
    $page = $fetcher(new CountedPage());
    expect($page->results)->toBe($expected);
    expect($page->totalCount)->toBe(1);
})->with(static function (): iterable {
    yield 'qualified names' => [['a.id', 'b.id']];
    yield 'stars' => [['a.*', 'b.*']];
    yield 'one SQL fragment' => [[new Fragment('a.id, b.id')]];
});

it('total counts aggregate result rows', function (bool $empty, int $offset, array $expected): void {
    $db = DatabaseFixture::database();
    $source = $db->select(new Fragment('COUNT(*) AS quantity'))
        ->from(new Fragment('(SELECT 1 AS id UNION ALL SELECT 2) AS items'));
    if ($empty) {
        $source->where('id', '>', 2);
    }
    $fetcher = new PaginationFetcher($db, $source);
    foreach ([new Page(1, $offset), new CountedPage(1, $offset)] as $query) {
        $page = $fetcher($query);
        Assert::assertSame(dataFetcherPaginationDriverRows($db, $expected), $page->results);
        expect($page->totalCount)->toBe($query instanceof CountedPage ? 1 : null);
        expect($page->hasNextPage)->toBeFalse();
    }
})->with(static function (): iterable {
    yield 'nonempty source' => [false, 0, [['quantity' => 2]]];
    yield 'empty source still has one aggregate row' => [true, 0, [['quantity' => 0]]];
    yield 'past aggregate result' => [false, 2, []];
});

it('total counts all union arms', function (): void {
    $db = DatabaseFixture::database();
    $source = $db->select('id')
        ->from(new Fragment('(SELECT 1 AS id UNION ALL SELECT 2) AS first_items'))
        ->where('id', '>', 1)
        ->unionAll(new Fragment(
            'SELECT id FROM (SELECT 3 AS id UNION ALL SELECT 4) AS second_items WHERE id < 4',
        ))
        ->orderBy('id');
    $fetcher = new PaginationFetcher($db, $source);

    $first = $fetcher(new CountedPage(1));
    Assert::assertSame(dataFetcherPaginationDriverRows($db, [['id' => 2]]), $first->results);
    expect($first->totalCount)->toBe(2);
    $second = $fetcher(new CountedPage(1, 1));
    Assert::assertSame(dataFetcherPaginationDriverRows($db, [['id' => 3]]), $second->results);
    expect($second->totalCount)->toBe(2);
});

it('pagination does not evaluate fields outside the page', function (): void {
    $db = DatabaseFixture::database();
    $integerType = $db->getType() === 'MySQL' ? 'SIGNED' : 'BIGINT';
    $fetcher = new PaginationFetcher($db, $db->select(new Fragment(
        "abs(CASE WHEN id < 2 THEN id ELSE CAST('-9223372036854775808' AS {$integerType}) END) AS value",
    ))->from(new Fragment(
        '(SELECT 1 AS id UNION ALL SELECT 2 UNION ALL SELECT 3 UNION ALL SELECT 4) AS items',
    )));

    $page = $fetcher(new CountedPage(1));
    Assert::assertSame(dataFetcherPaginationDriverRows($db, [['value' => 1]]), $page->results);
    expect($page->totalCount)->toBe(4);
    $page = $fetcher(new Page(1));
    Assert::assertSame(dataFetcherPaginationDriverRows($db, [['value' => 1]]), $page->results);
    expect($page->totalCount)->toBeNull();
    expect($page->hasNextPage)->toBeTrue();
});

it('postgres set returning projection preserves next page and total', function (): void {
    $db = DatabaseFixture::database();
    if ($db->getType() !== 'Postgres') {
        Assert::markTestSkipped('PostgreSQL set-returning select expressions are dialect-specific.');
    }

    $source = $db->select(new Fragment('generate_series(1, id) AS value'))
        ->from(new Fragment('(SELECT 3 AS id) AS items'));
    $fetcher = new PaginationFetcher($db, $source);

    foreach ([new Page(1), new CountedPage(1)] as $query) {
        $first = $fetcher($query);
        Assert::assertSame(dataFetcherPaginationDriverRows($db, [['value' => 1]]), $first->results);
        expect($first->hasNextPage)->toBeTrue();
        expect($first->totalCount)->toBe($query instanceof CountedPage ? 3 : null);
    }
    expect($fetcher(new Page(1, 2))->hasNextPage)->toBeFalse();
});

it('database manager preserves bound union parameters across repeated reads', function (): void {
    $db = DatabaseFixture::database();
    foreach ([[4, 2, false], [5, 3, true], [4, 2, false]] as [$upperBound, $total, $hasNext]) {
        $source = $db->select('id')
            ->from(new Fragment('(SELECT 1 AS id UNION ALL SELECT 2) AS first_items'))
            ->where('id', '>', 1)
            ->unionAll(new Fragment(
                'SELECT id FROM (SELECT 3 AS id UNION ALL SELECT 4) AS second_items WHERE id < ?',
                $upperBound,
            ))->orderBy('id');
        Assert::assertSame(dataFetcherPaginationDriverRows($db, [['id' => 3]]), (clone $source)->limit(1)->offset(1)->fetchAll());
        $fetcher = new PaginationFetcher($db, $source);
        foreach ([new Page(1, 1), new CountedPage(1, 1)] as $query) {
            $page = $fetcher($query);
            Assert::assertSame(dataFetcherPaginationDriverRows($db, [['id' => 3]]), $page->results);
            expect($page->hasNextPage)->toBe($hasNext, sprintf('upperBound=%d, query=%s', $upperBound, $query::class));
            expect($page->totalCount)->toBe($query instanceof CountedPage ? $total : null);
        }
    }
});

it('page flags agree with and without an exposed total', function (int $limit, int $offset, array $expected, bool $hasNext, bool $customFetch = false): void {
    $db = DatabaseFixture::database();
    $source = $db->select('category')->from(new Fragment(
        "(SELECT 'a' AS category UNION ALL SELECT 'a' UNION ALL SELECT 'b' UNION ALL SELECT 'c') AS items",
    ))->distinct()->orderBy('category');
    $fetcher = $customFetch ? new CustomPaginationFetcher($db, $source) : new PaginationFetcher($db, $source);
    foreach ([new Page($limit, $offset), new CountedPage($limit, $offset)] as $query) {
        $page = $fetcher($query);
        expect($page->results)->toBe($expected);
        expect($page->hasNextPage)->toBe($hasNext);
        expect($page->totalCount)->toBe($query instanceof CountedPage ? 3 : null);
    }
})->with(static function (): iterable {
    yield 'first page' => [2, 0, [['category' => 'a'], ['category' => 'b']], true];
    yield 'partial last page' => [2, 2, [['category' => 'c']], false];
    yield 'full last page' => [3, 0, [['category' => 'a'], ['category' => 'b'], ['category' => 'c']], false];
    yield 'past the end' => [2, 5, [], false];
    yield 'large limit' => [PHP_INT_MAX, 1, [['category' => 'b'], ['category' => 'c']], false];
    yield 'large offset' => [2, PHP_INT_MAX, [], false];
    yield 'custom fetch with next page' => [2, 0, [['category' => 'a'], ['category' => 'b']], true, true];
    yield 'custom fetch with large limit' => [PHP_INT_MAX, 1, [['category' => 'b'], ['category' => 'c']], false, true];
    yield 'custom fetch with large offset' => [2, PHP_INT_MAX, [], false, true];
});

it('next page probe stops when the next page is known', function (bool $distinct): void {
    $db = DatabaseFixture::database();
    $integerType = $db->getType() === 'MySQL' ? 'SIGNED' : 'BIGINT';
    $expression = "abs(CASE WHEN id < 3 THEN id ELSE CAST('-9223372036854775808' AS {$integerType}) END)";
    if ($distinct && $db->getType() === 'Postgres') {
        // DISTINCT may require evaluating all projected rows before LIMIT.
        // PostgreSQL does not promise SQLite/MySQL's short-circuit behavior.
        Assert::markTestSkipped('PostgreSQL DISTINCT may evaluate the full projection before LIMIT.');
    }
    $source = $db->select(new Fragment($distinct ? $expression . ' AS value' : 'id AS value'))
        ->from(new Fragment('(SELECT 1 AS id UNION ALL SELECT 2 UNION ALL SELECT 3) AS items'));
    if ($distinct) {
        $source->distinct();
    } else {
        // Bound the literal source so predicate pushdown cannot evaluate later UNION arms.
        $items = $db->select('id')->from(new Fragment(
            '(SELECT 1 AS id UNION ALL SELECT 2 UNION ALL SELECT 3) AS source_items',
        ))->limit(3)->orderBy('id');
        $source = $db->select(new Fragment('id AS value'))->from(new \Cycle\Database\Injection\SubQuery($items, 'items'));
        $source->where(new Fragment($expression), '>', 0);
    }

    $rawQuery = (clone $source)->limit(2);
    if ($distinct && $db->getType() === 'SQLServer') {
        // The bare DBAL's row-number fallback changes DISTINCT cardinality.
        // Use the projection-preserving ORDER BY required by SQL Server
        // before asserting that the optimizer can stop early.
        $rawQuery->orderBy(new Fragment('1'), null);
    }
    try {
        $raw = $rawQuery->fetchAll();
    } catch (\Cycle\Database\Exception\StatementException $e) {
        if ($distinct && $db->getType() === 'SQLServer' && str_contains($e->getMessage(), 'SQLSTATE[22003]')) {
            Assert::markTestSkipped('SQL Server evaluates the DISTINCT projection before the ordered page limit.');
        }
        throw $e;
    }
    // The bare DBAL may append its SQL Server fallback row-number column.
    // Verify the precondition without requiring DataFetcher's projection
    // preservation from the lower-level query builder.
    Assert::assertSame(
        array_column(dataFetcherPaginationDriverRows($db, [['value' => 1], ['value' => 2]]), 'value'),
        array_column($raw, 'value'),
    );

    $page = (new PaginationFetcher($db, $source))(new Page(1));

    Assert::assertSame(dataFetcherPaginationDriverRows($db, [['value' => 1]]), $page->results);
    expect($page->hasNextPage)->toBeTrue();
    expect($page->totalCount)->toBeNull();
})->with(static function (): iterable {
    yield 'distinct expression beyond the next row' => [true];
    yield 'filter expression beyond the next row' => [false];
});

it('configured my sql preserves parameterized select unions', function (): void {
    if (getenv('CYCLE_TEST_DB_DRIVER') !== 'mysql') {
        Assert::markTestSkipped('Set CYCLE_TEST_DB_DRIVER=mysql to test MySQL SELECT UNION syntax.');
    }
    $db = DatabaseFixture::database();
    $source = $db->select('id')
        ->from(new Fragment('(SELECT 1 AS id UNION ALL SELECT 2) AS first_items'))->where('id', '>', 1)
        ->unionAll($db->select('id')
            ->from(new Fragment('(SELECT 3 AS id UNION ALL SELECT 4) AS second_items'))->where('id', '<', 4))
        ->orderBy('id');
    Assert::assertSame(dataFetcherPaginationDriverRows($db, [['id' => 2]]), (clone $source)->limit(1)->offset(0)->fetchAll());
    $fetcher = new PaginationFetcher($db, $source);
    foreach ([new Page(1), new CountedPage(1)] as $query) {
        $page = $fetcher($query);
        Assert::assertSame(dataFetcherPaginationDriverRows($db, [['id' => 2]]), $page->results);
        expect($page->hasNextPage)->toBeTrue();
        expect($page->totalCount)->toBe($query instanceof CountedPage ? 2 : null);
    }
});

it('uses only necessary pagination queries on every supported database', function (): void {
    $db = DatabaseFixture::database();
    $driver = $db->getDriver(DatabaseInterface::READ);
    $db->query('SELECT 1')->close();
    $logger = new class extends \Psr\Log\AbstractLogger {
        /** @var list<string> */
        public array $queries = [];

        public function log($level, $message, array $context = []): void
        {
            if ($level === \Psr\Log\LogLevel::INFO && str_starts_with(ltrim((string) $message), 'SELECT')) {
                $this->queries[] = (string) $message;
            }
        }
    };
    $driver->setLogger($logger);
    $expectedId = $db->getType() === 'SQLServer' ? '1' : 1;
    $logger->queries = [];

    try {
        $source = $db->select('id', 'label AS category')->from(new Fragment(
            "(SELECT 1 AS id, 'a' AS label UNION ALL SELECT 2, 'b') AS items",
        ))->orderBy('id');
        $fetcher = new PaginationFetcher($db, $source);

        $page = $fetcher(new CountedPage(1));
        expect($page->results)->toBe([['id' => $expectedId, 'category' => 'a']]);
        expect($page->totalCount)->toBe(2);
        expect($page->hasNextPage)->toBeTrue();
        expect($logger->queries)->toHaveCount(2, 'Known projection width must not require metadata SQL.');

        $logger->queries = [];
        $page = $fetcher(new Page(1));
        expect($page->results)->toBe([['id' => $expectedId, 'category' => 'a']]);
        expect($page->hasNextPage)->toBeTrue();
        expect($logger->queries)->toHaveCount(2, 'An existence probe must not request metadata SQL.');

        foreach (['*', new Fragment('id, label')] as $projection) {
            $logger->queries = [];
            $source = $db->select($projection)->from(new Fragment(
                "(SELECT 1 AS id, 'a' AS label UNION ALL SELECT 2, 'b') AS items",
            ))->orderBy('id');
            $page = (new PaginationFetcher($db, $source))(new CountedPage(1));

            expect($page->results)->toBe([['id' => $expectedId, 'label' => 'a']]);
            expect($page->totalCount)->toBe(2);
            Assert::assertCount(
                in_array($db->getType(), ['MySQL', 'SQLServer'], true) ? 3 : 2,
                $logger->queries,
                'Unknown projection widths must retain the metadata fallback on relevant dialects.',
            );
        }
    } finally {
        $driver->setLogger(new \Psr\Log\NullLogger());
    }
});

it('preserves the projection and cardinality of unordered distinct SQL Server pages', function (): void {
    if (!in_array(getenv('CYCLE_TEST_DB_DRIVER'), ['sqlserver', 'mssql'], true)) {
        Assert::markTestSkipped('Set CYCLE_TEST_DB_DRIVER=sqlserver to test unordered SQL Server pagination.');
    }

    $db = DatabaseFixture::database();
    $source = $db->select('category')->from(new Fragment(
        "(SELECT 'one' AS category UNION ALL SELECT 'one' UNION ALL SELECT 'two') AS items",
    ))->distinct();
    $fetcher = new PaginationFetcher($db, $source);

    foreach ([new Page(1), new CountedPage(1)] as $query) {
        $first = $fetcher($query);
        expect($first->results)->toBe([['category' => 'one']]);
        expect($first->hasNextPage)->toBeTrue();
        expect($first->totalCount)->toBe($query instanceof CountedPage ? 2 : null);
    }

    $last = $fetcher(new Page(1, 1));
    expect($last->results)->toBe([['category' => 'two']]);
    expect($last->hasNextPage)->toBeFalse();
});

it('does not expose technical columns on unordered SQL Server pages', function (): void {
    if (!in_array(getenv('CYCLE_TEST_DB_DRIVER'), ['sqlserver', 'mssql'], true)) {
        Assert::markTestSkipped('This scenario requires SQL Server.');
    }

    $db = DatabaseFixture::database();
    $source = $db->select('id')->from(new Fragment('(SELECT 7 AS id UNION ALL SELECT 8) AS items'));
    $fetcher = new PaginationFetcher($db, $source);

    foreach ([new Page(2), new CountedPage(2)] as $query) {
        $page = $fetcher($query);
        expect($page->results)->toHaveCount(2);
        foreach ($page->results as $row) {
            expect(array_keys($row))->toBe(['id']);
        }
        expect(array_column($page->results, 'id'))->toEqualCanonicalizing([7, 8]);
        expect($page->hasNextPage)->toBeFalse();
        expect($page->totalCount)->toBe($query instanceof CountedPage ? 2 : null);
    }
});

it('direct fetch rejects invalid pagination before reading rows', function (?int $count, int $limit, int $offset): void {
    $fetcher = new DirectRowsPaginationFetcher($this->createStub(DatabaseInterface::class));
    $rows = (static function (): \Generator {
        throw new \LogicException('Invalid pagination must not consume rows.');
        yield [];
    })();

    $this->expectException(\InvalidArgumentException::class);
    $fetcher($rows, $count, new Page($limit, $offset));
})->with(static function (): iterable {
    foreach ([null, 1] as $count) {
        yield [$count, 0, 0];
        yield [$count, -1, 0];
        yield [$count, 1, -1];
    }
});

class Page implements PaginableInterface
{
    public function __construct(public int $limit = 10, public int $offset = 0) {}
}
final class CountedPage extends Page implements RequiresTotalCountInterface {}

final class PaginationFetcher extends DataFetcher
{
    protected bool $autoMapToCamelCase = false;
    public function __construct(DatabaseInterface $db, private SelectQuery $source) { parent::__construct($db); }
    public function __invoke(PaginableInterface $query): Paginator { return $this->doFetch($query); }
    protected function select(?object $query): SelectQuery { return $this->applyFilters(clone $this->source, $query); }
}

final class CustomPaginationFetcher extends DataFetcher
{
    protected bool $autoMapToCamelCase = false;
    public function __construct(DatabaseInterface $db, private SelectQuery $source) { parent::__construct($db); }
    public function __invoke(PaginableInterface $query): Paginator
    {
        $select = $this->applyFilters(clone $this->source, $query);
        return $this->fetchResults($select, $query);
    }
}

final class ResultTransformingPaginationFetcher extends DataFetcher
{
    public ?\Closure $beforeResults = null;

    public function __construct(DatabaseInterface $db, private SelectQuery $source, private bool $materialize = false) { parent::__construct($db); }
    public function __invoke(PaginableInterface $query): Paginator { return $this->doFetch($query); }
    protected function select(?object $query): SelectQuery { return $this->applyFilters(clone $this->source, $query); }

    public function fetchDirect(SelectQuery $select, PaginableInterface $query): Paginator
    {
        return parent::fetchResults($select, $query);
    }

    protected function fetchResults(iterable $rows, ?object $query = null, ?FetchMetadata $metadata = null): iterable|Paginator
    {
        if ($this->materialize) { $rows = iterator_to_array($rows); }
        ($this->beforeResults)?->__invoke($query);
        $page = parent::fetchResults($rows, $query, $metadata);
        return new Paginator(
            array_map(static fn (array $row): array => ['label' => 'item ' . $row['id']], $page->results),
            $page->limit,
            $page->offset,
            $page->totalCount,
            $page->hasNextPage,
        );
    }
}


final class DirectRowsPaginationFetcher extends DataFetcher
{
    public function __invoke(iterable $rows, ?int $count, PaginableInterface $query): Paginator
    {
        return $this->fetchResults($rows, $query, new FetchMetadata(totalCount: $count));
    }
}

it('binds projection parameters before the source and predicate on every page and count', function (): void {
    $db = DatabaseFixture::database();
    $type = $db->getType() === 'MySQL' ? 'SIGNED' : 'INTEGER';
    $source = $db->select(new Fragment('x - ? AS y', 2))
        ->from(new Fragment("(SELECT CAST(? AS $type) AS x) AS items", 7))
        ->where('x', '>', 3)
        ->orderBy('y');

    foreach ([new CountedPage(1), new Page(1), new CountedPage(1, 1)] as $query) {
        $page = (new PaginationFetcher($db, $source))($query);
        expect(array_map('intval', array_column($page->results, 'y')))->toBe($query->offset ? [] : [5])
            ->and($page->hasNextPage)->toBeFalse()
            ->and($page->totalCount)->toBe($query instanceof CountedPage ? 1 : null);
    }
});

it('keeps the original page bounds when a result callback changes the query', function (): void {
    $db = DatabaseFixture::database();
    $source = $db->select('id')->from(new Fragment('(SELECT 7 AS id UNION ALL SELECT 8) AS items'))->orderBy('id');
    $fetch = new ResultTransformingPaginationFetcher($db, $source, true);
    $fetch->beforeResults = static function (Page $page): void {
        $page->limit = 2;
        $page->offset = 1;
    };

    foreach ([new Page(1), new CountedPage(1)] as $query) {
        $page = $fetch($query);
        expect($page->results)->toBe([['label' => 'item 7']])
            ->and($page->offset)->toBe(0)
            ->and($page->limit)->toBe(1)
            ->and($page->hasNextPage)->toBeTrue();
    }
});

it('preserves expanded parameters and nested select scopes in SQL order', function (): void {
    $db = DatabaseFixture::database();
    $type = $db->getType() === 'MySQL' ? 'SIGNED' : 'INTEGER';
    $inner = $db->select(new Fragment('x - ? AS y', 2))
        ->from(new Fragment("(SELECT CAST(? AS $type) AS x, CAST(? AS $type) AS z) AS items", [7, 4]))
        ->where('z', '=', 4);
    $outer = $db->select(new Fragment('y - ? AS answer', 1))
        ->from(new \Cycle\Database\Injection\SubQuery($inner, 'derived'))
        ->where('y', '>', 3);
    expect((int) $outer->fetchAll()[0]['answer'])->toBe(4);
    $page = (new PaginationFetcher($db, $outer))(new CountedPage(1));
    expect($page->totalCount)->toBe(1)
        ->and((int) $page->results[0]['answer'])->toBe(4);
});

it('orders mixed select parameters with an externally supplied native DBAL driver', function (): void {
    $driver = \Cycle\Database\Driver\SQLite\SQLiteDriver::create(
        new \Cycle\Database\Config\SQLiteDriverConfig(new \Cycle\Database\Config\SQLite\MemoryConnectionConfig()),
    );
    $db = new \Cycle\Database\Database('native', '', $driver);
    $source = $db->select(new Fragment('x - ? AS y', 2))
        ->from(new Fragment('(SELECT CAST(? AS INTEGER) AS x) AS items', 7))->where('x', '>', 3);
    $materialized = (clone $source)->columns([new Fragment('x - ? AS id', 2)]);
    $page = (new ResultTransformingPaginationFetcher($db, $materialized, true))(new CountedPage(1));
    expect($page->results)->toBe([['label' => 'item 5']]);
    foreach ([new CountedPage(1), new Page(1)] as $query) {
        $page = (new PaginationFetcher($db, $source))($query);
        expect($page->results)->toBe([['y' => 5]])
            ->and($page->totalCount)->toBe($query instanceof CountedPage ? 1 : null);
    }
});

it('keeps the same nested WHERE bindings in the page and its total on a native driver', function (bool $cache): void {
    $driver = \Cycle\Database\Driver\SQLite\SQLiteDriver::create(
        new \Cycle\Database\Config\SQLiteDriverConfig(queryCache: $cache),
    );
    $db = new \Cycle\Database\Database('native', '', $driver);
    $db->execute('CREATE TABLE candidates (id INTEGER PRIMARY KEY)');
    $db->execute('INSERT INTO candidates VALUES (5)');
    $inner = $db->select(new Fragment('x - ? AS y', 2))
        ->from(new Fragment('(SELECT CAST(? AS INTEGER) AS x) AS items', 7));
    $source = $db->select('id')->from('candidates')->where('id', 'IN', $inner);
    $fetch = new PaginationFetcher($db, $source);

    $page = $fetch(new CountedPage(1));
    expect($page->totalCount)->toBe(1)
        ->and($page->results)->toBe([['id' => 5]]);

    $db->execute('INSERT INTO candidates VALUES (-5)');
    expect($fetch(new Page(1))->results)->toBe([['id' => 5]])
        ->and((new ResultTransformingPaginationFetcher($db, $source, true))(new CountedPage(1))->results)
        ->toBe([['label' => 'item 5']]);
})->with([false, true]);
