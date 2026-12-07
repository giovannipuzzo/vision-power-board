<?php
declare(strict_types=1);

// Services des membres, administration et listes de sujets sous MongoDB.

final class MongoMemberServicesRepository implements MemberServicesRepository {
    use MongoLookups;

    private const PM_NOTICE = 'Message privé de ';

    public function __construct(private MongoAdapter $db) {}

    public function unreadPrivateMessageCount(int $memberId): int {
        return $this->db->count('rb_pm', ['recipient'=>$memberId, 'seen'=>0]);
    }

    public function visibleUnreadNoticeCount(int $memberId, array $forumIds): int {
        return $this->db->count('rb_notices', ['member_id'=>$memberId, 'seen'=>0] + $this->visibleNotices($forumIds));
    }

    public function calendarEvents(string $from, string $to): array {
        $events = $this->db->find('rb_events3', ['event_date'=>['$gte'=>$from, '$lt'=>$to]], ['sort'=>['event_date'=>1, 'id'=>1]]);
        $members = $this->byId('rb_members', array_column($events, 'member_id'), ['username'=>1]);
        $rows = [];
        foreach ($events as $event) {
            if (isset($members[(int)$event['member_id']])) $rows[] = $event + ['username'=>$members[(int)$event['member_id']]['username']];
        }
        return $rows;
    }

    public function conversationPeers(int $memberId): array {
        $peers = $this->db->aggregate('rb_pm', [
            ['$match'=>['$or'=>[['sender'=>$memberId], ['recipient'=>$memberId]]]],
            ['$group'=>[
                '_id'=>['$cond'=>[['$eq'=>['$sender', $memberId]], '$recipient', '$sender']],
                'last_id'=>['$max'=>'$id'],
                'unread'=>['$sum'=>['$cond'=>[['$and'=>[['$eq'=>['$recipient', $memberId]], ['$eq'=>['$seen', 0]]]], 1, 0]]],
            ]],
            ['$sort'=>['last_id'=>-1]],
        ]);
        $members = $this->byId('rb_members', array_column($peers, '_id'), ['username'=>1]);
        $rows = [];
        foreach ($peers as $peer) {
            $member = $members[(int)$peer['_id']] ?? null;
            if ($member) $rows[] = ['id'=>$member['id'], 'username'=>$member['username'], 'last_id'=>$peer['last_id'], 'unread'=>$peer['unread']];
        }
        return $rows;
    }

    public function conversationCount(int $memberId, int $peerId): int {
        return $this->db->count('rb_pm', $this->between($memberId, $peerId));
    }

    public function conversation(int $memberId, int $peerId, int $limit, int $offset): array {
        return $this->db->find('rb_pm', $this->between($memberId, $peerId), ['sort'=>['id'=>-1], 'skip'=>$offset, 'limit'=>$limit]);
    }

    public function markConversationRead(int $memberId, int $peerId, array $messageIds): void {
        $messageIds = MongoAdapter::ids($messageIds);
        if ($messageIds) $this->db->update('rb_pm', ['recipient'=>$memberId, 'sender'=>$peerId, 'id'=>['$in'=>$messageIds]], ['$set'=>['seen'=>1]]);
    }

    public function notices(int $memberId, array $forumIds): array {
        $notices = $this->db->find('rb_notices', ['member_id'=>$memberId] + $this->visibleNotices($forumIds), ['sort'=>['id'=>-1], 'limit'=>100]);
        // L’expéditeur d’un message privé se retrouve par son pseudo, inscrit dans le libellé de la notification.
        $senders = [];
        foreach ($notices as $notice) {
            if ($notice['topic_id'] === null && str_starts_with($notice['label'], self::PM_NOTICE)) {
                $senders[substr($notice['label'], strlen(self::PM_NOTICE))] = null;
            }
        }
        foreach (array_keys($senders) as $name) {
            $senders[$name] = $this->db->findOne('rb_members', ['username'=>(string)$name], ['projection'=>['id'=>1,'username'=>1], 'collation'=>MongoAdapter::CI]);
        }
        $rows = [];
        foreach ($notices as $notice) {
            $sender = null;
            if ($notice['topic_id'] === null && str_starts_with($notice['label'], self::PM_NOTICE)) {
                $sender = $senders[substr($notice['label'], strlen(self::PM_NOTICE))] ?? null;
            }
            $rows[] = $notice + ['sender_id'=>$sender['id'] ?? null, 'sender_name'=>$sender['username'] ?? null];
        }
        return $rows;
    }

