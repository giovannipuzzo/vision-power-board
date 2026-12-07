<?php
declare(strict_types=1);

// Index du forum, sujets, messages, sondages, signalements, modération et flux sous MongoDB.

/** Lectures groupées par identifiant, partagées par les dépôts MongoDB. */
trait MongoLookups {
    /** Documents indexés par id, avec la projection demandée. */
    private function byId(string $collection, array $ids, array $projection = []): array {
        $ids = MongoAdapter::ids($ids);
        if (!$ids) return [];
        $options = $projection ? ['projection'=>$projection + ['id'=>1]] : [];
        $rows = [];
        foreach ($this->db->find($collection, ['id'=>['$in'=>$ids]], $options) as $row) $rows[(int)$row['id']] = $row;
        return $rows;
    }

    /** Nombre de messages et dernier message de chaque sujet : [topic_id => ['n'=>…, 'last'=>…]]. */
    private function postStats(array $topicIds): array {
        $topicIds = MongoAdapter::ids($topicIds);
        if (!$topicIds) return [];
        $stats = [];
        foreach ($this->db->aggregate('rb_posts', [
            ['$match'=>['topic_id'=>['$in'=>$topicIds]]],
            ['$group'=>['_id'=>'$topic_id', 'n'=>['$sum'=>1], 'last'=>['$max'=>'$id']]],
        ]) as $row) $stats[(int)$row['_id']] = ['n'=>(int)$row['n'], 'last'=>(int)$row['last']];
        return $stats;
    }

    /** Marqueurs de lecture d’un membre : [topic_id => post_id]. */
    private function reads(int $memberId, array $topicIds): array {
        $topicIds = MongoAdapter::ids($topicIds);
        if ($memberId < 1 || !$topicIds) return [];
        $reads = [];
        foreach ($this->db->find('rb_reads', ['member_id'=>$memberId, 'topic_id'=>['$in'=>$topicIds]]) as $row) {
            $reads[(int)$row['topic_id']] = (int)$row['post_id'];
        }
        return $reads;
    }

    /** Sujets qui comptent un message plus récent que le marqueur de lecture du membre ou du visiteur. */
    private function unreadTopicIds(array $topicFilter, int $memberId, int $globalSeen, array $topicReads): array {
        $candidates = [];
        foreach ($this->db->aggregate('rb_posts', [
            ['$match'=>['id'=>['$gt'=>max(0, $globalSeen)]]],
            ['$group'=>['_id'=>'$topic_id', 'last'=>['$max'=>'$id']]],
        ]) as $row) $candidates[(int)$row['_id']] = (int)$row['last'];
        if (!$candidates) return [];
        $topics = $this->db->column('rb_topics', 'id', ['id'=>['$in'=>array_keys($candidates)]] + $topicFilter);
        $reads = $memberId > 0 ? $this->reads($memberId, $topics) : array_map('intval', $topicReads);
        return array_values(array_filter($topics, static fn($id) => $candidates[$id] > max($globalSeen, (int)($reads[$id] ?? 0))));
    }
}

final class MongoBoardIndexRepository implements BoardIndexRepository {
    use MongoLookups;

    private const SLOT = ['kind'=>'board_index_v1', 'owner_id'=>0];
    private const VERSION = 'board_index_version';

    public function __construct(private MongoAdapter $db) {}

    public function forumInfo(int $forumId): ?array {
        $forum = $this->db->findOne('rb_forums', ['id'=>$forumId]);
        if (!$forum) return null;
        $category = $this->db->findOne('rb_categories', ['id'=>(int)$forum['category_id']], ['projection'=>['title'=>1]]);
        return $category ? $forum + ['category'=>$category['title']] : null;
    }

