<?php

declare(strict_types=1);

namespace Componenta\Cycle\Tests;

use Componenta\Config\ConfigFactory;
use Componenta\Config\Environment;
use Componenta\Cycle\ConfigKey;
use Componenta\Cycle\ConfigProvider;
use Componenta\Cycle\Tests\Support\DatabaseFixture;
use Componenta\DI\ContainerFactory;
use Componenta\Identity\Uuid;
use Componenta\Identity\UuidInterface;
use Cycle\Database\DatabaseManager;
use Cycle\Database\Injection\Fragment;
use Cycle\ORM\EntityManager;
use Cycle\ORM\ORMInterface;
use Cycle\ORM\SchemaInterface;
use Cycle\ORM\Relation;
use Cycle\ORM\Select;
use PHPUnit\Framework\Assert;

require_once __DIR__ . '/Support/DatabaseFixture.php';

it('round trips binary UUIDs through ORM inserts, lookups, updates and deletes', function (): void {
    $schema = [
        'binary_record' => [
            SchemaInterface::ENTITY => BinaryRecord::class,
            SchemaInterface::DATABASE => 'default',
            SchemaInterface::TABLE => 'cycle_test_binary_records',
            SchemaInterface::PRIMARY_KEY => 'id',
            SchemaInterface::COLUMNS => ['id' => 'id', 'label' => 'label'],
            SchemaInterface::RELATIONS => [],
            SchemaInterface::TYPECAST => ['id' => 'uuid'],
        ],
    ];
    $composition = (new ConfigFactory())->create(
        new Environment(DatabaseFixture::settings()),
        new ConfigProvider(),
        static fn (): array => [ConfigKey::ROOT => [ConfigKey::SCHEMA => $schema]],
    );
    $container = (new ContainerFactory())->create($composition->config, $composition->dependencies);
    $db = $container->service(DatabaseManager::class)->database();
    $type = match ($db->getType()) {
        'Postgres' => 'BYTEA',
        'MySQL' => 'BINARY(16)',
        'SQLServer' => 'VARBINARY(16)',
        default => 'BLOB',
    };

    $db->execute("CREATE TABLE cycle_test_binary_records (id $type NOT NULL PRIMARY KEY, label VARCHAR(64) NOT NULL)");
    try {
        $orm = $container->service(ORMInterface::class);
        $em = new EntityManager($orm);
        $uuid = Uuid::fromString('018f00ff-0080-7000-80ff-000000000001');
        $other = Uuid::fromString('018f00ff-0080-7000-80ff-000000000002');
        $em->persist(new BinaryRecord($uuid, 'first'));
        $em->persist(new BinaryRecord($other, 'second'));
        $em->run();
        $em->clean(true);

        // Cycle's query criteria accept database values. Use the same
        // role mapper to encode the primary key as the write commands.
        $mapper = $orm->getMapper(BinaryRecord::class);
        $repository = $orm->getRepository(BinaryRecord::class);
        $key = $mapper->uncast(['id' => $uuid])['id'];
        $otherKey = $mapper->uncast(['id' => $other])['id'];
        if ($db->getType() === 'SQLite') {
            // A native BLOB lookup must see the row inserted by the mapper.
            $blob = new \Cycle\Database\Injection\Parameter($uuid->bytes, \PDO::PARAM_LOB);
            expect($orm->with()->getRepository(BinaryRecord::class)->findByPK($blob)?->label)->toBe('first');
            $stream = fopen('php://memory', 'w+b');
            fwrite($stream, $uuid->bytes);
            rewind($stream);
            $streamKey = new \Cycle\Database\Injection\Parameter($stream, \PDO::PARAM_LOB);
            try {
                expect($orm->with()->getRepository(BinaryRecord::class)->findByPK($streamKey)?->label)->toBe('first');
            } finally {
                if (is_resource($stream)) {
                    fclose($stream);
                }
            }
            $db->execute("INSERT INTO cycle_test_binary_records VALUES (X'018f00ff0080700080ff000000000003', 'external')");
            $external = Uuid::fromString('018f00ff-0080-7000-80ff-000000000003');
            $stored = $repository->findByPK($mapper->uncast(['id' => $external])['id']);
            expect($stored?->label)->toBe('external');
            $em = new EntityManager($orm);
            $em->delete($stored)->run();
            $em->clean(true);
        }
        $record = $repository->findByPK($key);
        expect($record)->toBeInstanceOf(BinaryRecord::class);
        Assert::assertSame($uuid->toString(), $record->id->toString());
        expect($record->label)->toBe('first');
        expect($repository->findByPK($otherKey)->label)->toBe('second');

        $record->label = 'updated';
        $again = $repository->findByPK($key);
        expect($again)->toBe($record)
            ->and($again->label)->toBe('updated')
            ->and($repository->findByPK($uuid))->toBe($record);
        $em = new EntityManager($orm);
        $em->persist($record)->run();
        $em->clean(true);
        $record = $repository->findByPK($key);
        expect($record)->toBeInstanceOf(BinaryRecord::class);
        expect($record->label)->toBe('updated');
        Assert::assertSame($uuid->toString(), $record->id->toString());
        expect($repository->findByPK($otherKey)->label)->toBe('second');

        $em = new EntityManager($orm);
        $em->delete($record)->run();
        $em->clean(true);
        expect($repository->findByPK($key))->toBeNull();
        expect($repository->findByPK($otherKey)->label)->toBe('second');
        expect((int) $db->select('id')->from('cycle_test_binary_records')->count())->toBe(1);
    } finally {
        $db->execute('DROP TABLE cycle_test_binary_records');
    }
});

