<?php

declare(strict_types=1);

namespace Componenta\Cycle\Tests;

use Componenta\Config\ConfigFactory;
use Componenta\Config\ContainerValue;
use Componenta\Config\Environment;
use Componenta\Cycle\ConfigKey;
use Componenta\Cycle\ConfigProvider;
use Componenta\Cycle\Factory\MigratorFactory;
use Componenta\DI\ContainerFactory;
use Componenta\DI\ProxyFactory;
use Componenta\Identity\Uuid;
use Componenta\Identity\UuidInterface;
use Cycle\Database\Config\DatabaseConfig;
use Cycle\Database\Config\SQLiteDriverConfig;
use Cycle\Database\DatabaseInterface;
use Cycle\Database\DatabaseManager;
use Cycle\Database\DatabaseProviderInterface;
use Cycle\Migrations\Migrator;
use Cycle\ORM\EntityManager;
use Cycle\ORM\ORMInterface;
use Cycle\ORM\Schema;
use Cycle\ORM\SchemaInterface as S;

it('uses the selected provider for DBAL, ORM and migration configuration', function (): void {
    $app = new class extends ConfigProvider {
        protected function getAliases(): array
        {
            return [DatabaseProviderInterface::class => 'app.databases'] + parent::getAliases();
        }

        protected function getServices(): array
        {
            return ['app.databases' => new DatabaseManager(new DatabaseConfig([
                'databases' => ['default' => ['connection' => 'app']],
                'connections' => ['app' => new SQLiteDriverConfig()],
            ]))];
        }
    };
    $settings = (new ConfigFactory())->create(new Environment([
        'DB_DRIVER' => 'sqlite', 'DB_NAME' => ':memory:',
    ]), $app, static fn () => [ConfigKey::ROOT => [
        ConfigKey::MIGRATIONS => ['directory' => __DIR__ . '/migrations'],
    ]]);
    $services = (new ContainerFactory())->create($settings->config, $settings->dependencies);
    $active = $services->service(DatabaseInterface::class);
    $original = $services->service(DatabaseManager::class)->database();
    $services->service(Migrator::class)->configure();

    expect($services->service(ORMInterface::class)->getFactory()->database()->hasTable('migrations'))->toBeTrue()
        ->and($active->hasTable('migrations'))->toBeTrue()
        ->and($original->hasTable('migrations'))->toBeFalse();
});

it('rejects a provider that cannot enumerate migration targets', function (): void {
    $app = new class($this->createStub(DatabaseProviderInterface::class)) extends ConfigProvider {
        public function __construct(private DatabaseProviderInterface $provider) {}

        protected function getAliases(): array
        {
            return [DatabaseProviderInterface::class => 'app.databases'] + parent::getAliases();
        }

        protected function getServices(): array
        {
            return ['app.databases' => $this->provider];
        }
    };
    $settings = (new ConfigFactory())->create(new Environment([]), $app);
    $services = (new ContainerFactory())->create($settings->config, $settings->dependencies);
    $container = new ContainerValue($services, $settings->config);
    $factory = new MigratorFactory();
    $lazy = $factory->lazy($container, new ProxyFactory());

    expect(fn () => $factory($container))->toThrow(\LogicException::class, 'DatabaseManager')
        ->and(fn () => $lazy->configure())->toThrow(\LogicException::class, 'DatabaseManager');
});

it('keeps an operation on a derived schema isolated across inserts, updates and deletes', function (): void {
    $role = static fn (string $class, string $table) => [
        S::ENTITY => $class,
        S::DATABASE => 'default',
        S::TABLE => $table,
        S::PRIMARY_KEY => 'id',
        S::COLUMNS => ['id' => 'id', 'label' => 'label'],
        S::RELATIONS => [],
    ];
    $schema = static fn (string $table) => [
        'item' => $role(CatalogItem::class, $table),
        'audit' => $role(CatalogEntry::class, $table . '_log'),
    ];
    $settings = (new ConfigFactory())->create(
        new Environment(['DB_DRIVER' => 'sqlite', 'DB_NAME' => ':memory:']),
        new ConfigProvider(),
        static fn () => [ConfigKey::ROOT => [ConfigKey::SCHEMA => $schema('original')]],
    );
    $services = (new ContainerFactory())->create($settings->config, $settings->dependencies);
    $db = $services->service(DatabaseInterface::class);
    foreach (['original', 'other', 'original_log', 'other_log'] as $table) {
        $db->execute("CREATE TABLE $table (id INTEGER PRIMARY KEY, label TEXT)");
    }

    $original = $services->service(ORMInterface::class);
    $other = $original->with(schema: new Schema($schema('other')));
    (new EntityManager($original))->persist(new CatalogItem(1, 'original'))->run();
    $operation = new EntityManager($other);
    $operation->persist(new CatalogItem(1, 'first'))->persist(new CatalogItem(2, 'second'))->run();
    $items = $other->getRepository(CatalogItem::class);
    $item = $items->findByPK(1);
    expect($item->label)->toBe('first');
    $item->label = 'updated';
    $log = $other->getRepository(CatalogEntry::class);
    (new EntityManager($other))->persist(new CatalogEntry(1, 'draft'))->run();
    $entry = $log->findByPK(1);
    $entry->label = 'saved';
    (new EntityManager($other))->persist($item)->persist($entry)->delete($items->findByPK(2))->run();

    $fresh = $other->with()->getRepository(CatalogItem::class);
    expect($fresh->findByPK(1)->label)->toBe('updated')
        ->and($fresh->findByPK(2))->toBeNull()
        ->and($other->with()->getRepository(CatalogEntry::class)->findByPK(1)->label)->toBe('saved')
        ->and($original->with()->getRepository(CatalogEntry::class)->findByPK(1))->toBeNull()
        ->and($original->with()->getRepository(CatalogItem::class)->findByPK(1)->label)->toBe('original')
        ->and($original->with()->getRepository(CatalogItem::class)->findByPK(2))->toBeNull();
});

