<?php

declare(strict_types=1);

namespace Componenta\Cycle\Tests;

use Componenta\Config\ConfigFactory;
use Componenta\Config\Environment;
use Componenta\Cycle\ConfigProvider;
use Componenta\Cycle\DataFetcher;
use Componenta\Cycle\Tests\Support\DatabaseFixture;
use Componenta\DI\ContainerFactory;
use Cycle\Database\DatabaseManager;
use Cycle\Database\Injection\Fragment;
use Cycle\Database\Query\SelectQuery;

require_once __DIR__ . '/Support/DatabaseFixture.php';

it('repeated fetches read the current relation selection', function (): void {
    $composition = (new ConfigFactory())->create(
        new Environment(['DB_DRIVER' => 'sqlite', 'DB_NAME' => ':memory:']),
        new ConfigProvider(),
    );
    $container = (new ContainerFactory())->create($composition->config, $composition->dependencies);
    $fetcher = new RelatedRowsFetcher($container->service(DatabaseManager::class)->database());
    $query = (object) ['with' => 'tags'];

    expect($fetcher($query))->toBe([['id' => 1, 'relations' => ['tags']]]);
    $query->with = ['category'];
    expect($fetcher($query))->toBe([['id' => 1, 'relations' => ['category']]]);
    $query->with = null;
    expect($fetcher($query))->toBe([['id' => 1, 'relations' => []]]);
    expect($fetcher(new class { public ?string $with; }))->toBe([['id' => 1, 'relations' => []]]);
    expect($fetcher(new class { private string $with = 'tags'; }))->toBe([['id' => 1, 'relations' => []]]);
    expect($fetcher(new \stdClass()))->toBe([['id' => 1, 'relations' => []]]);
});

final class RelatedRowsFetcher extends DataFetcher
{
    public function __invoke(object $query): iterable
    {
        return $this->doFetch($query);
    }

    protected function select(?object $query): SelectQuery
    {
        return $this->db->select('id')->from(new Fragment('(SELECT 1 AS id) AS items'));
    }

    protected function relationColumns(?object $query): array
    {
        return [];
    }

    protected function loadRelations(array &$results, array $rows, ?object $query): void
    {
        foreach ($results as &$row) {
            $row['relations'] = array_values(array_filter(
                ['tags', 'category'],
                fn (string $relation): bool => $this->wantsRelation($query, $relation),
            ));
        }
    }
}

