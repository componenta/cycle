<?php

declare(strict_types=1);

namespace Componenta\Cycle\Tests\Support;

use Componenta\Config\ConfigFactory;
use Componenta\Config\Environment;
use Componenta\Cycle\ConfigProvider;
use Componenta\DI\ContainerFactory;
use Cycle\Database\Config\MySQL\TcpConnectionConfig;
use Cycle\Database\DatabaseInterface;
use Cycle\Database\DatabaseManager;

final class DatabaseFixture
{
    /** @var list<string> */
    private array $drops = [];

    public function __construct(private readonly DatabaseInterface $db) {}

    /** @return array<string, string> */
    public static function settings(): array
    {
        $settings = ['DB_DRIVER' => 'sqlite'];
        foreach (['DRIVER', 'NAME', 'HOST', 'PORT', 'USER', 'PASSWORD', 'SCHEMA', 'TRUST_SERVER_CERTIFICATE'] as $key) {
            $value = getenv('CYCLE_TEST_DB_' . $key);
            if ($value !== false) {
                $settings['DB_' . $key] = $value;
            }
        }

        if ($settings['DB_DRIVER'] === 'sqlite') {
            $settings['DB_NAME'] ??= ':memory:';
        }

        return $settings;
    }

    /** @param array<int, mixed> $options */
    public static function mysql(array $options, string $defaultName = 'cycle_tests'): TcpConnectionConfig
    {
        $settings = self::settings();
        return new TcpConnectionConfig(
            database: $settings['DB_NAME'] ?? $defaultName,
            host: $settings['DB_HOST'] ?? '127.0.0.1',
            port: (int) ($settings['DB_PORT'] ?? 3306),
            user: $settings['DB_USER'] ?? 'root',
            password: $settings['DB_PASSWORD'] ?? '',
            options: $options,
        );
    }

    public static function database(bool $useEnvironment = true): DatabaseInterface
    {
        $settings = $useEnvironment ? self::settings() : ['DB_DRIVER' => 'sqlite', 'DB_NAME' => ':memory:'];
        $composition = (new ConfigFactory())->create(new Environment($settings), new ConfigProvider());

        return (new ContainerFactory())->create($composition->config, $composition->dependencies)
            ->service(DatabaseManager::class)->database();
    }

    public function table(string $name, string $columns, bool $temporary = false): void
    {
        $kind = $temporary ? 'TEMPORARY TABLE' : 'TABLE';
        $this->db->execute("CREATE $kind $name ($columns)");
        // A failed CREATE never gives this fixture ownership of the name.
        $this->drops[] = "DROP $kind $name";
    }

    public function cleanup(): void
    {
        while (($drop = array_pop($this->drops)) !== null) {
            $this->db->execute($drop);
        }
    }
}