    public function bookmarks(int $memberId, array $forumIds): array {
        $forumIds = MongoAdapter::ids($forumIds);
        if (!$forumIds) return [];
        $posts = $this->byId('rb_posts', $this->db->column('rb_star', 'post_id', ['member_id'=>$memberId]), ['topic_id'=>1,'member_id'=>1,'created_at'=>1]);
        krsort($posts);
        $topics = $this->byId('rb_topics', array_column($posts, 'topic_id'), ['title'=>1,'forum_id'=>1]);
        $members = $this->byId('rb_members', array_column($posts, 'member_id'), ['username'=>1]);
        $rows = [];
        foreach ($posts as $post) {
            $topic = $topics[(int)$post['topic_id']] ?? null;
            $member = $members[(int)$post['member_id']] ?? null;
            if (!$topic || !$member || !in_array((int)$topic['forum_id'], $forumIds, true)) continue;
            $rows[] = ['post_id'=>$post['id'], 'topic_id'=>$topic['id'], 'title'=>$topic['title'], 'username'=>$member['username'], 'created_at'=>$post['created_at']];
        }
        return $rows;
    }

    public function markNoticesRead(int $memberId): void {
        $this->db->update('rb_notices', ['member_id'=>$memberId], ['$set'=>['seen'=>1]]);
    }

    public function sendPrivateMessage(int $senderId, int $recipientId, string $body): void {
        $this->db->insert('rb_pm', ['sender'=>$senderId, 'recipient'=>$recipientId, 'body'=>$body, 'created_at'=>MongoAdapter::now(), 'seen'=>0]);
    }

    public function setPostReaction(int $memberId, int $postId, string $reaction, bool $enabled): void {
        $collection = match($reaction) {'karma'=>'rb_karma', 'bookmark'=>'rb_star', default=>throw new InvalidArgumentException('Réaction inconnue.')};
        $key = ['member_id'=>$memberId, 'post_id'=>$postId];
        if ($enabled) $this->db->updateOne($collection, $key, ['$setOnInsert'=>$key], ['upsert'=>true]);
        else $this->db->delete($collection, $key);
    }

    public function addCalendarEvent(int $memberId, string $date, string $title, string $details): void {
        $this->db->insert('rb_events3', ['member_id'=>$memberId, 'title'=>$title, 'event_date'=>$date, 'details'=>$details]);
    }

    public function privateMessages(int $memberId): iterable {
        $cursor = $this->db->collection('rb_pm')->find(['$or'=>[['sender'=>$memberId], ['recipient'=>$memberId]]], ['sort'=>['id'=>1]]);
        $names = [];
        foreach ($cursor as $pm) {
            foreach (['sender','recipient'] as $side) {
                $id = (int)$pm[$side];
                $names[$id] ??= $this->db->findOne('rb_members', ['id'=>$id], ['projection'=>['username'=>1]])['username'] ?? null;
            }
            if ($names[(int)$pm['sender']] === null || $names[(int)$pm['recipient']] === null) continue;
            yield ['id'=>$pm['id'], 'sender'=>$names[(int)$pm['sender']], 'recipient'=>$names[(int)$pm['recipient']], 'body'=>$pm['body'], 'created_at'=>$pm['created_at']];
        }
    }

    public function addNotice(int $memberId, string $label, ?int $topicId): void {
        $this->db->insert('rb_notices', ['member_id'=>$memberId, 'label'=>$label, 'topic_id'=>$topicId, 'seen'=>0, 'created_at'=>MongoAdapter::now()]);
    }

    private function between(int $memberId, int $peerId): array {
        return ['$or'=>[['sender'=>$memberId, 'recipient'=>$peerId], ['sender'=>$peerId, 'recipient'=>$memberId]]];
    }

    /** Notifications générales, ou liées à un sujet d’une rubrique visible. */
    private function visibleNotices(array $forumIds): array {
        $forumIds = MongoAdapter::ids($forumIds);
        $topicIds = $forumIds ? $this->db->column('rb_topics', 'id', ['forum_id'=>['$in'=>$forumIds]]) : [];
        return ['$or'=>[['topic_id'=>null], ['topic_id'=>['$in'=>$topicIds]]]];
    }
}

final class MongoAdministrationRepository implements AdministrationRepository {
    use MongoLookups;

    public function __construct(private MongoAdapter $db) {}

    public function recordAction(int $actorId, string $detail): void {
        $this->db->insert('rb_admin_log', ['actor_id'=>$actorId, 'detail'=>$detail, 'created_at'=>MongoAdapter::now()]);
    }

