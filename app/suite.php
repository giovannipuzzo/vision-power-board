<?php
declare(strict_types=1);

function upgradeSuite(PDO|MongoAdapter $db): void {
    $settings=settingsRepository($db);
    if ($settings->has('suite_collation_v1')) return;
    $lock=databaseLockName($db,'rb-suite-',28);
    if(!acquireDatabaseLock($db,$lock,15)) problem(503,'Mise à jour en cours.');
    try {
        if($settings->has('suite_collation_v1')) return;
        if(!$settings->has('suite_v3')) {
            installSchema($db, 'suite');
            installSearchIndexes($db);
            $settings->add('suite_v3');
        }
        if(!$settings->has('suite_presence_v1')) {
            installSchema($db, 'presence');
            $settings->add('suite_presence_v1');
        }
        alignSuiteCollation($db);
        $settings->add('suite_collation_v1');
    } finally {releaseDatabaseLock($db,$lock);}
}

// Avant cette version, ces tables prenaient la collation par défaut du serveur
// (utf8mb4_0900_ai_ci sous MySQL 8), incompatible avec rb_members.username dans les jointures.
function alignSuiteCollation(PDO|MongoAdapter $db): void {
    if (!$db instanceof PDO || isPostgres($db)) return;
    foreach (['rb_notices','rb_spam_events'] as $table) {
        $current = one($db, 'SELECT table_collation AS c FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name=?', [$table]);
        if ($current && $current['c'] !== 'utf8mb4_unicode_ci') {
            $db->exec("ALTER TABLE $table CONVERT TO CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
        }
    }
}
// Lit les métadonnées JSON associées au couple (kind, owner_id). L’identifiant 0 sert notamment aux réglages globaux.
function vs(PDO|MongoAdapter $db,string $kind,int $id=0): array {
    return metadataRepository($db)->get($kind,$id);
}
function vsSave(PDO|MongoAdapter $db,string $kind,int $id,array $v): void {
    metadataRepository($db)->save($kind,$id,$v);
}
// La lecture publique ne transmet que le texte publié, indépendamment du cache des rubriques.
function publicHomeNote(PDO|MongoAdapter $db): ?string {
    $note = vs($db, 'home_note');
    return ($note['published'] ?? false) ? $note['text'] : null;
}
function vlist(string $s): array {return array_values(array_unique(array_filter(array_map('trim',preg_split('/[,\r\n]+/u',$s)),fn($x)=>$x!=='')));}
function vsec(PDO|MongoAdapter $db): array {
    return vs($db,'security')+['flood'=>5,'blacklist'=>'','ips'=>'','question'=>'Combien font deux plus trois ?','answer'=>'5','captcha'=>true,'qa'=>true,'threshold'=>4];
}
function skinDefaults(): array {
    return ['accent'=>'#37658f','template'=>'classic','lang'=>'fr','smileys'=>'classic','codes'=>'','fields'=>'Ville, Site personnel','packs'=>'','plugins'=>['rank'],'groups'=>'VIP, Rédaction'];
}
function vtheme(PDO|MongoAdapter $db): array {return vs($db,'theme')+skinDefaults();}
function publicProfile(PDO|MongoAdapter $db,int $id): array {
    $p=vs($db,'profile',$id);
    return array_intersect_key($p,array_flip(['avatar','signature','fields']));
}
function vAccount(PDO|MongoAdapter $db,?array $me): ?array {
    if(!$me)return null;
    $s=vs($db,'discipline',(int)$me['id']);
    if(($s['ban']??false)||($s['spammer']??false))problem(403,'Ce compte est banni. Contactez l’administration du forum.');
    if(($s['until']??0)>time())$me['role']='readonly';
    return $me;
}
function ipGuard(PDO|MongoAdapter $db): void {
    $ip=clientIp();
    foreach(vlist(vsec($db)['ips']) as $blocked){
        if(@inet_pton($ip)!==false && inet_pton($ip)===@inet_pton($blocked))problem(403,'Accès bloqué pour cette adresse IP.');
    }
}
function forumMap(PDO|MongoAdapter $db):array{
    static $readMaps;
    $readOnly=($_SERVER['REQUEST_METHOD']??'')==='GET'&&!$db->inTransaction();
    if($readOnly){
        $readMaps??=new WeakMap();
        if(isset($readMaps[$db]))return $readMaps[$db];
    }
    $map=[];
    foreach(forumCatalogRepository($db)->mapRows() as $row){
        $r=$row['payload']?json_decode($row['payload'],true):[];
        $map[(int)$row['id']]=['id'=>(int)$row['id'],'title'=>$row['title'],'category_id'=>(int)$row['category_id']]+$r+['parent'=>0,'type'=>'forum','redirect'=>'','read'=>[],'write'=>[],'mods'=>[],'template'=>''];
    }
    if($readOnly)$readMaps[$db]=$map;
    return $map;
}
// Parcourt aussi les rubriques parentes. Le jeu des identifiants déjà visités évite qu’un cycle bloque la vérification des droits.
function forumGate(array $map,int $id,?array $me,array $groups,string $mode): bool {
    if(!isset($map[$id]))return false;
    $staff=isStaff($me);$admin=($me['role']??'')==='admin';
    $seen=[];
    while($id){
        if(isset($seen[$id])||!isset($map[$id]))return false;
        $seen[$id]=1;$r=$map[$id];$local=$me&&in_array((int)$me['id'],$r['mods'],true);
        if($r['type']==='trash'&&!$staff)return false;
        if(!$admin&&!$staff&&!$local){
            if($r['read']&&!array_intersect($groups,$r['read']))return false;
            if($mode==='write'&&$r['write']&&!array_intersect($groups,$r['write']))return false;
        }
        $id=(int)$r['parent'];
    }
    return true;
}
function grants(PDO|MongoAdapter $db,?array $me,string $mode='read'): array {
    $groups=$me?array_merge(['members',$me['role']],vs($db,'groups',(int)$me['id'])):['guests'];
    $map=forumMap($db);$out=[];
    foreach($map as $id=>$row)if(forumGate($map,$id,$me,$groups,$mode))$out[]=$id;
    return $out;
}
function idSql(array $ids):string{return implode(',',array_map('intval',$ids))?:'0';}
function needForum(PDO|MongoAdapter $db,?array $me,int $id,string $mode='read'):array{
    if(!in_array($id,grants($db,$me,$mode),true))problem(403,'Cette rubrique est réservée à un autre groupe.');
    $rule=forumMap($db)[$id];
    if($mode==='write'&&$rule['type']!=='forum')problem(409,'Cette rubrique ne reçoit pas de publications.');
    return $rule;
}
function postModerationRights(PDO|MongoAdapter $db, ?array $member, int $forumId): array {
    if (($member['role'] ?? '') === 'admin') return ['edit'=>true, 'delete'=>true];
    if (!moderateHere($db, $member, $forumId)) return ['edit'=>false, 'delete'=>false];
    $rule = forumMap($db)[$forumId] ?? [];
    return ['edit'=>!empty($rule['edit_posts']), 'delete'=>!empty($rule['delete_posts'])];
}


function moderateHere(PDO|MongoAdapter $db,?array $me,int $fid):bool{
    if(!$me||$me['role']==='readonly')return false;
    if(isStaff($me))return true;
    $r=forumMap($db)[$fid]??[];
    return in_array((int)$me['id'],$r['mods']??[],true)&&in_array($fid,grants($db,$me),true);
}
function getTopic(PDO|MongoAdapter $db,?array $me,int $id,string $mode='read'):array {
    $t=forumCatalogRepository($db)->topic($id)??problem(404,'Sujet introuvable.');
    needForum($db,$me,(int)$t['forum_id'],$mode);
    $flags=vs($db,'topic',$id);
    if($mode==='write'&&($flags['archived']??false))problem(409,'Ce sujet est archivé.');
    return $t+$flags;
}
function getPost(PDO|MongoAdapter $db,?array $me,int $id):array{
    $p=forumCatalogRepository($db)->post($id)??problem(404,'Message introuvable.');
    getTopic($db,$me,(int)$p['topic_id']);return $p;
}
function staffTopic(PDO|MongoAdapter $db,?array $me,int $id):array{
    $t=getTopic($db,$me,$id);
    if(!moderateHere($db,$me,(int)$t['forum_id']))problem(403,'Droits de modération requis dans cette rubrique.');
    return $t;
}
function queuedMail(PDO|MongoAdapter $db,int $uid,string $address,string $msg):void{
    if(filter_var($address,FILTER_VALIDATE_EMAIL)&&!preg_match('/[\r\n]/',$address))mailQueueRepository($db)->queue($uid,$address,$msg);
}
function notifyMember(PDO|MongoAdapter $db,int $id,string $label,?int $tid=null):void{
    memberServicesRepository($db)->addNotice($id,$label,$tid);
    $p=vs($db,'profile',$id);
    if(!empty($p['verified'])&&!empty($p['mail']))queuedMail($db,$id,$p['email'],'Une nouvelle notification vous attend sur votre forum Vision Power Board.');
}
// Décode et vérifie les pièces reçues en base64, avant toute écriture en base.
function checkedFiles(array $in):array{
    $files=$in['files']??[];if(!is_array($files)||count($files)>4)problem(422,'Quatre fichiers maximum par message.');
    $checked=[];
    foreach($files as $f){
        if(!is_array($f))problem(422,'Fichier invalide.');
        $name=inputText($f,'name',1,140,'Le nom du fichier');
        $ext=strtolower(pathinfo($name,PATHINFO_EXTENSION));
        if(!in_array($ext,['png','jpg','jpeg','gif','webp','pdf','txt','csv','zip'],true)||preg_match('~[/\\\\\x00-\x1f]~',$name))problem(422,'Ce nom ou ce type de pièce jointe est refusé.');
        $b=is_string($f['data']??null)?base64_decode($f['data'],true):false;
        if($b===false||strlen($b)>524288||$b==='')problem(422,'Chaque pièce jointe doit contenir de 1 à 524 288 octets.');
        if(!attachmentMatchesExtension($ext,$b))problem(422,'Le contenu de « '.$name.' » ne correspond pas à son extension.');
        $checked[]=[$name,$b];
    }
    return $checked;
}
// Rattache au message, dans la transaction de publication, les pièces déjà vérifiées par checkedFiles().
function attachFiles(PDO|MongoAdapter $db,int $pid,array $files):void{
    $attachments=attachmentRepository($db);
    foreach($files as [$name,$bytes])$attachments->store($pid,$name,$bytes);
}
// Vérifie la signature réelle du fichier : une extension .png doit contenir une image PNG, etc.
function attachmentMatchesExtension(string $ext,string $bytes):bool{
    return match($ext){
        'png'=>str_starts_with($bytes,"\x89PNG\r\n\x1a\n"),
        'jpg','jpeg'=>str_starts_with($bytes,"\xFF\xD8\xFF"),
        'gif'=>str_starts_with($bytes,'GIF87a')||str_starts_with($bytes,'GIF89a'),
        'webp'=>strlen($bytes)>=12&&str_starts_with($bytes,'RIFF')&&substr($bytes,8,4)==='WEBP',
        'pdf'=>str_starts_with($bytes,'%PDF-'),
        'zip'=>str_starts_with($bytes,"PK\x03\x04")||str_starts_with($bytes,"PK\x05\x06"),
        // Texte : sans octet nul ni balise HTML ou script en tête de fichier.
        'txt','csv'=>!str_contains($bytes,"\0")&&!preg_match('/^\s*<(?:!doctype|html|script|svg|\?xml)/i',$bytes),
        default=>false,
    };
}
function spamCheck(PDO|MongoAdapter $db,array $me,string $content,bool $external):void{
    $s=vsec($db);$score=preg_match_all('~https?://~i',$content);
    foreach(vlist($s['blacklist']) as $word)if(stripos($content,$word)!==false)$score+=10;
    $service=getenv('RB_SPAM_URL')?:'';
    if($external&&$service!==''&&str_starts_with($service,'https://')){
        $ctx=stream_context_create(['http'=>['method'=>'POST','header'=>"Content-Type: application/json\r\n",'follow_location'=>0,'timeout'=>3,'content'=>json_encode(['text'=>$content])]]);
        $result=@file_get_contents($service,false,$ctx,0,4096);$remote=$result?json_decode($result,true):null;
        if(is_array($remote)&&($remote['spam']??false)===true)$score+=10;
    }
    if($score>=(int)$s['threshold']){
        administrationRepository($db)->recordSpamEvent($me['username'],'Filtre de publication : score '.$score);
        problem(422,'Le service antispam a refusé cette publication.');
    }
}
function writingGuard(PDO|MongoAdapter $db,array $me,string $body,bool $external=false):void{
    $seconds=(int)vsec($db)['flood'];
    if($seconds>0)throttle($db,'write-delay',1,$seconds,(string)$me['id']);
    spamCheck($db,$me,$body,$external);
}
function advancedTopics(PDO|MongoAdapter $db,?array $me):array{
    $q=inputText($_GET,'q',0,80,'La recherche');$author=inputText($_GET,'author',0,32,'Le pseudo');
    $forumId=!empty($_GET['forum'])?boundId($_GET['forum']):0;
    $since='';
    if(!empty($_GET['since'])){
        $since=(string)$_GET['since'];if(!preg_match('/^\d{4}-\d{2}-\d{2}$/D',$since))problem(422,'Date invalide.');
    }
    $filter=['mode'=>'advanced','query'=>$q,'author'=>$author,'forum_id'=>$forumId,'since'=>$since,'unread'=>($_GET['unread']??'')==='1'];
    return ['query'=>$q]+topicList($db,$me,$filter);
}
function topicExtras(PDO|MongoAdapter $db,?array $me,array &$posts):void{
    if(!$posts)return;
    $repository=topicPageRepository($db);$postIds=array_column($posts,'id');
    $files=attachmentRepository($db)->forPosts($postIds);
    $k=$repository->karmaByMembers(array_unique(array_column($posts,'member_id')));
    $profiles=[];foreach(array_unique(array_column($posts,'member_id')) as $mid)$profiles[$mid]=publicProfile($db,(int)$mid);
    $uid=$me['id']??0;
    $stars=$repository->bookmarkedPostIds((int)$uid,$postIds);
    $likes=$repository->likedPostIds((int)$uid,$postIds);
    foreach($posts as &$p){$p['profile']=$profiles[$p['member_id']];$p['karma']=$k[$p['member_id']]??0;$p['bookmarked']=in_array($p['id'],$stars);$p['liked']=in_array($p['id'],$likes);$p['files']=array_values(array_filter($files,fn($f)=>$f['post_id']==$p['id']));}
}
function suiteMeta(PDO|MongoAdapter $db,?array $me):array {
    $theme=vtheme($db);$unread=$me?memberServicesRepository($db)->unreadPrivateMessageCount((int)$me['id']):0;
    $local=false;if($me&&$me['role']!=='readonly'&&!isStaff($me))foreach(forumMap($db) as $f)if(in_array((int)$me['id'],$f['mods'],true)){$local=true;break;}
    return ['theme'=>$theme,'extensions'=>array_values(pluginCatalog()),'localmod'=>$local,'pm'=>$unread,'challenge'=>empty($me)?publicChallenge($db):null];
}
