<?php
declare(strict_types=1);
// Restaure dans MongoDB une sauvegarde JSON (ZIP) produite par l’administration du forum ou par bin/sql-to-mongo.php.
// Usage : php bin/restore.php <archive.zip> [--replace]
if (PHP_SAPI !== 'cli') exit(1);
require dirname(__DIR__) . '/app/bootstrap.php';
require dirname(__DIR__) . '/app/json_backup.php';

$args = array_slice($argv, 1);
$replace = in_array('--replace', $args, true);
$files = array_values(array_filter($args, static fn($a) => !str_starts_with($a, '--')));
if (count($files) !== 1 || array_diff($args, [...$files, '--replace'])) {
    fwrite(STDERR, "Usage : php bin/restore.php <archive.zip> [--replace]\n"
        . "  --replace  supprime d’abord le forum déjà présent dans la base MongoDB.\n");
    exit(2);
}
try {
    if (!is_file($files[0])) throw new RuntimeException('Archive introuvable : ' . $files[0]);
    $cfg = configuration();
    if ($cfg['driver'] !== 'mongodb') throw new RuntimeException('Cette commande restaure dans MongoDB : définissez RB_DRIVER=mongodb.');
    $db = connection($cfg);
    $lock = databaseLockName($db, 'rb-restore-', 28);
    if (!acquireDatabaseLock($db, $lock, 5)) throw new RuntimeException('Une autre restauration est en cours.');
    try {
        $counts = restoreJsonArchive($db, $files[0], $replace);
    } finally {
        releaseDatabaseLock($db, $lock);
    }
    foreach ($counts as $table=>$count) if ($count) echo str_pad($table, 18), $count, "\n";
    echo 'Restauration terminée : ', array_sum($counts), " documents.\n";
} catch (Throwable $e) {
    fwrite(STDERR, 'Restauration : ' . $e->getMessage() . "\n");
    exit(1);
}
