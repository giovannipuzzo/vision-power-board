<?php
// Copiez ce fichier sous le nom config.php pour une installation sans Docker.
return [
    'driver' => 'mysql', // mysql, mariadb, pgsql ou mongodb
    'host' => '127.0.0.1',
    'port' => null,
    'database' => 'retroboard',
    'user' => 'retroboard',
    'password' => '',
    // MongoDB : laissez vide pour utiliser host, port, user et password ci-dessus (base « database »).
    // Sinon, adresse complète, par exemple mongodb://forum:motdepasse@hote:27017/?authSource=retroboard&replicaSet=rs0
    'mongodb_uri' => '',
    'install_key' => '', // Choisissez ici une clé privée d’au moins 16 caractères.
    'timezone' => 'Europe/Brussels',
];
