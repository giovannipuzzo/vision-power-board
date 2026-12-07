<?php
declare(strict_types=1);

/** Shared lookups for forum rules and the topic/post entities they protect. */
interface ForumCatalogRepository {
    public function mapRows(): array;
    public function topic(int $topicId): ?array;
    public function post(int $postId): ?array;
    public function shadows(int $forumId, int $excludedForumId, array $visibleForumIds): array;
}

/** PDO implementation shared by MySQL, MariaDB and PostgreSQL. */
final class PdoForumCatalogRepository implements ForumCatalogRepository {
    public function __construct(private PDO $db) {}

    public function mapRows(): array {
        return sql($this->db,"SELECT f.id,f.title,f.category_id,f.position,m.payload
            FROM rb_forums f LEFT JOIN rb_v3_meta m ON m.kind='forum' AND m.owner_id=f.id
            ORDER BY f.position,f.id")->fetchAll();
    }

    public function topic(int $topicId): ?array {
        return one($this->db,'SELECT * FROM rb_topics WHERE id=?',[$topicId]);
    }

    public function post(int $postId): ?array {
        return one($this->db,'SELECT * FROM rb_posts WHERE id=?',[$postId]);
    }

    public function shadows(int $forumId, int $excludedForumId, array $visibleForumIds): array {
        $visibleForumIds=$this->positiveIds($visibleForumIds);
        if(!$visibleForumIds)return [];
        $marks=implode(',',array_fill(0,count($visibleForumIds),'?'));
        return sql($this->db,"SELECT t.id,t.title FROM rb_shadow s JOIN rb_topics t ON t.id=s.topic_id
            WHERE s.forum_id=? AND t.forum_id<>? AND t.forum_id IN ($marks)",
            [$forumId,$excludedForumId,...$visibleForumIds]
        )->fetchAll();
    }

    private function positiveIds(array $ids): array {
        return array_values(array_unique(array_filter(array_map('intval',$ids),fn($id)=>$id>0)));
    }
}
