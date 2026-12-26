<?php

declare(strict_types=1);

namespace Componenta\Cycle\Tests;

use Componenta\Caster\CasterInterface;
use Componenta\Caster\CasterProviderInterface;
use Componenta\Cycle\DataFetcher;
use Cycle\Database\DatabaseInterface;

it('maps only registered input fields including nulls and keeps the original row across projections', function (): void {
    $fetch = new class($this->createStub(DatabaseInterface::class)) extends DataFetcher {
        protected array $fieldMapping = ['amount' => 'total'];
        public string $prefix = 'A';

        public function __invoke(array $rows): iterable
        {
            return $this->fetchResults($rows);
        }

        protected function valueMappers(): array
        {
            return [
                'amount' => $this->decorate(...),
                'HTTP_code' => static fn (?int $value, array $row): string => ($row['amount'] ?? '-') . '/' . ($value ?? 'null'),
            ];
        }

        private function decorate(string $value): string
        {
            return $this->prefix . $value;
        }

        protected function mapRow(): never
        {
            throw new \LogicException('Unregistered helpers must not run.');
        }
    };

    expect($fetch([
        ['amount' => '42', 'HTTP_code' => null, 'row' => 'ok'],
        ['total' => '3.5'],
        ['amount' => '42', 'total' => '3.5'],
        ['HTTP_code' => 200],
    ]))->toBe([
        ['total' => 'A42', 'hTTPCode' => '42/null', 'row' => 'ok'],
        ['total' => '3.5'],
        ['total' => '3.5'],
        ['hTTPCode' => '-/200'],
    ]);

    $copy = clone $fetch;
    $copy->prefix = 'B';
    expect($copy([['amount' => '2']]))->toBe([['total' => 'B2']]);
});

it('keeps the registered callbacks local to each fetch including a nested read', function (): void {
    $fetch = new class($this->createStub(DatabaseInterface::class)) extends DataFetcher {
        public string $prefix = 'outer';

        public function __invoke(iterable $rows): iterable
        {
            return $this->fetchResults($rows);
        }

        protected function valueMappers(): array
        {
            $prefix = $this->prefix;
            return ['id' => static fn (int $id): string => $prefix . $id];
        }
    };

    $rows = (static function () use ($fetch) {
        yield ['id' => 1];
        $fetch->prefix = 'nested';
        expect($fetch([['id' => 3]]))->toBe([['id' => 'nested3']]);
        yield ['id' => 2];
    })();

    expect($fetch($rows))->toBe([['id' => 'outer1'], ['id' => 'outer2']]);
});

it('rejects invalid mapper registrations even for empty results', function (array $invalid): void {
    $fetch = new class($this->createStub(DatabaseInterface::class)) extends DataFetcher {
        public array $registrations;

        public function __invoke(array $registrations): iterable
        {
            $this->registrations = $registrations;
            return $this->fetchResults([]);
        }

        protected function valueMappers(): array
        {
            return $this->registrations;
        }
    };

    expect(fn () => $fetch($invalid))->toThrow(\InvalidArgumentException::class, 'Value mappers');
})->with([
    'method name string' => [['title' => 'trim']],
    'empty input name' => [['' => static fn () => null]],
    'numeric input name' => [[static fn () => null]],
]);

it('mapping preserves custom hooks and caster order', function (bool $referenced): void {
    $caster = $this->createStub(CasterInterface::class);
    $caster->method('cast')->willReturnCallback(static fn(mixed $value): int => (int) $value);
    $provider = $this->createStub(CasterProviderInterface::class);
    $provider->method('provide')->willReturnMap([['integer', $caster]]);

    $fetcher = new MappingContractFetcher($this->createStub(DatabaseInterface::class), $provider);
    $query = (object) ['increment' => 2];
    $row = ['total_value' => '5', 'hidden_value' => 'hidden', 'first_name' => 'Alice'];
    $total = '5';
    if ($referenced) {
        $row['total_value'] = &$total;
    }

    expect($fetcher($row, $query))->toBe([
        'amount' => 7,
        'customName' => 'ALICE',
        'rawTotal' => '5',
    ])->and($total)->toBe('5');
})->with(['literal row' => false, 'referenced field' => true]);