    public function build(): array {
        $categories = $this->db->find('rb_categories', [], ['projection'=>['id'=>1,'title'=>1], 'sort'=>['position'=>1,'id'=>1]]);
        $totals = [];
        foreach ($this->db->aggregate('rb_posts', [
            ['$group'=>['_id'=>'$topic_id', 'n'=>['$sum'=>1], 'last'=>['$max'=>'$id']]],
            ['$lookup'=>['from'=>'rb_topics', 'localField'=>'_id', 'foreignField'=>'_id', 'as'=>'t']],
            ['$unwind'=>'$t'],
            ['$group'=>['_id'=>'$t.forum_id', 'topic_count'=>['$sum'=>1], 'post_count'=>['$sum'=>'$n'], 'last_id'=>['$max'=>'$last']]],
        ]) as $row) $totals[(int)$row['_id']] = $row;
        $forums = [];
        foreach ($this->db->find('rb_forums', [], ['projection'=>['id'=>1,'category_id'=>1,'title'=>1,'description'=>1], 'sort'=>['position'=>1,'id'=>1]]) as $forum) {
            $total = $totals[(int)$forum['id']] ?? [];
            $forums[] = [
                'id'=>$forum['id'], 'category_id'=>$forum['category_id'], 'title'=>$forum['title'], 'description'=>$forum['description'],
                'topic_count'=>(int)($total['topic_count'] ?? 0), 'post_count'=>(int)($total['post_count'] ?? 0), 'last_id'=>(int)($total['last_id'] ?? 0),
            ];
        }
        return compact('categories','forums');
    }

    /**
     * Le cache porte le numéro de version de l’index au moment de sa construction.
     * Une écriture incrémente ce numéro tout de suite et une seconde fois après sa validation :
     * un index calculé avant la fin de la transaction ne peut donc jamais être servi ensuite.
     */
    public function invalidate(): void {
        $this->bump();
        $this->db->afterCommit(fn() => $this->bump());
    }

    public function cached(): array {
        $version = $this->version();
        $index = $this->unpack($this->slot(), $version);
        if ($index !== null) return $index + ['index_cache'=>'hit'];

        $started = hrtime(true);
        $index = $this->build();
        $index['cache_build_ms'] = (hrtime(true) - $started) / 1e6;
        $expires = time() + 60;
        $json = json_encode(['expires'=>$expires, 'index'=>$index], JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE);
        $index['cache_expires'] = $expires;
        $state = 'bypass';
        if (strlen($json) <= 1048576) {
            $this->db->collection('rb_v3_meta')->updateOne(self::SLOT, ['$set'=>['payload'=>$json, 'version'=>$version]], ['upsert'=>true]);
            $state = 'filled';
        }
        metadataRepository($this->db)->save('board_cache_timing', 0, [
            'cache_build_ms'=>$index['cache_build_ms'], 'expires'=>$expires, 'stored'=>$state === 'filled',
        ]);
        return $index + ['index_cache'=>$state];
    }

    public function latestTiming(): array {
        $timing = metadataRepository($this->db)->get('board_cache_timing');
        if ($timing) {
            $state = 'bypass';
            if ($timing['stored']) {
                $current = $this->slot();
                $state = $current !== null && (int)($current['version'] ?? -1) === $this->version() && $timing['expires'] > time() ? 'available' : 'stale';
            }
            return ['cache_build_ms'=>$timing['cache_build_ms'], 'index_cache'=>$state];
        }
        $index = $this->cached();
        return ['cache_build_ms'=>$index['cache_build_ms'], 'index_cache'=>$index['index_cache'] !== 'bypass' ? 'available' : 'bypass'];
    }

    private function slot(): ?array {
        return $this->db->collection('rb_v3_meta')->findOne(self::SLOT);
    }

    private function unpack(?array $row, int $version): ?array {
        if (!$row || (int)($row['version'] ?? -1) !== $version) return null;
        $entry = json_decode((string)$row['payload'], true);
        if (($entry['expires'] ?? 0) <= time() || !isset($entry['index']['cache_build_ms'])) return null;
        return $entry['index'] + ['cache_expires'=>$entry['expires']];
    }

    private function version(): int {
        $row = $this->db->collection('rb_counters')->findOne(['_id'=>self::VERSION]);
        return (int)($row['value'] ?? 0);
    }

    // Hors transaction : le numéro change même si la transaction échoue, ce qui ne coûte qu’un recalcul.
    private function bump(): void {
        $this->db->collection('rb_counters')->updateOne(['_id'=>self::VERSION], ['$inc'=>['value'=>1]], ['upsert'=>true]);
    }
}

final class MongoBoardHomeRepository implements BoardHomeRepository {
    use MongoLookups;

    public function __construct(private MongoAdapter $db) {}