final class CatalogItem
{
    public function __construct(public int $id, public string $label) {}
}

final class CatalogEntry
{
    public function __construct(public int $id, public string $label) {}
}

it('keeps equally named database instances with different prefixes separate', function (): void {
    $db = new DatabaseManager(new DatabaseConfig([
        'databases' => ['default' => ['connection' => 'app']],
        'connections' => ['app' => new SQLiteDriverConfig()],
    ]))->database();
    $provider = new class($db) implements DatabaseProviderInterface {
        public function __construct(private DatabaseInterface $db) {}

        public function database(?string $database = null): DatabaseInterface
        {
            return $this->db->withPrefix($database . '_');
        }
    };
    $app = new class($provider) extends ConfigProvider {
        public function __construct(private DatabaseProviderInterface $provider) {}
        protected function getAliases(): array
        {
            return [DatabaseProviderInterface::class => 'app.databases'] + parent::getAliases();
        }
        protected function getServices(): array
        {
            return ['app.databases' => $this->provider];
        }
    };
    $settings = (new ConfigFactory())->create(new Environment([]), $app);
    $services = (new ContainerFactory())->create($settings->config, $settings->dependencies);
    $schema = [];
    foreach (['left', 'right'] as $name) {
        $schema[$name] = [
            S::DATABASE => $name, S::TABLE => 'records', S::COLUMNS => ['id'], S::PRIMARY_KEY => 'id',
        ];
    }
    $orm = $services->service(ORMInterface::class)->with(schema: new Schema($schema));
    expect($orm->getSource('left')->getDatabase()->getPrefix())->toBe('left_')
        ->and($orm->getSource('right')->getDatabase()->getPrefix())->toBe('right_');
});

it('shares UUID mapping across database aliases in either source order', function (string $first): void {
    $app = new class extends ConfigProvider {
        protected function getFactories(): array
        {
            return [DatabaseConfig::class => static fn (): DatabaseConfig => new DatabaseConfig([
                'aliases' => ['archive' => 'default'],
                'databases' => ['default' => ['connection' => 'app']],
                'connections' => ['app' => new SQLiteDriverConfig()],
            ])] + parent::getFactories();
        }
    };
    $settings = (new ConfigFactory())->create(new Environment([]), $app);
    $services = (new ContainerFactory())->create($settings->config, $settings->dependencies);
    $orm = $services->service(ORMInterface::class)->with(schema: new Schema([
        'plain' => [
            S::DATABASE => 'default', S::TABLE => 'items', S::COLUMNS => ['id'], S::PRIMARY_KEY => 'id',
        ],
        'person' => [
            S::DATABASE => 'archive', S::TABLE => 'people', S::ENTITY => AliasPerson::class,
            S::COLUMNS => ['id' => 'id'], S::PRIMARY_KEY => 'id', S::TYPECAST => ['id' => 'uuid'],
        ],
    ]));
    $orm->getSource($first);
    $db = $orm->getSource('plain')->getDatabase();
    expect($orm->getSource('person')->getDatabase())->toBe($db);
    $db->execute('CREATE TABLE people (id BLOB PRIMARY KEY)');
    $db->execute("INSERT INTO people VALUES (X'018f00ff0080700080ff000000000001')");
    $id = Uuid::fromString('018f00ff-0080-7000-80ff-000000000001');
    expect($orm->getRepository('person')->findByPK($id)?->id->bytes)->toBe($id->bytes);
})->with(['plain', 'person']);

final class AliasPerson
{
    public UuidInterface $id;
}
