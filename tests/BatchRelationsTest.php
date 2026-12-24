<?php

declare(strict_types=1);

namespace Componenta\Cycle\Tests;

use Componenta\Cycle\DataFetcher;
use Componenta\Cycle\FetchMetadata;
use Componenta\Cycle\Tests\Support\DatabaseFixture;
use Cycle\Database\DatabaseInterface;
use Cycle\Database\Query\SelectQuery;

require_once __DIR__ . '/Support/DatabaseFixture.php';

it('belongs to preserves custom naming and row specific transformation', function (): void {
    $db = DatabaseFixture::database(false);
    $db->execute('CREATE TABLE records (id INTEGER, owner_id INTEGER)');
    $db->execute('CREATE TABLE owners (id INTEGER, name TEXT)');
    $db->execute("INSERT INTO records VALUES (1, 7), (2, 7), (3, NULL)");
    $db->execute("INSERT INTO owners VALUES (7, 'Alice')");

    $logger = new RelationQueryLogger();
    $db->getDriver(DatabaseInterface::READ)->setLogger($logger);
    $fetcher = new CustomRelationNamingFetcher($db);
    expect($fetcher())->toBe([
        ['custom_id' => 1, 'custom_owner_id' => 7, 'custom_owner' => 'Alice'],
        ['custom_id' => 2, 'custom_owner_id' => 7, 'custom_owner' => 'Alice'],
        ['custom_id' => 3, 'custom_owner_id' => null, 'custom_owner' => null],
    ]);
    expect($fetcher->transformed)->toBe(2);
    expect($logger->queries)->toHaveCount(2, 'Repeated foreign keys must be queried only once.');
});

it('keeps compound relation names in snake case unless a result key is explicit', function (): void {
    $db = DatabaseFixture::database(false);
    $db->execute("CREATE TABLE owners AS SELECT 7 AS id, 'Alice' AS name");
    $fetch = new class($db) extends DataFetcher {
        protected bool $autoMapToCamelCase = false;

        public function __invoke(?string $key = null): iterable
        {
            return $this->fetchResults([['team_lead_id' => 7]], (object) ['key' => $key]);
        }

        protected function relationColumns(?object $query): array
        {
            return [];
        }

        protected function loadRelations(array &$results, array $rows, ?object $query): void
        {
            $this->batchBelongsTo($results, $rows, 'team_lead_id', 'owners', resultKey: $query->key);
        }
    };

    $owner = ['id' => 7, 'name' => 'Alice'];
    expect($fetch())->toBe([['team_lead_id' => 7, 'team_lead' => $owner]])
        ->and($fetch('boss'))->toBe([['team_lead_id' => 7, 'boss' => $owner]]);
});

it('loads all relations without exposing the private keys in a partial selection', function (bool $materialize): void {
    $db = DatabaseFixture::database(false);
    $db->execute('CREATE TABLE records (id INTEGER, owner_id INTEGER, title TEXT)');
    $db->execute("INSERT INTO records VALUES (1, 7, 'one'), (2, NULL, 'two')");
    $db->execute('CREATE TABLE owners AS SELECT 7 AS id');
    $db->execute('CREATE TABLE children AS SELECT 8 AS id, 1 AS record_id');
    $db->execute('CREATE TABLE tags AS SELECT 9 AS id');
    $db->execute('CREATE TABLE record_tags AS SELECT 1 AS record_id, 9 AS tag_id');

    $fetch = new BatchRecordsFetcher($db);
    $fetch->materialize = $materialize;
    $fetch->projection = ['title' => 'title', 'id' => 'id', 'records.title' => 'records.title', 'records.id' => 'records.id'];
    $query = new class implements \Componenta\Cycle\Query\SelectableInterface, \Componenta\Cycle\Query\PaginableInterface {
        public int $limit = 2;
        public int $offset = 0;
        public ?array $columns = ['title'];
    };
    $page = $fetch($query);
    expect($page->hasNextPage)->toBeFalse()
        ->and($page->results)->toBe([
            ['title' => 'one', 'owner' => ['id' => 7], 'children' => [['id' => 8, 'record_id' => 1]], 'tags' => [['id' => 9]]],
            ['title' => 'two', 'owner' => null, 'children' => [], 'tags' => []],
        ]);
    $query->columns = ['id', 'title'];
    expect(array_keys($fetch($query)->results[0]))->toBe(['id', 'title', 'owner', 'children', 'tags']);
    $query->columns = ['records.id', 'records.title'];
    expect(array_keys($fetch($query)->results[0]))->toBe(['id', 'title', 'owner', 'children', 'tags']);
})->with(['streamed' => [false], 'materialized' => [true]]);

