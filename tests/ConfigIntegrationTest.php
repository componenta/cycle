<?php
declare(strict_types=1);
namespace Componenta\Cycle\Tests;
use Componenta\Config\ConfigFactory;
use Componenta\Config\Environment;
use Componenta\Cycle\ConfigKey;
use Componenta\Cycle\ConfigProvider;
use Componenta\Cycle\Scope\ActiveScope;
use Componenta\Cycle\Scope\NotDeletedScope;
use Componenta\Cycle\Tests\Support\DatabaseFixture;
use Componenta\Cycle\Typecast\UuidTypecast;
use Componenta\DI\ContainerFactory;
use Componenta\Identity\Uuid;
use Componenta\Identity\UuidInterface;
use Cycle\Database\DatabaseManager;
use Cycle\Migrations\Config\MigrationConfig;
use Cycle\ORM\ORMInterface;
use Cycle\ORM\Parser\CastableInterface;
use Cycle\ORM\Schema;
use Cycle\ORM\SchemaInterface;
use Cycle\ORM\Select;
use PHPUnit\Framework\Assert;

require_once __DIR__ . '/Support/DatabaseFixture.php';

function configIntegrationContainer(array $additionalConfig = [], array $environment = []): \Componenta\Config\ContainerValue
{
    $composition = (new ConfigFactory())->create(
        new Environment(array_replace(['DB_DRIVER' => 'sqlite', 'DB_NAME' => ':memory:'], $environment)),
        new ConfigProvider(),
        static fn (): array => [ConfigKey::ROOT => [ConfigKey::MIGRATIONS => ['namespace' => 'ExampleMigrations'], ...$additionalConfig]],
    );
    return (new ContainerFactory())->create($composition->config, $composition->dependencies);
}

it('creates database from the configured environment', function (): void {
    $database = configIntegrationContainer()->service(DatabaseManager::class)->database();
    expect($database->getName())->toBe('default');
    expect((int) $database->query('SELECT 1 AS value')->fetch()['value'])->toBe(1);
});

it('creates schema and migration settings from runtime config', function (): void {
    $container = configIntegrationContainer();
    expect(iterator_to_array($container->service(SchemaInterface::class)->getRoles()))->toBe([]);
    expect($container->service(MigrationConfig::class)->getNamespace())->toBe('ExampleMigrations');
});

it('preserves vendor migration directories through the configured repository', function (): void {
    $directories = [__DIR__ . '/vendor-one', __DIR__ . '/vendor-two'];
    $container = configIntegrationContainer([ConfigKey::MIGRATIONS => ['vendorDirectories' => $directories]]);
    $migrator = $container->service(\Cycle\Migrations\Migrator::class);
    expect($migrator->getConfig()->getVendorDirectories())->toBe($directories);
});

it('creates default typecasts without application classes', function (): void {
    $container = configIntegrationContainer();
    $orm = $container->service(ORMInterface::class);
    $database = $container->service(DatabaseManager::class)->database();
    $schema = new \Cycle\ORM\Schema([
        'record' => [SchemaInterface::ENTITY => \stdClass::class, SchemaInterface::TYPECAST => ['created' => 'carbon']],
    ]);

    $handler = $orm->getFactory()->typecast($schema, $database, 'record');
    expect($handler)->toBeInstanceOf(CastableInterface::class);
    expect($handler->cast(['created' => '2026-11-25 12:00:00'])['created'])->toBeInstanceOf(\Carbon\CarbonImmutable::class);
});

it('application can register additional typecast handlers', function (): void {
    $container = configIntegrationContainer([ConfigKey::TYPECAST_HANDLERS => [ExampleTypecast::class]]);
    $orm = $container->service(ORMInterface::class);
    $database = $container->service(DatabaseManager::class)->database();
    $schema = new \Cycle\ORM\Schema([
        'record' => [SchemaInterface::ENTITY => \stdClass::class, SchemaInterface::TYPECAST => ['name' => 'example']],
    ]);

    $handler = $orm->getFactory()->typecast($schema, $database, 'record');
    expect($handler)->toBeInstanceOf(CastableInterface::class);
    expect($handler->cast(['name' => 'example']))->toBe(['name' => 'EXAMPLE']);
});

