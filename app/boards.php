<?php
declare(strict_types=1);

function forumInfo(PDO|MongoAdapter $db, int $id): array {
    return boardIndexRepository($db)->forumInfo($id) ?? problem(404,'Cette rubrique est introuvable.');
}

function buildBoardIndex(PDO|MongoAdapter $db): array {
    return boardIndexRepository($db)->build();
}

function invalidateBoardIndex(PDO|MongoAdapter $db): void {
    boardIndexRepository($db)->invalidate();
}

// Partage entre les visiteurs les totaux de l’index. Les droits et les indicateurs de lecture sont appliqués par boardHome().
function cachedBoardIndex(PDO|MongoAdapter $db): array {
    return boardIndexRepository($db)->cached();
}

// Fournit aux autres pages la durée de la dernière génération et l’état du cache pour leur pied de page.
function latestIndexTiming(PDO|MongoAdapter $db): array {
    return boardIndexRepository($db)->latestTiming();
}

function boardHome(PDO|MongoAdapter $db, ?array $me): array {
    $index=cachedBoardIndex($db);
    $map=forumMap($db);$allowed=grants($db,$me);
    $forums=array_values(array_filter($index['forums'],fn($f)=>in_array((int)$f['id'],$allowed,true)));
    $homeRepository=boardHomeRepository($db);
    $lastRows=$homeRepository->latestPosts(array_column($forums,'last_id'),$allowed);
    $last=array_column($lastRows,null,'id');
    $unread=null;
    if($me||!empty($_SESSION['read'])){
        $globalSeen=(int)($me['all_seen']??$_SESSION['all_seen']??0);
        $unread=array_flip($homeRepository->unreadForumIds($allowed,(int)($me['id']??0),$globalSeen,$_SESSION['read']??[]));
    }
    foreach($forums as &$item){
        $fid=(int)$item['id'];$post=$last[$item['last_id']]??null;
        if($post&&(int)$post['forum_id']===$fid)$item+=array_intersect_key($post,array_flip(['last_at','last_topic_id','last_title','last_name','last_member_id']));
        $item+=['last_at'=>null,'last_topic_id'=>null,'last_title'=>null,'last_name'=>null,'last_member_id'=>null];
        $item['unread']=(int)($unread===null?(int)$item['last_id']>(int)($_SESSION['all_seen']??0):isset($unread[$fid]));
        unset($item['last_id']);
        $item+=array_intersect_key($map[$fid],array_flip(['parent','type','redirect','template']));
    }
    unset($item);
    $accounts=accountRepository($db);
    $stats=['members'=>$accounts->countMembers(),'newest'=>$accounts->newestMember()];
    $stats['topics']=array_sum(array_column($forums,'topic_count'));$stats['posts']=array_sum(array_column($forums,'post_count'));
    return ['categories'=>$index['categories'],'forums'=>$forums,'stats'=>$stats,'index_cache'=>$index['index_cache'],'cache_build_ms'=>$index['cache_build_ms']];
}

function topicList(PDO|MongoAdapter $db, ?array $me, array $filter): array {
    $allowed=grants($db,$me);$repository=topicListRepository($db);
    $memberId=(int)($me['id']??0);$globalSeen=(int)($me['all_seen']??$_SESSION['all_seen']??0);$topicReads=$_SESSION['read']??[];
    $paging=pager($repository->count($filter,$allowed,$memberId,$globalSeen,$topicReads));
    $rows=$repository->page($filter,$allowed,$memberId,$globalSeen,$topicReads,
        $paging['size'],$paging['offset']
    );
    foreach($rows as &$row)$row+=vs($db,'topic',(int)$row['id']);unset($row);
    return ['topics'=>$rows,'paging'=>$paging];
}