final class BinaryRecord
{
    public function __construct(
        public readonly UuidInterface $id,
        public string $label,
    ) {}
}

it('loads binary UUID references in both directions without a warm identity map', function (string $mode): void {
    $owners = 'cycle_test_uuid_owners';
    $items = 'cycle_test_uuid_items';
    $schema = [
        'uuid_owner' => [
            SchemaInterface::ENTITY => UuidOwner::class,
            SchemaInterface::DATABASE => 'default',
            SchemaInterface::TABLE => $owners,
            SchemaInterface::PRIMARY_KEY => 'id',
            SchemaInterface::COLUMNS => ['id' => 'id', 'label' => 'label'],
            SchemaInterface::TYPECAST => ['id' => 'uuid'],
            SchemaInterface::RELATIONS => ['items' => [
                Relation::TYPE => Relation::HAS_MANY,
                Relation::TARGET => 'uuid_item',
                Relation::SCHEMA => [
                    Relation::INNER_KEY => 'id', Relation::OUTER_KEY => 'ownerId', Relation::CASCADE => false,
                ],
            ]],
        ],
        'uuid_item' => [
            SchemaInterface::ENTITY => UuidItem::class,
            SchemaInterface::DATABASE => 'default',
            SchemaInterface::TABLE => $items,
            SchemaInterface::PRIMARY_KEY => 'id',
            SchemaInterface::COLUMNS => ['id' => 'id', 'ownerId' => 'owner_id'],
            SchemaInterface::TYPECAST => ['id' => 'int', 'ownerId' => 'uuid'],
            SchemaInterface::RELATIONS => ['owner' => [
                Relation::TYPE => Relation::BELONGS_TO,
                Relation::TARGET => 'uuid_owner',
                Relation::SCHEMA => [
                    Relation::INNER_KEY => 'ownerId', Relation::OUTER_KEY => 'id',
                    Relation::CASCADE => false, Relation::NULLABLE => true,
                ],
            ]],
        ],
    ];
    if (in_array($mode, ['shared join', 'alias', 'nested'], true)) {
        $schema['plain_owner'] = [
            SchemaInterface::TABLE => $owners,
            SchemaInterface::PRIMARY_KEY => 'id',
            SchemaInterface::COLUMNS => ['id', 'label'],
        ];
    }
    if ($mode === 'nested') {
        $schema['ticket'] = [
            SchemaInterface::ENTITY => UuidTicket::class,
            SchemaInterface::TABLE => 'cycle_test_uuid_tickets',
            SchemaInterface::PRIMARY_KEY => 'id',
            SchemaInterface::COLUMNS => ['id' => 'id', 'itemId' => 'item_id'],
            SchemaInterface::TYPECAST => ['id' => 'int', 'itemId' => 'int'],
            SchemaInterface::RELATIONS => ['item' => [
                Relation::TYPE => Relation::BELONGS_TO, Relation::TARGET => 'uuid_item',
                Relation::SCHEMA => [Relation::INNER_KEY => 'itemId', Relation::OUTER_KEY => 'id', Relation::CASCADE => false],
            ]],
        ];
    }
    $composition = (new ConfigFactory())->create(
        new Environment(DatabaseFixture::settings()),
        new ConfigProvider(),
        static fn (): array => [ConfigKey::ROOT => [ConfigKey::SCHEMA => $mode === 'derived' ? [] : $schema]],
    );
    $container = (new ContainerFactory())->create($composition->config, $composition->dependencies);
    $db = $container->service(DatabaseManager::class)->database();
    $orm = $container->service(ORMInterface::class);
    if ($mode === 'derived') {
        $orm = $orm->with(schema: new \Cycle\ORM\Schema($schema));
    }
    $tables = new DatabaseFixture($db);
    $type = match ($db->getType()) {
        'Postgres' => 'BYTEA',
        'MySQL' => 'BINARY(16)',
        'SQLServer' => 'VARBINARY(16)',
        default => 'BLOB',
    };

    try {
        $tables->table($owners, "id $type NOT NULL PRIMARY KEY, label VARCHAR(64) NOT NULL");
        $tables->table($items, "id INTEGER NOT NULL PRIMARY KEY, owner_id $type NULL REFERENCES $owners (id)");
        $mapper = $orm->getMapper(UuidOwner::class);
        $alice = Uuid::fromString('018f00ff-0080-7000-80ff-000000000001');
        $bob = Uuid::fromString('018f00ff-0080-7000-80ff-000000000002');
        foreach (['Alice' => $alice, 'Bob' => $bob] as $label => $uuid) {
            $key = $mapper->uncast(['id' => $uuid])['id'];
            $db->execute("INSERT INTO $owners VALUES (?, ?)", [$key, $label]);
            $db->execute("INSERT INTO $items VALUES (?, ?)", [$label === 'Alice' ? 3 : 4, $key]);
        }
        $db->execute("INSERT INTO $items VALUES (5, NULL)");
        $child = (new Select($orm->with(), 'uuid_item'))->orderBy('id');
        $parent = (new Select($orm->with(), 'uuid_owner'))->orderBy('label');
        if ($mode === 'mixed list') {
            $bound = $mapper->uncast(['id' => $bob])['id'];
            foreach (['IN' => ['Alice', 'Bob'], 'NOT IN' => []] as $operator => $labels) {
                $rows = (new Select($orm->with(), 'uuid_owner'))
                    ->where('id', $operator, [$alice, new Fragment('?', $bound)])->orderBy('label')->fetchAll();
                expect(array_column($rows, 'label'))->toBe($labels);
            }
            return;
        }
        if ($mode === 'having') {
            foreach ([[$alice], ['between', $alice, $alice->toString()]] as $operands) {
                $rows = (new Select($orm->with(), 'uuid_owner'))->groupBy('id')->groupBy('label')
                    ->having('id', ...$operands)->fetchAll();
                expect(array_column($rows, 'label'))->toBe(['Alice']);
            }
            return;
        }
        if ($mode === 'range') {
            foreach ([$alice, $alice->toString()] as $key) {
                $inside = (new Select($orm->with(), 'uuid_owner'))->where('id', 'between', $key, $key);
                $outside = (new Select($orm->with(), 'uuid_owner'))->where('id', 'not between', $key, $key);
                expect(array_column($inside->fetchAll(), 'label'))->toBe(['Alice'])
                    ->and(array_column($outside->fetchAll(), 'label'))->toBe(['Bob']);
            }
            return;
        }
        if ($mode === 'archive') {
            $tables->table('cycle_test_owner_archive', "id $type NOT NULL PRIMARY KEY, label VARCHAR(64) NOT NULL");
            $db->execute("INSERT INTO cycle_test_owner_archive SELECT * FROM $owners");
            foreach ([$alice, $alice->toString()] as $key) {
                $row = (new Select($orm->with(), 'uuid_owner'))->from('cycle_test_owner_archive')->wherePK($key)->fetchOne();
                expect($row?->label)->toBe('Alice');
            }
            return;
        }
        if (in_array($mode, ['shared join', 'alias', 'nested'], true)) {
            $orm->getSource('plain_owner');
        }
        if ($mode === 'nested') {
            $tables->table('cycle_test_uuid_tickets', 'id INTEGER PRIMARY KEY, item_id INTEGER');
            $db->execute('INSERT INTO cycle_test_uuid_tickets VALUES (13, 3), (14, 4)');
            $rows = (new Select($orm->with(), 'ticket'))
                ->load('item', ['method' => Select\JoinableLoader::JOIN])
                ->load('item.owner', ['method' => Select\JoinableLoader::JOIN, 'where' => ['id' => $alice]])
                ->fetchAll();
            expect(array_column($rows, 'id'))->toBe([13])->and($rows[0]->item->owner?->label)->toBe('Alice');
            return;
        }
        if (in_array($mode, ['filtered join', 'shared join', 'alias'], true)) {
            foreach ([$alice, $alice->toString()] as $key) {
                $rows = (new Select($orm->with(), 'uuid_item'))->load('owner', [
                    'method' => Select\JoinableLoader::JOIN,
                    'as' => $mode === 'alias' ? 'related_owner' : null,
                    'where' => ['id' => $key],
                ])->fetchAll();
                expect(array_column($rows, 'id'))->toBe([3])
                    ->and($rows[0]->owner?->label)->toBe('Alice');
            }
            return;
        }
        if ($mode !== 'lazy') {
            $child->load('owner');
            $parent->load('items');
        }

        if ($mode === 'one') {
            expect($child->fetchOne()->owner?->label)->toBe('Alice');
            expect(array_column($parent->fetchOne()->items, 'id'))->toBe([3]);
        } else {
            $children = $child->fetchAll();
            $parents = $parent->fetchAll();
            expect(array_map(static fn (UuidItem $item) => $item->owner?->label, $children))
                ->toBe(['Alice', 'Bob', null]);
            expect(array_column($parents[0]->items, 'id'))->toBe([3]);
            expect(array_column($parents[1]->items, 'id'))->toBe([4]);
            expect($children[2]->ownerId)->toBeNull();
        }
    } finally {
        $tables->cleanup();
    }
})->with(['lazy', 'one', 'all', 'derived', 'range', 'mixed list', 'having', 'filtered join', 'shared join', 'alias', 'nested', 'archive']);

final class UuidTicket
{
    public int $id;
    public int $itemId;
    public UuidItem $item;
}

final class UuidOwner
{
    public UuidInterface $id;
    public string $label;
    /** @var list<UuidItem> */
    public array $items;
}

final class UuidItem
{
    public int $id;
    public ?UuidInterface $ownerId;
    public ?UuidOwner $owner;
}
