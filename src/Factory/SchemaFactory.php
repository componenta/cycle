<?php

declare(strict_types=1);

namespace Componenta\Cycle\Factory;

use Componenta\Cycle\ConfigKey;
use Cycle\ORM\Schema;
use Componenta\Config\ContainerValue;

final class SchemaFactory
{
    public function __invoke(ContainerValue $container): Schema
    {
        $schema = $container->config->array(ConfigKey::ROOT, [])[ConfigKey::SCHEMA] ?? [];
        if (!is_array($schema)) {
            throw new \InvalidArgumentException('Cycle schema must be an array.');
        }

        return new Schema($schema);
    }
}
