<?php
declare(strict_types=1);

function isPostgres(PDO|MongoAdapter $db): bool {
    return $db instanceof PDO && $db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'pgsql';
}

function isMongo(PDO|MongoAdapter $db): bool {
    return $db instanceof MongoAdapter;
}

// Violation d’unicité, quel que soit le moteur : SQLSTATE 23505 (PostgreSQL), erreur 1062 (MySQL, MariaDB) ou E11000 (MongoDB).
function duplicateKey(Throwable $error): bool {
    if ($error instanceof PDOException) {
        return $error->getCode() === '23505' || (int)($error->errorInfo[1] ?? 0) === 1062;
    }
    if ($error instanceof \MongoDB\Driver\Exception\BulkWriteException) {
        foreach ($error->getWriteResult()->getWriteErrors() as $writeError) {
            if ($writeError->getCode() === 11000) return true;
        }
    }
    return $error instanceof \MongoDB\Driver\Exception\Exception && $error->getCode() === 11000;
}

// MongoDB signale immédiatement deux transactions qui modifient le même document, là où SQL fait attendre la seconde.
function transientConflict(Throwable $error): bool {
    return $error instanceof \MongoDB\Driver\Exception\RuntimeException
        && ($error->hasErrorLabel('TransientTransactionError') || $error->getCode() === 112);
}

function insertId(PDO $db, string $query, array $values): int {
    if (isPostgres($db)) return (int)sql($db, $query . ' RETURNING id', $values)->fetchColumn();
    sql($db, $query, $values);
    return (int)$db->lastInsertId();
}

// Les colonnes et expressions viennent exclusivement des requêtes définies dans le code.
function onConflict(PDO $db, string $keys, string $update): string {
    return isPostgres($db) ? " ON CONFLICT ($keys) DO UPDATE SET $update" : " ON DUPLICATE KEY UPDATE $update";
}

function skipDuplicate(PDO $db, string $keys, string $column): string {
    return isPostgres($db) ? " ON CONFLICT ($keys) DO NOTHING" : " ON DUPLICATE KEY UPDATE $column=$column";
}

function schemaSql(PDO $db, string $module): string {
    $dir = dirname(__DIR__) . '/data/' . (isPostgres($db) ? 'pgsql/' : '');
    $source = file_get_contents($dir . $module . '.sql');
    if ($source === false) throw new RuntimeException("Schéma SQL indisponible pour $module.");
    return $source;
}

// Sous MongoDB, les collections naissent à la première écriture : seuls les index sont à créer, en une fois pour tous les modules.
function installSchema(PDO|MongoAdapter $db, string $module): void {
    if ($db instanceof MongoAdapter) {
        $db->initialize();
        return;
    }
    foreach (explode(';', schemaSql($db, $module)) as $ddl) {
        if (trim($ddl) !== '') $db->exec($ddl);
    }
}

function databaseLockName(PDO|MongoAdapter $db, string $prefix, int $length): string {
    if ($db instanceof MongoAdapter) return $prefix . substr(hash('sha256', $db->databaseName()), 0, $length);
    $query = isPostgres($db) ? 'SELECT current_database()' : 'SELECT DATABASE()';
    return $prefix . substr(hash('sha256', (string)$db->query($query)->fetchColumn()), 0, $length);
}

function acquireDatabaseLock(PDO|MongoAdapter $db, string $name, int $seconds): bool {
    if ($db instanceof MongoAdapter) return $db->acquireLock($name, $seconds);
    if (!isPostgres($db)) return countSql($db, 'SELECT GET_LOCK(?,?)', [$name,$seconds]) === 1;
    $deadline = hrtime(true) + $seconds * 1000000000;
    do {
        if (countSql($db, 'SELECT CAST(pg_try_advisory_lock(hashtextextended(?,0)) AS integer)', [$name])) return true;
        if (hrtime(true) >= $deadline) return false;
        usleep(100000);
    } while (true);
}

function releaseDatabaseLock(PDO|MongoAdapter $db, string $name): void {
    if ($db instanceof MongoAdapter) {
        $db->releaseLock($name);
        return;
    }
    sql($db, isPostgres($db) ? 'SELECT pg_advisory_unlock(hashtextextended(?,0))' : 'SELECT RELEASE_LOCK(?)', [$name]);
}

function fullTextMatch(PDO $db, string $field): string {
    return isPostgres($db)
        ? "to_tsvector('simple', $field) @@ plainto_tsquery('simple', ?)"
        : "MATCH($field) AGAINST (? IN NATURAL LANGUAGE MODE)";
}

function installSearchIndexes(PDO|MongoAdapter $db): void {
    if ($db instanceof MongoAdapter) {
        $db->initialize();
        return;
    }
    if (isPostgres($db)) {
        installSchema($db, 'search');
        return;
    }
    foreach (['rb_topics'=>'title', 'rb_posts'=>'body'] as $table=>$field) {
        $index = 'rb_ft_' . $field;
        if (!countSql($db, 'SELECT COUNT(*) FROM information_schema.statistics WHERE table_schema=DATABASE() AND table_name=? AND index_name=?', [$table,$index])) {
            $db->exec("ALTER TABLE $table ADD FULLTEXT INDEX $index ($field)");
        }
    }
}