it('uuid rules do not leak across roles', function (): void {
    $container = configIntegrationContainer();
    $factory = $container->service(ORMInterface::class)->getFactory();
    $database = $container->service(DatabaseManager::class)->database();
    $schema = new \Cycle\ORM\Schema([
        'first' => [SchemaInterface::ENTITY => \stdClass::class, SchemaInterface::TYPECAST => ['id' => 'uuid']],
        'second' => [SchemaInterface::ENTITY => ExampleTypecast::class, SchemaInterface::TYPECAST => ['id' => 'int']],
    ]);

    $first = $factory->typecast($schema, $database, 'first');
    $second = $factory->typecast($schema, $database, 'second');

    expect($second->cast(['id' => '7']))->toBe(['id' => 7]);
    expect($first->cast(['id' => '018f0000-0000-7000-8000-000000000001'])['id']->toString())->toBe('018f0000-0000-7000-8000-000000000001');
});

it('application factory can replace uuid handler and register additional role local handlers', function (): void {
    $composition = (new ConfigFactory())->create(
        new Environment(['DB_DRIVER' => 'sqlite', 'DB_NAME' => ':memory:']),
        new ConfigProvider(),
        new ApplicationTypecastConfigProvider(),
    );
    $container = (new ContainerFactory())->create($composition->config, $composition->dependencies);
    $factory = $container->service(ORMInterface::class)->getFactory();
    $db = $container->service(DatabaseManager::class)->database();
    $schema = new \Cycle\ORM\Schema([
        'first' => [
            SchemaInterface::ENTITY => \stdClass::class,
            SchemaInterface::TYPECAST => ['id' => 'uuid', 'name' => 'application'],
        ],
        'second' => [
            SchemaInterface::ENTITY => ExampleTypecast::class,
            SchemaInterface::TYPECAST => ['other' => 'uuid', 'label' => 'application'],
        ],
    ]);

    $first = $factory->typecast($schema, $db, 'first');
    $second = $factory->typecast($schema, $db, 'second');

    expect($first->cast(['id' => 'one', 'name' => 'alice', 'other' => 'untouched']))->toBe(['id' => 'custom:one', 'name' => 'first:alice', 'other' => 'untouched']);
    expect($second->cast(['id' => 'untouched', 'other' => 'two', 'label' => 'bob']))->toBe(['id' => 'untouched', 'other' => 'custom:two', 'label' => 'second:bob']);
});

it('postgres uuid typecast round trips binary data with zero bytes', function (): void {
    if (getenv('CYCLE_TEST_DB_DRIVER') !== 'postgres') {
        Assert::markTestSkipped('This test requires a configured PostgreSQL database.');
    }
    $container = configIntegrationContainer(environment: DatabaseFixture::settings());
    $database = $container->service(DatabaseManager::class)->database();
    $factory = $container->service(ORMInterface::class)->getFactory();
    $schema = new \Cycle\ORM\Schema([
        'record' => [SchemaInterface::ENTITY => \stdClass::class, SchemaInterface::TYPECAST => ['id' => 'uuid']],
    ]);

    $handler = $factory->typecast($schema, $database, 'record');
    $uuid = \Componenta\Identity\Uuid::fromString('018f0000-0000-7000-8000-000000000001');
    $data = $handler->uncast(['id' => $uuid]);
    $statement = $database->query('SELECT CAST(? AS BYTEA) AS id', [$data['id']]);
    try {
        $row = $statement->fetch();
    } finally {
        $statement->close();
    }

    Assert::assertSame($uuid->toString(), $handler->cast($row)['id']->toString());
});

final class ExampleTypecast implements CastableInterface
{
    private array $columns = [];

    public function setRules(array $rules): array
    {
        foreach ($rules as $name => $rule) {
            if ($rule === 'example') {
                $this->columns[] = $name;
                unset($rules[$name]);
            }
        }
        return $rules;
    }

    public function cast(array $data): array
    {
        foreach ($this->columns as $name) {
            if (isset($data[$name])) {
                $data[$name] = strtoupper($data[$name]);
            }
        }
        return $data;
    }
}


final class ApplicationTypecastConfigProvider extends \Componenta\Config\ConfigProvider
{
    protected function getFactories(): array
    {
        return [
            \Componenta\Cycle\Typecast\UuidTypecast::class => static fn (\Componenta\Config\ContainerValue $c): ApplicationUuidHandler => new ApplicationUuidHandler(),
            ApplicationRoleHandler::class => static fn (\Componenta\Config\ContainerValue $c, array $context): ApplicationRoleHandler =>
                new ApplicationRoleHandler($context['role']),
        ];
    }

    protected function getConfig(): array
    {
        return [
            ConfigKey::ROOT => [
                ConfigKey::TYPECAST_HANDLERS => [ApplicationRoleHandler::class],
                ConfigKey::BINDINGS => [ApplicationRoleHandler::class],
            ],
        ];
    }
}

