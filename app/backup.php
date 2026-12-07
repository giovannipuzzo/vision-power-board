<?php
declare(strict_types=1);
require_once __DIR__ . '/json_backup.php';

// Le SQL brut et le ZIP parcourent le même instantané de la base.
function writeForumSql(PDO $db, callable $write): void {
    $tables = [
        'rb_settings', 'rb_members', 'rb_categories', 'rb_forums', 'rb_topics', 'rb_posts',
        'rb_reads', 'rb_limits', 'rb_follows', 'rb_reports', 'rb_admin_log', 'rb_poll_options',
        'rb_votes', 'rb_v3_meta', 'rb_files', 'rb_pm', 'rb_star', 'rb_karma', 'rb_notices',
        'rb_events3', 'rb_presence', 'rb_live_sessions', 'rb_shadow', 'rb_outbox', 'rb_spam_events'
    ];
    if (isPostgres($db)) {
        writePostgresSql($db, $tables, $write);
        return;
    }
    $db->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
    $db->beginTransaction();
    try {
        $db->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, false);
        $write("-- Vision Power Board : restauration dans une base vide.\nSET NAMES utf8mb4;\nSET FOREIGN_KEY_CHECKS=0;\n");
        foreach ($tables as $table) {
            $ddl = $db->query("SHOW CREATE TABLE $table");
            $definition = $ddl->fetch(PDO::FETCH_NUM);
            $ddl->closeCursor();
            $write($definition[1] . ";\n");
            if ($table === 'rb_live_sessions') continue;
            $where = backupFilter($table);
            $rows = $db->query("SELECT * FROM $table$where");
            try {
                while ($row = $rows->fetch(PDO::FETCH_ASSOC)) {
                    $values = [];
                    foreach ($row as $column => $value) {
                        if ($value === null) $values[] = 'NULL';
                        elseif ($table === 'rb_files' && $column === 'bytes') $values[] = "X'" . bin2hex($value) . "'";
                        else $values[] = "CONVERT(UNHEX('" . bin2hex((string)$value) . "') USING utf8mb4)";
                    }
                    $write("INSERT INTO $table VALUES (" . implode(',', $values) . ");\n");
                }
            } finally {
                $rows->closeCursor();
            }
        }
        $write("SET FOREIGN_KEY_CHECKS=1;\n");
        $db->commit();
    } finally {
        if ($db->inTransaction()) $db->rollBack();
        $db->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, true);
    }
}

function backupFilter(string $table): string {
    return $table === 'rb_v3_meta' ? " WHERE kind NOT IN ('board_index_v1','board_cache_timing')" : '';
}

