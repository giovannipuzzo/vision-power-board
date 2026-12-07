<?php
declare(strict_types=1);

/*
 * Sauvegarde JSON du forum : une archive ZIP qui contient manifest.json et un fichier par collection
 * (rb_members.json, rb_posts.json…). Chaque fichier est un tableau JSON écrit à raison d’un document par ligne,
 * ce qui permet de le relire ligne à ligne lors de la restauration, quelle que soit sa taille.
 *
 * Valeurs particulières : les pièces jointes (rb_files.bytes) sont écrites {"$binary":"<base64>"}.
 * Les dates restent des chaînes UTC « AAAA-MM-JJ HH:MM:SS », comme dans la base.
 *
 * Le même format sert à la sauvegarde d’un forum MongoDB et à la conversion d’un forum SQL (bin/sql-to-mongo.php).
 */

const JSON_BACKUP_FORMAT = 'vision-power-board-json';
const JSON_BACKUP_VERSION = 1;

/** Champs entiers, convertis depuis les chaînes que renvoient certains pilotes SQL. */
const JSON_BACKUP_INTEGERS = ['id','forum_id','member_id','topic_id','post_id','category_id','owner_id','option_id','reporter_id',
    'handled_by','actor_id','position','color','all_seen','pinned','locked','seen','attempts','started','hits','sender','recipient','page_id'];

/** Les entrées de cache se reconstruisent seules ; les sessions en ligne ne survivent pas à une restauration. */
function jsonBackupSkips(string $table, array $row): bool {
    if ($table === 'rb_live_sessions') return true;
    return $table === 'rb_v3_meta' && in_array($row['kind'] ?? '', ['board_index_v1','board_cache_timing'], true);
}

/** Écrit l’archive à partir d’une fonction qui fournit les lignes de chaque table. */
function writeJsonArchive(string $archivePath, string $engine, callable $rowsOf): array {
    if (!class_exists(ZipArchive::class)) throw new RuntimeException('Activez l’extension PHP zip.');
    $files = $counts = [];
    try {
        foreach (array_keys(MongoAdapter::TABLES) as $table) {
            $path = tempnam(sys_get_temp_dir(), 'vpb-json-');
            if ($path === false) throw new RuntimeException('Impossible de créer un fichier temporaire.');
            $files[$table] = $path;
            $out = fopen($path, 'wb');
            $count = 0;
            fwrite($out, '[');
            foreach ($rowsOf($table) as $row) {
                if (jsonBackupSkips($table, $row)) continue;
                $document = jsonBackupDocument($table, $row);
                fwrite($out, ($count ? ",\n" : "\n") . json_encode($document, JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR));
                $count++;
            }
            fwrite($out, "\n]\n");
            if (!fclose($out)) throw new RuntimeException("Écriture de $table interrompue.");
            $counts[$table] = $count;
        }
        $zip = new ZipArchive();
        if ($zip->open($archivePath, ZipArchive::CREATE|ZipArchive::OVERWRITE) !== true) throw new RuntimeException('Impossible de préparer le ZIP.');
        $manifest = ['format'=>JSON_BACKUP_FORMAT, 'version'=>JSON_BACKUP_VERSION, 'created_at'=>gmdate('Y-m-d H:i:s'),
            'source'=>$engine, 'collections'=>$counts];
        $zip->addFromString('manifest.json', json_encode($manifest, JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR) . "\n");
        foreach ($files as $table=>$path) $zip->addFile($path, "$table.json");
        if (!$zip->close()) throw new RuntimeException('Impossible de terminer le ZIP.');
        return $counts;
    } finally {
        foreach ($files as $path) if (is_file($path)) unlink($path);
    }
}

/** Ramène une ligne SQL ou un document MongoDB à la forme commune de l’archive. */
function jsonBackupDocument(string $table, array $row): array {
    unset($row['_id'], $row['_lock'], $row['version']);
    foreach ($row as $field=>$value) {
        if ($value === null) continue;
        if ($value instanceof \MongoDB\BSON\Binary) $row[$field] = ['$binary'=>base64_encode($value->getData())];
        elseif ($table === 'rb_files' && $field === 'bytes') {
            $row[$field] = ['$binary'=>base64_encode(is_resource($value) ? stream_get_contents($value) : (string)$value)];
        } elseif ($value instanceof \MongoDB\BSON\UTCDateTime) $row[$field] = $value->toDateTime()->format('Y-m-d H:i:s');
        elseif (in_array($field, JSON_BACKUP_INTEGERS, true)) $row[$field] = (int)$value;
        elseif ($field === 'important') $row[$field] = (bool)$value;
        elseif (is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}\.\d+$/', $value)) $row[$field] = substr($value, 0, 19);
    }
    if ($table === 'rb_v3_meta') {
        // Le drapeau de tri des sujets accompagne toujours le contenu, quel que soit le moteur d’origine.
        unset($row['important']);
        if (($row['kind'] ?? '') === 'topic') {
            $payload = json_decode((string)$row['payload'], true);
            $row['important'] = !empty($payload['important']);
        }
    }
    return $row;
}

