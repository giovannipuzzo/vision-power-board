<?php
declare(strict_types=1);

/** Persistence operations for online activity. */
interface PresenceRepository {
    public function topicForumId(int $topicId): ?int;
    public function publish(int $memberId, string $sessionKey, string $pageKind, int $pageId): void;
    public function removeExpired(): void;
    public function activeMembers(): array;
    public function removeSession(int $memberId, string $sessionKey): void;
}

/** PDO implementation shared by MySQL, MariaDB and PostgreSQL. */
final class PdoPresenceRepository implements PresenceRepository {
    public function __construct(private PDO $db) {}

    public function topicForumId(int $topicId): ?int {
        $row=one($this->db,'SELECT forum_id FROM rb_topics WHERE id=?',[$topicId]);
        return $row===null?null:(int)$row['forum_id'];
    }

    public function publish(int $memberId, string $sessionKey, string $pageKind, int $pageId): void {
        sql($this->db,
            'INSERT INTO rb_live_sessions(member_id,session_key,last_seen,page_kind,page_id) VALUES(?,?,CURRENT_TIMESTAMP(6),?,?)'
                . onConflict($this->db,'member_id,session_key','last_seen=CURRENT_TIMESTAMP(6),page_kind=?,page_id=?'),
            [$memberId,$sessionKey,$pageKind,$pageId,$pageKind,$pageId]
        );
    }

    public function removeExpired(): void {
        $cutoff=isPostgres($this->db)
            ? "CURRENT_TIMESTAMP - INTERVAL '15 minutes'"
            : 'CURRENT_TIMESTAMP - INTERVAL 15 MINUTE';
        $this->db->exec("DELETE FROM rb_live_sessions WHERE last_seen < $cutoff");
    }

    public function activeMembers(): array {
        $cutoff=isPostgres($this->db)
            ? "CURRENT_TIMESTAMP - INTERVAL '15 minutes'"
            : 'CURRENT_TIMESTAMP - INTERVAL 15 MINUTE';
        return $this->db->query("SELECT m.id,m.username,p.last_seen,p.page_kind,p.page_id,
                t.id topic_id,t.title topic_title,t.forum_id,c.title category_title
            FROM rb_live_sessions p JOIN rb_members m ON m.id=p.member_id
            LEFT JOIN rb_topics t ON p.page_kind='topic' AND t.id=p.page_id
            LEFT JOIN rb_categories c ON p.page_kind='category' AND c.id=p.page_id
            WHERE p.last_seen >= $cutoff
            ORDER BY p.last_seen DESC,m.id,p.session_key")->fetchAll();
    }

    public function removeSession(int $memberId, string $sessionKey): void {
        sql($this->db,'DELETE FROM rb_live_sessions WHERE member_id=? AND session_key=?',[$memberId,$sessionKey]);
    }
}
