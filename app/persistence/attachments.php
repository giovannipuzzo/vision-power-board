<?php
declare(strict_types=1);

/** Persistence operations for binary attachments. */
interface AttachmentRepository {
    public function store(int $postId, string $filename, string $bytes): void;
    public function find(int $fileId): ?array;
    public function bytes(int $fileId): mixed;
    public function forPosts(array $postIds): array;
}

/** PDO implementation handles the binary-value syntax used by each SQL driver. */
final class PdoAttachmentRepository implements AttachmentRepository {
    public function __construct(private PDO $db) {}

    public function store(int $postId, string $filename, string $bytes): void {
        $hex=bin2hex($bytes);
        $payload=isPostgres($this->db)?"decode(?, 'hex')":'UNHEX(?)';
        sql($this->db,"INSERT INTO rb_files(post_id,filename,bytes) VALUES(?,?,$payload)",[$postId,$filename,$hex]);
    }

    public function find(int $fileId): ?array {
        return one($this->db,'SELECT id,post_id,filename FROM rb_files WHERE id=?',[$fileId]);
    }

    public function bytes(int $fileId): mixed {
        return sql($this->db,'SELECT bytes FROM rb_files WHERE id=?',[$fileId])->fetchColumn();
    }

    public function forPosts(array $postIds): array {
        $postIds=$this->positiveIds($postIds);
        if(!$postIds)return [];
        $marks=implode(',',array_fill(0,count($postIds),'?'));
        return sql($this->db,"SELECT id,post_id,filename,OCTET_LENGTH(bytes) size FROM rb_files
            WHERE post_id IN ($marks) ORDER BY id",$postIds)->fetchAll();
    }

    private function positiveIds(array $ids): array {
        return array_values(array_unique(array_filter(array_map('intval',$ids),fn($id)=>$id>0)));
    }
}
