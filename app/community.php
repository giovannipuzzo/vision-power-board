<?php
declare(strict_types=1);

function communityTables(PDO|MongoAdapter $db): void {
    installSchema($db, 'community');
}
// Vérifie à nouveau le marqueur de version après la prise du verrou, car une autre requête a pu terminer la mise à niveau.
function upgradeCommunity(PDO|MongoAdapter $db): void {
    $settings=settingsRepository($db);
    if ($settings->has('community_v2')) return;
    $lock=databaseLockName($db,'rb-v2-',32);
    if (!acquireDatabaseLock($db,$lock,10)) problem(503,'Mise à jour en cours. Rechargez la page dans un instant.');
    try {
        if (!$settings->has('community_v2')) {
            communityTables($db);
            $settings->add('community_v2');
        }
    } finally { releaseDatabaseLock($db,$lock); }
}
function isStaff(?array $me): bool {
    return in_array($me['role'] ?? '', ['admin','moderator'], true);
}
function needStaff(?array $me): void {
    needMember($me);
    if (!isStaff($me)) problem(403,'Cet espace est réservé à l’équipe du forum.');
}
function needWriter(?array $me): int {
    $m=needMember($me);
    if ($m['role']==='readonly') problem(403,'Votre compte est en lecture seule.');
    return (int)$m['id'];
}
function audit(PDO|MongoAdapter $db,array $actor,string $detail): void {
    administrationRepository($db)->recordAction((int)$actor['id'],$detail);
}
function pollLabels(array $in): array {
    $text=inputText($in,'options',0,650,'Les choix du sondage');
    if ($text==='') return [];
    $labels=[];
    foreach (explode("\n",$text) as $line) {
        if (trim($line)==='') continue;
        $labels[]=inputText(['x'=>$line],'x',1,100,'Chaque réponse');
    }
    if (count($labels)<2 || count($labels)>6 || count(array_unique($labels))!==count($labels)) {
        problem(422,'Saisissez entre deux et six réponses différentes, une par ligne.');
    }
    return $labels;
}

function controlPanel(PDO|MongoAdapter $db,?array $me): array {
    needMember($me);
    $accounts=accountRepository($db);$admin=administrationRepository($db);
    $scopeForums=null;
    if(!isStaff($me)){
        $allowed=grants($db,$me);$ids=[];
        foreach(forumMap($db) as $f)if($me['role']!=='readonly'&&in_array((int)$me['id'],$f['mods'],true)&&in_array($f['id'],$allowed,true))$ids[]=$f['id'];
        if(!$ids)problem(403,'Cet espace est réservé à l’équipe du forum.');
        $scopeForums=$ids;
    }
    $tab=is_string($_GET['tab'] ?? null) ? $_GET['tab'] : 'dashboard';
    if (in_array($tab,['forums','people','log'],true)) needAdmin($me);
    $open=$admin->reportCount($scopeForums,false);
    switch ($tab) {
        case 'dashboard':
            $stats=$admin->topicAndPostCounts();
            $stats['members']=$accounts->countMembers();
            $dashboard=['open'=>$open,'stats'=>$stats];
            if($me['role']==='admin')$dashboard['home_note']=vs($db,'home_note');
            return $dashboard;
        case 'forums':
            return ['open'=>$open,'categories'=>$admin->categories(),'forums'=>$admin->forums()];
        case 'people':
            $q=inputText($_GET,'q',0,32,'Le filtre');
            $like='%'.strtr($q,['!'=>'!!','%'=>'!%','_'=>'!_']).'%';
            $paging=pager($accounts->countMatching($like),20);
            $people=$accounts->searchDirectory($like,$paging['size'],$paging['offset']);
            return compact('open','people','paging');
        case 'reports':
            $done=($_GET['state'] ?? '')==='done';
            $paging=pager($admin->reportCount($scopeForums,$done),20);
            $reports=$admin->reports($scopeForums,$done,$paging['size'],$paging['offset']);
            return compact('open','reports','paging');
        case 'log':
            $paging=pager($admin->actionLogCount(),25);
            $log=$admin->actionLog($paging['size'],$paging['offset']);
            return compact('open','log','paging');
        default: problem(404,'Section inconnue.');
    }
}