it('mapping uses current configuration and clone state', function (): void {
    $caster = $this->createStub(CasterInterface::class);
    $caster->method('cast')->willReturnCallback(static fn(mixed $value): int => (int) $value);
    $provider = $this->createStub(CasterProviderInterface::class);
    $provider->method('provide')->willReturnMap([['integer', $caster]]);
    $fetcher = new MappingContractFetcher($this->createStub(DatabaseInterface::class), $provider);
    $clone = clone $fetcher;
    $clone->renameAmount('newAmount');

    $row = ['total_value' => '5'];
    $query = (object) ['increment' => 1];
    expect($fetcher($row, $query))->toBe(['amount' => 6, 'rawTotal' => '5']);
    expect($clone($row, $query))->toBe(['newAmount' => 6, 'rawTotal' => '5']);
});

it('default mapping uses current field and caster configuration', function (): void {
    $caster = $this->createStub(CasterInterface::class);
    $caster->method('cast')->willReturnCallback(static fn(mixed $value): int => (int) $value);
    $provider = $this->createStub(CasterProviderInterface::class);
    $provider->method('provide')->willReturnMap([['integer', $caster]]);
    $fetcher = new PlainMappingFetcher($this->createStub(DatabaseInterface::class), $provider);
    $row = ['total_value' => '5', 'first_name' => 'Alice', 'hidden_value' => 'hidden'];

    expect($fetcher($row))->toBe(['amount' => '5', 'firstName' => 'Alice']);
    $fetcher->enableAmountCaster();
    expect($fetcher($row))->toBe(['amount' => 5, 'firstName' => 'Alice']);
});

it('cached default names preserve mutable policy and varied projections', function (): void {
    $fetcher = new MutableDefaultMappingFetcher($this->createStub(DatabaseInterface::class));

    expect($fetcher(['first_name' => 'Alice']))->toBe(['firstName' => 'Alice']);
    $fetcher->rename('first_name', 'displayName');
    expect($fetcher(['first_name' => 'Alice']))->toBe(['displayName' => 'Alice']);
    $fetcher->resetMapping();
    $fetcher->autoMap(false);
    expect($fetcher(['first_name' => 'Alice']))->toBe(['first_name' => 'Alice']);
    $fetcher->autoMap(true);

    // More distinct names than the bounded cache can retain, including
    // names longer than its admission limit.
    $row = [];
    $expected = [];
    for ($i = 0; $i < 300; ++$i) {
        $row['field_' . $i . '_value'] = $i;
        $expected['field' . $i . 'Value'] = $i;
    }
    $longName = str_repeat('x', 200);
    $row[$longName . '_value'] = 'long';
    $expected[$longName . 'Value'] = 'long';
    expect($fetcher($row))->toBe($expected);
    expect($fetcher($row))->toBe($expected);

    // Multiple names can map to one output key: preserve row order and
    // the original last-write-wins semantics.
    expect($fetcher(['first_name' => 'first', 'firstName' => 'second']))->toBe(['firstName' => 'second']);
    expect($fetcher(['first_name' => 'Alice']))->toBe(['firstName' => 'Alice']);
});

it('honors overridden naming hooks during default mapping', function (): void {
    $fetcher = new CustomSnakeMappingFetcher($this->createStub(DatabaseInterface::class));
    expect($fetcher(['first_name' => 'Alice']))->toBe(['custom_first_name' => 'Alice']);
    $fetcher->disableCamelCase();
    expect($fetcher(['first_name' => 'Alice', 'total_value' => 2]))
        ->toBe(['custom_first_name' => 'Alice', 'amount' => 2]);
});

it('rejects declared casters without a provider during construction', function (): void {
    $db = $this->createStub(DatabaseInterface::class);
    expect(fn () => new MappingContractFetcher($db))->toThrow(
        \LogicException::class, MappingContractFetcher::class . ' declares casters but has no CasterProvider.',
    );
});

it('missing caster provider fails through public fetch', function (): void {
    $fetcher = new PlainMappingFetcher($this->createStub(DatabaseInterface::class));
    $fetcher->enableAmountCaster();
    $this->expectException(\RuntimeException::class);
    $this->expectExceptionMessage('Caster "integer" is registered for field "total_value", but CasterProvider is not provided');

    $fetcher(['total_value' => '5']);
});

it('unknown caster fails through public fetch', function (): void {
    $provider = $this->createStub(CasterProviderInterface::class);
    $provider->method('provide')->willReturn(null);
    $fetcher = new MappingContractFetcher($this->createStub(DatabaseInterface::class), $provider);
    $this->expectException(\RuntimeException::class);
    $this->expectExceptionMessage('Caster "integer" for field "total_value" cannot be resolved from CasterProvider');

    $fetcher(['total_value' => '5'], (object) ['increment' => 1]);
});

