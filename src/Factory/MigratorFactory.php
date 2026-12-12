<?php

declare(strict_types=1);

namespace Componenta\Cycle\Factory;

use Componenta\Config\ContainerValue;
use Componenta\DI\LazyServiceFactoryInterface;
use Componenta\DI\ProxyFactoryInterface;
use Cycle\Database\DatabaseManager;
use Cycle\Migrations\Config\MigrationConfig;
use Cycle\Migrations\Migrator;
use Cycle\Migrations\RepositoryInterface;

final class MigratorFactory implements LazyServiceFactoryInterface
{
    public function __invoke(ContainerValue $container): Migrator
    {
        return new Migrator(
            $container->get(MigrationConfig::class),
            $container->get(DatabaseManager::class),
            $container->get(RepositoryInterface::class),
        );
    }

    public function lazy(ContainerValue $container, ProxyFactoryInterface $proxyFactory, array $context = []): object
    {
        return $proxyFactory->makeLazy(
            Migrator::class,
            fn(object $instance) => $instance->__construct(
                $container->get(MigrationConfig::class),
                $container->get(DatabaseManager::class),
                $container->get(RepositoryInterface::class),
            ),
        );
    }
}
