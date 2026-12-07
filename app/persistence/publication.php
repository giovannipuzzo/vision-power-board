<?php
declare(strict_types=1);

/** Writes that create discussion topics, polls and posts. */
interface PublicationRepository {
    public function createTopic(int $forumId, int $memberId, string $title): int;
    public function addPollOption(int $topicId, string $label): void;
    public function lockReplyTopic(int $topicId): ?array;
    public function createPost(int $topicId, int $memberId, string $body): int;
    /** Creates a topic with an explicit date and state, for example content d’exemple or a split. */
    public function importTopic(int $forumId, int $memberId, string $title, bool $pinned, bool $locked, string $createdAt): int;
    public function importPost(int $topicId, int $memberId, string $body, string $createdAt): int;
    public function latestPostId(): int;
}

/** PDO implementation shared by MySQL, MariaDB and PostgreSQL. */
final class PdoPublicationRepository implements PublicationRepository {
    public function __construct(private PDO $db) {}

    public function createTopic(int $forumId, int $memberId, string $title): int {
        return insertId($this->db,'INSERT INTO rb_topics(forum_id,member_id,title,created_at) VALUES(?,?,?,CURRENT_TIMESTAMP)',
            [$forumId,$memberId,$title]
        );
    }

    public function addPollOption(int $topicId, string $label): void {
        sql($this->db,'INSERT INTO rb_poll_options(topic_id,label) VALUES(?,?)',[$topicId,$label]);
    }

    public function lockReplyTopic(int $topicId): ?array {
        return one($this->db,'SELECT locked FROM rb_topics WHERE id=? FOR UPDATE',[$topicId]);
    }

    public function createPost(int $topicId, int $memberId, string $body): int {
        return insertId($this->db,'INSERT INTO rb_posts(topic_id,member_id,body,created_at) VALUES(?,?,?,CURRENT_TIMESTAMP)',
            [$topicId,$memberId,$body]
        );
    }

    public function importTopic(int $forumId, int $memberId, string $title, bool $pinned, bool $locked, string $createdAt): int {
        return insertId($this->db,'INSERT INTO rb_topics(forum_id,member_id,title,pinned,locked,created_at) VALUES(?,?,?,?,?,?)',
            [$forumId,$memberId,$title,(int)$pinned,(int)$locked,$createdAt]
        );
    }

    public function importPost(int $topicId, int $memberId, string $body, string $createdAt): int {
        return insertId($this->db,'INSERT INTO rb_posts(topic_id,member_id,body,created_at) VALUES(?,?,?,?)',
            [$topicId,$memberId,$body,$createdAt]
        );
    }

    public function latestPostId(): int {
        return countSql($this->db,'SELECT COALESCE(MAX(id),0) FROM rb_posts');
    }
}
