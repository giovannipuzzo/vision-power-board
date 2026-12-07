<?php
declare(strict_types=1);

/** Persistence operations for follows, polls, reports and topic moves. */
interface CommunityRepository {
    public function setFollow(int $memberId, int $topicId, bool $follow): void;
    public function lockVoteTopic(int $topicId): ?array;
    public function hasPollOption(int $topicId, int $optionId): bool;
    public function hasVoted(int $topicId, int $memberId): bool;
    public function addVote(int $topicId, int $memberId, int $optionId): void;
    public function addReport(int $postId, int $memberId, string $reason): void;
    public function lockReportTopic(int $reportId): ?array;
    public function resolveReport(int $reportId, int $memberId): bool;
    public function lockTopicForMove(int $topicId): ?array;
    public function addShadow(int $forumId, int $topicId): void;
    public function moveTopic(int $topicId, int $forumId): void;
    /** Members following the topic, except the given one. */
    public function followers(int $topicId, int $exceptMemberId): array;
}

/** PDO implementation shared by MySQL, MariaDB and PostgreSQL. */
final class PdoCommunityRepository implements CommunityRepository {
    public function __construct(private PDO $db) {}

    public function setFollow(int $memberId, int $topicId, bool $follow): void {
        if($follow)sql($this->db,'INSERT INTO rb_follows(member_id,topic_id) VALUES(?,?)'
            .skipDuplicate($this->db,'member_id,topic_id','topic_id'),[$memberId,$topicId]);
        else sql($this->db,'DELETE FROM rb_follows WHERE member_id=? AND topic_id=?',[$memberId,$topicId]);
    }

    public function lockVoteTopic(int $topicId): ?array {
        return one($this->db,'SELECT locked FROM rb_topics WHERE id=? FOR UPDATE',[$topicId]);
    }

    public function hasPollOption(int $topicId, int $optionId): bool {
        return one($this->db,'SELECT id FROM rb_poll_options WHERE id=? AND topic_id=?',[$optionId,$topicId])!==null;
    }

    public function hasVoted(int $topicId, int $memberId): bool {
        return one($this->db,'SELECT option_id FROM rb_votes WHERE topic_id=? AND member_id=?',[$topicId,$memberId])!==null;
    }

    public function addVote(int $topicId, int $memberId, int $optionId): void {
        sql($this->db,'INSERT INTO rb_votes(topic_id,member_id,option_id) VALUES(?,?,?)',[$topicId,$memberId,$optionId]);
    }

    public function addReport(int $postId, int $memberId, string $reason): void {
        sql($this->db,'INSERT INTO rb_reports(post_id,reporter_id,reason,created_at) VALUES(?,?,?,CURRENT_TIMESTAMP)',
            [$postId,$memberId,$reason]
        );
    }

    public function lockReportTopic(int $reportId): ?array {
        return one($this->db,'SELECT p.topic_id FROM rb_reports r JOIN rb_posts p ON p.id=r.post_id WHERE r.id=? FOR UPDATE',[$reportId]);
    }

    public function resolveReport(int $reportId, int $memberId): bool {
        return sql($this->db,'UPDATE rb_reports SET handled_by=?,handled_at=CURRENT_TIMESTAMP WHERE id=? AND handled_at IS NULL',
            [$memberId,$reportId]
        )->rowCount()>0;
    }

    public function lockTopicForMove(int $topicId): ?array {
        return one($this->db,'SELECT title,forum_id FROM rb_topics WHERE id=? FOR UPDATE',[$topicId]);
    }

    public function addShadow(int $forumId, int $topicId): void {
        sql($this->db,'INSERT INTO rb_shadow(forum_id,topic_id) VALUES(?,?)'
            .skipDuplicate($this->db,'forum_id,topic_id','topic_id'),[$forumId,$topicId]);
    }

    public function moveTopic(int $topicId, int $forumId): void {
        sql($this->db,'UPDATE rb_topics SET forum_id=? WHERE id=?',[$forumId,$topicId]);
    }

    public function followers(int $topicId, int $exceptMemberId): array {
        return array_map('intval',sql($this->db,'SELECT member_id FROM rb_follows WHERE topic_id=? AND member_id<>?',[$topicId,$exceptMemberId])->fetchAll(PDO::FETCH_COLUMN));
    }
}
