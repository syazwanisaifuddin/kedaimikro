<?php

declare(strict_types=1);

namespace KedaiMikro\Common\Database;

use PDO;

/** Runs idempotent `CREATE TABLE IF NOT EXISTS` statements (portable across SQLite, PostgreSQL and MySQL). */
final class Migrator
{
    /** @param list<string> $statements */
    public static function run(PDO $pdo, array $statements): void
    {
        foreach ($statements as $sql) {
            $pdo->exec($sql);
        }
    }
}
