<?php
declare(strict_types=1);

// Choisit le service avec le paramètre tab. La vue cliente correspondante se trouve dans suite-ui.js.
function suiteView(PDO|MongoAdapter $db,?array $me,PresenceRepository $presence):array{
    $tab=is_string($_GET['tab']??null)?$_GET['tab']:'hub';$uid=(int)($me['id']??0);$accounts=accountRepository($db);
    $services=memberServicesRepository($db);
    $map=forumMap($db);$allowed=grants($db,$me);
    $boards=array_values(array_map(fn($f)=>['id'=>$f['id'],'title'=>$f['title']],array_filter($map,fn($f)=>in_array($f['id'],$allowed,true)&&$f['type']==='forum')));
    switch($tab){
        case 'hub':return ['forums'=>$boards,'plugins'=>array_values(pluginCatalog())];
        case 'pulse':return ['pm'=>$me?$services->unreadPrivateMessageCount($uid):0,'notices'=>$me?$services->visibleUnreadNoticeCount($uid,$allowed):0];
        case 'search':return ['forums'=>$boards]+advancedTopics($db,$me);
        case 'online':return liveMembers($db,$presence,$me,['place'=>'online'],false);
        case 'calendar':
            $month=(string)($_GET['month']??gmdate('Y-m'));if(!preg_match('/^\d{4}-(0[1-9]|1[0-2])$/D',$month))problem(422,'Mois invalide.');
            $from=$month.'-01';$to=(new DateTimeImmutable($from))->modify('+1 month')->format('Y-m-d');
            return ['month'=>$month,'events'=>$services->calendarEvents($from,$to)];
        case 'profile':needMember($me);$p=vs($db,'profile',$uid);unset($p['token'],$p['expires']);return ['profile'=>$p,'discipline'=>vs($db,'discipline',$uid),'groups'=>vs($db,'groups',$uid)];
        case 'inbox':
            needMember($me);$peer=(int)($_GET['peer']??0);
            $peers=$services->conversationPeers($uid);
            $messages=[];$other=null;$paging=null;
            if($peer){$other=$accounts->findIdentityById($peer)??problem(404,'Membre introuvable.');
                $paging=pager($services->conversationCount($uid,$peer),40);
                $off=$paging['offset'];$messages=$services->conversation($uid,$peer,40,$off);
                $messages=array_reverse($messages);if($messages)$services->markConversationRead($uid,$peer,array_column($messages,'id'));}
            return compact('peers','other','messages','paging');
        case 'notices':
            needMember($me);
            return ['items'=>$services->notices($uid,$allowed)];
        case 'bookmarks':
            needMember($me);return ['items'=>$services->bookmarks($uid,$allowed)];
        case 'rules':case 'security':case 'appearance':case 'data':
            needAdmin($me);$d=['forums'=>$boards,'plugins'=>array_values(pluginCatalog())];
            if($tab==='rules'){
                $d['rules']=array_values($map);$d['current']=$map[(int)($_GET['fid']??0)]??(reset($map)?:[]);
                $d['mods']=empty($d['current']['mods'])?'':implode(', ',$accounts->usernamesByIds($d['current']['mods']));
            }
            if($tab==='security'){$d['security']=vsec($db);$d['spam']=administrationRepository($db)->spamEvents(40);}
            if($tab==='data'){
                $d['zip_available']=class_exists(ZipArchive::class);
                $d['pending_mail']=mailQueueRepository($db)->pendingCount();
                $d['backup_format']=isMongo($db)?'json':'sql';
            }
            return $d;
        default:problem(404,'Page introuvable.');
    }
}
// Écrit le contenu et ses en-têtes HTTP directement. Le point d’entrée quitte ensuite le traitement avant l’enveloppe JSON habituelle.
function suiteStream(PDO|MongoAdapter $db,?array $me,int $started):void{
    $fmt=$_GET['format']??'';$id=(int)($_GET['id']??0);
    $e=fn($s)=>htmlspecialchars((string)$s,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
    if($fmt==='file'){
        $attachments=attachmentRepository($db);
        $f=$attachments->find($id)??problem(404,'Pièce jointe introuvable.');
        getPost($db,$me,(int)$f['post_id']);header('Content-Type: application/octet-stream');
        header("Content-Disposition: attachment; filename=\"attachment\"; filename*=UTF-8''".rawurlencode($f['filename']));
        $bytes=$attachments->bytes($id);
        if (is_resource($bytes)) fpassthru($bytes); else echo $bytes;
        return;
    }
    if($fmt==='pm'){
        $uid=(int)needMember($me)['id'];header('Content-Type: application/json; charset=utf-8');header('Content-Disposition: attachment; filename="mes-messages.json"');
        echo '[';$sep='';foreach(memberServicesRepository($db)->privateMessages($uid) as $r){echo $sep,json_encode($r,JSON_UNESCAPED_UNICODE);$sep=" ,\n";}echo ']';return;
    }
    if(in_array($fmt,['sql','sqlzip','jsonzip'],true)){
        sendForumBackup($db,$me,$fmt);
        return;
    }
    if(!in_array($fmt,['rss','atom','lofi'],true))problem(404,'Format inconnu.');
    $public=$fmt==='lofi'?$me:null;
    $feeds=feedRepository($db);
    $base=rtrim(getenv('RB_PUBLIC_URL')?:'', '/');
    if(!$base){$host=$_SERVER['HTTP_HOST']??'localhost';if(!preg_match('/^[a-zA-Z0-9.:\[\]-]+$/D',$host))$host='localhost';
        $base=(!empty($_SERVER['HTTPS'])&&$_SERVER['HTTPS']!=='off'?'https://':'http://').$host.rtrim(str_replace('\\','/',dirname($_SERVER['SCRIPT_NAME'])),'/');}
    $list=$feeds->recentTopics(grants($db,$public),60);
    if($fmt==='lofi'){
        header('Content-Type: text/html; charset=utf-8');echo '<!doctype html><html lang="fr"><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Vision Power Board · Lo-Fi</title><body><main><h1>Vision Power Board · Lo-Fi</h1><p><a href="./">Version complète</a> · <a href="?action=stream&amp;format=lofi">Sujets récents</a></p>';
        if($id){$t=getTopic($db,$me,$id);$p=pager(topicPageRepository($db)->countPosts($id),30);$off=$p['offset'];echo '<h2>',$e($t['title']),'</h2>';
            foreach($feeds->topicPosts($id,30,$off) as $r)echo '<article><h3><a href="./#member/',(int)$r['member_id'],'">',$e($r['username']),'</a></h3><small>',$e($r['created_at']),'</small><p>',nl2br($e($r['body'])),'</p></article>';
            for($i=1;$i<=$p['pages'];$i++)echo ' <a href="?action=stream&amp;format=lofi&amp;id=',$id,'&amp;page=',$i,'">',$i,'</a>';
        }else{
            $note=publicHomeNote($db);
            if($note!==null)echo '<section><h2>Note d’accueil</h2><p>',nl2br($e($note)),'</p></section>';
            echo '<ul>';foreach($list as $r)echo '<li><a href="?action=stream&amp;format=lofi&amp;id=',(int)$r['id'],'">',$e($r['title']),'</a></li>';echo '</ul>';
        }
        $timing=latestIndexTiming($db);
        $ms=$timing['cache_build_ms'];
        $label=$timing['index_cache']==='bypass'?'Calcul de l’index en':'Dernière génération du cache en';
        $status=['available'=>'Cache de l’index disponible','stale'=>'Cache de l’index à actualiser','bypass'=>'Index non mis en cache'][$timing['index_cache']];
        echo '</main><footer><b>Vision Power Board dev 3.0.x beta</b> &middot; Génération serveur · ',number_format((hrtime(true)-$started)/1e6,1,',',' '),' ms · ',$status,' · ',$label,' ',($ms<0.01?'&lt; 0,01':number_format($ms,2,',',' ')),' ms</footer></body></html>';return;
    }
    $when=fn($date,$format)=>gmdate($format,strtotime($date.' UTC'));
    header('Content-Type: application/'.($fmt==='rss'?'rss':'atom').'+xml; charset=utf-8');echo '<?xml version="1.0" encoding="UTF-8"?>';
    $x=fn($s)=>htmlspecialchars(preg_replace('/[^\x{9}\x{A}\x{D}\x{20}-\x{D7FF}\x{E000}-\x{FFFD}\x{10000}-\x{10FFFF}]/u','',(string)$s),ENT_XML1|ENT_QUOTES,'UTF-8');
    if($fmt==='rss')echo '<rss version="2.0"><channel><title>Vision Power Board</title><link>',$x($base.'/'),'</link><description>Discussions publiques récentes</description>';
    else echo '<feed xmlns="http://www.w3.org/2005/Atom"><title>Vision Power Board</title><id>',$x($base.'/'),'</id><link rel="self" href="',$x($base.'/api.php?action=stream&format=atom'),'"/><updated>',($list?$when($list[0]['created_at'],DATE_ATOM):gmdate(DATE_ATOM)),'</updated>';
    foreach($list as $r){$url=$x($base.'/permalink.php?id='.(int)$r['id']);
        if($fmt==='rss')echo '<item><title>',$x($r['title']),'</title><link>',$url,'</link><guid>',$url,'</guid><pubDate>',$when($r['created_at'],DATE_RSS),'</pubDate><description>',$x($r['body']),'</description></item>';
        else echo '<entry><title>',$x($r['title']),'</title><id>',$url,'</id><link href="',$url,'"/><author><name>',$x($r['username']),'</name></author><updated>',$when($r['created_at'],DATE_ATOM),'</updated><summary>',$x($r['body']),'</summary></entry>';
    }echo $fmt==='rss'?'</channel></rss>':'</feed>';
}
