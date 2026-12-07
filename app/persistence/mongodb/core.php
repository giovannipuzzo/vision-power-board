<?php
declare(strict_types=1);

// Comptes, métadonnées, présence, réglages, limites de débit et file des courriels sous MongoDB.

final class MongoAccountRepository implements AccountRepository {
    public function __construct(private MongoAdapter $db) {}

    private function member(array $filter, array $fields): ?array {
        return $this->db->findOne('rb_members', $filter, ['projection'=>array_fill_keys($fields, 1)]);
    }

    public function findForSession(int $memberId): ?array {
        return $this->member(['id'=>$memberId], ['id','username','role','color','all_seen']);
    }

    public function findCredentials(string $username): ?array {
        return $this->db->findOne('rb_members', ['username'=>$username], ['projection'=>['id'=>1,'passhash'=>1], 'collation'=>MongoAdapter::CI]);
    }

    public function findIdentityById(int $memberId): ?array {
        return $this->member(['id'=>$memberId], ['id','username']);
    }

    public function findIdentityByUsername(string $username): ?array {
        return $this->db->findOne('rb_members', ['username'=>$username], ['projection'=>['id'=>1,'username'=>1,'role'=>1], 'collation'=>MongoAdapter::CI]);
    }

    public function countMembers(): int {
        return $this->db->count('rb_members');
    }

    public function newestMember(): ?array {
        return $this->db->findOne('rb_members', [], ['projection'=>['id'=>1,'username'=>1], 'sort'=>['joined_at'=>-1,'id'=>-1]]);
    }

    public function directory(int $limit, int $offset): array {
        $members = $this->db->find('rb_members', [], [
            'projection'=>['id'=>1,'username'=>1,'color'=>1,'role'=>1,'joined_at'=>1],
            'sort'=>['username'=>1], 'collation'=>MongoAdapter::CI, 'skip'=>$offset, 'limit'=>$limit,
        ]);
        return $this->withPostCounts($members);
    }

    public function profileSummary(int $memberId): ?array {
        $member = $this->member(['id'=>$memberId], ['id','username','color','role','joined_at']);
        return $member ? $this->withPostCounts([$member])[0] : null;
    }

    public function countMatching(string $pattern): int {
        return $this->db->count('rb_members', ['username'=>MongoAdapter::likeRegex($pattern)]);
    }

    public function searchDirectory(string $pattern, int $limit, int $offset): array {
        return $this->db->find('rb_members', ['username'=>MongoAdapter::likeRegex($pattern)], [
            'projection'=>['id'=>1,'username'=>1,'role'=>1,'joined_at'=>1],
            'sort'=>['username'=>1], 'collation'=>MongoAdapter::CI, 'skip'=>$offset, 'limit'=>$limit,
        ]);
    }

    public function create(string $username, string $passwordHash, int $color): int {
        return $this->insert($username, $passwordHash, 'member', $color, MongoAdapter::now());
    }

    public function createAdministrator(string $username, string $passwordHash): int {
        return $this->insert($username, $passwordHash, 'admin', 0, MongoAdapter::now());
    }

    public function createExampleMember(string $username, int $color, string $joinedAt): int {
        return $this->insert($username, null, 'member', $color, $joinedAt);
    }

    private function insert(string $username, ?string $hash, string $role, int $color, string $joinedAt): int {
        return $this->db->insert('rb_members', [
            'username'=>$username, 'passhash'=>$hash, 'role'=>$role, 'color'=>$color, 'all_seen'=>0, 'joined_at'=>$joinedAt,
        ]);
    }

    public function advanceReadMarker(int $memberId, int $postId): void {
        $this->db->update('rb_members', ['id'=>$memberId], ['$max'=>['all_seen'=>$postId]]);
    }

    public function findForUpdate(int $memberId): ?array {
        $this->db->lock('rb_members', ['id'=>$memberId]);
        return $this->member(['id'=>$memberId], ['username','role']);
    }

    public function updateRole(int $memberId, string $role): void {
        $this->db->update('rb_members', ['id'=>$memberId], ['$set'=>['role'=>$role]]);
    }

    public function usernamesByIds(array $memberIds): array {
        $ids = MongoAdapter::ids($memberIds);
        if (!$ids) return [];
        return array_column($this->db->find('rb_members', ['id'=>['$in'=>$ids]], ['projection'=>['username'=>1], 'sort'=>['id'=>1]]), 'username');
    }