it('attaches all relation types to object projections with missing and present keys', function (): void {
    $db = DatabaseFixture::database(false);
    $db->execute('CREATE TABLE records AS SELECT 1 AS id, 7 AS owner_id UNION ALL SELECT 2, NULL');
    $db->execute('CREATE TABLE owners AS SELECT 7 AS id');
    $db->execute('CREATE TABLE children AS SELECT 8 AS id, 1 AS record_id');
    $db->execute('CREATE TABLE tags AS SELECT 9 AS id');
    $db->execute('CREATE TABLE record_tags AS SELECT 1 AS record_id, 9 AS tag_id');

    $fetch = new class($db) extends BatchRecordsFetcher {
        protected function fetchRow(array $row, ?object $query, array $valueMappers): object
        {
            return (object) parent::fetchRow($row, $query, $valueMappers);
        }
    };

    [$present, $absent] = $fetch();
    expect($present->owner)->toBe(['id' => 7])
        ->and($present->children)->toBe([['id' => 8, 'record_id' => 1]])
        ->and($present->tags)->toBe([['id' => 9]])
        ->and((array) $absent)->toBe(['id' => 2, 'ownerId' => null, 'owner' => null, 'children' => [], 'tags' => []]);
});

it('loads all relation types across large batches', function (): void {
    $db = DatabaseFixture::database(false);

    $db->execute('CREATE TABLE records (id INTEGER, owner_id INTEGER)');
    $db->execute('CREATE TABLE owners (id INTEGER)');
    $db->execute('CREATE TABLE children (id INTEGER, record_id INTEGER)');
    $db->execute('CREATE TABLE tags (id INTEGER)');
    $db->execute('CREATE TABLE record_tags (record_id INTEGER, tag_id INTEGER)');

    $sequence = 'WITH RECURSIVE seq(i) AS (SELECT 1 UNION ALL SELECT i + 1 FROM seq WHERE i < 1101) ';
    $db->execute($sequence . 'INSERT INTO records SELECT i, i FROM seq');
    $db->execute($sequence . 'INSERT INTO owners SELECT i FROM seq');
    $db->execute($sequence . 'INSERT INTO children SELECT i, i FROM seq');
    $db->execute($sequence . 'INSERT INTO tags SELECT i FROM seq');
    $db->execute($sequence . 'INSERT INTO record_tags SELECT i, i FROM seq');
    $db->execute('INSERT INTO records VALUES (1102, NULL)');

    $logger = new RelationQueryLogger();
    $db->getDriver(DatabaseInterface::READ)->setLogger($logger);
    $rows = (new BatchRecordsFetcher($db))();

    expect($rows)->toHaveCount(1102);
    expect($logger->queries)->toHaveCount(10, 'One root query and three bounded queries per relation type.');
    foreach (array_slice($rows, 0, 1101) as $index => $row) {
        $id = $index + 1;
        expect($row)->toBe([
            'id' => $id,
            'ownerId' => $id,
            'owner' => ['id' => $id],
            'children' => [['id' => $id, 'record_id' => $id]],
            'tags' => [['id' => $id]],
        ]);
    }
    expect($rows[1101])->toBe([
        'id' => 1102, 'ownerId' => null, 'owner' => null, 'children' => [], 'tags' => [],
    ]);
});

it('no related queries are executed without any usable keys', function (): void {
    $db = DatabaseFixture::database(false);
    $db->execute('CREATE TABLE records (id INTEGER, owner_id INTEGER)');
    $db->execute('INSERT INTO records VALUES (NULL, NULL)');

    // Deliberately do not create the related tables: an unnecessary query
    // would fail as well as exceed the query budget.
    $logger = new RelationQueryLogger();
    $db->getDriver(DatabaseInterface::READ)->setLogger($logger);

    expect((new BatchRecordsFetcher($db))())->toBe([
        ['id' => null, 'ownerId' => null, 'owner' => null, 'children' => [], 'tags' => []],
    ]);
    expect($logger->queries)->toHaveCount(1);
});