    public function latestPosts(array $postIds, array $forumIds): array {
        $forumIds = MongoAdapter::ids($forumIds);
        $posts = $this->byId('rb_posts', $postIds, ['topic_id'=>1,'member_id'=>1,'created_at'=>1]);
        if (!$posts || !$forumIds) return [];
        $topics = $this->byId('rb_topics', array_column($posts, 'topic_id'), ['title'=>1,'forum_id'=>1]);
        $members = $this->byId('rb_members', array_column($posts, 'member_id'), ['username'=>1]);
        $rows = [];
        foreach ($posts as $post) {
            $topic = $topics[(int)$post['topic_id']] ?? null;
            $member = $members[(int)$post['member_id']] ?? null;
            if (!$topic || !$member || !in_array((int)$topic['forum_id'], $forumIds, true)) continue;
            $rows[] = ['id'=>$post['id'], 'forum_id'=>$topic['forum_id'], 'last_at'=>$post['created_at'], 'last_topic_id'=>$topic['id'],
                'last_title'=>$topic['title'], 'last_name'=>$member['username'], 'last_member_id'=>$member['id']];
        }
        return $rows;
    }

    public function unreadForumIds(array $forumIds, int $memberId, int $globalSeen, array $topicReads = []): array {
        $forumIds = MongoAdapter::ids($forumIds);
        if (!$forumIds) return [];
        $topics = $this->unreadTopicIds(['forum_id'=>['$in'=>$forumIds]], $memberId, $globalSeen, $topicReads);
        if (!$topics) return [];
        return array_values(array_unique($this->db->column('rb_topics', 'forum_id', ['id'=>['$in'=>$topics]])));
    }
}

final class MongoForumCatalogRepository implements ForumCatalogRepository {
    use MongoLookups;

    public function __construct(private MongoAdapter $db) {}

    public function mapRows(): array {
        $forums = $this->db->find('rb_forums', [], ['projection'=>['id'=>1,'title'=>1,'category_id'=>1,'position'=>1], 'sort'=>['position'=>1,'id'=>1]]);
        $payloads = [];
        foreach ($this->db->find('rb_v3_meta', ['kind'=>'forum'], ['projection'=>['owner_id'=>1,'payload'=>1]]) as $row) {
            $payloads[(int)$row['owner_id']] = $row['payload'];
        }
        foreach ($forums as &$forum) $forum['payload'] = $payloads[(int)$forum['id']] ?? null;
        return $forums;
    }

    public function topic(int $topicId): ?array {
        return $this->db->findOne('rb_topics', ['id'=>$topicId]);
    }

    public function post(int $postId): ?array {
        return $this->db->findOne('rb_posts', ['id'=>$postId]);
    }

    public function shadows(int $forumId, int $excludedForumId, array $visibleForumIds): array {
        $visibleForumIds = MongoAdapter::ids($visibleForumIds);
        if (!$visibleForumIds) return [];
        $topicIds = $this->db->column('rb_shadow', 'topic_id', ['forum_id'=>$forumId]);
        if (!$topicIds) return [];
        return $this->db->find('rb_topics', [
            'id'=>['$in'=>$topicIds],
            'forum_id'=>['$ne'=>$excludedForumId, '$in'=>$visibleForumIds],
        ], ['projection'=>['id'=>1,'title'=>1]]);
    }
}

final class MongoPublicationRepository implements PublicationRepository {
    public function __construct(private MongoAdapter $db) {}

    public function createTopic(int $forumId, int $memberId, string $title): int {
        return $this->importTopic($forumId, $memberId, $title, false, false, MongoAdapter::now());
    }

    public function addPollOption(int $topicId, string $label): void {
        $this->db->insert('rb_poll_options', ['topic_id'=>$topicId, 'label'=>$label]);
    }

    public function lockReplyTopic(int $topicId): ?array {
        $this->db->lock('rb_topics', ['id'=>$topicId]);
        return $this->db->findOne('rb_topics', ['id'=>$topicId], ['projection'=>['locked'=>1]]);
    }

    public function createPost(int $topicId, int $memberId, string $body): int {
        return $this->importPost($topicId, $memberId, $body, MongoAdapter::now());
    }

    public function importTopic(int $forumId, int $memberId, string $title, bool $pinned, bool $locked, string $createdAt): int {
        return $this->db->insert('rb_topics', [
            'forum_id'=>$forumId, 'member_id'=>$memberId, 'title'=>$title,
            'pinned'=>(int)$pinned, 'locked'=>(int)$locked, 'created_at'=>$createdAt,
        ]);
    }

