<?php
declare(strict_types=1);

/** Filtered topic lists and their pagination counts. */
interface TopicListRepository {
    public function count(array $filter, array $allowedForumIds, int $memberId, int $globalSeen, array $topicReads): int;
    public function page(array $filter, array $allowedForumIds, int $memberId, int $globalSeen, array $topicReads, int $limit, int $offset): array;
}

/** PDO implementation shared by MySQL, MariaDB and PostgreSQL. */
final class PdoTopicListRepository implements TopicListRepository {
    public function __construct(private PDO $db) {}

    public function count(array $filter, array $allowedForumIds, int $memberId, int $globalSeen, array $topicReads): int {
        $allowedForumIds=$this->positiveIds($allowedForumIds);
        if(!$allowedForumIds)return 0;
        [$where,$params]=$this->filterWhere($filter,$memberId,$globalSeen,$topicReads);
        $marks=implode(',',array_fill(0,count($allowedForumIds),'?'));
        return countSql($this->db,"SELECT COUNT(*) FROM rb_topics t WHERE ($where) AND t.forum_id IN ($marks)",
            [...$params,...$allowedForumIds]
        );
    }

    public function page(array $filter, array $allowedForumIds, int $memberId, int $globalSeen, array $topicReads, int $limit, int $offset): array {
        $allowedForumIds=$this->positiveIds($allowedForumIds);
        if(!$allowedForumIds)return [];
        [$where,$params]=$this->filterWhere($filter,$memberId,$globalSeen,$topicReads);
        $marks=implode(',',array_fill(0,count($allowedForumIds),'?'));
        $important=isPostgres($this->db)?"(v.payload::jsonb ->> 'important')":"JSON_UNQUOTE(JSON_EXTRACT(v.payload,'$.important'))";
        $threshold=$this->readThreshold($memberId,$globalSeen,$topicReads);
        return sql($this->db,"SELECT t.id,t.title,t.pinned,t.locked,t.forum_id,f.title forum_title,m.username author,m.id author_id,
            (SELECT COUNT(*)-1 FROM rb_posts WHERE topic_id=t.id) replies,
            CASE WHEN p.id > $threshold THEN 1 ELSE 0 END unread,p.created_at last_at,l.username last_name,l.id last_member_id
            FROM rb_topics t JOIN rb_forums f ON f.id=t.forum_id JOIN rb_members m ON m.id=t.member_id
            JOIN rb_posts p ON p.id=(SELECT MAX(id) FROM rb_posts WHERE topic_id=t.id)
            JOIN rb_members l ON l.id=p.member_id LEFT JOIN rb_reads r ON r.topic_id=t.id AND r.member_id=?
            WHERE ($where) AND t.forum_id IN ($marks)
            ORDER BY t.pinned DESC,CASE WHEN (SELECT $important FROM rb_v3_meta v WHERE v.kind='topic' AND v.owner_id=t.id)='true' THEN 1 ELSE 0 END DESC,p.id DESC
            LIMIT $limit OFFSET $offset",
            [$memberId,...$params,...$allowedForumIds]
        )->fetchAll();
    }

    private function filterWhere(array $filter, int $memberId, int $globalSeen, array $topicReads): array {
        return match($filter['mode']??'') {
            'following'=>['EXISTS (SELECT 1 FROM rb_follows sf WHERE sf.topic_id=t.id AND sf.member_id=?)',[(int)($filter['member_id']??0)]],
            'forum'=>['t.forum_id=?',[(int)($filter['id']??0)]],
            'member'=>['t.member_id=?',[(int)($filter['id']??0)]],
            'search'=>["(LOWER(t.title) LIKE LOWER(?) ESCAPE '!' OR EXISTS (SELECT 1 FROM rb_posts p2 WHERE p2.topic_id=t.id AND LOWER(p2.body) LIKE LOWER(?) ESCAPE '!'))",[(string)($filter['pattern']??''),(string)($filter['pattern']??'')]],
            'advanced'=>$this->advancedWhere($filter,$memberId,$globalSeen,$topicReads),
            default=>throw new InvalidArgumentException('Filtre de sujets inconnu.')
        };
    }

    private function advancedWhere(array $filter, int $memberId, int $globalSeen, array $topicReads): array {
        $conditions=[];$params=[];
        $query=(string)($filter['query']??'');
        if($query!==''){
            $titleMatch=fullTextMatch($this->db,'t.title');
            $bodyMatch=fullTextMatch($this->db,'p.body');
            $conditions[]="($titleMatch OR EXISTS(SELECT 1 FROM rb_posts p WHERE p.topic_id=t.id AND $bodyMatch) OR LOWER(t.title) LIKE LOWER(?) ESCAPE '!' OR EXISTS(SELECT 1 FROM rb_posts p WHERE p.topic_id=t.id AND LOWER(p.body) LIKE LOWER(?) ESCAPE '!'))";
            $like='%'.strtr($query,['!'=>'!!','%'=>'!%','_'=>'!_']).'%';
            array_push($params,$query,$query,$like,$like);
        }
        $author=(string)($filter['author']??'');
        if($author!==''){
            $conditions[]='EXISTS(SELECT 1 FROM rb_posts a JOIN rb_members m ON m.id=a.member_id WHERE a.topic_id=t.id AND LOWER(m.username)=LOWER(?))';
            $params[]=$author;
        }
        $forumId=(int)($filter['forum_id']??0);
        if($forumId>0){$conditions[]='t.forum_id=?';$params[]=$forumId;}
        $since=(string)($filter['since']??'');
        if($since!==''){$conditions[]='EXISTS(SELECT 1 FROM rb_posts s WHERE s.topic_id=t.id AND s.created_at>=?)';$params[]=$since;}
        if(!empty($filter['unread'])){
            $threshold=$this->readThreshold($memberId,$globalSeen,$topicReads);
            $conditions[]="EXISTS(SELECT 1 FROM rb_posts up LEFT JOIN rb_reads r ON r.topic_id=t.id AND r.member_id=? WHERE up.topic_id=t.id AND up.id>$threshold)";
            $params[]=$memberId;
        }
        return [$conditions?implode(' AND ',$conditions):'0=1',$params];
    }

    private function readThreshold(int $memberId, int $globalSeen, array $topicReads): string {
        if($memberId>0)return 'GREATEST('.max(0,$globalSeen).',COALESCE(r.post_id,0))';
        $cases=[];
        foreach($topicReads as $topicId=>$postId){
            $topicId=(int)$topicId;$postId=(int)$postId;
            if($topicId>0&&$postId>=0)$cases[]='WHEN '.$topicId.' THEN '.$postId;
        }
        $seen=$cases?'(CASE t.id '.implode(' ',$cases).' ELSE 0 END)':'0';
        return 'GREATEST('.max(0,$globalSeen).','.$seen.')';
    }

    private function positiveIds(array $ids): array {
        return array_values(array_unique(array_filter(array_map('intval',$ids),fn($id)=>$id>0)));
    }
}