it('uses the unambiguous output key of an aliased projection for a relation', function (): void {
    $db = DatabaseFixture::database();
    $tables = new DatabaseFixture($db);
    try {
        $tables->table('cycle_test_sources', 'id INTEGER, owner_id INTEGER, alt_id INTEGER');
        $tables->table('cycle_test_targets', 'id INTEGER, name VARCHAR(10)');
        $db->execute('INSERT INTO cycle_test_sources VALUES (1, 7, 9)');
        $db->execute("INSERT INTO cycle_test_targets VALUES (7, 'Alice'), (9, 'Bob')");
        $fetcher = new class($db) extends DataFetcher {
            public function __invoke(SelectQuery $source): array
            {
                return $this->fetchResults($source);
            }

            protected function relationColumns(?object $query): array
            {
                return ['owner_id', 'id'];
            }

            protected function loadRelations(array &$results, array $rows, ?object $query): void
            {
                $this->batchBelongsTo($results, $rows, 'owner_id', 'cycle_test_targets', ['id', 'name']);
            }
        };
        foreach (['cycle_test_sources.owner_id AS owner_id' => [7, 'Alice'], 'alt_id AS owner_id' => [9, 'Bob']] as $column => [$id, $name]) {
            $row = $fetcher($db->select($column)->from('cycle_test_sources'))[0];
            expect((int) $row['ownerId'])->toBe($id)
                ->and($row['owner']['name'])->toBe($name)
                ->and($row)->not->toHaveKey('id');
        }
        $distinct = $db->select('id', 'alt_id AS owner_id')->from('cycle_test_sources')->distinct();
        expect($fetcher($distinct)[0]['owner']['name'])->toBe('Bob');

        $owner = new \Cycle\Database\Injection\SubQuery(
            $db->select('alt_id')->from('cycle_test_sources')->where('id', 1),
            'owner_id',
        );
        foreach ([
            $owner,
            new Fragment('id AS owner_id /* explicit */'),
            new Fragment('COALESCE(id, 7) owner_id'),
            new Fragment('id + 0 owner_id'),
            new Fragment('id + 0 AS owner_id'),
        ] as $column) {
            // The root has no physical owner_id. Only the projected alias can supply it.
            $source = $db->select('id', $column)->from('cycle_test_targets')->where('id', 9);
            foreach ([$source, (clone $source)->distinct()] as $query) {
                $row = $fetcher($query)[0];
                expect((int) $row['ownerId'])->toBe(9)
                    ->and($row['owner']['name'])->toBe('Bob');
            }
            $duplicate = $db->select('owner_id', $column)->from('cycle_test_sources');
            expect(fn () => $fetcher($duplicate))->toThrow(\InvalidArgumentException::class, 'Ambiguous relation key');
        }

        $withAlias = $db->select('cycle_test_targets.*', 'id AS owner_id')->from('cycle_test_targets')->where('id', 9);
        expect($fetcher($withAlias)[0]['owner']['name'])->toBe('Bob');
        foreach (['*', 'owner_id'] as $extra) {
            $overlap = $db->select($extra, 'cycle_test_sources.*')->from('cycle_test_sources');
            expect(fn () => $fetcher($overlap))->toThrow(\InvalidArgumentException::class, 'Ambiguous relation key');
        }

        $implicit = $db->select(new Fragment('alt_id owner_id'))->from('cycle_test_sources');
        expect($fetcher($implicit)[0]['owner']['name'])->toBe('Bob');

        foreach (['alt_id + 0 _componenta_key_0', 'alt_id + 0 AS _componenta_key_0'] as $sql) {
            $query = $db->select('id', new Fragment($sql))->from('cycle_test_sources');
            $row = $fetcher($query)[0];
            expect((int) $row['componentaKey0'])->toBe(9)
                ->and($row['owner']['name'])->toBe('Alice')
                ->and($row)->not->toHaveKey('ownerId');
        }

        $null = $db->select('id', new Fragment('NULL owner_id'))->from('cycle_test_sources');
        expect($fetcher($null)[0])->toMatchArray(['ownerId' => null, 'owner' => null]);

        $duplicate = $db->select('owner_id', new Fragment('alt_id + 0 /* computed */ owner_id'))
            ->from('cycle_test_sources');
        expect(fn () => $fetcher($duplicate))->toThrow(\InvalidArgumentException::class, 'Ambiguous relation key');

        $complex = $db->select(new Fragment('alt_id + owner_id AS sum_id'), new Fragment('alt_id AS owner_id /* explicit */'))
            ->from('cycle_test_sources');
        $item = $fetcher($complex)[0];
        expect($item['owner']['name'])->toBe('Bob')->and((int) $item['sumId'])->toBe(16);

        $joined = $db->select('a.id', 'a.owner_id', 'b.owner_id')
            ->from('cycle_test_sources AS a')
            ->innerJoin('cycle_test_sources AS b')->on('b.id', 'a.id');
        expect(fn () => $fetcher($joined))->toThrow(\InvalidArgumentException::class);
        expect(fn () => $fetcher((clone $joined)->columns('*')))->toThrow(\InvalidArgumentException::class);

        $duplicate = $db->select('owner_id', 'alt_id AS owner_id')->from('cycle_test_sources');
        expect(fn () => $fetcher($duplicate))->toThrow(\InvalidArgumentException::class);

        // Different physical owners must not split an identical projected pair.
        $db->execute('INSERT INTO cycle_test_sources VALUES (1, 9, 9)');
        foreach (['alt_id + 0 owner_id', 'alt_id + 0 AS owner_id', 'alt_id + 0 /* computed */ owner_id'] as $sql) {
            $query = $db->select('id', new Fragment($sql))->from('cycle_test_sources');
            expect($fetcher($query))->toHaveCount(2);
            $rows = $fetcher($query->distinct());
            expect($rows)->toHaveCount(1)
                ->and($rows[0]['owner']['name'])->toBe('Bob');
        }
    } finally {
        $tables->cleanup();
    }
});

it('cannot use a missing SQLite column name as the hidden key value', function (): void {
    $db = DatabaseFixture::database(false);
    $db->execute('CREATE TABLE jobs (id INTEGER PRIMARY KEY)');
    $db->execute('INSERT INTO jobs VALUES (1)');
    $fetch = new class($db) extends DataFetcher {
        public function __invoke(): iterable
        {
            return $this->fetchResults($this->db->select('id')->from('jobs AS j'));
        }
        protected function relationColumns(?object $query): array { return ['owner_id']; }
    };
    expect(fn () => $fetch())->toThrow(\Cycle\Database\Exception\StatementException::class, 'owner_id');
});

it('keeps hidden keys private when PDO uppercases output names', function (): void {
    $config = new \Cycle\Database\Config\SQLiteDriverConfig(
        new \Cycle\Database\Config\SQLite\MemoryConnectionConfig([\PDO::ATTR_CASE => \PDO::CASE_UPPER]),
    );
    $db = new \Cycle\Database\Database('default', 'test_', \Cycle\Database\Driver\SQLite\SQLiteDriver::create($config));
    $db->execute('CREATE TABLE test_jobs (id INTEGER, team_lead_id INTEGER)');
    $db->execute('INSERT INTO test_jobs VALUES (1, 7)');
    $fetch = new class($db) extends DataFetcher {
        protected bool $autoMapToCamelCase = false;
        public function __invoke(): iterable
        {
            return $this->fetchResults($this->db->select('id')->from('jobs'));
        }
        protected function relationColumns(?object $query): array { return ['TEAM_LEAD_ID']; }
        protected function loadRelations(array &$results, array $rows, ?object $query): void
        {
            $results[0]['lead'] = $rows[0]['TEAM_LEAD_ID'] ?? null;
        }
    };
    expect($fetch())->toBe([['ID' => 1, 'lead' => 7]]);
});