    public function importPost(int $topicId, int $memberId, string $body, string $createdAt): int {
        return $this->db->insert('rb_posts', ['topic_id'=>$topicId, 'member_id'=>$memberId, 'body'=>$body, 'created_at'=>$createdAt]);
    }

    public function latestPostId(): int {
        return $this->db->max('rb_posts', 'id');
    }
}

final class MongoCommunityRepository implements CommunityRepository {
    public function __construct(private MongoAdapter $db) {}

    public function setFollow(int $memberId, int $topicId, bool $follow): void {
        $key = ['member_id'=>$memberId, 'topic_id'=>$topicId];
        if ($follow) $this->db->updateOne('rb_follows', $key, ['$setOnInsert'=>$key], ['upsert'=>true]);
        else $this->db->delete('rb_follows', $key);
    }

    public function lockVoteTopic(int $topicId): ?array {
        $this->db->lock('rb_topics', ['id'=>$topicId]);
        return $this->db->findOne('rb_topics', ['id'=>$topicId], ['projection'=>['locked'=>1]]);
    }

    public function hasPollOption(int $topicId, int $optionId): bool {
        return $this->db->exists('rb_poll_options', ['id'=>$optionId, 'topic_id'=>$topicId]);
    }

    public function hasVoted(int $topicId, int $memberId): bool {
        return $this->db->exists('rb_votes', ['topic_id'=>$topicId, 'member_id'=>$memberId]);
    }

    public function addVote(int $topicId, int $memberId, int $optionId): void {
        $this->db->insert('rb_votes', ['topic_id'=>$topicId, 'member_id'=>$memberId, 'option_id'=>$optionId]);
    }

    public function addReport(int $postId, int $memberId, string $reason): void {
        $this->db->insert('rb_reports', [
            'post_id'=>$postId, 'reporter_id'=>$memberId, 'reason'=>$reason, 'created_at'=>MongoAdapter::now(),
            'handled_by'=>null, 'handled_at'=>null,
        ]);
    }

    public function lockReportTopic(int $reportId): ?array {
        $this->db->lock('rb_reports', ['id'=>$reportId]);
        $report = $this->db->findOne('rb_reports', ['id'=>$reportId], ['projection'=>['post_id'=>1]]);
        if (!$report) return null;
        $post = $this->db->findOne('rb_posts', ['id'=>(int)$report['post_id']], ['projection'=>['topic_id'=>1]]);
        return $post ? ['topic_id'=>$post['topic_id']] : null;
    }

    public function resolveReport(int $reportId, int $memberId): bool {
        return $this->db->update('rb_reports', ['id'=>$reportId, 'handled_at'=>null],
            ['$set'=>['handled_by'=>$memberId, 'handled_at'=>MongoAdapter::now()]]) > 0;
    }

    public function lockTopicForMove(int $topicId): ?array {
        $this->db->lock('rb_topics', ['id'=>$topicId]);
        return $this->db->findOne('rb_topics', ['id'=>$topicId], ['projection'=>['title'=>1,'forum_id'=>1]]);
    }

    public function addShadow(int $forumId, int $topicId): void {
        $key = ['forum_id'=>$forumId, 'topic_id'=>$topicId];
        $this->db->updateOne('rb_shadow', $key, ['$setOnInsert'=>$key], ['upsert'=>true]);
    }

    public function moveTopic(int $topicId, int $forumId): void {
        $this->db->update('rb_topics', ['id'=>$topicId], ['$set'=>['forum_id'=>$forumId]]);
    }

    public function followers(int $topicId, int $exceptMemberId): array {
        return $this->db->column('rb_follows', 'member_id', ['topic_id'=>$topicId, 'member_id'=>['$ne'=>$exceptMemberId]]);
    }
}

final class MongoTopicPageRepository implements TopicPageRepository {
    use MongoLookups;

    public function __construct(private MongoAdapter $db) {}

    public function hasPost(int $topicId, int $postId): bool {
        return $this->db->exists('rb_posts', ['id'=>$postId, 'topic_id'=>$topicId]);
    }

