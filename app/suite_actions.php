<?php
declare(strict_types=1);

// Distribue les écritures x_* des services. Chaque branche détermine les droits et la transaction nécessaires à son opération.
function suiteWrite(PDO|MongoAdapter $db,?array $me,string $op,array $in):array{
    $uid=(int)needMember($me)['id'];
    $accounts=accountRepository($db);
    $id=(int)($in['id']??0);
    $text=fn($key,$max,$min=0)=>inputText($in,$key,$min,$max,$key);
    $on=fn($key)=>in_array($in[$key]??null,[true,'1','on',1],true);
    if (in_array($op, ['x_edit_post','x_delete_post'], true)) return moderatePost($db, $me, $op, $in);
    if($op==='x_read_notifications'){
        memberServicesRepository($db)->markNoticesRead($uid);return [];
    }
    if($op==='x_profile'){
        $p=vs($db,'profile',$uid);$email=$text('email',254);
        if($email!==''&&!filter_var($email,FILTER_VALIDATE_EMAIL))problem(422,'Adresse e-mail invalide.');
        $p['avatar']=$text('avatar',30);if(!in_array($p['avatar'],['','chat','lune','manette','robot','fleur','disque'],true))problem(422,'Avatar inconnu.');
        $p['signature']=$text('signature',300);$p['fields']=[];
        foreach(vlist(vtheme($db)['fields']) as $n=>$label)$p['fields'][$label]=$text('custom'.$n,120);
        $db->beginTransaction();
        if(($p['email']??'')!==$email||($on('resend')&&$email!=='')){
            $p['verified']=false;$p['email']=$email;$p['token']='';
            if($email!==''){
                throttle($db,'mail-verify',3,1800,(string)$uid);
                $token=(string)random_int(10000000,99999999);$p['token']=hash('sha256',$token);$p['expires']=time()+3600;
                queuedMail($db,$uid,$email,'Code de confirmation Vision Power Board : '.$token.' (valable une heure).');
            }
        }
        $p['mail']=$on('mail');vsSave($db,'profile',$uid,$p);$db->commit();return [];
    }
    if($op==='x_verify'){
        throttle($db,'mail-code',10,600,(string)$uid);$p=vs($db,'profile',$uid);
        if(($p['expires']??0)<time()||empty($p['token'])||!hash_equals($p['token'],hash('sha256',$text('code',16,1))))problem(422,'Code incorrect ou expiré.');
        $p['verified']=true;unset($p['token'],$p['expires']);vsSave($db,'profile',$uid,$p);return [];
    }
    if($op==='x_pm'){
        needWriter($me);$body=$text('body',4000,1);$m=$accounts->findIdentityByUsername($text('recipient',32,1))??problem(404,'Destinataire introuvable.');
        if($m['id']==$uid)problem(422,'Choisissez un autre membre.');
        writingGuard($db,$me,$body);$db->beginTransaction();
        memberServicesRepository($db)->sendPrivateMessage($uid,(int)$m['id'],$body);
        notifyMember($db,(int)$m['id'],'Message privé de '.$me['username']);$db->commit();return ['peer'=>(int)$m['id']];
    }
    if(in_array($op,['x_karma','x_bookmark'],true)){
        $post=getPost($db,$me,$id);
        if($op==='x_karma'){
            needWriter($me);if($uid===$post['member_id']||(int)$post['member_id']===$uid)problem(422,'Choisissez le message d’un autre membre.');
        }
        memberServicesRepository($db)->setPostReaction($uid,$id,$op==='x_karma'?'karma':'bookmark',$on('value'));
        return [];
    }
    if($op==='x_event'){
        needWriter($me);$date=$text('date',10,10);$day=DateTimeImmutable::createFromFormat('!Y-m-d',$date);
        if(!$day||$day->format('Y-m-d')!==$date)problem(422,'Date incorrecte.');
        throttle($db,'calendar',8,600,(string)$uid);
        memberServicesRepository($db)->addCalendarEvent($uid,$date,$text('title',120,2),$text('details',700));return [];
    }
    if(in_array($op,['x_solve','x_important','x_archive','x_split','x_trash','x_restore'],true)){
        $db->beginTransaction();
        $moderation=moderationRepository($db);$community=communityRepository($db);
        $row=$moderation->lockTopic($id)??problem(404,'Sujet introuvable.');
        $t=getTopic($db,$me,$id);$flags=vs($db,'topic',$id);
        if($op==='x_solve'&&(int)$row['member_id']===$uid){needWriter($me);needForum($db,$me,(int)$row['forum_id'],'write');}
        else staffTopic($db,$me,$id);
        if($op==='x_solve'){
            $pid=(int)($in['post']??0);
            if($pid&&!topicPageRepository($db)->hasPost($id,$pid))problem(422,'Réponse introuvable.');
            $flags['solution']=$pid;
        }elseif($op==='x_important')$flags['important']=$on('value');
        elseif($op==='x_archive')$flags['archived']=$on('value');
        elseif($op==='x_split'){
            $ids=array_values(array_unique(array_filter(array_map('intval',vlist($text('posts',600,1))))));
            $posts=$moderation->lockTopicPosts($id);
            $selected=array_values(array_filter($posts,fn($p)=>in_array((int)$p['id'],$ids,true)));
            if(!$selected||count($selected)!==count($ids)||in_array((int)$posts[0]['id'],$ids,true))problem(422,'Sélectionnez des réponses de ce sujet et conservez son premier message.');
            $first=$selected[0];$new=publicationRepository($db)->importTopic((int)$t['forum_id'],(int)$first['member_id'],$text('title',120,3),false,false,(string)$first['created_at']);$moderation->movePosts($id,$new,$ids);
            if(in_array((int)($flags['solution']??0),$ids,true))$flags['solution']=0;
        }elseif($op==='x_trash'){
            $trash=trashId($db);if($t['forum_id']==$trash)problem(409,'Sujet déjà dans la corbeille.');
            $flags['original_forum']=(int)$t['forum_id'];$community->moveTopic($id,$trash);
        }else{
            if(empty($flags['original_forum']))problem(422,'Rubrique d’origine inconnue.');
            $dest=needForum($db,$me,(int)$flags['original_forum'],'write');$community->moveTopic($id,(int)$dest['id']);unset($flags['original_forum']);
        }
        vsSave($db,'topic',$id,$flags);
        if(in_array($op,['x_split','x_trash','x_restore'],true))invalidateBoardIndex($db);
        if($op!=='x_solve'||isStaff($me))audit($db,$me,substr($op,2).' · '.$t['title']);
        $db->commit();return ['id'=>$new??$id];
    }
    needAdmin($me);
    $db->beginTransaction();
    switch($op){
        case 'x_home_note':
            $published=$on('published');
            $body=inputText($in,'text',$published?1:0,2000,'Le texte de la note');
            vsSave($db,'home_note',0,['text'=>$body,'published'=>$published]);
            audit($db,$me,$published?'Publication de la note d’accueil':'Enregistrement de la note d’accueil masquée');
            $db->commit();return [];
        case 'x_rule':
            moderationRepository($db)->lockForums();
            $map=forumMap($db);$f=$map[$id]??problem(404,'Rubrique inconnue.');$parent=(int)($in['parent']??0);
            $type=$text('type',10,1);if(!in_array($type,['forum','redirect','trash'],true))problem(422,'Type invalide.');
            $anc=$parent;$seen=[$id=>true];
            while($anc){if(!isset($map[$anc])||isset($seen[$anc]))problem(422,'La hiérarchie contient un cycle ou un parent inconnu.');$seen[$anc]=true;$anc=(int)$map[$anc]['parent'];}
            $redirect=$text('redirect',500);
            if($type==='redirect'&&(!filter_var($redirect,FILTER_VALIDATE_URL)||!in_array(strtolower(parse_url($redirect,PHP_URL_SCHEME)?:''),['http','https'],true)))problem(422,'Indiquez une URL HTTP ou HTTPS.');
            if($type==='redirect'&&moderationRepository($db)->countForumTopics($id))problem(422,'Déplacez les sujets avant de convertir la rubrique en redirection.');
            if($type==='trash')foreach($map as $other)if($other['id']!==$id&&$other['type']==='trash')problem(409,'Une corbeille est déjà définie.');
            $mods=[];foreach(vlist($text('mods',500)) as $name){$m=$accounts->findIdentityByUsername($name)??problem(422,'Modérateur introuvable : '.$name);$mods[]=(int)$m['id'];}
            $tpl=$text('template',16);if(!in_array($tpl,['','classic','compact','cards'],true))problem(422,'Gabarit invalide.');
            vsSave($db,'forum',$id,['parent'=>$parent,'type'=>$type,'redirect'=>$redirect,'read'=>vlist($text('read',500)),'write'=>vlist($text('write',500)),'mods'=>$mods,'template'=>$tpl,
                'edit_posts'=>array_key_exists('edit_posts',$in)?$on('edit_posts'):!empty($f['edit_posts']),
                'delete_posts'=>array_key_exists('delete_posts',$in)?$on('delete_posts'):!empty($f['delete_posts'])]);break;
        case 'x_groups':case 'x_discipline':
            $m=$accounts->findIdentityByUsername($text('username',32,1))??problem(404,'Membre introuvable.');
            if($m['role']==='admin')problem(403,'Compte administrateur protégé.');
            if($op==='x_groups'){
                $groups=vlist($text('groups',500));if(array_diff($groups,vlist(vtheme($db)['groups'])))problem(422,'Groupe supplémentaire non défini.');
                vsSave($db,'groups',(int)$m['id'],$groups);
            }else{
                $d=vs($db,'discipline',(int)$m['id']);$mode=$text('mode',20);$reason=$text('reason',200,3);
                switch($mode){
                    case 'warn':$d['warnings'][]=['when'=>gmdate('Y-m-d H:i'),'reason'=>$reason];break;
                    case 'suspend':$days=filter_var($in['days']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1,'max_range'=>365]]);if(!$days)problem(422,'Durée de 1 à 365 jours.');$d['until']=time()+86400*$days;break;
                    case 'ban':$d['ban']=true;break;
                    case 'spammer':$d['spammer']=true;break;
                    case 'lift':$d['ban']=$d['spammer']=false;$d['until']=0;break;
                    default:problem(422,'Mesure inconnue.');
                }
                vsSave($db,'discipline',(int)$m['id'],$d);notifyMember($db,(int)$m['id'],'Modération : '.$reason);
                audit($db,$me,$mode.' · '.$m['username'].' · '.$reason);
            }break;
        case 'x_security':
            $s=['captcha'=>$on('captcha'),'qa'=>$on('qa'),'question'=>$text('question',150,1),'answer'=>$text('answer',80,1),'blacklist'=>$text('blacklist',1500),'ips'=>$text('ips',1500),'threshold'=>max(1,min(30,(int)($in['threshold']??4))),'flood'=>max(0,min(180,(int)($in['flood']??5)))];
            foreach(vlist($s['ips']) as $ip)if(!filter_var($ip,FILTER_VALIDATE_IP)||@inet_pton($ip)===@inet_pton($_SERVER['REMOTE_ADDR']??''))problem(422,'Adresse IP invalide ou utilisée par votre session.');
            vsSave($db,'security',0,$s);break;
        case 'x_theme':
            $v=vtheme($db);foreach(['accent'=>7,'template'=>15,'lang'=>5,'smileys'=>20,'fields'=>350,'codes'=>1000,'packs'=>1000,'groups'=>350] as $k=>$max)$v[$k]=$text($k,$max);
            if(!preg_match('/^#[0-9a-f]{6}$/i',$v['accent'])||!in_array($v['lang'],['fr','en'],true)||!in_array($v['template'],['classic','compact','cards'],true)||!in_array($v['smileys'],['classic','space','custom'],true))problem(422,'Paramètres de thème invalides.');
            $v['plugins']=array_values(array_intersect(vlist($text('plugins',500)),array_keys(pluginCatalog())));
            vsSave($db,'theme',0,$v);break;
        case 'x_maintain':
            $days=(int)($in['days']??0);if($days<1||$days>36500)problem(422,'Âge minimum invalide.');
            $mode=$text('mode',12);if(!in_array($mode,['archive','trash'],true))problem(422,'Opération inconnue.');
            if(($in['confirm']??'')!=='CONFIRMER')problem(422,'Tapez CONFIRMER pour appliquer le traitement.');
            $fid=boundId($in['forum']??0);needForum($db,$me,$fid,'write');
            $rows=moderationRepository($db)->staleTopicIds($fid,gmdate('Y-m-d H:i:s',time()-$days*86400));
            $n=0;foreach($rows as $tid){$flags=vs($db,'topic',(int)$tid);if(!empty($flags['important']))continue;
                if($mode==='archive')$flags['archived']=true;else{$flags['original_forum']=$fid;communityRepository($db)->moveTopic((int)$tid,trashId($db));}
                vsSave($db,'topic',(int)$tid,$flags);$n++;
            }
            if($mode==='trash'&&$n)invalidateBoardIndex($db);
            audit($db,$me,'Maintenance '.$mode.' : '.$n.' sujet(s)');$db->commit();return ['count'=>$n];
        case 'x_import':
            $fid=boundId($in['forum']??0);needForum($db,$me,$fid,'write');
            $raw=$text('records',1500000,2);$format=$text('format',8);
            if($format==='json'){$rows=json_decode($raw,true);if(!is_array($rows)||!array_is_list($rows))problem(422,'Liste JSON attendue.');}
            elseif($format==='csv'){$fp=fopen('php://temp','w+');fwrite($fp,$raw);rewind($fp);$head=fgetcsv($fp,0,',','"','');if($head!==['title','body'])problem(422,'En-tête CSV attendu : title,body');$rows=[];while(($r=fgetcsv($fp,0,',','"',''))!==false){if($r===[null])continue;if(count($r)!==2)problem(422,'Ligne CSV invalide.');$rows[]=['title'=>$r[0],'body'=>$r[1]];}fclose($fp);}
            else problem(422,'Format inconnu.');
            if(!$rows||count($rows)>500)problem(422,'Importez entre 1 et 500 sujets par lot.');
            $digest=hash('sha256',$fid.'|'.json_encode($rows,JSON_THROW_ON_ERROR));$batch=(int)hexdec(substr($digest,0,14));
            try{metadataRepository($db)->insertNew('import',$batch,['digest'=>$digest]);}
            catch(Throwable $e){if(duplicateKey($e))problem(409,'Ce lot a déjà été importé dans cette rubrique.');throw $e;}
            foreach($rows as $r){if(!is_array($r))problem(422,'Enregistrement invalide.');$title=inputText($r,'title',3,120,'Titre');$body=inputText($r,'body',1,10000,'Message');
                $publication=publicationRepository($db);$tid=$publication->createTopic($fid,$uid,$title);
                $publication->createPost($tid,$uid,$body);}
            invalidateBoardIndex($db);
            break;
        default:problem(404,'Commande inconnue.');
    }
    audit($db,$me,substr($op,2).' · '.($in['username']??($id?:'forum')));$db->commit();return [];
}
// Le sujet est verrouillé avant le message, comme pour les réponses et les scissions.
function moderatePost(PDO|MongoAdapter $db, array $member, string $action, array $input): array {
    $tid = boundId($input['topic_id'] ?? 0);
    $pid = boundId($input['id'] ?? 0);
    $deleting = $action === 'x_delete_post';
    $db->beginTransaction();
    $moderation = moderationRepository($db);
    $topic = $moderation->lockTopic($tid)
        ?? problem(404, 'Sujet introuvable.');
    $fid = (int)$topic['forum_id'];
    // Les modifications de x_rule verrouillent la même rubrique avant de changer les droits.
    $moderation->lockForumShared($fid);
    $actor = $moderation->lockMemberShared((int)$member['id']);
    $actor = needMember(vAccount($db, $actor));
    needForum($db, $actor, $fid);
    $rights = postModerationRights($db, $actor, $fid);
    if (!$rights[$deleting ? 'delete' : 'edit']) problem(403, 'Cette action de modération ne vous est pas accordée dans cette rubrique.');

    $post = $moderation->lockPostBody($pid, $tid)
        ?? problem(404, 'Message introuvable dans ce sujet.');
    if (($input['original_body'] ?? null) !== $post['body']) {
        problem(409, 'Ce message a changé. Rouvrez-le pour consulter sa dernière version.');
    }
    $result = ['id'=>$tid, 'post_id'=>$pid, 'forum_id'=>$fid, 'topic_removed'=>false];
    if (!$deleting) {
        $body = inputText($input, 'body', 1, 10000, 'Le message');
        $moderation->updatePostBody($pid, $body);
    } else {
        $next = $moderation->neighbourPostId($tid, $pid);
        if ($next === null && ($input['confirm_last'] ?? false) !== true) {
            problem(409, 'Ce message est désormais le dernier du sujet. Rouvrez la confirmation de suppression.');
        }
        $moderation->deletePost($pid);
        if ($next !== null) {
            $flags = vs($db, 'topic', $tid);
            if ((int)($flags['solution'] ?? 0) === $pid) {
                $flags['solution'] = 0;
                vsSave($db, 'topic', $tid, $flags);
            }
            $result['post_id'] = $next;
        } else {
            $moderation->deleteTopic($tid);
            $result['post_id'] = null;
            $result['topic_removed'] = true;
        }
        invalidateBoardIndex($db);
    }
    $verb = $deleting ? 'Suppression' : 'Modification';
    audit($db, $actor, "$verb du message #$pid · ".$topic['title']." (#$tid)");
    $db->commit();
    return $result;
}


function trashId(PDO|MongoAdapter $db):int{
    foreach(forumMap($db) as $f)if($f['type']==='trash')return $f['id'];
    problem(409,'Désignez d’abord une rubrique comme corbeille dans les permissions des forums.');
}
function pluginCatalog():array{
    $catalog=[];
    foreach(glob(dirname(__DIR__).'/plugins/*.json')?:[] as $path){
        $p=json_decode(file_get_contents($path),true);
        if(is_array($p)&&preg_match('/^[a-z0-9_-]+$/D',$p['id']??'')&&isset($p['name'],$p['hook'],$p['text']))$catalog[$p['id']]=$p;
    }
    return $catalog;
}
// À la publication, une extension activée peut fournir dans plugins/ un fichier PHP qui retourne une fonction pour l’événement demandé.
function installedHook(PDO|MongoAdapter $db,string $event,array $context):void{
    $enabled=vtheme($db)['plugins'];
    foreach(pluginCatalog() as $id=>$p){
        if(!in_array($id,$enabled,true)||($p['event']??'')!==$event)continue;
        $file=dirname(__DIR__).'/plugins/'.$id.'.php';
        if(is_file($file)){$fn=require $file;if(is_callable($fn))$fn($db,$context);}
    }
}
