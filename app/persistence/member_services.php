<?php
declare(strict_types=1);

/** Persistence operations for private messages, notifications and member services. */
interface MemberServicesRepository {
    public function unreadPrivateMessageCount(int $memberId): int;
    public function visibleUnreadNoticeCount(int $memberId, array $forumIds): int;
    public function calendarEvents(string $from, string $to): array;
    public function conversationPeers(int $memberId): array;
    public function conversationCount(int $memberId, int $peerId): int;
    public function conversation(int $memberId, int $peerId, int $limit, int $offset): array;
    public function markConversationRead(int $memberId, int $peerId, array $messageIds): void;
    public function notices(int $memberId, array $forumIds): array;
    public function bookmarks(int $memberId, array $forumIds): array;
    public function markNoticesRead(int $memberId): void;
    public function sendPrivateMessage(int $senderId, int $recipientId, string $body): void;
    public function setPostReaction(int $memberId, int $postId, string $reaction, bool $enabled): void;
    public function addCalendarEvent(int $memberId, string $date, string $title, string $details): void;
    public function privateMessages(int $memberId): iterable;
    public function addNotice(int $memberId, string $label, ?int $topicId): void;
}

/** PDO implementation shared by MySQL, MariaDB and PostgreSQL. */
final class PdoMemberServicesRepository implements MemberServicesRepository {
    public function __construct(private PDO $db) {}

    public function unreadPrivateMessageCount(int $memberId): int {
        return countSql($this->db,'SELECT COUNT(*) FROM rb_pm WHERE recipient=? AND seen=0',[$memberId]);
    }

    public function visibleUnreadNoticeCount(int $memberId, array $forumIds): int {
        $forumIds=$this->positiveIds($forumIds);
        $marks=$forumIds?implode(',',array_fill(0,count($forumIds),'?')):'0';
        return countSql($this->db,"SELECT COUNT(*) FROM rb_notices n LEFT JOIN rb_topics t ON t.id=n.topic_id
            WHERE n.member_id=? AND n.seen=0 AND (n.topic_id IS NULL OR t.forum_id IN ($marks))",
            [$memberId,...$forumIds]
        );
    }

