<?php
declare(strict_types=1);

// Le paramètre d’écriture distingue l’annonce d’activité de la simple consultation. Le résultat tient compte des rubriques que l’observateur peut lire.
function liveMembers(PDO|MongoAdapter $db,PresenceRepository $presence,?array $me,array $input,bool $publish):array {
    $kind=$input['place']??'online';
    if(!in_array($kind,['home','category','forum','topic','online','other'],true))problem(422,'Emplacement inconnu.');
    $id=in_array($kind,['category','forum','topic'],true)?boundId($input['id']??0):0;
    $place=$kind==='online'?'other':$kind;
    $map=forumMap($db);
    $groups=$me?array_merge(['members',$me['role']],vs($db,'groups',(int)$me['id'])):['guests'];
    $visible=[];$categories=[];
    foreach($map as $fid=>$forum){
        if(forumGate($map,$fid,$me,$groups,'read')){
            $visible[$fid]=$forum;
            $categories[$forum['category_id']]=true;
        }
    }
    $permitted=true;
    if($kind==='category')$permitted=isset($categories[$id]);
    if($kind==='forum')$permitted=isset($visible[$id]);
    if($kind==='topic'){
        $forumId=$presence->topicForumId($id);
        $permitted=$forumId!==null&&isset($visible[$forumId]);
    }
    if($publish&&$me){
        $key=hash('sha256',session_id());
        $location=$permitted?$place:'other';$target=$permitted?$id:0;
        $presence->publish((int)$me['id'],$key,$location,$target);
        if(($_SESSION['live_cleanup']??0)<time()-900){
            $presence->removeExpired();
            $_SESSION['live_cleanup']=time();
        }
    }
    if(!$permitted||$kind==='other')return ['online'=>[]];

    $rows=$presence->activeMembers();
    $seen=[];$members=[];
    foreach($rows as $row){
        $uid=(int)$row['id'];
        if(isset($seen[$uid]))continue;
        $seen[$uid]=true;
        $type=$row['page_kind'];$target=(int)$row['page_id'];
        $activity=['kind'=>'other'];$cat=0;$fid=0;
        if($type==='home')$activity=['kind'=>'home'];
        if($type==='category'&&isset($categories[$target])&&$row['category_title']!==null){
            $cat=$target;$activity=['kind'=>'category','id'=>$target,'title'=>$row['category_title']];
        }
        if($type==='forum'||($type==='topic'&&$row['topic_id']!==null)){
            $board=$visible[$type==='forum'?$target:(int)$row['forum_id']]??null;
            if($board){
                $fid=$board['id'];$cat=$board['category_id'];
                $activity=['kind'=>$type,'id'=>$target,'title'=>$type==='forum'?$board['title']:$row['topic_title']];
            }
        }
        if($kind==='category'&&$cat!==$id)continue;
        if($kind==='forum'&&$fid!==$id)continue;
        if($kind==='topic'&&($activity['kind']!=='topic'||$target!==$id))continue;
        $members[]=['id'=>$uid,'username'=>$row['username'],'last_seen'=>substr($row['last_seen'],0,19),'activity'=>$activity,'category_id'=>$cat];
    }
    return ['online'=>$members];
}
