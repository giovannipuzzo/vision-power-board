<?php
declare(strict_types=1);

/** Account data used by authentication and the current session. */
interface AccountRepository {
    public function findForSession(int $memberId): ?array;
    public function findCredentials(string $username): ?array;
    public function findIdentityById(int $memberId): ?array;
    public function findIdentityByUsername(string $username): ?array;
    public function countMembers(): int;
    public function newestMember(): ?array;
    public function directory(int $limit, int $offset): array;
    public function profileSummary(int $memberId): ?array;
    public function countMatching(string $pattern): int;
    public function searchDirectory(string $pattern, int $limit, int $offset): array;
    public function create(string $username, string $passwordHash, int $color): int;
    public function createAdministrator(string $username, string $passwordHash): int;
    public function createExampleMember(string $username, int $color, string $joinedAt): int;
    public function advanceReadMarker(int $memberId, int $postId): void;
    public function findForUpdate(int $memberId): ?array;
    public function updateRole(int $memberId, string $role): void;
    public function usernamesByIds(array $memberIds): array;
    /** The oldest administrator account: id, username, role, all_seen. */
    public function firstAdministrator(): ?array;
}

/** PDO implementation shared by MySQL, MariaDB and PostgreSQL. */
final class PdoAccountRepository implements AccountRepository {
    public function __construct(private PDO $db) {}

    public function findForSession(int $memberId): ?array {
        return one($this->db,
            'SELECT id,username,role,color,all_seen FROM rb_members WHERE id=?',
            [$memberId]
        );
    }

    public function findCredentials(string $username): ?array {
        return one($this->db,
            'SELECT id,passhash FROM rb_members WHERE LOWER(username)=LOWER(?)',
            [$username]
        );
    }

    public function findIdentityById(int $memberId): ?array {
        return one($this->db,
            'SELECT id,username FROM rb_members WHERE id=?',
            [$memberId]
        );
    }

    public function findIdentityByUsername(string $username): ?array {
        return one($this->db,
            'SELECT id,username,role FROM rb_members WHERE LOWER(username)=LOWER(?)',
            [$username]
        );
    }

    public function countMembers(): int {
        return countSql($this->db,'SELECT COUNT(*) FROM rb_members');
    }

    public function newestMember(): ?array {
        return one($this->db,
            'SELECT id,username FROM rb_members ORDER BY joined_at DESC,id DESC LIMIT 1'
        );
    }

    public function directory(int $limit, int $offset): array {
        return sql($this->db,"SELECT m.id,m.username,m.color,m.role,m.joined_at,
            (SELECT COUNT(*) FROM rb_posts WHERE member_id=m.id) member_posts
            FROM rb_members m ORDER BY m.username LIMIT $limit OFFSET $offset")->fetchAll();
    }

    public function profileSummary(int $memberId): ?array {
        return one($this->db,'SELECT id,username,color,role,joined_at,
            (SELECT COUNT(*) FROM rb_posts WHERE member_id=m.id) member_posts
            FROM rb_members m WHERE id=?',[$memberId]);
    }

    public function countMatching(string $pattern): int {
        return countSql($this->db,
            "SELECT COUNT(*) FROM rb_members WHERE LOWER(username) LIKE LOWER(?) ESCAPE '!'",
            [$pattern]
        );
    }

    public function searchDirectory(string $pattern, int $limit, int $offset): array {
        return sql($this->db,"SELECT id,username,role,joined_at FROM rb_members
            WHERE LOWER(username) LIKE LOWER(?) ESCAPE '!' ORDER BY username LIMIT $limit OFFSET $offset",
            [$pattern]
        )->fetchAll();
    }

    public function create(string $username, string $passwordHash, int $color): int {
        return insertId($this->db,
            'INSERT INTO rb_members(username,passhash,color,joined_at) VALUES(?,?,?,CURRENT_TIMESTAMP)',
            [$username,$passwordHash,$color]
        );
    }

    public function createAdministrator(string $username, string $passwordHash): int {
        return insertId($this->db,
            "INSERT INTO rb_members(username,passhash,role,joined_at) VALUES(?,?,'admin',CURRENT_TIMESTAMP)",
            [$username,$passwordHash]
        );
    }

    public function createExampleMember(string $username, int $color, string $joinedAt): int {
        return insertId($this->db,
            'INSERT INTO rb_members(username,color,joined_at) VALUES(?,?,?)',
            [$username,$color,$joinedAt]
        );
    }

    public function advanceReadMarker(int $memberId, int $postId): void {
        sql($this->db,
            'UPDATE rb_members SET all_seen=GREATEST(all_seen,?) WHERE id=?',
            [$postId,$memberId]
        );
    }

    public function findForUpdate(int $memberId): ?array {
        return one($this->db,
            'SELECT username,role FROM rb_members WHERE id=? FOR UPDATE',
            [$memberId]
        );
    }

    public function updateRole(int $memberId, string $role): void {
        sql($this->db,'UPDATE rb_members SET role=? WHERE id=?',[$role,$memberId]);
    }

    public function usernamesByIds(array $memberIds): array {
        $ids=array_values(array_unique(array_filter(array_map('intval',$memberIds),fn($id)=>$id>0)));
        if(!$ids)return [];
        $placeholders=implode(',',array_fill(0,count($ids),'?'));
        return sql($this->db,"SELECT username FROM rb_members WHERE id IN ($placeholders)",$ids)
            ->fetchAll(PDO::FETCH_COLUMN);
    }

    public function firstAdministrator(): ?array {
        return one($this->db,"SELECT id,username,role,all_seen FROM rb_members WHERE role='admin' ORDER BY id LIMIT 1");
    }
}
