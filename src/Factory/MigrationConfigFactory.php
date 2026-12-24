<?php

declare(strict_types=1);

namespace Componenta\Cycle\Factory;

use Componenta\Cycle\ConfigKey;
use Cycle\Migrations\Config\MigrationConfig;
use Componenta\Config\ContainerValue;

final class MigrationConfigFactory
{
    public function __invoke(ContainerValue $container): MigrationConfig
    {
        $config = $container->config->array(ConfigKey::ROOT, []);

        $migrations = $config[ConfigKey::MIGRATIONS] ?? [];
        if (!is_array($migrations)) {
            throw new \InvalidArgumentException('Cycle migration settings must be an array.');
        }

        return new MigrationConfig([
            'directory' => $migrations['directory'] ?? getcwd() . '/migrations',
            'vendorDirectories' => $migrations['vendorDirectories'] ?? [],
            'namespace' => $migrations['namespace'] ?? 'Migration',
            'table' => $migrations['table'] ?? 'migrations',
            'safe' => $migrations['safe'] ?? true,
        ]);
    }
}
