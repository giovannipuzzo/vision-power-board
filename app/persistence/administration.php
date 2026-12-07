<?php
declare(strict_types=1);

/** Persistence operations for the administration dashboard, reports and action log. */
interface AdministrationRepository {
    public function recordAction(int $actorId, string $detail): void;
    public function reportCount(?array $forumIds, ?bool $handled): int;
    public function reports(?array $forumIds, bool $handled, int $limit, int $offset): array;
    public function topicAndPostCounts(): array;
    public function categories(): array;
    public function forums(): array;
    public function actionLogCount(): int;
    public function actionLog(int $limit, int $offset): array;
    public function createCategory(string $title, int $position): int;
    public function categoryExists(int $categoryId, bool $lock = false): bool;
    public function updateCategory(int $categoryId, string $title, int $position): void;
    public function createForum(int $categoryId, string $title, string $description, int $position): int;
    public function updateForum(int $forumId, int $categoryId, string $title, string $description, int $position): void;
    public function recordSpamEvent(string $username, string $reason): void;
    /** Most recent antispam refusals with the matching member id, when the account exists. */
    public function spamEvents(int $limit): array;
}

/** PDO implementation shared by MySQL, MariaDB and PostgreSQL. */
final class PdoAdministrationRepository implements AdministrationRepository {
    public function __construct(private PDO $db) {}

    public function recordAction(int $actorId, string $detail): void {
        sql($this->db,'INSERT INTO rb_admin_log(actor_id,detail,created_at) VALUES(?,?,CURRENT_TIMESTAMP)',[$actorId,$detail]);
    }

    public function reportCount(?array $forumIds, ?bool $handled): int {
        [$where,$params]=$this->reportWhere($forumIds,$handled);
        return countSql($this->db,"SELECT COUNT(*) FROM rb_reports r WHERE $where",$params);
    }

    public function reports(?array $forumIds, bool $handled, int $limit, int $offset): array {
        [$where,$params]=$this->reportWhere($forumIds,$handled);
        return sql($this->db,"SELECT r.id,r.post_id,r.reporter_id,r.handled_by,r.reason,r.created_at,r.handled_at,
            p.topic_id,t.title,m.username reporter,h.username handler
            FROM rb_reports r JOIN rb_posts p ON p.id=r.post_id JOIN rb_topics t ON t.id=p.topic_id
            JOIN rb_members m ON m.id=r.reporter_id LEFT JOIN rb_members h ON h.id=r.handled_by
            WHERE $where ORDER BY r.id DESC LIMIT $limit OFFSET $offset",$params)->fetchAll();
    }

    public function topicAndPostCounts(): array {
        return one($this->db,'SELECT (SELECT COUNT(*) FROM rb_topics) topics,(SELECT COUNT(*) FROM rb_posts) posts')??['topics'=>0,'posts'=>0];
    }

    public function categories(): array {
        return sql($this->db,'SELECT id,title,position FROM rb_categories ORDER BY position,id')->fetchAll();
    }

    public function forums(): array {
        return sql($this->db,'SELECT id,category_id,title,description,position FROM rb_forums ORDER BY position,id')->fetchAll();
    }

    public function actionLogCount(): int {
        return countSql($this->db,'SELECT COUNT(*) FROM rb_admin_log');
    }

    public function actionLog(int $limit, int $offset): array {
        return sql($this->db,"SELECT l.detail,l.created_at,l.actor_id,m.username FROM rb_admin_log l
            JOIN rb_members m ON m.id=l.actor_id ORDER BY l.id DESC LIMIT $limit OFFSET $offset")->fetchAll();
    }

    public function createCategory(string $title, int $position): int {
        return insertId($this->db,'INSERT INTO rb_categories(title,position) VALUES(?,?)',[$title,$position]);
    }

    public function categoryExists(int $categoryId, bool $lock = false): bool {
        return one($this->db,'SELECT id FROM rb_categories WHERE id=?'.($lock?' FOR UPDATE':''),[$categoryId])!==null;
    }

    public function updateCategory(int $categoryId, string $title, int $position): void {
        sql($this->db,'UPDATE rb_categories SET title=?,position=? WHERE id=?',[$title,$position,$categoryId]);
    }

    public function createForum(int $categoryId, string $title, string $description, int $position): int {
        return insertId($this->db,'INSERT INTO rb_forums(category_id,title,description,position) VALUES(?,?,?,?)',[$categoryId,$title,$description,$position]);
    }

    public function updateForum(int $forumId, int $categoryId, string $title, string $description, int $position): void {
        sql($this->db,'UPDATE rb_forums SET category_id=?,title=?,description=?,position=? WHERE id=?',[$categoryId,$title,$description,$position,$forumId]);
    }

    public function recordSpamEvent(string $username, string $reason): void {
        sql($this->db,'INSERT INTO rb_spam_events(username,reason,created_at) VALUES(?,?,CURRENT_TIMESTAMP)',[$username,$reason]);
    }

    public function spamEvents(int $limit): array {
        return sql($this->db,"SELECT s.username,s.reason,s.created_at,m.id member_id FROM rb_spam_events s LEFT JOIN rb_members m ON m.username=s.username ORDER BY s.id DESC LIMIT $limit")->fetchAll();
    }

    private function reportWhere(?array $forumIds, ?bool $handled): array {
        $conditions=[];$params=[];
        if($handled!==null)$conditions[]=$handled?'r.handled_at IS NOT NULL':'r.handled_at IS NULL';
        if($forumIds!==null){
            $forumIds=$this->positiveIds($forumIds);
            if(!$forumIds)return ['0=1',[]];
            $marks=implode(',',array_fill(0,count($forumIds),'?'));
            $conditions[]="r.post_id IN (SELECT p.id FROM rb_posts p JOIN rb_topics t ON t.id=p.topic_id WHERE t.forum_id IN ($marks))";
            array_push($params,...$forumIds);
        }
        return [$conditions?implode(' AND ',$conditions):'1=1',$params];
    }

    private function positiveIds(array $ids): array {
        return array_values(array_unique(array_filter(array_map('intval',$ids),fn($id)=>$id>0)));
    }
}