    public function countPostsBefore(int $topicId, int $postId): int {
        return $this->db->count('rb_posts', ['topic_id'=>$topicId, 'id'=>['$lt'=>$postId]]);
    }

    public function countPosts(int $topicId): int {
        return $this->db->count('rb_posts', ['topic_id'=>$topicId]);
    }

    public function posts(int $topicId, int $limit, int $offset): array {
        $posts = $this->db->find('rb_posts', ['topic_id'=>$topicId], [
            'projection'=>['id'=>1,'body'=>1,'created_at'=>1,'member_id'=>1], 'sort'=>['id'=>1], 'skip'=>$offset, 'limit'=>$limit,
        ]);
        $members = $this->byId('rb_members', array_column($posts, 'member_id'), ['username'=>1,'color'=>1,'role'=>1,'joined_at'=>1]);
        $counts = [];
        if ($members) {
            foreach ($this->db->aggregate('rb_posts', [
                ['$match'=>['member_id'=>['$in'=>array_keys($members)]]],
                ['$group'=>['_id'=>'$member_id', 'n'=>['$sum'=>1]]],
            ]) as $row) $counts[(int)$row['_id']] = (int)$row['n'];
        }
        $rows = [];
        foreach ($posts as $post) {
            $member = $members[(int)$post['member_id']] ?? null;
            if (!$member) continue;
            $rows[] = ['id'=>$post['id'], 'body'=>$post['body'], 'created_at'=>$post['created_at'], 'member_id'=>$member['id'],
                'username'=>$member['username'], 'color'=>$member['color'], 'role'=>$member['role'], 'joined_at'=>$member['joined_at'],
                'member_posts'=>$counts[(int)$member['id']] ?? 0];
        }
        return $rows;
    }

    public function isFollowed(int $topicId, int $memberId): bool {
        return $this->db->exists('rb_follows', ['topic_id'=>$topicId, 'member_id'=>$memberId]);
    }

    public function pollOptions(int $topicId): array {
        $votes = [];
        foreach ($this->db->aggregate('rb_votes', [
            ['$match'=>['topic_id'=>$topicId]],
            ['$group'=>['_id'=>'$option_id', 'n'=>['$sum'=>1]]],
        ]) as $row) $votes[(int)$row['_id']] = (int)$row['n'];
        $options = [];
        foreach ($this->db->find('rb_poll_options', ['topic_id'=>$topicId], ['projection'=>['id'=>1,'label'=>1], 'sort'=>['id'=>1]]) as $option) {
            $options[] = ['id'=>$option['id'], 'label'=>$option['label'], 'votes'=>$votes[(int)$option['id']] ?? 0];
        }
        return $options;
    }

    public function votedOption(int $topicId, int $memberId): int {
        $vote = $this->db->findOne('rb_votes', ['topic_id'=>$topicId, 'member_id'=>$memberId], ['projection'=>['option_id'=>1]]);
        return (int)($vote['option_id'] ?? 0);
    }

    public function karmaByMembers(array $memberIds): array {
        $memberIds = MongoAdapter::ids($memberIds);
        if (!$memberIds) return [];
        $karma = [];
        foreach ($this->db->aggregate('rb_posts', [
            ['$match'=>['member_id'=>['$in'=>$memberIds]]],
            ['$lookup'=>['from'=>'rb_karma', 'localField'=>'_id', 'foreignField'=>'post_id', 'as'=>'k']],
            ['$group'=>['_id'=>'$member_id', 'n'=>['$sum'=>['$size'=>'$k']]]],
            ['$match'=>['n'=>['$gt'=>0]]],
        ]) as $row) $karma[(int)$row['_id']] = (int)$row['n'];
        return $karma;
    }

    public function bookmarkedPostIds(int $memberId, array $postIds): array {
        return $this->memberPostIds('rb_star', $memberId, $postIds);
    }

    public function likedPostIds(int $memberId, array $postIds): array {
        return $this->memberPostIds('rb_karma', $memberId, $postIds);
    }

    public function recordRead(int $memberId, int $topicId, int $postId): void {
        $this->db->updateOne('rb_reads', ['member_id'=>$memberId, 'topic_id'=>$topicId], ['$max'=>['post_id'=>$postId]], ['upsert'=>true]);
    }