    public function firstAdministrator(): ?array {
        return $this->db->findOne('rb_members', ['role'=>'admin'], ['projection'=>['id'=>1,'username'=>1,'role'=>1,'all_seen'=>1], 'sort'=>['id'=>1]]);
    }

    /** Ajoute member_posts à chaque membre, en une seule agrégation. */
    private function withPostCounts(array $members): array {
        $ids = array_map(static fn($m) => (int)$m['id'], $members);
        $counts = [];
        if ($ids) {
            foreach ($this->db->aggregate('rb_posts', [
                ['$match'=>['member_id'=>['$in'=>$ids]]],
                ['$group'=>['_id'=>'$member_id', 'n'=>['$sum'=>1]]],
            ]) as $row) $counts[(int)$row['_id']] = (int)$row['n'];
        }
        foreach ($members as &$member) $member['member_posts'] = $counts[(int)$member['id']] ?? 0;
        return $members;
    }
}

/**
 * Le contenu reste une chaîne JSON, comme sous SQL : les clés libres (noms de champs personnalisés, libellés)
 * peuvent contenir « . » ou « $ », interdits dans les noms de champs MongoDB.
 */
final class MongoMetadataRepository implements MetadataRepository {
    public function __construct(private MongoAdapter $db) {}

    public function get(string $kind, int $ownerId = 0): array {
        $row = $this->db->findOne('rb_v3_meta', ['kind'=>$kind, 'owner_id'=>$ownerId], ['projection'=>['payload'=>1]]);
        return $row ? json_decode($row['payload'], true, 512, JSON_THROW_ON_ERROR) : [];
    }

    public function save(string $kind, int $ownerId, array $payload): void {
        $this->db->updateOne('rb_v3_meta', ['kind'=>$kind, 'owner_id'=>$ownerId],
            ['$set'=>self::document($kind, $payload)], ['upsert'=>true]);
    }

    public function insertNew(string $kind, int $ownerId, array $payload): void {
        $this->db->insert('rb_v3_meta', ['kind'=>$kind, 'owner_id'=>$ownerId] + self::document($kind, $payload));
    }

    /** Le drapeau « important » d’un sujet est recopié hors du JSON pour trier les listes de sujets. */
    public static function document(string $kind, array $payload): array {
        $document = ['payload'=>json_encode($payload, JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR)];
        if ($kind === 'topic') $document['important'] = !empty($payload['important']);
        return $document;
    }
}

final class MongoPresenceRepository implements PresenceRepository {
    private const WINDOW = 900;

    public function __construct(private MongoAdapter $db) {}

    public function topicForumId(int $topicId): ?int {
        $row = $this->db->findOne('rb_topics', ['id'=>$topicId], ['projection'=>['forum_id'=>1]]);
        return $row === null ? null : (int)$row['forum_id'];
    }

    public function publish(int $memberId, string $sessionKey, string $pageKind, int $pageId): void {
        $this->db->updateOne('rb_live_sessions', ['member_id'=>$memberId, 'session_key'=>$sessionKey],
            ['$set'=>['last_seen'=>self::moment(0), 'page_kind'=>$pageKind, 'page_id'=>$pageId]], ['upsert'=>true]);
    }

    public function removeExpired(): void {
        $this->db->delete('rb_live_sessions', ['last_seen'=>['$lt'=>self::moment(self::WINDOW)]]);
    }

    public function activeMembers(): array {
        $sessions = $this->db->find('rb_live_sessions', ['last_seen'=>['$gte'=>self::moment(self::WINDOW)]],
            ['sort'=>['last_seen'=>-1, 'member_id'=>1, 'session_key'=>1]]);
        if (!$sessions) return [];
        $members = $this->byId('rb_members', array_column($sessions, 'member_id'), ['id'=>1,'username'=>1]);
        $topicIds = $categoryIds = [];
        foreach ($sessions as $s) {
            if ($s['page_kind'] === 'topic') $topicIds[] = $s['page_id'];
            if ($s['page_kind'] === 'category') $categoryIds[] = $s['page_id'];
        }
        $topics = $this->byId('rb_topics', $topicIds, ['id'=>1,'title'=>1,'forum_id'=>1]);
        $categories = $this->byId('rb_categories', $categoryIds, ['id'=>1,'title'=>1]);
        $active = [];
        foreach ($sessions as $s) {
            $member = $members[(int)$s['member_id']] ?? null;
            if (!$member) continue;
            $topic = $s['page_kind'] === 'topic' ? ($topics[(int)$s['page_id']] ?? null) : null;
            $category = $s['page_kind'] === 'category' ? ($categories[(int)$s['page_id']] ?? null) : null;
            $active[] = [
                'id'=>$member['id'], 'username'=>$member['username'],
                'last_seen'=>$s['last_seen']->toDateTime()->format('Y-m-d H:i:s.u'),
                'page_kind'=>$s['page_kind'], 'page_id'=>$s['page_id'],
                'topic_id'=>$topic['id'] ?? null, 'topic_title'=>$topic['title'] ?? null, 'forum_id'=>$topic['forum_id'] ?? null,
                'category_title'=>$category['title'] ?? null,
            ];
        }
        return $active;
    }