/** Sauvegarde d’un forum MongoDB, lue dans un instantané cohérent de la base. */
function writeForumJsonZip(MongoAdapter $db, string $archivePath): array {
    $session = $db->snapshotSession();
    try {
        return writeJsonArchive($archivePath, 'mongodb', static function (string $table) use ($db, $session): iterable {
            yield from $db->collection($table)->find([], ['session'=>$session, 'sort'=>['_id'=>1]]);
        });
    } finally {
        $session->endSession();
    }
}

/** Export d’un forum MySQL, MariaDB ou PostgreSQL au format de l’archive JSON, dans une transaction en lecture seule. */
function writeSqlForumJsonZip(PDO $db, string $archivePath): array {
    $engine = (string)$db->getAttribute(PDO::ATTR_DRIVER_NAME);
    if (isPostgres($db)) {
        $db->beginTransaction();
        $db->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ, READ ONLY');
    } else {
        $db->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
        $db->beginTransaction();
        // Lit les lignes au fil de l’eau au lieu de charger chaque table en mémoire.
        $db->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, false);
    }
    try {
        $counts = writeJsonArchive($archivePath, $engine, static function (string $table) use ($db): iterable {
            $order = isset(MongoAdapter::TABLES[$table]) && MongoAdapter::TABLES[$table]['id'] ? ' ORDER BY id' : '';
            $rows = $db->query("SELECT * FROM $table$order");
            while ($row = $rows->fetch(PDO::FETCH_ASSOC)) yield $row;
            $rows->closeCursor();
        });
        $db->commit();
        return $counts;
    } finally {
        if ($db->inTransaction()) $db->rollBack();
        if (!isPostgres($db)) $db->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, true);
    }
}

/**
 * Restaure une archive JSON dans une base MongoDB.
 * Sans $replace, la base doit être vide de tout forum ; avec $replace, les collections du forum sont d’abord supprimées.
 */
function restoreJsonArchive(MongoAdapter $db, string $archivePath, bool $replace): array {
    if (!class_exists(ZipArchive::class)) throw new RuntimeException('Activez l’extension PHP zip.');
    $zip = new ZipArchive();
    if ($zip->open($archivePath, ZipArchive::RDONLY) !== true) throw new RuntimeException('Archive ZIP illisible.');
    try {
        $manifest = json_decode((string)$zip->getFromName('manifest.json'), true);
        if (($manifest['format'] ?? '') !== JSON_BACKUP_FORMAT || (int)($manifest['version'] ?? 0) !== JSON_BACKUP_VERSION) {
            throw new RuntimeException('Cette archive n’est pas une sauvegarde JSON de Vision Power Board.');
        }
        $unknown = array_diff(array_keys($manifest['collections'] ?? []), array_keys(MongoAdapter::TABLES));
        if ($unknown) throw new RuntimeException('Collections inconnues dans l’archive : ' . implode(', ', $unknown));
        if ($replace) $db->dropAll();
        elseif (settingsRepository($db)->has('installed') || $db->count('rb_members') > 0) {
            throw new RuntimeException('La base MongoDB contient déjà un forum. Relancez avec --replace pour l’écraser.');
        }
        $db->initialize();
        $restored = [];
        foreach (array_keys($manifest['collections']) as $table) {
            $stream = $zip->getStream("$table.json");
            if ($stream === false) throw new RuntimeException("Fichier $table.json absent de l’archive.");
            $collection = $db->collection($table);
            $batch = [];
            $count = $maxId = 0;
            while (($line = fgets($stream)) !== false) {
                $line = rtrim(trim($line), ',');
                if ($line === '' || $line === '[' || $line === ']') continue;
                $document = jsonRestoreDocument($table, json_decode($line, true, 512, JSON_THROW_ON_ERROR));
                if (isset($document['id'])) $maxId = max($maxId, (int)$document['id']);
                $batch[] = $document;
                if (count($batch) === 500) { $collection->insertMany($batch); $count += 500; $batch = []; }
            }
            fclose($stream);
            if ($batch) { $collection->insertMany($batch); $count += count($batch); }
            if ($count !== (int)$manifest['collections'][$table]) {
                throw new RuntimeException("$table : $count documents lus au lieu de " . (int)$manifest['collections'][$table] . '.');
            }
            if (MongoAdapter::TABLES[$table]['id']) $db->raiseCounter($table, $maxId);
            $restored[$table] = $count;
        }
        return $restored;
    } finally {
        $zip->close();
    }
}

function jsonRestoreDocument(string $table, array $document): array {
    foreach ($document as $field=>$value) {
        if (is_array($value) && array_keys($value) === ['$binary']) {
            $document[$field] = new \MongoDB\BSON\Binary(base64_decode($value['$binary'], true) ?: '', \MongoDB\BSON\Binary::TYPE_GENERIC);
        }
    }
    if (MongoAdapter::TABLES[$table]['id']) $document = ['_id'=>(int)$document['id']] + $document;
    if ($table === 'rb_v3_meta' && ($document['kind'] ?? '') === 'topic') {
        $payload = json_decode((string)$document['payload'], true);
        $document['important'] = !empty($payload['important']);
    }
    return $document;
}
