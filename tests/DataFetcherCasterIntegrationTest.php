<?php

declare(strict_types=1);

namespace Componenta\Cycle\Tests;

use Componenta\Caster\CasterException;
use Componenta\Caster\CasterProviderInterface;
use Componenta\Caster\ConfigProvider as CasterConfigProvider;
use Componenta\Config\ConfigFactory;
use Componenta\Config\Environment;
use Componenta\Cycle\ConfigProvider;
use Componenta\Cycle\DataFetcher;
use Componenta\DI\ContainerFactory;
use Componenta\Stdlib\Byte;
use Cycle\Database\DatabaseManager;
use PHPUnit\Framework\Assert;

final class CasterModuleFetcher extends DataFetcher
{
    protected array $casters = [
        'labels' => 'decode:json|map:snake',
        'size' => 'byte:bits',
        'published' => 'date:rfc3339',
    ];

    /** @return array<array-key, mixed> */
    public function read(string $labels): array
    {
        $statement = $this->db->query("SELECT ? AS labels, '16' AS size, '2026-01-01T01:05+02:00' AS published", [$labels]);

        $row = $statement->fetch();
        Assert::assertIsArray($row);
        $result = $this->fetchRow($row, null, $this->valueMappers());
        Assert::assertIsArray($result);

        return $result;
    }
}

it('reads typed values and dates from SQLite and recovers after a malformed JSON row', function (): void {
    $config = (new ConfigFactory())->create(
        new Environment(['DB_DRIVER' => 'sqlite', 'DB_NAME' => ':memory:']),
        new ConfigProvider(),
        new CasterConfigProvider(),
    );
    $services = (new ContainerFactory())->create($config->config, $config->dependencies);
    $fetcher = new CasterModuleFetcher(
        $services->service(DatabaseManager::class)->database(),
        $services->service(CasterProviderInterface::class),
    );

    try {
        $fetcher->read('{');
        Assert::fail('Malformed JSON was accepted');
    } catch (CasterException $error) {
        expect($error->value)->toBe('{')
            ->and($error->getPrevious())->toBeInstanceOf(\JsonException::class);
    }
    $row = $fetcher->read('["HTTPServer", "JobName"]');
    Assert::assertInstanceOf(Byte::class, $row['size']);
    expect($row['labels'])->toBe(['http_server', 'job_name'])
        ->and($row['size']->value)->toBe(2)
        ->and($row['published'])->toBe('2025-12-31T23:05:00+00:00');
});