it('preserves the storage type of integer keys in all batched relations', function (): void {
    $db = DatabaseFixture::database(false);

    // No declared affinity: SQLite must compare bound integer values as
    // integers, not text. Zero and negative keys are both valid identifiers.
    $db->execute('CREATE TABLE records (id, owner_id)');
    $db->execute('CREATE TABLE owners (id)');
    $db->execute('CREATE TABLE children (id, record_id)');
    $db->execute('CREATE TABLE tags (id)');
    $db->execute('CREATE TABLE record_tags (record_id, tag_id)');
    $db->execute('INSERT INTO records VALUES (-1, 7), (0, 7), (1, NULL)');
    $db->execute('INSERT INTO owners VALUES (7)');
    $db->execute('INSERT INTO children VALUES (8, -1), (9, 0)');
    $db->execute('INSERT INTO tags VALUES (10), (11)');
    $db->execute('INSERT INTO record_tags VALUES (-1, 10), (0, 11)');

    $logger = new RelationQueryLogger();
    $db->getDriver(DatabaseInterface::READ)->setLogger($logger);

    expect((new BatchRecordsFetcher($db))())->toBe([
        [
            'id' => -1, 'ownerId' => 7,
            'owner' => ['id' => 7],
            'children' => [['id' => 8, 'record_id' => -1]],
            'tags' => [['id' => 10]],
        ],
        [
            'id' => 0, 'ownerId' => 7,
            'owner' => ['id' => 7],
            'children' => [['id' => 9, 'record_id' => 0]],
            'tags' => [['id' => 11]],
        ],
        [
            'id' => 1, 'ownerId' => null,
            'owner' => null,
            'children' => [],
            'tags' => [],
        ],
    ]);
    expect($logger->queries)->toHaveCount(4);
});

it('does not merge distinct integer and text relation keys in SQLite', function (): void {
    $db = DatabaseFixture::database(false);

    // SQLite's affinity-free columns distinguish the integer 1 from the text '1'.
    $db->execute('CREATE TABLE records (id, owner_id)');
    $db->execute('CREATE TABLE owners (id, label TEXT)');
    $db->execute('CREATE TABLE children (id, record_id)');
    $db->execute('CREATE TABLE tags (id)');
    $db->execute('CREATE TABLE record_tags (record_id, tag_id)');
    $db->execute("INSERT INTO records VALUES (1, 7), ('1', '7')");
    $db->execute("INSERT INTO owners VALUES (7, 'numeric'), ('7', 'text')");
    $db->execute("INSERT INTO children VALUES (8, 1), (9, '1')");
    $db->execute('INSERT INTO tags VALUES (10), (11)');
    $db->execute("INSERT INTO record_tags VALUES (1, 10), ('1', 11)");

    $logger = new RelationQueryLogger();
    $db->getDriver(DatabaseInterface::READ)->setLogger($logger);

    expect((new BatchRecordsFetcher($db))())->toBe([
        [
            'id' => 1, 'ownerId' => 7,
            'owner' => ['id' => 7, 'label' => 'numeric'],
            'children' => [['id' => 8, 'record_id' => 1]],
            'tags' => [['id' => 10]],
        ],
        [
            'id' => '1', 'ownerId' => '7',
            'owner' => ['id' => '7', 'label' => 'text'],
            'children' => [['id' => 9, 'record_id' => '1']],
            'tags' => [['id' => 11]],
        ],
    ]);
    // At most two bounded batches per relation, never a query per row.
    expect(count($logger->queries))->toBeLessThanOrEqual(7);
});