// Charge une page de messages. Le paramètre de requête post peut désigner le message à localiser dans la pagination.
function topicPage(PDO|MongoAdapter $db, ?array $me, int $id): array {
    $topic=getTopic($db,$me,$id);
    $repository=topicPageRepository($db);
    $forum = forumInfo($db,(int)$topic['forum_id']);
    $forum['template']=forumMap($db)[(int)$topic['forum_id']]['template'];
    $targetPage=null;
    if (isset($_GET['post'])) {
        $post=boundId($_GET['post']);
        if (!$repository->hasPost($id,$post)) problem(404,'Message introuvable dans ce sujet.');
        $targetPage=1+intdiv($repository->countPostsBefore($id,$post),12);
    }
    $paging = pager($repository->countPosts($id),12,$targetPage);
    $posts = $repository->posts($id,$paging['size'],$paging['offset']);
    if ($posts) recordRead($db,$me,$id,(int)end($posts)['id']);
    $uid=$me['id'] ?? 0;
    $followed=$repository->isFollowed($id,(int)$uid);
    $choices=$repository->pollOptions($id);
    $voted=$repository->votedOption($id,(int)$uid);
    $can_moderate=moderateHere($db,$me,(int)$topic['forum_id']);
    $post_rights=postModerationRights($db,$me,(int)$topic['forum_id']);
    $destinations=$can_moderate?array_values(array_map(fn($r)=>['id'=>$r['id'],'title'=>$r['title']],array_filter(forumMap($db),fn($r)=>$r['type']!=='redirect'&&moderateHere($db,$me,$r['id'])))):[];
    topicExtras($db,$me,$posts);
    return compact('forum','topic','posts','paging','followed','choices','voted','destinations','can_moderate','post_rights');
}
function membersPage(PDO|MongoAdapter $db): array {
    $accounts=accountRepository($db);
    $paging = pager($accounts->countMembers(),30);
    $members=$accounts->directory($paging['size'],$paging['offset']);
    return compact('members','paging');
}
function readPage(PDO|MongoAdapter $db, ?array $me, string $action): array {
    switch ($action) {
        case 'home': return boardHome($db,$me) + ['home_note'=>publicHomeNote($db)];
        case 'category':
            $id=boundId($_GET['id']??0);
            $home=boardHome($db,$me);
            $forums=array_values(array_filter($home['forums'],fn($f)=>(int)$f['category_id']===$id));
            if(!$forums)problem(404,'Cette catégorie est indisponible.');
            foreach($home['categories'] as $category)if((int)$category['id']===$id)return compact('category','forums')+['index_cache'=>$home['index_cache'],'cache_build_ms'=>$home['cache_build_ms']];
            problem(404,'Cette catégorie est indisponible.');
        case 'admin': return controlPanel($db,$me);
        case 'following':
            return topicList($db,$me,['mode'=>'following','member_id'=>(int)needMember($me)['id']]);
        case 'forum':
            $id=boundId($_GET['id'] ?? 0);
            $r=needForum($db,$me,$id);$map=forumMap($db);$allowed=grants($db,$me);
            $sub=array_values(array_map(fn($f)=>['id'=>$f['id'],'title'=>$f['title']],array_filter($map,fn($f)=>$f['parent']==$id&&in_array($f['id'],$allowed,true))));
            $shadows=forumCatalogRepository($db)->shadows($id,$id,$allowed);
            return ['forum'=>forumInfo($db,$id)+array_intersect_key($r,array_flip(['type','redirect','template'])),'sub'=>$sub,'shadows'=>$shadows]+topicList($db,$me,['mode'=>'forum','id'=>$id]);
        case 'topic': return topicPage($db,$me,boundId($_GET['id'] ?? 0));
        case 'members': return membersPage($db);
        case 'member':
            $id=boundId($_GET['id'] ?? 0);
            $member=accountRepository($db)->profileSummary($id) ?? problem(404,'Ce membre est introuvable.');
            return ['member'=>$member+publicProfile($db,$id)]+topicList($db,$me,['mode'=>'member','id'=>$id]);
        case 'search':
            $q = trim(is_string($_GET['q'] ?? null) ? $_GET['q'] : '');
            if ($q === '') return ['topics'=>[],'paging'=>pager(0),'query'=>''];
            $q = inputText(['q'=>$q],'q',2,80,'La recherche');
            $like='%'.strtr($q,['!'=>'!!','%'=>'!%','_'=>'!_']).'%';
            return ['query'=>$q] + topicList($db,$me,['mode'=>'search','pattern'=>$like]);
        case 'session': return [];
        default: problem(404,'Cette page est introuvable.');
    }
}