    public function calendarEvents(string $from, string $to): array {
        return sql($this->db,'SELECT e.*,m.username FROM rb_events3 e JOIN rb_members m ON m.id=e.member_id
            WHERE e.event_date>=? AND e.event_date<? ORDER BY e.event_date,e.id',[$from,$to])->fetchAll();
    }

    public function conversationPeers(int $memberId): array {
        return sql($this->db,'SELECT m.id,m.username,MAX(p.id) last_id,
            SUM(CASE WHEN p.recipient=? AND p.seen=0 THEN 1 ELSE 0 END) unread
            FROM rb_pm p JOIN rb_members m ON m.id=CASE WHEN p.sender=? THEN p.recipient ELSE p.sender END
            WHERE p.sender=? OR p.recipient=? GROUP BY m.id,m.username ORDER BY last_id DESC',
            [$memberId,$memberId,$memberId,$memberId]
        )->fetchAll();
    }

    public function conversationCount(int $memberId, int $peerId): int {
        return countSql($this->db,'SELECT COUNT(*) FROM rb_pm WHERE (sender=? AND recipient=?) OR (sender=? AND recipient=?)',
            [$memberId,$peerId,$peerId,$memberId]
        );
    }

    public function conversation(int $memberId, int $peerId, int $limit, int $offset): array {
        return sql($this->db,"SELECT * FROM rb_pm WHERE (sender=? AND recipient=?) OR (sender=? AND recipient=?)
            ORDER BY id DESC LIMIT $limit OFFSET $offset",[$memberId,$peerId,$peerId,$memberId])->fetchAll();
    }

    public function markConversationRead(int $memberId, int $peerId, array $messageIds): void {
        $messageIds=$this->positiveIds($messageIds);
        if(!$messageIds)return;
        $marks=implode(',',array_fill(0,count($messageIds),'?'));
        sql($this->db,"UPDATE rb_pm SET seen=1 WHERE recipient=? AND sender=? AND id IN ($marks)",
            [$memberId,$peerId,...$messageIds]
        );
    }

    public function notices(int $memberId, array $forumIds): array {
        $forumIds=$this->positiveIds($forumIds);
        $marks=$forumIds?implode(',',array_fill(0,count($forumIds),'?')):'0';
        return sql($this->db,"SELECT n.*,a.id sender_id,a.username sender_name FROM rb_notices n
            LEFT JOIN rb_topics t ON t.id=n.topic_id
            LEFT JOIN rb_members a ON n.topic_id IS NULL AND n.label LIKE 'Message privé de %'
                AND a.username=SUBSTRING(n.label,CHAR_LENGTH('Message privé de ')+1)
            WHERE n.member_id=? AND (n.topic_id IS NULL OR t.forum_id IN ($marks))
            ORDER BY n.id DESC LIMIT 100",[$memberId,...$forumIds])->fetchAll();
    }

    public function bookmarks(int $memberId, array $forumIds): array {
        $forumIds=$this->positiveIds($forumIds);
        if(!$forumIds)return [];
        $marks=implode(',',array_fill(0,count($forumIds),'?'));
        return sql($this->db,"SELECT p.id post_id,t.id topic_id,t.title,m.username,p.created_at
            FROM rb_star s JOIN rb_posts p ON p.id=s.post_id JOIN rb_topics t ON t.id=p.topic_id
            JOIN rb_members m ON m.id=p.member_id WHERE s.member_id=? AND t.forum_id IN ($marks) ORDER BY p.id DESC",
            [$memberId,...$forumIds]
        )->fetchAll();
    }

    public function markNoticesRead(int $memberId): void {
        sql($this->db,'UPDATE rb_notices SET seen=1 WHERE member_id=?',[$memberId]);
    }

    public function sendPrivateMessage(int $senderId, int $recipientId, string $body): void {
        sql($this->db,'INSERT INTO rb_pm(sender,recipient,body,created_at) VALUES(?,?,?,CURRENT_TIMESTAMP)',
            [$senderId,$recipientId,$body]
        );
    }

    public function setPostReaction(int $memberId, int $postId, string $reaction, bool $enabled): void {
        $table=match($reaction){'karma'=>'rb_karma','bookmark'=>'rb_star',default=>throw new InvalidArgumentException('Réaction inconnue.')};
        if($enabled)sql($this->db,"INSERT INTO $table(member_id,post_id) VALUES(?,?)"
            .skipDuplicate($this->db,'member_id,post_id','post_id'),[$memberId,$postId]);
        else sql($this->db,"DELETE FROM $table WHERE member_id=? AND post_id=?",[$memberId,$postId]);
    }

    public function addCalendarEvent(int $memberId, string $date, string $title, string $details): void {
        sql($this->db,'INSERT INTO rb_events3(member_id,event_date,title,details) VALUES(?,?,?,?)',
            [$memberId,$date,$title,$details]
        );
    }

    public function privateMessages(int $memberId): iterable {
        $rows=sql($this->db,'SELECT p.id,a.username sender,b.username recipient,p.body,p.created_at
            FROM rb_pm p JOIN rb_members a ON a.id=p.sender JOIN rb_members b ON b.id=p.recipient
            WHERE p.sender=? OR p.recipient=? ORDER BY p.id',[$memberId,$memberId]);
        while($row=$rows->fetch())yield $row;
    }

    public function addNotice(int $memberId, string $label, ?int $topicId): void {
        sql($this->db,'INSERT INTO rb_notices(member_id,label,topic_id,created_at) VALUES(?,?,?,CURRENT_TIMESTAMP)',[$memberId,$label,$topicId]);
    }

    private function positiveIds(array $ids): array {
        return array_values(array_unique(array_filter(array_map('intval',$ids),fn($id)=>$id>0)));
    }
}
