<?php

declare(strict_types=1);

namespace Componenta\Cycle\Tests;

use Componenta\Config\Config;
use Componenta\Config\ContainerValue;
use Componenta\Config\Environment;
use Componenta\Config\Exception\InvalidContainerValueException;
use Componenta\Cycle\ConfigKey;
use Componenta\Cycle\Factory\DatabaseFactory;
use Componenta\Cycle\Factory\ORMFactory;
use Componenta\DI\ProxyFactory;
use Cycle\Database\DatabaseInterface;
use Cycle\Database\DatabaseProviderInterface;
use Psr\Container\ContainerInterface;

it('lazy factory supports alternative database implementations', function (): void {
    $database = $this->createStub(DatabaseInterface::class);
    $database->method('getName')->willReturn('custom');
    $provider = $this->createStub(DatabaseProviderInterface::class);
    $provider->method('database')->willReturn($database);
    $container = $this->createStub(ContainerInterface::class);
    $container->method('get')->willReturn($provider);

    $services = new ContainerValue($container, new Config([], new Environment([])));
    $factory = new DatabaseFactory();
    expect($factory->lazy($services, new ProxyFactory())->getName())->toBe('custom')
        ->and($factory($services))->toBe($database);
});

it('rejects invalid database providers at both factory entry points', function (): void {
    $container = $this->createStub(ContainerInterface::class);
    $container->method('get')->willReturn(new \stdClass());
    $services = new ContainerValue($container, new Config([], new Environment([])));
    $factory = new DatabaseFactory();

    expect(fn () => $factory($services))
        ->toThrow(InvalidContainerValueException::class, DatabaseProviderInterface::class)
        ->and(fn () => $factory->lazy($services, new ProxyFactory()))
        ->toThrow(InvalidContainerValueException::class, DatabaseProviderInterface::class);
});

it('reads ORM typecast handlers from the supplied config without a separate config service', function (): void {
    $container = $this->createMock(ContainerInterface::class);
    $container->expects($this->never())->method('get');
    $config = new Config([ConfigKey::ROOT => [ConfigKey::TYPECAST_HANDLERS => 'invalid']], new Environment([]));

    expect(fn () => (new ORMFactory())(new ContainerValue($container, $config)))
        ->toThrow(\InvalidArgumentException::class, 'Cycle typecast handlers must be a list of class names.');
});