// Reçoit les actions communautaires déléguées par writeAction(), dont les votes, les signalements et les déplacements de sujets.
function communityAction(PDO|MongoAdapter $db,?array $me,string $action,array $in): array {
    $uid=(int)needMember($me)['id'];
    $id=boundId($in['id'] ?? 0);
    $community=communityRepository($db);
    switch ($action) {
        case 'follow':
            getTopic($db,$me,$id);
            if (!is_bool($in['value'] ?? null)) problem(422,'Préférence de suivi invalide.');
            $community->setFollow($uid,$id,$in['value']);
            break;
        case 'vote':
            needWriter($me);
            getTopic($db,$me,$id,'write');
            $choice=boundId($in['option'] ?? 0);
            $db->beginTransaction();
            $t=$community->lockVoteTopic($id) ?? problem(404,'Sujet introuvable.');
            if ($t['locked']) problem(409,'Le sondage est fermé.');
            if (!$community->hasPollOption($id,$choice)) problem(422,'Choix invalide.');
            if ($community->hasVoted($id,$uid)) problem(409,'Votre vote a déjà été enregistré.');
            $community->addVote($id,$uid,$choice);
            $db->commit();
            break;
        case 'report':
            getPost($db,$me,$id);
            $reason=inputText($in,'reason',3,500,'Le motif');
            throttle($db,'reports',12,600,(string)$uid);
            try { $community->addReport($id,$uid,$reason); }
            catch(Throwable $e){if (duplicateKey($e)) problem(409,'Vous avez déjà signalé ce message.'); throw $e;}
            break;
        case 'resolve':
            $db->beginTransaction();
            $reported=$community->lockReportTopic($id)??problem(404,'Signalement introuvable.');
            staffTopic($db,$me,(int)$reported['topic_id']);
            if ($community->resolveReport($id,$uid)) audit($db,$me,'Traitement du signalement n° '.$id);
            $db->commit();
            break;
        case 'move_topic':
            staffTopic($db,$me,$id);
            $dest=forumInfo($db,boundId($in['forum'] ?? 0));
            if(!moderateHere($db,$me,(int)$dest['id'])||needForum($db,$me,(int)$dest['id'])['type']==='redirect')problem(403,'Destination non autorisée.');
            $db->beginTransaction();
            $t=$community->lockTopicForMove($id) ?? problem(404,'Sujet introuvable.');
            if ((int)$t['forum_id']!==(int)$dest['id']) {
                if(!empty($in['shadow']))$community->addShadow((int)$t['forum_id'],$id);
                if(needForum($db,$me,(int)$dest['id'])['type']==='trash'){$flags=vs($db,'topic',$id);$flags['original_forum']=(int)$t['forum_id'];vsSave($db,'topic',$id,$flags);}
                $community->moveTopic($id,(int)$dest['id']);
                invalidateBoardIndex($db);
                audit($db,$me,'Déplacement de « '.$t['title'].' » vers « '.$dest['title'].' »');
            }
            $db->commit();
            break;
        case 'set_role':
            needAdmin($me);
            $role=$in['role'] ?? '';
            $labels=['member'=>'Membre','moderator'=>'Modérateur','readonly'=>'Lecture seule'];
            if (!is_string($role) || !isset($labels[$role])) problem(422,'Groupe invalide.');
            $db->beginTransaction();
            $accounts=accountRepository($db);
            $m=$accounts->findForUpdate($id) ?? problem(404,'Membre introuvable.');
            if ($m['role']==='admin' || $id===$uid) problem(403,'Le compte administrateur est protégé.');
            if ($m['role']!==$role) {
                $accounts->updateRole($id,$role);
                audit($db,$me,$m['username'].' rejoint le groupe « '.$labels[$role].' »');
            }
            $db->commit();
            break;
        case 'edit_category':
            needAdmin($me);
            $name=inputText($in,'title',2,80,'Le nom de la catégorie');
            $pos=displayPosition($in);
            $db->beginTransaction();
            $administration=administrationRepository($db);
            if (!$administration->categoryExists($id,true)) problem(404,'Catégorie introuvable.');
            $administration->updateCategory($id,$name,$pos);
            invalidateBoardIndex($db);
            audit($db,$me,'Modification de la catégorie « '.$name.' »');
            $db->commit();
            break;
        case 'edit_forum':
            needAdmin($me);
            $name=inputText($in,'title',2,90,'Le nom de la rubrique');
            $desc=inputText($in,'description',1,220,'La description');
            $cid=boundId($in['category'] ?? 0);
            $pos=displayPosition($in);
            $db->beginTransaction();
            forumInfo($db,$id);
            $administration=administrationRepository($db);
            if (!$administration->categoryExists($cid)) problem(404,'Catégorie introuvable.');
            $administration->updateForum($id,$cid,$name,$desc,$pos);
            invalidateBoardIndex($db);
            audit($db,$me,'Modification de la rubrique « '.$name.' »');
            $db->commit();
            break;
        default: problem(404,'Commande inconnue.');
    }
    return [];
}
function displayPosition(array $in): int {
    $pos=filter_var($in['position'] ?? null,FILTER_VALIDATE_INT,['options'=>['min_range'=>0,'max_range'=>9999]]);
    if ($pos===false) problem(422,'L’ordre doit être compris entre 0 et 9999.');
    return $pos;
}
