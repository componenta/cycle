<?php

declare(strict_types=1);

namespace Componenta\Cycle\Factory;

use Componenta\Config\ContainerValue;
use Componenta\DI\LazyServiceFactoryInterface;
use Componenta\DI\ProxyFactoryInterface;
use Cycle\ORM\EntityManager;
use Cycle\ORM\ORMInterface;

final class EntityManagerFactory implements LazyServiceFactoryInterface
{
    public function __invoke(ContainerValue $container): EntityManager
    {
        return new EntityManager(
            $container->service(ORMInterface::class),
        );
    }

    public function lazy(ContainerValue $container, ProxyFactoryInterface $proxyFactory, array $context = []): object
    {
        return $proxyFactory->makeLazy(
            EntityManager::class,
            fn(object $instance) => $instance->__construct($container->service(ORMInterface::class)),
        );
    }
}