    private function memberPostIds(string $collection, int $memberId, array $postIds): array {
        $postIds = MongoAdapter::ids($postIds);
        if (!$postIds) return [];
        return $this->db->column($collection, 'post_id', ['member_id'=>$memberId, 'post_id'=>['$in'=>$postIds]]);
    }
}

final class MongoAttachmentRepository implements AttachmentRepository {
    public function __construct(private MongoAdapter $db) {}

    public function store(int $postId, string $filename, string $bytes): void {
        $this->db->insert('rb_files', [
            'post_id'=>$postId, 'filename'=>$filename,
            'bytes'=>new \MongoDB\BSON\Binary($bytes, \MongoDB\BSON\Binary::TYPE_GENERIC),
        ]);
    }

    public function find(int $fileId): ?array {
        return $this->db->findOne('rb_files', ['id'=>$fileId], ['projection'=>['id'=>1,'post_id'=>1,'filename'=>1]]);
    }

    public function bytes(int $fileId): mixed {
        $row = $this->db->findOne('rb_files', ['id'=>$fileId], ['projection'=>['bytes'=>1]]);
        return $row ? $row['bytes']->getData() : false;
    }

    public function forPosts(array $postIds): array {
        $postIds = MongoAdapter::ids($postIds);
        if (!$postIds) return [];
        return $this->db->aggregate('rb_files', [
            ['$match'=>['post_id'=>['$in'=>$postIds]]],
            ['$sort'=>['id'=>1]],
            ['$project'=>['_id'=>0, 'id'=>1, 'post_id'=>1, 'filename'=>1, 'size'=>['$binarySize'=>'$bytes']]],
        ]);
    }
}

final class MongoModerationRepository implements ModerationRepository {
    public function __construct(private MongoAdapter $db) {}

    public function lockTopic(int $topicId): ?array {
        $this->db->lock('rb_topics', ['id'=>$topicId]);
        return $this->db->findOne('rb_topics', ['id'=>$topicId]);
    }

    public function setTopicFlag(int $topicId, string $field, bool $value): void {
        if (!in_array($field, ['pinned','locked'], true)) throw new InvalidArgumentException('Option de sujet inconnue.');
        $this->db->update('rb_topics', ['id'=>$topicId], ['$set'=>[$field=>(int)$value]]);
    }

    public function lockTopicPosts(int $topicId): array {
        $this->db->lock('rb_posts', ['topic_id'=>$topicId]);
        return $this->db->find('rb_posts', ['topic_id'=>$topicId], ['projection'=>['id'=>1,'member_id'=>1,'created_at'=>1], 'sort'=>['id'=>1]]);
    }

    public function movePosts(int $fromTopicId, int $toTopicId, array $postIds): void {
        $postIds = MongoAdapter::ids($postIds);
        if ($postIds) $this->db->update('rb_posts', ['topic_id'=>$fromTopicId, 'id'=>['$in'=>$postIds]], ['$set'=>['topic_id'=>$toTopicId]]);
    }

    public function countForumTopics(int $forumId): int {
        return $this->db->count('rb_topics', ['forum_id'=>$forumId]);
    }

    public function lockForums(): void {
        $this->db->lock('rb_forums', []);
    }

    public function staleTopicIds(int $forumId, string $before): array {
        $ids = [];
        foreach ($this->db->aggregate('rb_topics', [
            ['$match'=>['forum_id'=>$forumId, 'pinned'=>0]],
            ['$lookup'=>['from'=>'rb_posts', 'localField'=>'_id', 'foreignField'=>'topic_id', 'as'=>'p',
                'pipeline'=>[['$group'=>['_id'=>null, 'latest'=>['$max'=>'$created_at']]]]]],
            ['$match'=>['p.0.latest'=>['$lt'=>$before]]],
            ['$sort'=>['id'=>1]],
            ['$project'=>['id'=>1]],
        ]) as $row) $ids[] = (int)$row['id'];
        if ($ids) $this->db->lock('rb_topics', ['id'=>['$in'=>$ids]]);
        return $ids;
    }

    public function lockForumShared(int $forumId): void {
        $this->db->lock('rb_forums', ['id'=>$forumId]);
    }

    public function lockMemberShared(int $memberId): ?array {
        return $this->db->findOne('rb_members', ['id'=>$memberId], ['projection'=>['id'=>1,'username'=>1,'role'=>1]]);
    }

