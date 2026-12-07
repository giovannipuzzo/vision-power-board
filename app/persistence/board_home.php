<?php
declare(strict_types=1);

/** Read models assembled for the forum home page. */
interface BoardHomeRepository {
    public function latestPosts(array $postIds, array $forumIds): array;
    public function unreadForumIds(array $forumIds, int $memberId, int $globalSeen, array $topicReads = []): array;
}

/** PDO implementation shared by MySQL, MariaDB and PostgreSQL. */
final class PdoBoardHomeRepository implements BoardHomeRepository {
    public function __construct(private PDO $db) {}

    public function latestPosts(array $postIds, array $forumIds): array {
        $postIds=$this->positiveIds($postIds);
        $forumIds=$this->positiveIds($forumIds);
        if(!$postIds||!$forumIds)return [];
        $postMarks=implode(',',array_fill(0,count($postIds),'?'));
        $forumMarks=implode(',',array_fill(0,count($forumIds),'?'));
        return sql($this->db,"SELECT p.id,t.forum_id,p.created_at last_at,t.id last_topic_id,t.title last_title,m.username last_name,m.id last_member_id
            FROM rb_posts p JOIN rb_topics t ON t.id=p.topic_id JOIN rb_members m ON m.id=p.member_id
            WHERE p.id IN ($postMarks) AND t.forum_id IN ($forumMarks)",
            array_merge($postIds,$forumIds)
        )->fetchAll();
    }

    public function unreadForumIds(array $forumIds, int $memberId, int $globalSeen, array $topicReads = []): array {
        $forumIds=$this->positiveIds($forumIds);
        if(!$forumIds)return [];
        $forumMarks=implode(',',array_fill(0,count($forumIds),'?'));
        $params=$forumIds;
        if($memberId>0){
            $seen='GREATEST(?,COALESCE(r.post_id,0))';
            $params=[$memberId,...$forumIds,$globalSeen];
            $join=' LEFT JOIN rb_reads r ON r.topic_id=t.id AND r.member_id=?';
        }else{
            $cases=[];$readParams=[];
            foreach($topicReads as $topicId=>$postId){
                $topicId=(int)$topicId;$postId=(int)$postId;
                if($topicId<1||$postId<0)continue;
                $cases[]='WHEN ? THEN ?';
                $readParams[]=$topicId;$readParams[]=$postId;
            }
            $seen=$cases?'CASE t.id '.implode(' ',$cases).' ELSE 0 END':'0';
            $seen='GREATEST(?,'.$seen.')';
            $params=[...$forumIds,$globalSeen,...$readParams];
            $join='';
        }
        $rows=sql($this->db,"SELECT DISTINCT t.forum_id FROM rb_topics t JOIN rb_posts p ON p.topic_id=t.id$join
            WHERE t.forum_id IN ($forumMarks) AND p.id > $seen",$params)->fetchAll(PDO::FETCH_COLUMN);
        return array_map('intval',$rows);
    }

    private function positiveIds(array $ids): array {
        return array_values(array_unique(array_filter(array_map('intval',$ids),fn($id)=>$id>0)));
    }
}