function writePostgresSql(PDO $db, array $tables, callable $write): void {
    $db->beginTransaction();
    try {
        $db->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ, READ ONLY');
        $write("-- Vision Power Board · PostgreSQL · restaurer dans une base vide.\nBEGIN;\nSET client_encoding TO 'UTF8';\nSET standard_conforming_strings TO on;\n");
        foreach (['schema','community','suite','presence','search'] as $module) {
            $write(schemaSql($db, $module) . "\n");
        }
        foreach ($tables as $table) {
            if ($table === 'rb_live_sessions') continue;
            $db->exec("DECLARE backup_rows NO SCROLL CURSOR FOR SELECT * FROM $table" . backupFilter($table));
            // Limite la mémoire utilisée par PDO, y compris pour les pièces jointes de 512 Kio.
            do {
                $rows = $db->query('FETCH FORWARD 8 FROM backup_rows')->fetchAll(PDO::FETCH_ASSOC);
                foreach ($rows as $row) {
                    $values = [];
                    foreach ($row as $column=>$value) {
                        if ($value === null) {
                            $values[] = 'NULL';
                        } elseif ($table === 'rb_files' && $column === 'bytes') {
                            $bytes = is_resource($value) ? stream_get_contents($value) : $value;
                            $values[] = "decode('" . bin2hex($bytes) . "','hex')";
                        } else {
                            $values[] = $db->quote((string)$value);
                        }
                    }
                    $write("INSERT INTO $table (" . implode(',',array_keys($row)) . ') VALUES (' . implode(',',$values) . ");\n");
                }
            } while (count($rows) === 8);
            $db->exec('CLOSE backup_rows');
            $sequence = one($db, "SELECT pg_get_serial_sequence(?, 'id') AS name FROM information_schema.columns
                WHERE table_schema=current_schema() AND table_name=? AND column_name='id'", [$table,$table]);
            if ($sequence && $sequence['name'] !== null) {
                // Noms qualifiés et protégés par pg_get_serial_sequence, y compris dans un schéma personnalisé.
                $state = one($db, 'SELECT last_value, CAST(is_called AS integer) AS called FROM ' . $sequence['name']);
                $called = (int)$state['called'] ? 'true' : 'false';
                $write("SELECT setval(pg_get_serial_sequence('$table','id'), " . (int)$state['last_value'] . ", $called);\n");
            }
        }
        $write("COMMIT;\n");
        $db->commit();
    } finally {
        if ($db->inTransaction()) $db->rollBack();
    }
}

// Les formats sql et sqlzip concernent MySQL, MariaDB et PostgreSQL ; jsonzip concerne MongoDB (un fichier JSON par collection).
function sendForumBackup(PDO|MongoAdapter $db, ?array $me, string $format): void {
    needAdmin($me);
    $expected = isMongo($db) ? ['jsonzip'] : ['sql','sqlzip'];
    if (!in_array($format, $expected, true)) problem(422, 'Ce format de sauvegarde ne correspond pas au moteur de base de données.');
    if ($format === 'sql') {
        audit($db, $me, 'Export SQL du forum');
        header('Content-Type: application/sql');
        header('Content-Disposition: attachment; filename="vision-power-board.sql"');
        writeForumSql($db, static function (string $chunk): void { echo $chunk; });
        return;
    }
    if (!class_exists(ZipArchive::class)) {
        problem(503, $format === 'jsonzip' ? 'Activez l’extension PHP zip pour sauvegarder un forum MongoDB.' : 'Activez l’extension PHP zip ou choisissez le téléchargement SQL sans compression.');
    }
    $archivePath = tempnam(sys_get_temp_dir(), 'vpb-');
    if ($archivePath === false) problem(500, 'Impossible de créer le ZIP temporaire.');
    register_shutdown_function(static function () use ($archivePath): void {
        if (is_file($archivePath)) unlink($archivePath);
    });
    $download = null;
    try {
        if ($format === 'jsonzip') {
            audit($db, $me, 'Export JSON du forum en ZIP');
            writeForumJsonZip($db, $archivePath);
        } else {
            audit($db, $me, 'Export SQL du forum en ZIP');
            writeForumSqlZip($db, $archivePath);
        }
        $download = fopen($archivePath, 'rb');
        if ($download === false) problem(500, 'Impossible de lire la sauvegarde.');
        $filename = 'vision-power-board-' . gmdate('Y-m-d-His') . '-UTC.zip';
        header('Content-Type: application/zip');
        header('Content-Disposition: attachment; filename="' . $filename . '"');
        header('Content-Length: ' . fstat($download)['size']);
        fpassthru($download);
    } finally {
        if (is_resource($download)) fclose($download);
        if (is_file($archivePath)) unlink($archivePath);
    }
}

function writeForumSqlZip(PDO $db, string $archivePath): void {
    $sql = tmpfile();
    if ($sql === false) problem(500, 'Impossible de créer le fichier SQL temporaire.');
    try {
        writeForumSql($db, static function (string $chunk) use ($sql): void {
            if (fwrite($sql, $chunk) !== strlen($chunk)) problem(500, 'Écriture de la sauvegarde SQL interrompue.');
        });
        if (!fflush($sql)) problem(500, 'Écriture de la sauvegarde SQL interrompue.');
        $zip = new ZipArchive();
        if ($zip->open($archivePath, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            problem(500, 'Impossible de préparer le ZIP.');
        }
        $added = $zip->addFile(stream_get_meta_data($sql)['uri'], 'vision-power-board.sql');
        if (!$zip->close() || !$added) problem(500, 'Impossible de terminer le ZIP.');
    } finally {
        fclose($sql);
    }
}