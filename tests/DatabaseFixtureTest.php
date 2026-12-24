<?php

declare(strict_types=1);

namespace Componenta\Cycle\Tests;

use Componenta\Cycle\Benchmark\RelationDatabaseBench;
use Componenta\Cycle\Benchmark\RelationDatabaseScaleBench;
use Cycle\Database\Exception\StatementException;

require_once __DIR__ . '/../benchmarks/Fixtures.php';
require_once __DIR__ . '/../benchmarks/RelationDatabaseBench.php';
require_once __DIR__ . '/../benchmarks/RelationDatabaseScaleBench.php';

it('preserves pre-existing benchmark tables and unwinds partial setup', function (string $class, string $table): void {
    $file = tempnam(sys_get_temp_dir(), 'cycle');
    $driver = getenv('CYCLE_TEST_DB_DRIVER');
    $name = getenv('CYCLE_TEST_DB_NAME');
    try {
        putenv('CYCLE_TEST_DB_DRIVER=sqlite');
        putenv('CYCLE_TEST_DB_NAME=' . $file);
        $pdo = new \PDO('sqlite:' . $file);
        $pdo->exec("CREATE TABLE $table (id INTEGER)");
        $pdo->exec("INSERT INTO $table VALUES (7)");

        $bench = new $class();
        $params = ['binary' => false, 'kind' => 'exact', 'text' => false, 'binaryText' => false];
        try {
            expect(fn () => $bench->prepare($params))->toThrow(StatementException::class);
        } finally {
            $bench->cleanup();
            expect($pdo->query("SELECT id FROM $table")->fetchColumn())->toBe(7)
                ->and($pdo->query("SELECT name FROM sqlite_master WHERE type = 'table'")->fetchAll(\PDO::FETCH_COLUMN))
                ->toBe([$table]);
        }
    } finally {
        putenv($driver === false ? 'CYCLE_TEST_DB_DRIVER' : 'CYCLE_TEST_DB_DRIVER=' . $driver);
        putenv($name === false ? 'CYCLE_TEST_DB_NAME' : 'CYCLE_TEST_DB_NAME=' . $name);
        unset($pdo, $bench);
        gc_collect_cycles();
        unlink($file);
    }
})->with([
    'second table' => [RelationDatabaseBench::class, 'cycle_bench_owners'],
    'scale table' => [RelationDatabaseScaleBench::class, 'cycle_bench_scale'],
]);
