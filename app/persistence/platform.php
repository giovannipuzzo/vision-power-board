<?php
declare(strict_types=1);

/** Installation and migration markers stored in rb_settings. */
interface SettingsRepository {
    public function has(string $name): bool;
    public function add(string $name, string $value = '1'): void;
}

/** Fixed-window counters used by throttle(). */
interface RateLimitRepository {
    /** Records one hit in the bucket and returns the hits counted in the current window. */
    public function hit(string $bucket, int $now, int $windowStart): int;
    public function prune(int $before): void;
}

/** Outgoing e-mail queue processed by bin/mail.php. */
interface MailQueueRepository {
    public function queue(int $memberId, string $address, string $message): void;
    public function pendingCount(): int;
    public function due(int $limit): array;
    public function markAttempt(int $id): void;
    public function markSent(int $id): void;
}

/** PDO implementation shared by MySQL, MariaDB and PostgreSQL. */
final class PdoSettingsRepository implements SettingsRepository {
    public function __construct(private PDO $db) {}

    public function has(string $name): bool {
        try {
            return one($this->db, 'SELECT value FROM rb_settings WHERE name=?', [$name]) !== null;
        } catch (PDOException $e) {
            // Table absente : le forum n’est pas encore installé.
            if (in_array($e->getCode(), ['42S02','42P01'], true)) return false;
            throw $e;
        }
    }

    public function add(string $name, string $value = '1'): void {
        sql($this->db, 'INSERT INTO rb_settings(name,value) VALUES(?,?)', [$name,$value]);
    }
}

final class PdoRateLimitRepository implements RateLimitRepository {
    public function __construct(private PDO $db) {}

    public function hit(string $bucket, int $now, int $windowStart): int {
        $update = 'hits=CASE WHEN rb_limits.started<=? THEN 1 ELSE rb_limits.hits+1 END, '
            . 'started=CASE WHEN rb_limits.started<=? THEN ? ELSE rb_limits.started END';
        sql($this->db, 'INSERT INTO rb_limits (bucket,started,hits) VALUES (?,?,1)' . onConflict($this->db, 'bucket', $update),
            [$bucket,$now,$windowStart,$windowStart,$now]);
        return countSql($this->db, 'SELECT hits FROM rb_limits WHERE bucket=?', [$bucket]);
    }

    public function prune(int $before): void {
        sql($this->db, 'DELETE FROM rb_limits WHERE started<?', [$before]);
    }
}

final class PdoMailQueueRepository implements MailQueueRepository {
    public function __construct(private PDO $db) {}

    public function queue(int $memberId, string $address, string $message): void {
        sql($this->db, 'INSERT INTO rb_outbox(member_id,address,message,queued_at) VALUES(?,?,?,CURRENT_TIMESTAMP)', [$memberId,$address,$message]);
    }

    public function pendingCount(): int {
        return countSql($this->db, 'SELECT COUNT(*) FROM rb_outbox WHERE sent_at IS NULL');
    }

    public function due(int $limit): array {
        return sql($this->db, "SELECT * FROM rb_outbox WHERE sent_at IS NULL AND attempts<5 ORDER BY id LIMIT $limit")->fetchAll();
    }

    public function markAttempt(int $id): void {
        sql($this->db, 'UPDATE rb_outbox SET attempts=attempts+1 WHERE id=?', [$id]);
    }

    public function markSent(int $id): void {
        sql($this->db, 'UPDATE rb_outbox SET sent_at=CURRENT_TIMESTAMP WHERE id=?', [$id]);
    }
}