    public function lockPostBody(int $postId, int $topicId): ?array {
        $this->db->lock('rb_posts', ['id'=>$postId, 'topic_id'=>$topicId]);
        return $this->db->findOne('rb_posts', ['id'=>$postId, 'topic_id'=>$topicId], ['projection'=>['body'=>1]]);
    }

    public function updatePostBody(int $postId, string $body): void {
        $this->db->update('rb_posts', ['id'=>$postId], ['$set'=>['body'=>$body]]);
    }

    public function neighbourPostId(int $topicId, int $postId): ?int {
        $next = $this->db->findOne('rb_posts', ['topic_id'=>$topicId, 'id'=>['$gt'=>$postId]], ['projection'=>['id'=>1], 'sort'=>['id'=>1]])
            ?? $this->db->findOne('rb_posts', ['topic_id'=>$topicId, 'id'=>['$lt'=>$postId]], ['projection'=>['id'=>1], 'sort'=>['id'=>-1]]);
        return $next === null ? null : (int)$next['id'];
    }

    public function deletePost(int $postId): void {
        foreach (['rb_files','rb_star','rb_karma','rb_reports'] as $collection) $this->db->delete($collection, ['post_id'=>$postId]);
        $this->db->delete('rb_posts', ['id'=>$postId]);
    }

    public function deleteTopic(int $topicId): void {
        foreach (['rb_votes','rb_poll_options','rb_follows','rb_reads','rb_notices','rb_shadow'] as $collection) {
            $this->db->delete($collection, ['topic_id'=>$topicId]);
        }
        $this->db->delete('rb_v3_meta', ['kind'=>'topic', 'owner_id'=>$topicId]);
        $this->db->update('rb_live_sessions', ['page_kind'=>'topic', 'page_id'=>$topicId], ['$set'=>['page_kind'=>'other', 'page_id'=>0]]);
        $this->db->delete('rb_topics', ['id'=>$topicId]);
    }
}

final class MongoFeedRepository implements FeedRepository {
    use MongoLookups;

    public function __construct(private MongoAdapter $db) {}

    public function recentTopics(array $forumIds, int $limit): array {
        $forumIds = MongoAdapter::ids($forumIds);
        if (!$forumIds) return [];
        $topics = $this->db->aggregate('rb_topics', [
            ['$match'=>['forum_id'=>['$in'=>$forumIds]]],
            ['$lookup'=>['from'=>'rb_posts', 'localField'=>'_id', 'foreignField'=>'topic_id', 'as'=>'s',
                'pipeline'=>[['$group'=>['_id'=>null, 'last'=>['$max'=>'$id']]]]]],
            ['$unwind'=>'$s'],
            ['$sort'=>['s.last'=>-1]],
            ['$limit'=>$limit],
            ['$project'=>['_id'=>0, 'id'=>1, 'title'=>1, 'last'=>'$s.last']],
        ]);
        $posts = $this->byId('rb_posts', array_column($topics, 'last'), ['created_at'=>1,'body'=>1,'member_id'=>1]);
        $members = $this->byId('rb_members', array_column($posts, 'member_id'), ['username'=>1]);
        $rows = [];
        foreach ($topics as $topic) {
            $post = $posts[(int)$topic['last']] ?? null;
            $member = $post ? ($members[(int)$post['member_id']] ?? null) : null;
            if (!$member) continue;
            $rows[] = ['id'=>$topic['id'], 'title'=>$topic['title'], 'created_at'=>$post['created_at'], 'body'=>$post['body'], 'username'=>$member['username']];
        }
        return $rows;
    }

    public function topicPosts(int $topicId, int $limit, int $offset): array {
        $posts = $this->db->find('rb_posts', ['topic_id'=>$topicId], [
            'projection'=>['body'=>1,'member_id'=>1,'created_at'=>1], 'sort'=>['id'=>1], 'skip'=>$offset, 'limit'=>$limit,
        ]);
        $members = $this->byId('rb_members', array_column($posts, 'member_id'), ['username'=>1]);
        $rows = [];
        foreach ($posts as $post) {
            $member = $members[(int)$post['member_id']] ?? null;
            if ($member) $rows[] = ['body'=>$post['body'], 'member_id'=>$post['member_id'], 'username'=>$member['username'], 'created_at'=>$post['created_at']];
        }
        return $rows;
    }
}
