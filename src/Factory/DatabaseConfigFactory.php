<?php

declare(strict_types=1);

namespace Componenta\Cycle\Factory;

use Componenta\Cycle\Exception\DatabaseConfigException;
use Cycle\Database\Config\DatabaseConfig;
use Cycle\Database\Config\MySQL\TcpConnectionConfig as MySQLTcpConnectionConfig;
use Cycle\Database\Config\MySQLDriverConfig;
use Cycle\Database\Config\Postgres\TcpConnectionConfig as PostgresTcpConnectionConfig;
use Cycle\Database\Config\PostgresDriverConfig;
use Cycle\Database\Config\SQLite\FileConnectionConfig;
use Cycle\Database\Config\SQLite\MemoryConnectionConfig;
use Cycle\Database\Config\SQLiteDriverConfig;
use Cycle\Database\Config\SQLServer\TcpConnectionConfig as SQLServerTcpConnectionConfig;
use Cycle\Database\Config\SQLServerDriverConfig;
use Componenta\Config\ContainerValue;
use Componenta\Config\Environment;

class DatabaseConfigFactory
{
    public function __invoke(ContainerValue $container): DatabaseConfig
    {
        $env = $container->config->environment;
        $driver = $env->string('DB_DRIVER');

        return new DatabaseConfig([
            'default' => 'default',
            'databases' => [
                'default' => [
                    'connection' => $driver,
                ],
            ],
            'connections' => [
                $driver => $this->createDriverConfig($driver, $env),
            ],
        ]);
    }

    private function createDriverConfig(string $driver, Environment $env): SQLiteDriverConfig|MySQLDriverConfig|PostgresDriverConfig|SQLServerDriverConfig
    {
        return match ($driver) {
            'sqlite' => $this->createSQLiteDriverConfig($env),
            'mysql' => $this->createMySQLDriverConfig($env),
            'postgres', 'pgsql' => $this->createPostgresDriverConfig($env),
            'sqlserver', 'mssql' => $this->createSQLServerDriverConfig($env),
            default => throw DatabaseConfigException::unsupportedDriver($driver),
        };
    }

    /** @return non-empty-string */
    private static function required(Environment $env, string $key, ?string $default = null): string
    {
        $value = $default === null ? $env->string($key) : $env->string($key, $default);
        if ($value === '') {
            throw DatabaseConfigException::missingOption($key);
        }

        return $value;
    }

    /** @return non-empty-string|null */
    private static function password(Environment $env): ?string
    {
        $value = $env->string('DB_PASSWORD', '');
        return $value === '' ? null : $value;
    }

    /** @return int<1, 65535> */
    private static function port(Environment $env, int $default): int
    {
        $port = $env->int('DB_PORT', $default);
        if ($port < 1 || $port > 65535) {
            throw new DatabaseConfigException('DB_PORT must be between 1 and 65535.');
        }

        return $port;
    }

    private function createSQLiteDriverConfig(Environment $env): SQLiteDriverConfig
    {
        $database = self::required($env, 'DB_NAME');

        return new SQLiteDriverConfig(
            driver: \Componenta\Cycle\Internal\Database\SQLiteDriver::class,
            connection: $database === ':memory:'
                ? new MemoryConnectionConfig()
                : new FileConnectionConfig(database: $database),
            queryCache: false,
        );
    }

    private function createMySQLDriverConfig(Environment $env): MySQLDriverConfig
    {
        return new MySQLDriverConfig(
            driver: \Componenta\Cycle\Internal\Database\MySQLDriver::class,
            connection: new MySQLTcpConnectionConfig(
                database: self::required($env, 'DB_NAME'),
                host: self::required($env, 'DB_HOST', '127.0.0.1'),
                port: self::port($env, 3306),
                charset: 'utf8mb4',
                user: self::required($env, 'DB_USER'),
                password: self::password($env),
                // DBAL's legacy SET NAMES UTF8 initialization would
                // override the DSN and discard four-byte Unicode support.
                // 1002 is PDO MySQL's initialization-command option (also
                // used by DBAL); avoid the PHP 8.5 deprecated PDO alias.
                options: [1002 => 'SET NAMES utf8mb4'],
            ),
            queryCache: false,
        );
    }

    private function createPostgresDriverConfig(Environment $env): PostgresDriverConfig
    {
        return new PostgresDriverConfig(
            driver: \Componenta\Cycle\Internal\Database\PostgresDriver::class,
            connection: new PostgresTcpConnectionConfig(
                database: self::required($env, 'DB_NAME'),
                host: self::required($env, 'DB_HOST', '127.0.0.1'),
                port: self::port($env, 5432),
                user: self::required($env, 'DB_USER'),
                password: self::password($env),
            ),
            schema: self::required($env, 'DB_SCHEMA', 'public'),
            queryCache: false,
        );
    }

    private function createSQLServerDriverConfig(Environment $env): SQLServerDriverConfig
    {
        return new SQLServerDriverConfig(
            driver: \Componenta\Cycle\Internal\Database\SQLServerDriver::class,
            connection: new SQLServerTcpConnectionConfig(
                database: self::required($env, 'DB_NAME'),
                host: self::required($env, 'DB_HOST', '127.0.0.1'),
                port: self::port($env, 1433),
                trustServerCertificate: $env->bool('DB_TRUST_SERVER_CERTIFICATE', false),
                user: self::required($env, 'DB_USER'),
                password: self::password($env),
            ),
            queryCache: false,
        );
    }
}
