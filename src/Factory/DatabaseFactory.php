<?php

declare(strict_types=1);

namespace Componenta\Cycle\Factory;

use Componenta\Config\ContainerValue;
use Componenta\DI\LazyServiceFactoryInterface;
use Componenta\DI\ProxyFactoryInterface;
use Cycle\Database\Database;
use Cycle\Database\DatabaseInterface;
use Cycle\Database\DatabaseManager;
use Cycle\Database\DatabaseProviderInterface;

final class DatabaseFactory implements LazyServiceFactoryInterface
{
    public function __invoke(ContainerValue $container): DatabaseInterface
    {
        return $container->service(DatabaseProviderInterface::class)->database();
    }

    public function lazy(ContainerValue $container, ProxyFactoryInterface $proxyFactory, array $context = []): object
    {
        $provider = $container->service(DatabaseProviderInterface::class);

        // The native manager guarantees a Database instance. An arbitrary
        // provider only promises DatabaseInterface and may return another class.
        if (!$provider instanceof DatabaseManager) {
            return $provider->database();
        }

        return $proxyFactory->makeProxy(
            Database::class,
            static fn(object $proxy): DatabaseInterface => $provider->database(),
        );
    }
}
