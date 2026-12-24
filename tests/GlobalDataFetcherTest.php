<?php

declare(strict_types=1);

use Componenta\Cycle\DataFetcher;
use Componenta\Cycle\Tests\Support\DatabaseFixture;

require_once __DIR__ . '/Support/DatabaseFixture.php';

class GlobalRecordFetcher extends DataFetcher
{
    public function __invoke(): iterable
    {
        return $this->doFetch();
    }
}

final class HTTPLogFetcher extends GlobalRecordFetcher {}
final class Fetcher extends GlobalRecordFetcher {}

it('derives table names for acronyms and for a class named Fetcher', function (): void {
    $db = DatabaseFixture::database(false);
    $db->execute('CREATE TABLE http_logs AS SELECT 1 AS id');
    $db->execute('CREATE TABLE fetchers AS SELECT 2 AS id');
    expect((new HTTPLogFetcher($db))())->toBe([['id' => 1]])
        ->and((new Fetcher($db))())->toBe([['id' => 2]]);
});

it('derives a table name from a class in the global namespace', function (): void {
    $db = DatabaseFixture::database(false);
    $db->execute('CREATE TABLE global_records (id INTEGER)');
    $db->execute('INSERT INTO global_records VALUES (1)');

    expect((new GlobalRecordFetcher($db))())->toBe([['id' => 1]]);
});
