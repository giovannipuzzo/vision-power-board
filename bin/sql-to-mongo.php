<?php
declare(strict_types=1);
// Copie un forum MySQL, MariaDB ou PostgreSQL vers MongoDB en conservant tous les identifiants.
//
// Étape 1, dans l’installation SQL : php bin/sql-to-mongo.php <archive.zip>
//   écrit une sauvegarde JSON du forum SQL (même format que la sauvegarde d’un forum MongoDB) ;
// Étape 2, dans l’installation MongoDB : php bin/restore.php <archive.zip>
//
// Avec --mongodb-uri=<adresse>, les deux étapes s’enchaînent : l’archive est aussitôt restaurée dans la base
// MongoDB désignée (le nom de la base est lu dans l’adresse, par exemple mongodb://forum:secret@hote:27017/forum).
if (PHP_SAPI !== 'cli') exit(1);
require dirname(__DIR__) . '/app/bootstrap.php';
require dirname(__DIR__) . '/app/json_backup.php';

$options = getopt('', ['mongodb-uri:', 'replace'], $rest);
$files = array_slice($argv, $rest);
if (count($files) !== 1) {
    fwrite(STDERR, "Usage : php bin/sql-to-mongo.php [--mongodb-uri=<adresse> [--replace]] <archive.zip>\n");
    exit(2);
}
try {
    $cfg = configuration();
    if ($cfg['driver'] === 'mongodb') throw new RuntimeException('Le forum source doit utiliser mysql, mariadb ou pgsql.');
    $db = connection($cfg);
    if (!installed($db)) throw new RuntimeException('Le forum SQL n’est pas installé.');
    // Le schéma doit être à jour pour que toutes les tables existent.
    require dirname(__DIR__) . '/app/community.php';
    require dirname(__DIR__) . '/app/suite.php';
    upgradeCommunity($db);
    upgradeSuite($db);
    $counts = writeSqlForumJsonZip($db, $files[0]);
    echo 'Archive écrite : ', $files[0], ' (', array_sum($counts), " documents).\n";

    if (isset($options['mongodb-uri'])) {
        $uri = (string)$options['mongodb-uri'];
        $name = ltrim((string)parse_url($uri, PHP_URL_PATH), '/');
        if ($name === '') throw new RuntimeException('Indiquez le nom de la base dans l’adresse MongoDB, par exemple mongodb://hote:27017/forum.');
        $target = MongoAdapter::fromConfig(['mongodb_uri'=>$uri, 'database'=>$name] + $cfg);
        $restored = restoreJsonArchive($target, $files[0], isset($options['replace']));
        echo 'Copie dans MongoDB terminée : ', array_sum($restored), " documents.\n";
    }
} catch (Throwable $e) {
    fwrite(STDERR, 'Conversion : ' . $e->getMessage() . "\n");
    exit(1);
}
