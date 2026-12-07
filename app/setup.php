<?php
declare(strict_types=1);

/**
 * Initialise le forum sous verrou de base de données et renvoie l’identifiant du premier administrateur.
 * Le schéma est créé avant la transaction qui insère les données initiales.
 */
function installBoard(PDO|MongoAdapter $db, array $cfg, array $input): int {
    if (strlen((string)$cfg['install_key']) < 16) problem(503, 'Définissez une clé d’installation privée d’au moins 16 caractères dans la configuration.');
    if (!is_string($input['key'] ?? null) || !hash_equals((string)$cfg['install_key'], $input['key'])) problem(403, 'La clé d’installation est incorrecte.');
    $name = memberName($input);
    $hash = newHash($input);
    $seed = json_decode(file_get_contents(dirname(__DIR__).'/data/seed.json'), true, 512, JSON_THROW_ON_ERROR);
    $examples = ($input['examples'] ?? false) === true;
    if ($examples) {
        foreach ($seed['members'] as $person) {
            if (strcasecmp($name,$person['username']) === 0) problem(422, 'Ce pseudo appartient à un membre de démonstration. Choisissez un autre pseudo ou décochez les exemples.');
        }
    }
    $lock = 'rb-install-' . substr(hash('sha256', $cfg['database']),0,32);
    if (!acquireDatabaseLock($db,$lock,5)) problem(409,'Une installation est déjà en cours.');
    try {
        if (installed($db)) problem(409, 'Le forum est déjà installé.');
        installSchema($db, 'schema');
        communityTables($db);
        $db->beginTransaction();
        $admin=accountRepository($db)->createAdministrator($name,$hash);
        $administration=administrationRepository($db);
        $categories = $forums = [];
        foreach ($seed['categories'] as $c) {
            $categories[$c['id']]=$administration->createCategory($c['title'],$c['id']);
        }
        foreach ($seed['forums'] as $f) {
            $forums[$f['id']]=$administration->createForum($categories[$f['category']],$f['title'],$f['description'],$f['id']);
        }
        if ($examples) seedDiscussions($db,$seed,$forums);
        $settings=settingsRepository($db);
        $settings->add('installed');
        $settings->add('community_v2');
        $db->commit();
        return $admin;
    } finally {
        if ($db->inTransaction()) $db->rollBack();
        releaseDatabaseLock($db,$lock);
    }
}

function seedDiscussions(PDO|MongoAdapter $db, array $seed, array $forums): void {
    $accounts=accountRepository($db);
    $publication=publicationRepository($db);
    $people = $events = [];
    $now = time();
    foreach ($seed['members'] as $p) {
        $people[$p['id']]=$accounts->createExampleMember($p['username'],$p['color'],gmdate('Y-m-d H:i:s',$now-(35-$p['id'])*86400));
    }
    foreach ($seed['topics'] as $t) {
        $lastTime = $now - (int)round($t['hours']*3600);
        $firstTime = $lastTime - (count($t['posts'])-1)*2400;
        $author = $people[$t['posts'][0]['member']];
        $tid=$publication->importTopic($forums[$t['forum']],$author,$t['title'],(bool)$t['pinned'],(bool)$t['locked'],gmdate('Y-m-d H:i:s',$firstTime));
        foreach ($t['options'] ?? [] as $label) $publication->addPollOption($tid,$label);
        foreach ($t['posts'] as $i=>$post) {
            $events[] = [$firstTime+$i*2400,$tid,$people[$post['member']],$post['body']];
        }
    }
    usort($events, fn($a,$b)=>$a[0]<=>$b[0]);
    foreach ($events as [$time,$tid,$uid,$body]) {
        $publication->importPost($tid,$uid,$body,gmdate('Y-m-d H:i:s',$time));
    }
}
