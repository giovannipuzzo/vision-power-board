<?php
declare(strict_types=1);

/** Structured application metadata keyed by a kind and an owner. */
interface MetadataRepository {
    public function get(string $kind, int $ownerId = 0): array;
    public function save(string $kind, int $ownerId, array $payload): void;
    /** Inserts a new entry; a duplicate (kind, owner) raises the driver’s duplicate-key error. */
    public function insertNew(string $kind, int $ownerId, array $payload): void;
}

/** PDO implementation shared by MySQL, MariaDB and PostgreSQL. */
final class PdoMetadataRepository implements MetadataRepository {
    public function __construct(private PDO $db) {}

    public function get(string $kind, int $ownerId = 0): array {
        $row = one($this->db,
            'SELECT payload FROM rb_v3_meta WHERE kind=? AND owner_id=?',
            [$kind,$ownerId]
        );
        return $row ? json_decode($row['payload'],true,512,JSON_THROW_ON_ERROR) : [];
    }

    public function save(string $kind, int $ownerId, array $payload): void {
        $json = json_encode($payload,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR);
        sql($this->db,
            'INSERT INTO rb_v3_meta(kind,owner_id,payload) VALUES(?,?,?)'
                . onConflict($this->db,'kind,owner_id','payload=?'),
            [$kind,$ownerId,$json,$json]
        );
    }

    public function insertNew(string $kind, int $ownerId, array $payload): void {
        sql($this->db,'INSERT INTO rb_v3_meta(kind,owner_id,payload) VALUES(?,?,?)',[$kind,$ownerId,json_encode($payload)]);
    }
}
