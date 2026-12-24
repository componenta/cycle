<?php

declare(strict_types=1);

namespace Componenta\Cycle\Factory;

use Componenta\Config\ContainerValue;
use Componenta\DI\LazyServiceFactoryInterface;
use Componenta\DI\ProxyFactoryInterface;
use Cycle\Database\DatabaseManager;
use Cycle\Database\DatabaseProviderInterface;
use Cycle\Migrations\Config\MigrationConfig;
use Cycle\Migrations\Migrator;
use Cycle\Migrations\RepositoryInterface;

final class MigratorFactory implements LazyServiceFactoryInterface
{
    public function __invoke(ContainerValue $container): Migrator
    {
        return new Migrator(
            $container->service(MigrationConfig::class),
            self::manager($container),
            $container->service(RepositoryInterface::class),
        );
    }

    public function lazy(ContainerValue $container, ProxyFactoryInterface $proxyFactory, array $context = []): object
    {
        return $proxyFactory->makeLazy(
            Migrator::class,
            fn(object $instance) => $instance->__construct(
                $container->service(MigrationConfig::class),
                self::manager($container),
                $container->service(RepositoryInterface::class),
            ),
        );
    }

    private static function manager(ContainerValue $container): DatabaseManager
    {
        $provider = $container->service(DatabaseProviderInterface::class);
        // Cycle Migrations enumerates databases only for a DatabaseManager.
        if (!$provider instanceof DatabaseManager) {
            throw new \LogicException('Migrations require a DatabaseManager as the database provider.');
        }

        return $provider;
    }
}
