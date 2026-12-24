<?php

declare(strict_types=1);

namespace Componenta\Cycle\Benchmark;

use RuntimeException;

require_once dirname(__DIR__) . '/vendor/autoload.php';

$root = getenv('CYCLE_BENCH_SOURCE_ROOT');
if ($root !== false && $root !== '') {
    $root = realpath($root);
    if ($root === false || !is_dir($root) || !is_file($root . '/DataFetcher.php')) {
        throw new RuntimeException('CYCLE_BENCH_SOURCE_ROOT must point to the package src directory.');
    }
    // Load every package class from the chosen revision, even if Composer's
    // current classmap was optimized. Never mix the two source trees.
    spl_autoload_register(static function (string $class) use ($root): void {
        $prefix = 'Componenta\\Cycle\\';
        if (!str_starts_with($class, $prefix)) {
            return;
        }
        $file = $root . '/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
        if (!is_file($file)) {
            throw new RuntimeException('Missing class in comparison source: ' . $class);
        }
        require $file;
    }, prepend: true);
}

function check(bool $condition): void
{
    if (!$condition) {
        throw new RuntimeException('Benchmark preflight returned an unexpected result.');
    }
}

require_once __DIR__ . '/Fixtures.php';
