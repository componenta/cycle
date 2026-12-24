<?php

declare(strict_types=1);

namespace Componenta\Cycle\Tests;

use Componenta\Cycle\FilterInterface;
use Componenta\Cycle\Filter\BetweenFilter;
use Componenta\Cycle\Filter\BooleanFilter;
use Componenta\Cycle\Filter\ComparisonFilter;
use Componenta\Cycle\Filter\DateFilter;
use Componenta\Cycle\Filter\DateRangeFilter;
use Componenta\Cycle\Filter\DateTimeBetweenFilter;
use Componenta\Cycle\Filter\DateTimeFilter;
use Componenta\Cycle\Filter\Direction;
use Componenta\Cycle\Filter\InFilter;
use Componenta\Cycle\Filter\LikeFilter;
use Componenta\Cycle\Filter\LikeMode;
use Componenta\Cycle\Filter\LimitFilter;
use Componenta\Cycle\Filter\NotInFilter;
use Componenta\Cycle\Filter\NotNullFilter;
use Componenta\Cycle\Filter\NullFilter;
use Componenta\Cycle\Filter\OffsetFilter;
use Componenta\Cycle\Filter\OrderFilter;
use Componenta\Cycle\Filter\PaginationFilter;
use Componenta\Cycle\Filter\SearchFilter;
use Componenta\Cycle\Filter\SoftDeleteFilter;
use Componenta\Cycle\Query\PaginableInterface;
use Componenta\Cycle\Query\SortableInterface;
use Componenta\Cycle\Tests\Support\DatabaseFixture;
use Cycle\Database\DatabaseInterface;
use Cycle\Database\Injection\Fragment;
use Cycle\Database\Injection\SubQuery;
use Cycle\Database\Query\SelectQuery;
use DateTimeImmutable;

require_once __DIR__ . '/Support/DatabaseFixture.php';

function predicateFilterQuery(DatabaseInterface $db): SelectQuery
{
    $boolean = match ($db->getType()) {
        'Postgres' => ['TRUE', 'FALSE', 'CAST(NULL AS BOOLEAN)'],
        'SQLServer' => ['CAST(1 AS BIT)', 'CAST(0 AS BIT)', 'CAST(NULL AS BIT)'],
        default => ['1', '0', 'NULL'],
    };
    [$yes, $no, $unknown] = $boolean;
    $dateType = match ($db->getType()) {
        'Postgres' => 'TIMESTAMP',
        'SQLServer' => 'DATETIME2',
        'MySQL' => 'DATETIME',
        default => 'TEXT',
    };

    return $db->select('id')->from(new Fragment(
        "(SELECT 1 AS id, 10 AS amount, 'alpha' AS label, $yes AS active, "
        . "CAST('2025-01-01 00:00:00' AS $dateType) AS created_at, CAST(NULL AS $dateType) AS deleted_at "
        . "UNION ALL SELECT 2, 20, 'alphabet', $no, CAST('2025-01-02 00:00:00' AS $dateType), CAST('2025-01-03 00:00:00' AS $dateType) "
        . "UNION ALL SELECT 3, 30, 'beta', $yes, CAST('2025-01-03 00:00:00' AS $dateType), NULL "
        . "UNION ALL SELECT 4, NULL, NULL, $unknown, CAST(NULL AS $dateType), NULL) AS records",
    ));
}

it('wraps a LIKE pattern without changing its case or existing wildcards', function (LikeMode $mode, string $pattern): void {
    expect($mode->pattern('A_%b'))->toBe($pattern);
})->with([
    'contains' => [LikeMode::Contains, '%A_%b%'],
    'prefix' => [LikeMode::StartsWith, 'A_%b%'],
    'suffix' => [LikeMode::EndsWith, '%A_%b'],
    'exact' => [LikeMode::Exact, 'A_%b'],
]);