final class ApplicationUuidHandler implements CastableInterface
{
    private array $columns = [];

    public function setRules(array $rules): array
    {
        foreach ($rules as $column => $rule) {
            if ($rule === 'uuid') {
                $this->columns[] = $column;
                unset($rules[$column]);
            }
        }
        return $rules;
    }

    public function cast(array $data): array
    {
        foreach ($this->columns as $column) {
            if (isset($data[$column])) {
                $data[$column] = 'custom:' . $data[$column];
            }
        }
        return $data;
    }
}

final class ApplicationRoleHandler implements CastableInterface
{
    private array $columns = [];

    public function __construct(private readonly string $role) {}

    public function setRules(array $rules): array
    {
        foreach ($rules as $column => $rule) {
            if ($rule === 'application') {
                $this->columns[] = $column;
                unset($rules[$column]);
            }
        }
        return $rules;
    }

    public function cast(array $data): array
    {
        foreach ($this->columns as $column) {
            if (isset($data[$column])) {
                $data[$column] = $this->role . ':' . $data[$column];
            }
        }
        return $data;
    }
}


it('uses a MySQL connection that round trips full UTF-8 text through the default factory', function (): void {
    if (getenv('CYCLE_TEST_DB_DRIVER') !== 'mysql') {
        Assert::markTestSkipped('MySQL connection encoding integration.');
    }
    $database = configIntegrationContainer(environment: DatabaseFixture::settings())->service(DatabaseManager::class)->database();
    $value = 'Русский текст, café, 😀, 𐐀';
    $database->execute('CREATE TABLE cycle_test_connection_utf8 (value VARCHAR(128) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin)');
    try {
        $database->execute('INSERT INTO cycle_test_connection_utf8 (value) VALUES (?)', [new \Cycle\Database\Injection\Parameter($value)]);
        $statement = $database->query('SELECT value FROM cycle_test_connection_utf8');
        try {
            expect($statement->fetchColumn())->toBe($value);
        } finally {
            $statement->close();
        }
        $assertEncoding = static function () use ($database): void {
            $statement = $database->query('SELECT @@character_set_client AS client_charset, @@character_set_connection AS connection_charset, @@character_set_results AS result_charset');
            try {
                $row = $statement->fetch();
                expect($row['client_charset'])->toBe('utf8mb4');
                expect($row['connection_charset'])->toBe('utf8mb4');
                expect($row['result_charset'])->toBe('utf8mb4');
            } finally {
                $statement->close();
            }
        };
        $assertEncoding();

        // Force a different session encoding, then ensure that the driver
        // really reconnects and restores the configured encoding.
        $database->execute('SET NAMES latin1');
        $driver = $database->getDriver();
        $driver->disconnect();
        expect($driver->isConnected())->toBeFalse();
        $assertEncoding();
        expect($driver->isConnected())->toBeTrue();

        $second = 'Повторное подключение, 🚀, 𐐷';
        $database->execute('INSERT INTO cycle_test_connection_utf8 (value) VALUES (?)', [new \Cycle\Database\Injection\Parameter($second)]);
        $statement = $database->query('SELECT value FROM cycle_test_connection_utf8 WHERE value = ?', [new \Cycle\Database\Injection\Parameter($second)]);
        try {
            expect($statement->fetchColumn())->toBe($second);
        } finally {
            $statement->close();
        }
    } finally {
        $database->execute('DROP TABLE IF EXISTS cycle_test_connection_utf8');
    }
});

it('leaves UUID storage to an application typecast in repository queries', function (): void {
    $schema = ['custom_uuid' => uuidRecordRole(CustomUuidRecord::class)];
    $composition = (new ConfigFactory())->create(
        new Environment(['DB_DRIVER' => 'sqlite', 'DB_NAME' => ':memory:']),
        new ConfigProvider(),
        new ApplicationTypecastConfigProvider(),
        static fn (): array => [ConfigKey::ROOT => [ConfigKey::SCHEMA => $schema]],
    );
    $container = (new ContainerFactory())->create($composition->config, $composition->dependencies);
    $db = $container->service(DatabaseManager::class)->database();
    $db->execute('CREATE TABLE custom_uuids (id TEXT PRIMARY KEY)');
    $repository = $container->service(ORMInterface::class)->getRepository(CustomUuidRecord::class);
    foreach (['018f00ff-0080-7000-80ff-000000000001', 'plain-text-value'] as $key) {
        $db->execute('INSERT INTO custom_uuids VALUES (?)', [$key]);
        expect($repository->findByPK($key)?->id)->toBe('custom:' . $key);
    }
});

