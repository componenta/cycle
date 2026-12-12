<?php

declare(strict_types=1);

namespace Componenta\Cycle\Tests;

use Componenta\Config\ConfigFactory;
use Componenta\Config\ConfigKey;
use Componenta\Config\ContainerValue;
use Componenta\Config\Environment;
use Componenta\Cycle\ConfigProvider;
use Componenta\Cycle\Typecast\UuidTypecast;
use Componenta\Identity\Uuid;
use Componenta\Identity\UuidFactory;
use Componenta\Identity\UuidFactoryInterface;
use Psr\Container\ContainerInterface;
use RuntimeException;

function configuredUuidTypecast(ContainerInterface $container): UuidTypecast
{
    $composition = (new ConfigFactory())->create(new Environment([]), new ConfigProvider());
    $factory = $composition->dependencies->sections[ConfigKey::FACTORIES][UuidTypecast::class];

    return $factory(new ContainerValue($container, $composition->config));
}

it('uses scalar rules and existing UUID values without resolving the UUID factory', function (): void {
    $failure = new RuntimeException('The configured UUID factory is unavailable.');
    $container = $this->createMock(ContainerInterface::class);
    $container->expects($this->once())->method('has')->with(UuidFactoryInterface::class)->willReturn(true);
    $container->expects($this->once())->method('get')->with(UuidFactoryInterface::class)->willThrowException($failure);

    $typecast = configuredUuidTypecast($container);
    expect($typecast->setRules(['id' => 'int']))->toBe(['id' => 'int'])
        ->and($typecast->cast(['id' => 7]))->toBe(['id' => 7]);

    $uuid = Uuid::fromString('018f0000-0000-7000-8000-000000000001');
    $typecast->setRules(['token' => 'uuid']);
    expect($typecast->cast(['token' => null]))->toBe(['token' => null])
        ->and($typecast->cast(['token' => $uuid]))->toBe(['token' => $uuid])
        ->and($typecast->uncast(['token' => $uuid]))->toBe(['token' => $uuid->bytes]);

    $this->expectExceptionObject($failure);
    $typecast->cast(['token' => $uuid->bytes]);
});

it('resolves and reuses the configured factory on UUID hydration', function (): void {
    $text = '018f0000-0000-7000-8000-000000000001';
    $uuid = Uuid::fromString($text);
    $factory = $this->createMock(UuidFactoryInterface::class);
    $factory->expects($this->exactly(2))->method('fromBytes')->with($uuid->bytes)->willReturn($uuid);
    $container = $this->createMock(ContainerInterface::class);
    $container->expects($this->once())->method('has')->with(UuidFactoryInterface::class)->willReturn(true);
    $container->expects($this->once())->method('get')->with(UuidFactoryInterface::class)->willReturn($factory);

    $typecast = configuredUuidTypecast($container);
    $typecast->setRules(['token' => 'uuid']);
    expect($typecast->cast(['token' => $uuid->bytes]))->toBe(['token' => $uuid])
        ->and($typecast->cast(['token' => $text]))->toBe(['token' => $uuid]);
});

it('accepts binary text hex and stream representations', function (): void {
    $typecast = new UuidTypecast(new UuidFactory());
    $typecast->setRules(['id' => 'uuid']);
    $text = '018f0000-0000-7000-8000-000000000001';
    $bytes = hex2bin(str_replace('-', '', $text));
    $stream = fopen('php://memory', 'r+');
    fwrite($stream, $bytes);
    rewind($stream);
    try {
        foreach ([$bytes, $text, '\\x' . bin2hex($bytes), $stream] as $value) {
            $uuid = $typecast->cast(['id' => $value])['id'];
            expect($uuid->toString())->toBe($text);
            expect($typecast->uncast(['id' => $uuid]))->toBe(['id' => $bytes]);
        }
    } finally {
        fclose($stream);
    }
});

it('uses the injected factory for every database representation', function (): void {
    $text = '018f0000-0000-7000-8000-000000000001';
    $expected = Uuid::fromString($text);
    $factory = $this->createMock(UuidFactoryInterface::class);
    $factory->expects($this->exactly(4))->method('fromBytes')->with($expected->bytes)->willReturn($expected);

    $typecast = new UuidTypecast($factory);
    $typecast->setRules(['id' => 'uuid']);

    $stream = fopen('php://memory', 'r+');
    fwrite($stream, $text);
    rewind($stream);
    try {
        foreach ([$expected->bytes, $text, '\\x' . bin2hex($expected->bytes), $stream] as $value) {
            expect($typecast->cast(['id' => $value])['id'])->toBe($expected);
        }
    } finally {
        fclose($stream);
    }
});

it('rejects trailing payload in uuid stream', function (): void {
    $typecast = new UuidTypecast(new UuidFactory());
    $typecast->setRules(['id' => 'uuid']);
    $stream = fopen('php://memory', 'r+');
    fwrite($stream, "018f0000-0000-7000-8000-000000000001\ntrailing");
    rewind($stream);
    try {
        $this->expectException(\InvalidArgumentException::class);
        $typecast->cast(['id' => $stream]);
    } finally {
        fclose($stream);
    }
});

it('rejects values other than strings and streams', function (): void {
    $typecast = new UuidTypecast(new UuidFactory());
    $typecast->setRules(['id' => 'uuid']);

    $this->expectException(\InvalidArgumentException::class);
    $typecast->cast(['id' => []]);
});

it('preserves absent, null and already converted UUID values', function (): void {
    $typecast = new UuidTypecast(new UuidFactory());
    $typecast->setRules(['id' => 'uuid']);
    $uuid = Uuid::fromString('018f0000-0000-7000-8000-000000000001');

    expect($typecast->cast([]))->toBe([]);
    expect($typecast->cast(['id' => null]))->toBe(['id' => null]);
    expect($typecast->cast(['id' => $uuid]))->toBe(['id' => $uuid]);
});