final class MappingContractFetcher extends DataFetcher
{
    protected array $fieldMapping = ['total_value' => 'amount', 'first_name' => 'customName'];
    protected array $casters = ['total_value' => 'integer'];
    protected array $excluded = ['hiddenValue'];

    public function __invoke(array $row, object $query): array
    {
        return $this->fetchResults([$row], $query)[0];
    }

    public function renameAmount(string $name): void
    {
        $this->fieldMapping['total_value'] = $name;
    }

    protected function valueMappers(): array
    {
        return [
            'first_name' => static fn (string $value): string => strtoupper($value),
            'total_value' => $this->adjustTotal(...),
        ];
    }

    private function adjustTotal(int $value, array $data, ?object $query): int
    {
        if ($data['total_value'] !== '5') {
            throw new \LogicException('The mapper must receive the original row.');
        }

        return $value + $query->increment;
    }

    protected function transformData(array $data, ?object $query, array $valueMappers): array
    {
        return parent::transformData($data, $query, $valueMappers) + ['rawTotal' => $data['total_value']];
    }
}


class PlainMappingFetcher extends DataFetcher
{
    protected array $fieldMapping = ['total_value' => 'amount'];
    protected array $excluded = ['hiddenValue'];

    public function __invoke(array $row): array
    {
        return $this->fetchResults([$row])[0];
    }

    public function enableAmountCaster(): void
    {
        $this->casters['total_value'] = 'integer';
    }
}

final class CustomSnakeMappingFetcher extends PlainMappingFetcher
{
    public function disableCamelCase(): void
    {
        $this->autoMapToCamelCase = false;
    }

    protected function fieldNameMapper(): ?\Closure
    {
        return static fn (string $name): string => 'custom_' . $name;
    }
}


final class MutableDefaultMappingFetcher extends DataFetcher
{
    public function __invoke(array $row): array
    {
        return $this->fetchResults([$row])[0];
    }

    public function rename(string $from, string $to): void
    {
        $this->fieldMapping[$from] = $to;
    }

    public function resetMapping(): void
    {
        $this->fieldMapping = [];
    }

    public function autoMap(bool $enabled): void
    {
        $this->autoMapToCamelCase = $enabled;
    }
}

it('reuses only default conversions without caching virtual naming decisions', function (): void {
    $fetcher = new StatefulNamingFetcher($this->createStub(DatabaseInterface::class));
    expect($fetcher->beforeParent)->toBe('initialName');
    expect($fetcher(['first_name' => 'Alice', 'other_name' => 1]))->toBe([
        'firstName_1' => 'ALICE', 'otherName_2' => 1,
    ]);
    expect($fetcher(['first_name' => 'Bob']))->toBe(['firstName_3' => 'BOB']);
    $fetcher->rename('first_name', 'displayName');
    expect($fetcher(['first_name' => 'Eve']))->toBe(['displayName' => 'EVE']);
    $fetcher->rename('first_name', null);
    expect($fetcher(['first_name' => 'Sam']))->toBe(['firstName_4' => 'SAM']);
});

final class StatefulNamingFetcher extends DataFetcher
{
    public string $beforeParent;
    private int $calls = 0;

    public function __construct(DatabaseInterface $db)
    {
        $this->beforeParent = parent::snakeToCamel('initial_name');
        parent::__construct($db);
    }

    public function __invoke(array $row): array
    {
        return $this->fetchResults([$row])[0];
    }

    public function rename(string $from, ?string $to): void
    {
        if ($to === null) {
            unset($this->fieldMapping[$from]);
        } else {
            $this->fieldMapping[$from] = $to;
        }
    }

    protected function fieldNameMapper(): ?\Closure
    {
        return fn (string $name): string => $this->snakeToCamel($name) . '_' . ++$this->calls;
    }

    protected function valueMappers(): array
    {
        return ['first_name' => static fn (string $value): string => strtoupper($value)];
    }
}

it('isolates the original input of each mapper even with a reference parameter', function (): void {
    $fetch = new class($this->createStub(DatabaseInterface::class)) extends DataFetcher {
        public function __invoke(): iterable
        {
            return $this->fetchResults([['a' => 1, 'b' => 2]]);
        }

        protected function valueMappers(): array
        {
            return [
                'a' => static function (int $value, array &$row): int {
                    unset($row['b']);
                    return $value;
                },
                'b' => static fn (int $value, array $row): int => $value + 10 * $row['a'],
            ];
        }
    };
    expect($fetch())->toBe([['a' => 1, 'b' => 12]]);
});