it('retains equivalent relation keys when SQLite applies column affinity', function (string $type, int|string $storedKey): void {
    $db = DatabaseFixture::database(false);

    // The parent columns preserve the original integer and text values.
    // The related columns, however, compare them as equivalent by affinity.
    $db->execute('CREATE TABLE records (id, owner_id)');
    $db->execute("CREATE TABLE owners (id $type, label TEXT)");
    $db->execute("CREATE TABLE children (id INTEGER, record_id $type)");
    $db->execute('CREATE TABLE tags (id INTEGER)');
    $db->execute("CREATE TABLE record_tags (record_id $type, tag_id INTEGER)");

    $db->execute("INSERT INTO records VALUES (1, 1), ('1', '1')");
    $db->execute("INSERT INTO owners VALUES (1, 'owner')");
    $db->execute('INSERT INTO children VALUES (8, 1)');
    $db->execute('INSERT INTO tags VALUES (10)');
    $db->execute('INSERT INTO record_tags VALUES (1, 10)');

    $logger = new RelationQueryLogger();
    $db->getDriver(DatabaseInterface::READ)->setLogger($logger);

    $expectedRelations = [
        'owner' => ['id' => $storedKey, 'label' => 'owner'],
        'children' => [['id' => 8, 'record_id' => $storedKey]],
        'tags' => [['id' => 10]],
    ];
    expect((new BatchRecordsFetcher($db))())->toBe([
        ['id' => 1, 'ownerId' => 1] + $expectedRelations,
        ['id' => '1', 'ownerId' => '1'] + $expectedRelations,
    ]);
    expect(count($logger->queries))->toBeLessThanOrEqual(7);
})->with([
    'integer affinity' => ['INTEGER', 1],
    'text affinity' => ['TEXT', '1'],
]);


it('uses database equality for textual and non-canonical relation keys', function (string $type, string $rootValues, string $ownerValues, string $childValues, string $pivotValues, array $expected): void {
    $db = DatabaseFixture::database(false);

    $db->execute('CREATE TABLE records (id, owner_id)');
    $db->execute("CREATE TABLE owners (id $type, label TEXT)");
    $db->execute("CREATE TABLE children (id INTEGER, record_id $type)");
    $db->execute('CREATE TABLE tags (id INTEGER)');
    $db->execute("CREATE TABLE record_tags (record_id $type, tag_id INTEGER)");
    $db->execute('INSERT INTO records VALUES ' . $rootValues);
    $db->execute('INSERT INTO owners VALUES ' . $ownerValues);
    $db->execute('INSERT INTO children VALUES ' . $childValues);
    $db->execute('INSERT INTO tags VALUES (10), (11)');
    $db->execute('INSERT INTO record_tags VALUES ' . $pivotValues);

    $logger = new RelationQueryLogger();
    $db->getDriver(DatabaseInterface::READ)->setLogger($logger);
    $results = (new BatchRecordsFetcher($db))();

    expect($results)->toHaveCount(count($expected));
    foreach ($results as $index => $result) {
        expect($result['id'])->toBe($expected[$index][0]);
        expect($result['owner']['label'] ?? null)->toBe($expected[$index][1]);
        expect(array_column($result['children'], 'id'))->toEqualCanonicalizing($expected[$index][2]);
        expect(array_column($result['tags'], 'id'))->toEqualCanonicalizing($expected[$index][3]);
    }
    expect($logger->queries)->toHaveCount(4);
})->with([
    'case insensitive and multiple matching rows' => [
        'TEXT COLLATE NOCASE',
        "('ABC', 'ABC'), ('abc', 'abc'), ('missing', 'missing')",
        "('abc', 'owner')",
        "(8, 'ABC'), (9, 'abc')",
        "('ABC', 10), ('abc', 11)",
        [['ABC', 'owner', [8, 9], [10, 11]], ['abc', 'owner', [8, 9], [10, 11]], ['missing', null, [], []]],
    ],
    'integer affinity with noncanonical strings' => [
        'INTEGER',
        "(1, 1), ('01', '01'), ('1', '1'), ('2', '2')",
        "(1, 'owner')",
        "(8, 1), (9, '01')",
        "(1, 10), ('01', 11)",
        [[1, 'owner', [8, 9], [10, 11]], ['01', 'owner', [8, 9], [10, 11]], ['1', 'owner', [8, 9], [10, 11]], ['2', null, [], []]],
    ],
    'text affinity and trailing spaces with integer input' => [
        'TEXT COLLATE RTRIM',
        "(1, 1)",
        "('1 ', 'owner')",
        "(8, '1 '), (9, '1')",
        "('1 ', 10), ('1', 11)",
        [[1, 'owner', [8, 9], [10, 11]]],
    ],
    'case sensitive keys must remain distinct' => [
        'TEXT COLLATE BINARY',
        "('ABC', 'ABC'), ('abc', 'abc')",
        "('ABC', 'upper'), ('abc', 'lower')",
        "(8, 'ABC'), (9, 'abc')",
        "('ABC', 10), ('abc', 11)",
        [['ABC', 'upper', [8], [10]], ['abc', 'lower', [9], [11]]],
    ],
]);

