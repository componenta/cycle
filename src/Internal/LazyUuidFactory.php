<?php

declare(strict_types=1);

namespace Componenta\Cycle\Internal;

use Closure;
use Componenta\Identity\RfcUuidInterface;
use Componenta\Identity\UuidFactoryInterface;
use Componenta\Identity\UuidInterface;

/** @internal */
final class LazyUuidFactory implements UuidFactoryInterface
{
    private ?UuidFactoryInterface $factory = null;

    /** @param Closure(): UuidFactoryInterface $resolve */
    public function __construct(private readonly Closure $resolve) {}

    public function generate(): UuidInterface
    {
        return $this->factory()->generate();
    }

    public function fromBytes(string $bytes): RfcUuidInterface
    {
        return $this->factory()->fromBytes($bytes);
    }

    private function factory(): UuidFactoryInterface
    {
        return $this->factory ??= ($this->resolve)();
    }
}