function uuidRecordRole(string $entity): array
{
    return [
        SchemaInterface::ENTITY => $entity,
        SchemaInterface::DATABASE => 'default',
        SchemaInterface::TABLE => 'custom_uuids',
        SchemaInterface::PRIMARY_KEY => 'id',
        SchemaInterface::COLUMNS => ['id' => 'id'],
        SchemaInterface::TYPECAST => ['id' => 'uuid'],
        SchemaInterface::RELATIONS => [],
    ];
}

it('respects the handler that accepted the UUID rule for text lookups', function (string $mode): void {
    $container = configIntegrationContainer();
    $db = $container->service(DatabaseManager::class)->database();
    $db->execute('CREATE TABLE custom_uuids (id TEXT PRIMARY KEY)');
    $key = '018f00ff-0080-7000-80ff-000000000001';
    $db->execute('INSERT INTO custom_uuids VALUES (?)', [$key]);
    $orm = $container->service(ORMInterface::class);
    $factory = $orm->getFactory();
    $role = uuidRecordRole(CustomUuidRecord::class);
    if ($mode === 'defaults') {
        $factory = $factory->withDefaultSchemaClasses([
            SchemaInterface::TYPECAST_HANDLER => [ApplicationUuidHandler::class],
        ]);
    } else {
        $role[SchemaInterface::TYPECAST_HANDLER] = [
            $mode === 'instance' ? new ApplicationUuidHandler() : ApplicationUuidHandler::class,
            UuidTypecast::class,
        ];
    }
    $view = $orm->with(factory: $factory, schema: new Schema(['record' => $role]));
    expect($view->getRepository('record')->findByPK($key)?->id)->toBe('custom:' . $key);
})->with(['chain', 'defaults', 'instance']);

it('isolates the UUID representation of two roles on the same table', function (string $first): void {
    $container = configIntegrationContainer();
    $db = $container->service(DatabaseManager::class)->database();
    $db->execute('CREATE TABLE custom_uuids (id BLOB PRIMARY KEY)');
    $db->execute("INSERT INTO custom_uuids VALUES (X'018f00ff0080700080ff000000000001')");
    $id = Uuid::fromString('018f00ff-0080-7000-80ff-000000000001');
    $orm = $container->service(ORMInterface::class)->with(schema: new Schema([
        'raw' => uuidRecordRole(CustomUuidRecord::class) + [
            SchemaInterface::TYPECAST_HANDLER => ApplicationUuidHandler::class,
        ],
        'binary' => uuidRecordRole(BinaryUuidRecord::class),
    ]));
    $orm->getSource($first);
    $binary = $orm->getRepository('binary')->findByPK($id);
    expect($binary?->id->bytes)->toBe($id->bytes)
        ->and((new Select($orm, 'raw'))->fetchOne()?->id)->toBe('custom:' . $id->bytes);
})->with(['raw', 'binary']);

final class BinaryUuidRecord
{
    public UuidInterface $id;
}

final class CustomUuidRecord
{
    public string $id;
}

it('applies active and deletion scopes to physical columns and mapped properties', function (): void {
    $container = configIntegrationContainer([ConfigKey::SCHEMA => [
        'state' => [
            SchemaInterface::ENTITY => ScopedRecord::class,
            SchemaInterface::TABLE => 'sample_states',
            SchemaInterface::PRIMARY_KEY => 'id',
            SchemaInterface::COLUMNS => ['id' => 'id', 'isActive' => 'is_active', 'deletedAt' => 'deleted_at'],
            SchemaInterface::RELATIONS => [],
        ],
    ]]);
    $db = $container->service(DatabaseManager::class)->database();
    $db->execute('CREATE TABLE sample_states (id INTEGER PRIMARY KEY, is_active INTEGER, deleted_at TEXT)');
    $db->execute("INSERT INTO sample_states VALUES (1, 1, NULL), (2, 0, NULL), (3, 1, '2026-03-20')");

    $orm = $container->service(ORMInterface::class);
    $ids = static fn ($scope) => array_column(
        (new Select($orm->with(), 'state'))->scope($scope)->orderBy('id')->fetchAll(),
        'id',
    );
    expect($ids(new ActiveScope()))->toBe([1, 3])
        ->and($ids(new ActiveScope('isActive', 0)))->toBe([2])
        ->and($ids(new NotDeletedScope()))->toBe([1, 2])
        ->and($ids(new NotDeletedScope('deletedAt')))->toBe([1, 2]);
});

final class ScopedRecord
{
    public int $id;
    public int $isActive;
    public ?string $deletedAt;
}