class BatchRecordsFetcher extends DataFetcher
{
    public bool $materialize = false;
    public array $projection = [];

    protected function selectableColumns(): array
    {
        return $this->projection;
    }

    protected function fetchResults(iterable $rows, ?object $query = null, ?FetchMetadata $metadata = null): iterable|\Componenta\Stdlib\Paginator
    {
        if ($this->materialize) {
            $rows = iterator_to_array($rows);
        }
        return parent::fetchResults($rows, $query, $metadata);
    }

    public function __invoke(?object $query = null): iterable|\Componenta\Stdlib\Paginator
    {
        return $this->doFetch($query);
    }

    protected function relationColumns(?object $query): array
    {
        return ['id', 'owner_id'];
    }

    protected function getTableName(): string
    {
        return 'records';
    }

    protected function select(?object $query): SelectQuery
    {
        return parent::select($query)->orderBy('id');
    }

    protected function loadRelations(array &$results, array $rows, ?object $query): void
    {
        $this->batchBelongsTo($results, $rows, 'owner_id', 'owners');
        $this->batchHasMany($results, $rows, 'children', 'children', 'record_id');
        $this->batchBelongsToMany($results, $rows, 'tags', 'tags', 'record_tags', 'record_id', 'tag_id');
    }
}


final class CustomRelationNamingFetcher extends DataFetcher
{
    protected bool $autoMapToCamelCase = false;
    public int $transformed = 0;

    public function __invoke(): array
    {
        return $this->doFetch();
    }

    protected function getTableName(): string
    {
        return 'records';
    }

    protected function select(?object $query): SelectQuery
    {
        return parent::select($query)->orderBy('id');
    }

    protected function fieldNameMapper(): ?\Closure
    {
        return static fn (string $name): string => 'custom_' . $name;
    }

    protected function relationColumns(?object $query): array
    {
        return ['owner_id'];
    }

    protected function loadRelations(array &$results, array $rows, ?object $query): void
    {
        $this->batchBelongsTo(
            $results, $rows, 'owner_id', 'owners', ['name'],
            transform: function (array $row): string {
                ++$this->transformed;
                return $row['name'];
            },
        );
    }
}


/** Records successful SQL reads, without affecting their execution. */
final class RelationQueryLogger extends \Psr\Log\AbstractLogger
{
    /** @var list<string> */
    public array $queries = [];

    public function log($level, $message, array $context = []): void
    {
        if ($level === \Psr\Log\LogLevel::INFO && str_starts_with(ltrim((string) $message), 'SELECT')) {
            $this->queries[] = (string) $message;
        }
    }
}

it('binds every relation key on the default native SQLite compiler', function (int $size): void {
    $driver = \Cycle\Database\Driver\SQLite\SQLiteDriver::create(new \Cycle\Database\Config\SQLiteDriverConfig());
    $db = new \Cycle\Database\Database('native', '', $driver);
    $db->execute('CREATE TABLE records (id INTEGER PRIMARY KEY, owner_id INTEGER)');
    $db->execute("WITH RECURSIVE seq(i) AS (SELECT 1 UNION ALL SELECT i+1 FROM seq WHERE i < $size)
        INSERT INTO records SELECT i, i FROM seq");
    $db->execute('CREATE TABLE owners AS SELECT id FROM records');
    $db->execute('CREATE TABLE children AS SELECT id + 1 AS id, id AS record_id FROM records');
    $db->execute('CREATE TABLE tags AS SELECT id + 2 AS id FROM records');
    $db->execute('CREATE TABLE record_tags AS SELECT id AS record_id, id + 2 AS tag_id FROM records');

    $fetch = new BatchRecordsFetcher($db);
    $last = $fetch()[$size - 1];

    expect($last['owner'])->toBe(['id' => $size])
        ->and($last['children'])->toBe([['id' => $size + 1, 'record_id' => $size]])
        ->and($last['tags'])->toBe([['id' => $size + 2]]);
})->with([1, 16, 64, 501]);