it('returns the correct rows for each public predicate filter', function (FilterInterface $filter, array $expected): void {
    $query = predicateFilterQuery(DatabaseFixture::database())->orderBy('id');

    $rows = $filter->apply($query)->fetchAll();

    expect(array_map('intval', array_column($rows, 'id')))->toBe($expected);

    foreach ([[1, 2], [2, 3]] as $ids) {
        $either = predicateFilterQuery(DatabaseFixture::database())
            ->where('id', $ids[0])->orWhere('id', $ids[1])->orderBy('id');
        expect(array_map('intval', array_column($filter->apply($either)->fetchAll(), 'id')))
            ->toBe(array_values(array_intersect($ids, $expected)));
    }
})->with(static function (): iterable {
    yield 'inclusive between' => [new BetweenFilter('amount', 10, 20), [1, 2]];
    yield 'no dates' => [new DateFilter([]), []];
    yield 'empty list of dates' => [new DateFilter(['dates' => []]), []];
    yield 'date from' => [new DateFilter(['from' => '2025-01-02']), [2, 3]];
    yield 'search' => [new SearchFilter(['label'], 'beta'), [3]];
    yield 'calendar date' => [new DateTimeFilter('created_at', new DateTimeImmutable('2025-01-02')), [2]];
    yield 'calendar range' => [
        new DateTimeBetweenFilter('created_at', new DateTimeImmutable('2025-01-02'), new DateTimeImmutable('2025-01-03')),
        [2, 3],
    ];
    yield 'equal' => [new ComparisonFilter('amount', 20), [2]];
    yield 'not equal' => [new ComparisonFilter('amount', 20, '!='), [1, 3]];
    yield 'alternative not equal' => [new ComparisonFilter('amount', 20, '<>'), [1, 3]];
    yield 'less' => [new ComparisonFilter('amount', 20, '<'), [1]];
    yield 'less or equal' => [new ComparisonFilter('amount', 20, '<='), [1, 2]];
    yield 'greater' => [new ComparisonFilter('amount', 20, '>'), [3]];
    yield 'greater or equal' => [new ComparisonFilter('amount', 20, '>='), [2, 3]];
    yield 'boolean true' => [new BooleanFilter('active', true), [1, 3]];
    yield 'boolean false' => [new BooleanFilter('active', false), [2]];
    yield 'in' => [new InFilter('amount', [10, 30]), [1, 3]];
    yield 'not in' => [new NotInFilter('amount', [10, 30]), [2]];
    yield 'in with explicit parameter' => [new InFilter('amount', [new \Cycle\Database\Injection\Parameter(10, \PDO::PARAM_INT), 30]), [1, 3]];
    yield 'in with null' => [new InFilter('amount', [10, null]), [1]];
    yield 'not in with null' => [new NotInFilter('amount', [10, null]), []];
    yield 'in with mixed bound expression' => [
        new InFilter('amount', [10, new Fragment('CAST(? AS DECIMAL(10,0)) + CAST(? AS DECIMAL(10,0))', 15, 15)]),
        [1, 3],
    ];
    yield 'not in with mixed bound expression' => [
        new NotInFilter('amount', [10, new Fragment('CAST(? AS DECIMAL(10,0)) + CAST(? AS DECIMAL(10,0))', 15, 15)]),
        [2],
    ];
    yield 'null' => [new NullFilter('amount'), [4]];
    yield 'not null' => [new NotNullFilter('amount'), [1, 2, 3]];
    yield 'active by default' => [new SoftDeleteFilter(), [1, 3, 4]];
    yield 'deleted by default' => [new SoftDeleteFilter(onlyActive: false), [2]];
    yield 'active records' => [new SoftDeleteFilter('deleted_at'), [1, 3, 4]];
    yield 'deleted records' => [new SoftDeleteFilter('deleted_at', false), [2]];
    yield 'like exact' => [new LikeFilter('label', 'alpha', LikeMode::Exact), [1]];
    yield 'like exact with wildcards' => [new LikeFilter('label', 'a_p%', LikeMode::Exact), [1, 2]];
    yield 'like prefix' => [new LikeFilter('label', 'alpha', LikeMode::StartsWith), [1, 2]];
    yield 'like suffix' => [new LikeFilter('label', 'beta', LikeMode::EndsWith), [3]];
    yield 'like contains' => [new LikeFilter('label', 'pha'), [1, 2]];
    yield 'bound search text' => [new LikeFilter('label', "' OR 1=1 --", LikeMode::Exact), []];
    yield 'date range' => [
        new DateRangeFilter('created_at', new DateTimeImmutable('2025-01-01'), new DateTimeImmutable('2025-01-02')),
        [1, 2],
    ];
    yield 'date range from' => [new DateRangeFilter('created_at', new DateTimeImmutable('2025-01-02')), [2, 3]];
    yield 'date range to' => [new DateRangeFilter('created_at', to: new DateTimeImmutable('2025-01-02')), [1, 2]];
});