    public function reportCount(?array $forumIds, ?bool $handled): int {
        if ($forumIds === null) return $this->db->count('rb_reports', $this->handled($handled));
        $result = $this->db->aggregate('rb_reports', [...$this->reportPipeline($forumIds, $handled), ['$count'=>'n']]);
        return (int)($result[0]['n'] ?? 0);
    }

    public function reports(?array $forumIds, bool $handled, int $limit, int $offset): array {
        $reports = $this->db->aggregate('rb_reports', [
            ...$this->reportPipeline($forumIds, $handled),
            ['$sort'=>['id'=>-1]], ['$skip'=>$offset], ['$limit'=>$limit],
        ]);
        $members = $this->byId('rb_members', array_merge(array_column($reports, 'reporter_id'), array_column($reports, 'handled_by')), ['username'=>1]);
        $rows = [];
        foreach ($reports as $r) {
            $reporter = $members[(int)$r['reporter_id']] ?? null;
            if (!$reporter) continue;
            $handler = $r['handled_by'] === null ? null : ($members[(int)$r['handled_by']] ?? null);
            $rows[] = ['id'=>$r['id'], 'post_id'=>$r['post_id'], 'reporter_id'=>$r['reporter_id'], 'handled_by'=>$r['handled_by'],
                'reason'=>$r['reason'], 'created_at'=>$r['created_at'], 'handled_at'=>$r['handled_at'],
                'topic_id'=>$r['p']['topic_id'], 'title'=>$r['t']['title'], 'reporter'=>$reporter['username'], 'handler'=>$handler['username'] ?? null];
        }
        return $rows;
    }

    public function topicAndPostCounts(): array {
        return ['topics'=>$this->db->count('rb_topics'), 'posts'=>$this->db->count('rb_posts')];
    }

    public function categories(): array {
        return $this->db->find('rb_categories', [], ['projection'=>['id'=>1,'title'=>1,'position'=>1], 'sort'=>['position'=>1,'id'=>1]]);
    }

    public function forums(): array {
        return $this->db->find('rb_forums', [], ['projection'=>['id'=>1,'category_id'=>1,'title'=>1,'description'=>1,'position'=>1], 'sort'=>['position'=>1,'id'=>1]]);
    }

    public function actionLogCount(): int {
        return $this->db->count('rb_admin_log');
    }

    public function actionLog(int $limit, int $offset): array {
        $entries = $this->db->find('rb_admin_log', [], ['sort'=>['id'=>-1], 'skip'=>$offset, 'limit'=>$limit]);
        $members = $this->byId('rb_members', array_column($entries, 'actor_id'), ['username'=>1]);
        $rows = [];
        foreach ($entries as $entry) {
            $member = $members[(int)$entry['actor_id']] ?? null;
            if ($member) $rows[] = ['detail'=>$entry['detail'], 'created_at'=>$entry['created_at'], 'actor_id'=>$entry['actor_id'], 'username'=>$member['username']];
        }
        return $rows;
    }

    public function createCategory(string $title, int $position): int {
        return $this->db->insert('rb_categories', ['title'=>$title, 'position'=>$position]);
    }

    public function categoryExists(int $categoryId, bool $lock = false): bool {
        if ($lock) $this->db->lock('rb_categories', ['id'=>$categoryId]);
        return $this->db->exists('rb_categories', ['id'=>$categoryId]);
    }

    public function updateCategory(int $categoryId, string $title, int $position): void {
        $this->db->update('rb_categories', ['id'=>$categoryId], ['$set'=>['title'=>$title, 'position'=>$position]]);
    }

    public function createForum(int $categoryId, string $title, string $description, int $position): int {
        return $this->db->insert('rb_forums', ['category_id'=>$categoryId, 'title'=>$title, 'description'=>$description, 'position'=>$position]);
    }

    public function updateForum(int $forumId, int $categoryId, string $title, string $description, int $position): void {
        $this->db->update('rb_forums', ['id'=>$forumId], ['$set'=>['category_id'=>$categoryId, 'title'=>$title, 'description'=>$description, 'position'=>$position]]);
    }

    public function recordSpamEvent(string $username, string $reason): void {
        $this->db->insert('rb_spam_events', ['username'=>$username, 'reason'=>$reason, 'created_at'=>MongoAdapter::now()]);
    }