    public function removeSession(int $memberId, string $sessionKey): void {
        $this->db->delete('rb_live_sessions', ['member_id'=>$memberId, 'session_key'=>$sessionKey]);
    }

    private function byId(string $collection, array $ids, array $projection): array {
        $ids = MongoAdapter::ids($ids);
        if (!$ids) return [];
        $rows = [];
        foreach ($this->db->find($collection, ['id'=>['$in'=>$ids]], ['projection'=>$projection]) as $row) $rows[(int)$row['id']] = $row;
        return $rows;
    }

    private static function moment(int $secondsAgo): \MongoDB\BSON\UTCDateTime {
        return new \MongoDB\BSON\UTCDateTime((int)((microtime(true) - $secondsAgo) * 1000));
    }
}

final class MongoSettingsRepository implements SettingsRepository {
    public function __construct(private MongoAdapter $db) {}

    public function has(string $name): bool {
        return $this->db->exists('rb_settings', ['name'=>$name]);
    }

    public function add(string $name, string $value = '1'): void {
        $this->db->insert('rb_settings', ['name'=>$name, 'value'=>$value]);
    }
}

final class MongoRateLimitRepository implements RateLimitRepository {
    public function __construct(private MongoAdapter $db) {}

    public function hit(string $bucket, int $now, int $windowStart): int {
        // Une seule mise à jour atomique : nouvelle fenêtre si l’ancienne a expiré, sinon un passage de plus.
        $expired = ['$lte'=>['$started', $windowStart]];
        $row = $this->db->collection('rb_limits')->findOneAndUpdate(['bucket'=>$bucket], [[
            '$set'=>[
                'bucket'=>$bucket,
                'hits'=>['$cond'=>[['$or'=>[['$eq'=>[['$type'=>'$started'], 'missing']], $expired]], 1, ['$add'=>['$hits', 1]]]],
                'started'=>['$cond'=>[['$or'=>[['$eq'=>[['$type'=>'$started'], 'missing']], $expired]], $now, '$started']],
            ],
        ]], $this->db->options(['upsert'=>true, 'returnDocument'=>\MongoDB\Operation\FindOneAndUpdate::RETURN_DOCUMENT_AFTER]));
        return (int)$row['hits'];
    }

    public function prune(int $before): void {
        $this->db->delete('rb_limits', ['started'=>['$lt'=>$before]]);
    }
}

final class MongoMailQueueRepository implements MailQueueRepository {
    public function __construct(private MongoAdapter $db) {}

    public function queue(int $memberId, string $address, string $message): void {
        $this->db->insert('rb_outbox', [
            'member_id'=>$memberId, 'address'=>$address, 'message'=>$message,
            'queued_at'=>MongoAdapter::now(), 'attempts'=>0, 'sent_at'=>null,
        ]);
    }

    public function pendingCount(): int {
        return $this->db->count('rb_outbox', ['sent_at'=>null]);
    }

    public function due(int $limit): array {
        return $this->db->find('rb_outbox', ['sent_at'=>null, 'attempts'=>['$lt'=>5]], ['sort'=>['id'=>1], 'limit'=>$limit]);
    }

    public function markAttempt(int $id): void {
        $this->db->update('rb_outbox', ['id'=>$id], ['$inc'=>['attempts'=>1]]);
    }

    public function markSent(int $id): void {
        $this->db->update('rb_outbox', ['id'=>$id], ['$set'=>['sent_at'=>MongoAdapter::now()]]);
    }
}