it('applies pagination and ordering filters to real query results', function (array $filters, array $expected): void {
    $query = predicateFilterQuery(DatabaseFixture::database());
    foreach ($filters as $filter) {
        $query = $filter->apply($query);
    }

    expect(array_map('intval', array_column($query->fetchAll(), 'id')))->toBe($expected);
})->with(static function (): iterable {
    $asc = new OrderFilter(['id' => Direction::ASC]);
    $desc = new OrderFilter(['id' => Direction::DESC]);
    yield 'ascending' => [[$asc], [1, 2, 3, 4]];
    yield 'descending' => [[$desc], [4, 3, 2, 1]];
    yield 'limit' => [[$asc, new LimitFilter(2)], [1, 2]];
    yield 'offset' => [[$asc, new OffsetFilter(2)], [3, 4]];
    yield 'pagination' => [[$desc, new PaginationFilter(2, 1)], [3, 2]];
    yield 'past the end' => [[$asc, new PaginationFilter(2, 4)], []];
    yield 'pagination factory' => [[$asc, PaginationFilter::fromPaginable(new class implements PaginableInterface {
        public int $limit = 2;
        public int $offset = 1;
    })], [2, 3]];
    yield 'ordering factory' => [[OrderFilter::fromSortable(new class implements SortableInterface {
        public ?array $orderBy = ['id' => Direction::DESC];
    })], [4, 3, 2, 1]];
});

it('rejects unsupported inputs at the filter constructor boundary', function (string $filter, array $arguments): void {
    expect(fn () => new $filter(...$arguments))->toThrow(\InvalidArgumentException::class);
})->with([
    'invalid comparison operator' => [ComparisonFilter::class, ['amount', 10, 'OR']],
    'non-scalar comparison value' => [ComparisonFilter::class, ['amount', [10]]],
    'empty in' => [InFilter::class, ['amount', []]],
    'empty not in' => [NotInFilter::class, ['amount', []]],
    'empty pattern' => [LikeFilter::class, ['label', '']],
    'no date boundaries' => [DateRangeFilter::class, ['created_at']],
    'negative offset' => [OffsetFilter::class, [-1]],
    'invalid sort direction' => [OrderFilter::class, [['id' => 'DESC']]],
    'unnamed sort column' => [OrderFilter::class, [[Direction::ASC]]],
]);

it('keeps derived aliases unprefixed in predicates and sorting', function (): void {
    $db = DatabaseFixture::database()->withPrefix('tenant_');
    $source = predicateFilterQuery($db)->columns(['id', 'amount', 'created_at', 'deleted_at', 'label', 'active']);
    $query = $db->select('id')->from(new SubQuery($source, 'items'));
    $day = new DateTimeImmutable('2025-01-01', new \DateTimeZone('UTC'));
    $filters = [
        new ComparisonFilter('items.id', 1, '>='),
        new BetweenFilter('items.amount', 10, 30),
        new BooleanFilter('items.active', true),
        new InFilter('items.id', [1, 2, 3]),
        new NotInFilter('items.id', [4]),
        new LikeFilter('items.label', 'a'),
        new NullFilter('items.deleted_at'),
        new NotNullFilter('items.created_at'),
        new SoftDeleteFilter('items.deleted_at'),
        new DateRangeFilter('items.created_at', $day),
        new DateFilter(['from' => '2025-01-01', 'to' => '2025-01-04'], 'items.created_at'),
        new OrderFilter(['items.id' => Direction::DESC]),
    ];
    foreach ($filters as $filter) {
        $filter->apply($query);
    }
    expect(array_map('intval', array_column($query->fetchAll(), 'id')))->toBe([3, 1]);
});

it('matches only the requested UTC instant including fractional seconds', function (): void {
    $db = DatabaseFixture::database();
    $type = match ($db->getType()) {
        'Postgres' => 'TIMESTAMP(6)',
        'MySQL' => 'DATETIME(6)',
        'SQLServer' => 'DATETIME2(6)',
        default => 'TEXT',
    };
    $tables = new DatabaseFixture($db);
    try {
        $tables->table('cycle_test_instants', "id INTEGER, moment $type");
        $db->execute("INSERT INTO cycle_test_instants VALUES
            (1, '2026-03-14 22:23:34'), (2, '2026-03-14 22:23:34.125000'),
            (3, '2026-03-14 22:23:34.000000'), (4, '2026-03-14 22:23:34.125001')");
        $read = static function (DateRangeFilter $filter) use ($db): array {
            $query = $db->select('id')->from('cycle_test_instants')->orderBy('id');
            return array_map('intval', array_column($filter->apply($query)->fetchAll(), 'id'));
        };
        $whole = new DateTimeImmutable('2026-03-14 22:23:34Z');
        $fraction = new DateTimeImmutable('2026-03-15 01:23:34.125000+03:00');
        expect($read(new DateRangeFilter('moment', $fraction, $fraction)))->toBe([2])
            ->and($read(new DateRangeFilter('moment', $whole, $whole)))->toBe([1, 3])
            ->and($read(new DateRangeFilter('moment', $fraction)))->toBe([2, 4])
            ->and($read(new DateRangeFilter('moment', to: $fraction)))->toBe([1, 2, 3]);
    } finally {
        $tables->cleanup();
    }
});
