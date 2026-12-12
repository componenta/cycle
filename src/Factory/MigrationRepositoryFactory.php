<?php

declare(strict_types=1);

namespace Componenta\Cycle\Factory;

use Componenta\Config\ContainerValue;
use Cycle\Migrations\Config\MigrationConfig;
use Cycle\Migrations\FileRepository;

final class MigrationRepositoryFactory
{
    public function __invoke(ContainerValue $container): FileRepository
    {
        return new FileRepository(
            $container->service(MigrationConfig::class),
        );
    }
}