<?php
declare(strict_types=1);

function writeAction(PDO|MongoAdapter $db, ?array $me, string $action, array $in, AccountRepository $accounts): array {
    $ip = clientIp();
    switch ($action) {
        case 'register':
            throttle($db,'register',8,900,$ip);
            checkRegistration($db,$in);
            $name=memberName($in); $hash=newHash($in);
            try {
                $uid=$accounts->create($name,$hash,random_int(0,5));
            } catch (Throwable $e) {
                if (duplicateKey($e)) problem(409,'Ce pseudo est déjà utilisé.');
                throw $e;
            }
            loginMember($uid);
            return [];
        case 'login':
            throttle($db,'login',18,900,$ip);
            $name=inputText($in,'username',1,32,'Le pseudo');
            // Limite aussi par compte visé : des essais répartis sur beaucoup d’adresses IP restent bornés.
            throttle($db,'login-account',10,900,(function_exists('mb_strtolower')?mb_strtolower($name,'UTF-8'):strtolower($name)));
            $p=$in['password'] ?? '';
            $row=$accounts->findCredentials($name);
            $dummy='$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2uheWG/igi.';
            if (!is_string($p) || str_contains($p,"\0") || strlen($p)>72 || !password_verify($p, $row['passhash'] ?? $dummy) || empty($row['passhash'])) {
                problem(401,'Pseudo ou mot de passe incorrect.');
            }
            vAccount($db,['id'=>(int)$row['id'],'role'=>'member']);loginMember((int)$row['id']);
            return [];
        case 'logout':
            if($me)presenceRepository($db)->removeSession((int)$me['id'],hash('sha256',session_id()));
            $_SESSION=[]; session_regenerate_id(true);
            $_SESSION['csrf']=bin2hex(random_bytes(24));
            return [];
        case 'mark':
            $latest=publicationRepository($db)->latestPostId();
            if ($me) accountRepository($db)->advanceReadMarker((int)$me['id'],$latest);
            else { $_SESSION['all_seen']=$latest; $_SESSION['read']=[]; }
            return [];
        // Le paramètre id désigne une rubrique pour create et un sujet pour reply. Les deux opérations renvoient le sujet et le message créés ou concernés.
        case 'create': case 'reply':
            $uid=needWriter($me);
            $id=boundId($in['id'] ?? 0);
            $body=inputText($in,'body',1,10000,'Le message');
            $title=$action==='create' ? inputText($in,'title',3,120,'Le titre') : '';
            $options=$action==='create' ? pollLabels($in) : [];
            if($action==='create'){$boardId=$id;needForum($db,$me,$id,'write');}else{$boardId=(int)getTopic($db,$me,$id,'write')['forum_id'];}
            writingGuard($db,$me,$title.' '.$body,in_array($boardId,grants($db,null),true));
            throttle($db,'posting',25,120,(string)$uid);
            $files=checkedFiles($in);
            $db->beginTransaction();
            $publication=publicationRepository($db);
            if ($action==='create') {
                forumInfo($db,$id);
                $tid=$publication->createTopic($id,$uid,$title);
                foreach ($options as $label) $publication->addPollOption($tid,$label);
            } else {
                $topic=$publication->lockReplyTopic($id) ?? problem(404,'Ce sujet est introuvable.');
                if ($topic['locked']) problem(409,'Ce sujet est fermé aux réponses.');
                $tid=$id;
            }
            $pid=$publication->createPost($tid,$uid,$body);
            // La transaction englobe le message, ses pièces jointes, le suivi de lecture et l’invalidation de l’index.
            attachFiles($db,$pid,$files);
            installedHook($db,'post.created',['post_id'=>$pid,'topic_id'=>$tid,'member_id'=>$uid]);
            if($action==='reply'){
                foreach(communityRepository($db)->followers($tid,$uid) as $follower)
                    notifyMember($db,$follower,'Nouvelle réponse dans un sujet suivi',$tid);
            }
            recordRead($db,$me,$tid,$pid);
            invalidateBoardIndex($db);
            $db->commit();
            return ['id'=>$tid,'post_id'=>$pid];
        case 'moderate':
            $id=boundId($in['id'] ?? 0);
            staffTopic($db,$me,$id);
            $field=$in['field'] ?? '';
            if (!in_array($field,['pinned','locked'],true) || !is_bool($in['value'] ?? null)) problem(422,'Option de modération inconnue.');
            $db->beginTransaction();
            $moderation=moderationRepository($db);
            $topic=$moderation->lockTopic($id) ?? problem(404,'Sujet introuvable.');
            if ((bool)$topic[$field]!==$in['value']) {
                $moderation->setTopicFlag($id,$field,$in['value']);
                $verb=$field==='locked' ? ($in['value']?'Fermeture':'Réouverture') : ($in['value']?'Épinglage':'Retrait de l’épingle');
                audit($db,$me,$verb.' du sujet « '.$topic['title'].' »');
            }
            $db->commit();
            return [];
        case 'add_forum':
            needAdmin($me);
            $title=inputText($in,'title',2,90,'Le nom de la rubrique');
            $description=inputText($in,'description',1,220,'La description');
            $db->beginTransaction();
            $administration=administrationRepository($db);
            if (($in['category'] ?? '')==='new') {
                $cat=inputText($in,'category_title',2,80,'Le nom de la catégorie');
                $cid=$administration->createCategory($cat,1000);
            } else {
                $cid=boundId($in['category'] ?? 0);
                if (!$administration->categoryExists($cid)) problem(404,'Catégorie introuvable.');
            }
            $fid=$administration->createForum($cid,$title,$description,1000);
            audit($db,$me,'Création de la rubrique « '.$title.' »');
            invalidateBoardIndex($db);
            $db->commit();
            return ['id'=>$fid];
        default: return communityAction($db,$me,$action,$in);
    }
}
