# Binary UUIDs in SQLite · Двоичные UUID в SQLite

**Проверьте базу до смены привязки параметров.** SQLite различает TEXT и BLOB даже при совпадении всех байтов. В таблице с первичным ключом могут быть оба варианта одного UUID. Проверяйте каждую колонку ключа и все ссылки, включая таблицы связей. На время переноса остановите запись. Сделайте резервную копию и сначала проверьте восстановление и миграцию на копии.

**Check storage before switching parameter binding.** SQLite distinguishes TEXT and BLOB even for identical bytes. Both forms of a UUID can coexist under a primary key. Inventory every UUID and referencing column, including join tables. Stop writes, back up the database and rehearse recovery and migration on a copy.

```sql
SELECT typeof(id), length(CAST(id AS BLOB)), count(*)
FROM records GROUP BY 1, 2;

SELECT hex(id), count(*)
FROM records GROUP BY CAST(id AS BLOB) HAVING count(*) > 1;
```

Пример рассчитан на UTF-8, первичный ключ `records.id BLOB NOT NULL` и единственную ссылку `children.record_id BLOB REFERENCES records(id)`. Колонки содержат исходные 16 байт UUID. Проверьте происхождение данных, кодировку, триггеры и внешние ключи. Для текстовых UUID из 36 символов нужен разбор строки. При совпадениях определите судьбу каждой записи и её ссылок вручную.

This example assumes UTF-8, a primary key `records.id BLOB NOT NULL`, a single reference `children.record_id BLOB REFERENCES records(id)` and 16 raw bytes per UUID. Verify byte provenance, encoding, triggers and references. Canonical 36-character UUIDs require parsing. Resolve collisions and all associated references explicitly.

```php
function migrateRecordUuids(PDO $db): void
{
    if ($db->inTransaction() || $db->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'sqlite'
        || $db->getAttribute(PDO::ATTR_ERRMODE) !== PDO::ERRMODE_EXCEPTION
        || $db->query('PRAGMA encoding')->fetchColumn() !== 'UTF-8'
        || (int) $db->query('PRAGMA foreign_keys')->fetchColumn() !== 1
    ) {
        throw new LogicException('Use a dedicated UTF-8 SQLite connection with foreign keys and exceptions enabled.');
    }

    $db->beginTransaction();
    try {
        $db->exec('PRAGMA defer_foreign_keys = ON');
        $invalid = $db->query(<<<'SQL'
            SELECT id FROM records
            WHERE typeof(id) NOT IN ('text','blob') OR length(CAST(id AS BLOB)) <> 16
            UNION ALL
            SELECT record_id FROM children
            WHERE record_id IS NOT NULL AND (
                typeof(record_id) NOT IN ('text','blob') OR length(CAST(record_id AS BLOB)) <> 16
            )
            LIMIT 1
            SQL);
        if ($invalid->fetch() !== false) {
            throw new RuntimeException('Unexpected UUID representation.');
        }
        $conflict = $db->query(<<<'SQL'
            SELECT hex(id) FROM records GROUP BY CAST(id AS BLOB) HAVING count(*) > 1 LIMIT 1
            SQL);
        if ($conflict->fetch() !== false) {
            throw new RuntimeException('Conflicting UUIDs. Reconcile records and their references first.');
        }

        $db->exec("UPDATE children SET record_id = CAST(record_id AS BLOB) WHERE typeof(record_id) = 'text'");
        $db->exec("UPDATE records SET id = CAST(id AS BLOB) WHERE typeof(id) = 'text'");
        if ($db->query('PRAGMA foreign_key_check')->fetch() !== false) {
            throw new RuntimeException('Unresolved foreign keys.');
        }

        $db->commit();
    } catch (Throwable $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        throw $e;
    }
}
```

Сверьте число строк и значения `hex()` ключей до и после переноса. Повторите проверку типов и `PRAGMA foreign_key_check`. Затем проверьте чтение записей и связей через ORM и DBAL. Установка пакета не запускает этот пример.

Compare row counts and `hex()` values before and after the migration. Repeat the storage checks and `PRAGMA foreign_key_check`. Verify records and relations through ORM and DBAL. Installing the package never runs this example.
