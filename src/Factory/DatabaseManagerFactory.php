<?php

declare(strict_types=1);

namespace Componenta\Cycle\Factory;

use Componenta\Config\ContainerValue;
use Componenta\DI\LazyServiceFactoryInterface;
use Componenta\DI\ProxyFactoryInterface;
use Cycle\Database\Config\DatabaseConfig;
use Cycle\Database\DatabaseManager;

final class DatabaseManagerFactory implements LazyServiceFactoryInterface
{
    public function __invoke(ContainerValue $container): DatabaseManager
    {
        return new DatabaseManager($container->service(DatabaseConfig::class));
    }

    public function lazy(ContainerValue $container, ProxyFactoryInterface $proxyFactory, array $context = []): object
    {
        return $proxyFactory->makeLazy(
            DatabaseManager::class,
            fn(object $instance) => $instance->__construct($container->service(DatabaseConfig::class)),
        );
    }
}