    public function spamEvents(int $limit): array {
        $events = $this->db->find('rb_spam_events', [], ['sort'=>['id'=>-1], 'limit'=>$limit]);
        $ids = [];
        foreach (array_unique(array_column($events, 'username')) as $name) {
            $ids[$name] = $this->db->findOne('rb_members', ['username'=>$name], ['projection'=>['id'=>1], 'collation'=>MongoAdapter::CI])['id'] ?? null;
        }
        return array_map(static fn($e) => ['username'=>$e['username'], 'reason'=>$e['reason'], 'created_at'=>$e['created_at'], 'member_id'=>$ids[$e['username']] ?? null], $events);
    }

    private function handled(?bool $handled): array {
        return $handled === null ? [] : ['handled_at'=>$handled ? ['$ne'=>null] : null];
    }

    /** Signalements joints à leur message et à leur sujet, éventuellement limités à certaines rubriques. */
    private function reportPipeline(?array $forumIds, ?bool $handled): array {
        $pipeline = [
            ['$match'=>$this->handled($handled)],
            ['$lookup'=>['from'=>'rb_posts', 'localField'=>'post_id', 'foreignField'=>'_id', 'as'=>'p']],
            ['$unwind'=>'$p'],
            ['$lookup'=>['from'=>'rb_topics', 'localField'=>'p.topic_id', 'foreignField'=>'_id', 'as'=>'t']],
            ['$unwind'=>'$t'],
        ];
        if ($forumIds !== null) $pipeline[] = ['$match'=>['t.forum_id'=>['$in'=>MongoAdapter::ids($forumIds)]]];
        return $pipeline;
    }
}

final class MongoTopicListRepository implements TopicListRepository {
    use MongoLookups;

    public function __construct(private MongoAdapter $db) {}

    public function count(array $filter, array $allowedForumIds, int $memberId, int $globalSeen, array $topicReads): int {
        $match = $this->match($filter, $allowedForumIds, $memberId, $globalSeen, $topicReads);
        return $match === null ? 0 : $this->db->count('rb_topics', $match);
    }

    public function page(array $filter, array $allowedForumIds, int $memberId, int $globalSeen, array $topicReads, int $limit, int $offset): array {
        $match = $this->match($filter, $allowedForumIds, $memberId, $globalSeen, $topicReads);
        if ($match === null) return [];
        // Ordre de la version SQL : épinglés, puis importants, puis dernier message le plus récent.
        $topics = $this->db->aggregate('rb_topics', [
            ['$match'=>$match],
            ['$lookup'=>['from'=>'rb_posts', 'localField'=>'_id', 'foreignField'=>'topic_id', 'as'=>'s',
                'pipeline'=>[['$group'=>['_id'=>null, 'n'=>['$sum'=>1], 'last'=>['$max'=>'$id']]]]]],
            ['$unwind'=>'$s'],
            ['$lookup'=>['from'=>'rb_v3_meta', 'localField'=>'_id', 'foreignField'=>'owner_id', 'as'=>'v',
                'pipeline'=>[['$match'=>['kind'=>'topic']], ['$project'=>['important'=>1]]]]],
            ['$addFields'=>['_important'=>['$cond'=>[['$eq'=>[['$first'=>'$v.important'], true]], 1, 0]]]],
            ['$sort'=>['pinned'=>-1, '_important'=>-1, 's.last'=>-1]],
            ['$skip'=>$offset],
            ['$limit'=>$limit],
            ['$project'=>['_id'=>0, 'id'=>1, 'title'=>1, 'pinned'=>1, 'locked'=>1, 'forum_id'=>1, 'member_id'=>1, 'n'=>'$s.n', 'last'=>'$s.last']],
        ]);
        if (!$topics) return [];
        $forums = $this->byId('rb_forums', array_column($topics, 'forum_id'), ['title'=>1]);
        $lastPosts = $this->byId('rb_posts', array_column($topics, 'last'), ['member_id'=>1,'created_at'=>1]);
        $members = $this->byId('rb_members', array_merge(array_column($topics, 'member_id'), array_column($lastPosts, 'member_id')), ['username'=>1]);
        $reads = $memberId > 0 ? $this->reads($memberId, array_column($topics, 'id')) : array_map('intval', $topicReads);
        $rows = [];
        foreach ($topics as $t) {
            $last = $lastPosts[(int)$t['last']] ?? null;
            $author = $members[(int)$t['member_id']] ?? null;
            $lastAuthor = $last ? ($members[(int)$last['member_id']] ?? null) : null;
            $forum = $forums[(int)$t['forum_id']] ?? null;
            if (!$last || !$author || !$lastAuthor || !$forum) continue;
            $seen = max(0, $globalSeen, (int)($reads[(int)$t['id']] ?? 0));
            $rows[] = ['id'=>$t['id'], 'title'=>$t['title'], 'pinned'=>$t['pinned'], 'locked'=>$t['locked'], 'forum_id'=>$t['forum_id'],
                'forum_title'=>$forum['title'], 'author'=>$author['username'], 'author_id'=>$author['id'], 'replies'=>(int)$t['n'] - 1,
                'unread'=>(int)$t['last'] > $seen ? 1 : 0, 'last_at'=>$last['created_at'], 'last_name'=>$lastAuthor['username'], 'last_member_id'=>$lastAuthor['id']];
        }
        return $rows;
    }

