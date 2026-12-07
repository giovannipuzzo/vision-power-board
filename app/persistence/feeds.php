<?php
declare(strict_types=1);

/** Read models of the RSS and Atom feeds and of the Lo-Fi pages. */
interface FeedRepository {
    /** Topics of the given forums, most recently active first: id, title, created_at, body and username of the last post. */
    public function recentTopics(array $forumIds, int $limit): array;
    /** A page of posts for the Lo-Fi view: body, member_id, username, created_at. */
    public function topicPosts(int $topicId, int $limit, int $offset): array;
}

/** PDO implementation shared by MySQL, MariaDB and PostgreSQL. */
final class PdoFeedRepository implements FeedRepository {
    public function __construct(private PDO $db) {}

    public function recentTopics(array $forumIds, int $limit): array {
        $ids = idSql($forumIds);
        return sql($this->db, "SELECT t.id,t.title,p.created_at,p.body,m.username FROM rb_topics t JOIN rb_posts p ON p.id=(SELECT MAX(id) FROM rb_posts WHERE topic_id=t.id) JOIN rb_members m ON m.id=p.member_id WHERE t.forum_id IN ($ids) ORDER BY p.id DESC LIMIT $limit")->fetchAll();
    }

    public function topicPosts(int $topicId, int $limit, int $offset): array {
        return sql($this->db, "SELECT p.body,p.member_id,m.username,p.created_at FROM rb_posts p JOIN rb_members m ON m.id=p.member_id WHERE topic_id=? ORDER BY p.id LIMIT $limit OFFSET $offset", [$topicId])->fetchAll();
    }
}
