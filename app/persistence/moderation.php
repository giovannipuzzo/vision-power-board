<?php
declare(strict_types=1);

/** Topic and post maintenance performed by moderators: flags, splits, deletions and bulk upkeep. */
interface ModerationRepository {
    /** Reads every column of the topic and locks it until the transaction ends. */
    public function lockTopic(int $topicId): ?array;
    public function setTopicFlag(int $topicId, string $field, bool $value): void;
    /** Locks the posts of a topic, oldest first: id, member_id, created_at. */
    public function lockTopicPosts(int $topicId): array;
    public function movePosts(int $fromTopicId, int $toTopicId, array $postIds): void;
    public function countForumTopics(int $forumId): int;
    /** Serialises the changes to forum rules. */
    public function lockForums(): void;
    /** Unpinned topics of the forum whose most recent post is older than the given UTC date. */
    public function staleTopicIds(int $forumId, string $before): array;
    /** Shared locks taken before the rights of a post moderator are checked. */
    public function lockForumShared(int $forumId): void;
    public function lockMemberShared(int $memberId): ?array;
    public function lockPostBody(int $postId, int $topicId): ?array;
    public function updatePostBody(int $postId, string $body): void;
    /** The next post of the topic, or failing that the previous one. */
    public function neighbourPostId(int $topicId, int $postId): ?int;
    /** Deletes the post with its attachments, reactions and reports. */
    public function deletePost(int $postId): void;
    /** Deletes an empty topic with its poll, follows, read markers, notices, traces and flags. */
    public function deleteTopic(int $topicId): void;
}

/** PDO implementation shared by MySQL, MariaDB and PostgreSQL. */
final class PdoModerationRepository implements ModerationRepository {
    public function __construct(private PDO $db) {}

    public function lockTopic(int $topicId): ?array {
        return one($this->db, 'SELECT * FROM rb_topics WHERE id=? FOR UPDATE', [$topicId]);
    }

    public function setTopicFlag(int $topicId, string $field, bool $value): void {
        if (!in_array($field, ['pinned','locked'], true)) throw new InvalidArgumentException('Option de sujet inconnue.');
        sql($this->db, "UPDATE rb_topics SET $field=? WHERE id=?", [(int)$value,$topicId]);
    }

    public function lockTopicPosts(int $topicId): array {
        return sql($this->db, 'SELECT id,member_id,created_at FROM rb_posts WHERE topic_id=? ORDER BY id FOR UPDATE', [$topicId])->fetchAll();
    }

    public function movePosts(int $fromTopicId, int $toTopicId, array $postIds): void {
        sql($this->db, 'UPDATE rb_posts SET topic_id=? WHERE topic_id=? AND id IN ('.idSql($postIds).')', [$toTopicId,$fromTopicId]);
    }

    public function countForumTopics(int $forumId): int {
        return countSql($this->db, 'SELECT COUNT(*) FROM rb_topics WHERE forum_id=?', [$forumId]);
    }

    public function lockForums(): void {
        sql($this->db, 'SELECT id FROM rb_forums ORDER BY id FOR UPDATE')->fetchAll();
    }

    public function staleTopicIds(int $forumId, string $before): array {
        return array_map('intval', sql($this->db, 'SELECT t.id FROM rb_topics t WHERE t.forum_id=? AND t.pinned=0 AND (SELECT MAX(p.created_at) FROM rb_posts p WHERE p.topic_id=t.id)<? ORDER BY t.id FOR UPDATE',
            [$forumId,$before])->fetchAll(PDO::FETCH_COLUMN));
    }

    public function lockForumShared(int $forumId): void {
        one($this->db, 'SELECT id FROM rb_forums WHERE id=?' . $this->sharedLock(), [$forumId]);
    }

    public function lockMemberShared(int $memberId): ?array {
        return one($this->db, 'SELECT id,username,role FROM rb_members WHERE id=?' . $this->sharedLock(), [$memberId]);
    }

    public function lockPostBody(int $postId, int $topicId): ?array {
        return one($this->db, 'SELECT body FROM rb_posts WHERE id=? AND topic_id=? FOR UPDATE', [$postId,$topicId]);
    }

    public function updatePostBody(int $postId, string $body): void {
        sql($this->db, 'UPDATE rb_posts SET body=? WHERE id=?', [$body,$postId]);
    }

    public function neighbourPostId(int $topicId, int $postId): ?int {
        $next = one($this->db, 'SELECT id FROM rb_posts WHERE topic_id=? AND id>? ORDER BY id LIMIT 1', [$topicId,$postId])
            ?? one($this->db, 'SELECT id FROM rb_posts WHERE topic_id=? AND id<? ORDER BY id DESC LIMIT 1', [$topicId,$postId]);
        return $next === null ? null : (int)$next['id'];
    }

    public function deletePost(int $postId): void {
        foreach (['rb_files','rb_star','rb_karma','rb_reports'] as $table) {
            sql($this->db, "DELETE FROM $table WHERE post_id=?", [$postId]);
        }
        sql($this->db, 'DELETE FROM rb_posts WHERE id=?', [$postId]);
    }

    public function deleteTopic(int $topicId): void {
        foreach (['rb_votes','rb_poll_options','rb_follows','rb_reads','rb_notices','rb_shadow'] as $table) {
            sql($this->db, "DELETE FROM $table WHERE topic_id=?", [$topicId]);
        }
        sql($this->db, "DELETE FROM rb_v3_meta WHERE kind='topic' AND owner_id=?", [$topicId]);
        sql($this->db, "UPDATE rb_live_sessions SET page_kind='other',page_id=0 WHERE page_kind='topic' AND page_id=?", [$topicId]);
        sql($this->db, 'DELETE FROM rb_topics WHERE id=?', [$topicId]);
    }

    private function sharedLock(): string {
        return isPostgres($this->db) ? ' FOR SHARE' : ' LOCK IN SHARE MODE';
    }
}