    /** Filtre MongoDB des sujets, ou null quand aucun sujet ne peut correspondre. */
    private function match(array $filter, array $allowedForumIds, int $memberId, int $globalSeen, array $topicReads): ?array {
        $allowed = MongoAdapter::ids($allowedForumIds);
        if (!$allowed) return null;
        $conditions = [['forum_id'=>['$in'=>$allowed]]];
        switch ($filter['mode'] ?? '') {
            case 'following':
                $conditions[] = ['id'=>['$in'=>$this->db->column('rb_follows', 'topic_id', ['member_id'=>(int)($filter['member_id'] ?? 0)])]];
                break;
            case 'forum':
                $conditions[] = ['forum_id'=>(int)($filter['id'] ?? 0)];
                break;
            case 'member':
                $conditions[] = ['member_id'=>(int)($filter['id'] ?? 0)];
                break;
            case 'search':
                $regex = MongoAdapter::likeRegex((string)($filter['pattern'] ?? ''));
                $conditions[] = ['$or'=>[['title'=>$regex], ['id'=>['$in'=>$this->postTopics(['body'=>$regex])]]]];
                break;
            case 'advanced':
                $advanced = $this->advanced($filter, $memberId, $globalSeen, $topicReads);
                if ($advanced === null) return null;
                array_push($conditions, ...$advanced);
                break;
            default:
                throw new InvalidArgumentException('Filtre de sujets inconnu.');
        }
        return ['$and'=>$conditions];
    }

    private function advanced(array $filter, int $memberId, int $globalSeen, array $topicReads): ?array {
        $conditions = [];
        $query = (string)($filter['query'] ?? '');
        if ($query !== '') {
            $like = MongoAdapter::likeRegex('%' . strtr($query, ['!'=>'!!', '%'=>'!%', '_'=>'!_']) . '%');
            $ids = array_merge($this->postTopics(['body'=>$like]), $this->db->column('rb_topics', 'id', ['title'=>$like]));
            // Recherche plein texte par mots, comme MATCH … AGAINST sous MySQL, en plus de la recherche de sous-chaîne.
            $words = trim(preg_replace('/[\s"\-]+/u', ' ', $query));
            if ($words !== '') {
                $ids = array_merge($ids, $this->db->column('rb_topics', 'id', ['$text'=>['$search'=>$words]]), $this->postTopics(['$text'=>['$search'=>$words]]));
            }
            $conditions[] = ['id'=>['$in'=>array_values(array_unique($ids))]];
        }
        $author = (string)($filter['author'] ?? '');
        if ($author !== '') {
            $member = $this->db->findOne('rb_members', ['username'=>$author], ['projection'=>['id'=>1], 'collation'=>MongoAdapter::CI]);
            $conditions[] = ['id'=>['$in'=>$member ? $this->postTopics(['member_id'=>(int)$member['id']]) : []]];
        }
        $forumId = (int)($filter['forum_id'] ?? 0);
        if ($forumId > 0) $conditions[] = ['forum_id'=>$forumId];
        $since = (string)($filter['since'] ?? '');
        if ($since !== '') $conditions[] = ['id'=>['$in'=>$this->postTopics(['created_at'=>['$gte'=>$since]])]];
        if (!empty($filter['unread'])) $conditions[] = ['id'=>['$in'=>$this->unreadTopicIds([], $memberId, $globalSeen, $topicReads)]];
        return $conditions ?: null;
    }

    /** Sujets dont au moins un message correspond au filtre. */
    private function postTopics(array $filter): array {
        // $text n’est accepté qu’en première étape d’une agrégation ou dans un find, pas dans distinct.
        return array_map(static fn($row) => (int)$row['_id'], $this->db->aggregate('rb_posts', [
            ['$match'=>$filter],
            ['$group'=>['_id'=>'$topic_id']],
        ]));
    }
}
