<?php
declare(strict_types=1);

/** Queries needed to render one topic and a page of its posts. */
interface TopicPageRepository {
    public function hasPost(int $topicId, int $postId): bool;
    public function countPostsBefore(int $topicId, int $postId): int;
    public function countPosts(int $topicId): int;
    public function posts(int $topicId, int $limit, int $offset): array;
    public function isFollowed(int $topicId, int $memberId): bool;
    public function pollOptions(int $topicId): array;
    public function votedOption(int $topicId, int $memberId): int;
    public function karmaByMembers(array $memberIds): array;
    public function bookmarkedPostIds(int $memberId, array $postIds): array;
    public function likedPostIds(int $memberId, array $postIds): array;
    /** Moves the member’s read marker of the topic forward, never backward. */
    public function recordRead(int $memberId, int $topicId, int $postId): void;
}

/** PDO implementation shared by MySQL, MariaDB and PostgreSQL. */
final class PdoTopicPageRepository implements TopicPageRepository {
    public function __construct(private PDO $db) {}

    public function hasPost(int $topicId, int $postId): bool {
        return one($this->db,'SELECT id FROM rb_posts WHERE id=? AND topic_id=?',[$postId,$topicId])!==null;
    }

    public function countPostsBefore(int $topicId, int $postId): int {
        return countSql($this->db,'SELECT COUNT(*) FROM rb_posts WHERE topic_id=? AND id<?',[$topicId,$postId]);
    }

    public function countPosts(int $topicId): int {
        return countSql($this->db,'SELECT COUNT(*) FROM rb_posts WHERE topic_id=?',[$topicId]);
    }

    public function posts(int $topicId, int $limit, int $offset): array {
        return sql($this->db,"SELECT p.id,p.body,p.created_at,m.id member_id,m.username,m.color,m.role,m.joined_at,
            (SELECT COUNT(*) FROM rb_posts WHERE member_id=m.id) member_posts
            FROM rb_posts p JOIN rb_members m ON m.id=p.member_id WHERE p.topic_id=? ORDER BY p.id LIMIT $limit OFFSET $offset",
            [$topicId]
        )->fetchAll();
    }

    public function isFollowed(int $topicId, int $memberId): bool {
        return one($this->db,'SELECT topic_id FROM rb_follows WHERE topic_id=? AND member_id=?',[$topicId,$memberId])!==null;
    }

    public function pollOptions(int $topicId): array {
        return sql($this->db,'SELECT o.id,o.label,COUNT(v.member_id) votes FROM rb_poll_options o LEFT JOIN rb_votes v ON v.topic_id=o.topic_id AND v.option_id=o.id WHERE o.topic_id=? GROUP BY o.id,o.label ORDER BY o.id',[$topicId])->fetchAll();
    }

    public function votedOption(int $topicId, int $memberId): int {
        return countSql($this->db,'SELECT COALESCE(MAX(option_id),0) FROM rb_votes WHERE topic_id=? AND member_id=?',[$topicId,$memberId]);
    }

    public function karmaByMembers(array $memberIds): array {
        $memberIds=$this->positiveIds($memberIds);
        if(!$memberIds)return [];
        $marks=implode(',',array_fill(0,count($memberIds),'?'));
        return sql($this->db,"SELECT p.member_id,COUNT(*) n FROM rb_karma k JOIN rb_posts p ON p.id=k.post_id
            WHERE p.member_id IN ($marks) GROUP BY p.member_id",$memberIds)->fetchAll(PDO::FETCH_KEY_PAIR);
    }

    public function bookmarkedPostIds(int $memberId, array $postIds): array {
        return $this->memberPostIds('rb_star',$memberId,$postIds);
    }

    public function likedPostIds(int $memberId, array $postIds): array {
        return $this->memberPostIds('rb_karma',$memberId,$postIds);
    }

    public function recordRead(int $memberId, int $topicId, int $postId): void {
        sql($this->db,'INSERT INTO rb_reads(member_id,topic_id,post_id) VALUES(?,?,?)'
            . onConflict($this->db,'member_id,topic_id','post_id=GREATEST(rb_reads.post_id,?)'),[$memberId,$topicId,$postId,$postId]);
    }

    private function memberPostIds(string $table, int $memberId, array $postIds): array {
        $postIds=$this->positiveIds($postIds);
        if(!$postIds)return [];
        $marks=implode(',',array_fill(0,count($postIds),'?'));
        return sql($this->db,"SELECT post_id FROM $table WHERE member_id=? AND post_id IN ($marks)",
            [$memberId,...$postIds]
        )->fetchAll(PDO::FETCH_COLUMN);
    }

    private function positiveIds(array $ids): array {
        return array_values(array_unique(array_filter(array_map('intval',$ids),fn($id)=>$id>0)));
    }
}
