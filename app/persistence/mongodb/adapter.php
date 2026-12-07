<?php
declare(strict_types=1);

/**
 * Accès MongoDB partagé par les dépôts Mongo*.
 *
 * Les collections portent le nom des tables SQL (rb_members, rb_posts…) et leurs documents les mêmes champs.
 * Les tables à clé « id » gardent un identifiant entier, tiré de rb_counters, recopié dans _id.
 * Les dates sont des chaînes UTC « AAAA-MM-JJ HH:MM:SS », comme celles que renvoient MySQL et PostgreSQL.
 * Seule rb_live_sessions.last_seen est une date BSON, pour la précision à la microseconde.
 */
final class MongoAdapter {
    /** Comparaison sans casse, équivalente à lower() sous PostgreSQL et à utf8mb4_unicode_ci pour les noms. */
    public const CI = ['locale'=>'fr', 'strength'=>2];

    /**
     * Description des collections : id (identifiant entier), unique (clés composées ou insensibles à la casse),
     * index (recherches fréquentes) et text (recherche plein texte).
     */
    public const TABLES = [
        'rb_settings'     => ['id'=>false, 'unique'=>[[['name'=>1]]]],
        'rb_members'      => ['id'=>true,  'unique'=>[[['username'=>1], self::CI]], 'index'=>[['role'=>1,'id'=>1]]],
        'rb_categories'   => ['id'=>true,  'unique'=>[[['title'=>1], self::CI]]],
        'rb_forums'       => ['id'=>true,  'unique'=>[[['category_id'=>1,'title'=>1], self::CI]]],
        'rb_topics'       => ['id'=>true,  'index'=>[['forum_id'=>1,'pinned'=>1,'id'=>1], ['member_id'=>1]], 'text'=>'title'],
        'rb_posts'        => ['id'=>true,  'index'=>[['topic_id'=>1,'id'=>1], ['member_id'=>1], ['created_at'=>1]], 'text'=>'body'],
        'rb_reads'        => ['id'=>false, 'unique'=>[[['member_id'=>1,'topic_id'=>1]]], 'index'=>[['topic_id'=>1]]],
        'rb_limits'       => ['id'=>false, 'unique'=>[[['bucket'=>1]]], 'index'=>[['started'=>1]]],
        'rb_follows'      => ['id'=>false, 'unique'=>[[['member_id'=>1,'topic_id'=>1]]], 'index'=>[['topic_id'=>1]]],
        'rb_reports'      => ['id'=>true,  'unique'=>[[['post_id'=>1,'reporter_id'=>1]]], 'index'=>[['handled_at'=>1,'id'=>1]]],
        'rb_admin_log'    => ['id'=>true],
        'rb_poll_options' => ['id'=>true,  'index'=>[['topic_id'=>1,'id'=>1]]],
        'rb_votes'        => ['id'=>false, 'unique'=>[[['topic_id'=>1,'member_id'=>1]]]],
        'rb_v3_meta'      => ['id'=>false, 'unique'=>[[['kind'=>1,'owner_id'=>1]]], 'index'=>[['kind'=>1,'important'=>1]]],
        'rb_files'        => ['id'=>true,  'index'=>[['post_id'=>1]]],
        'rb_pm'           => ['id'=>true,  'index'=>[['recipient'=>1,'sender'=>1,'id'=>1], ['sender'=>1,'recipient'=>1,'id'=>1]]],
        'rb_star'         => ['id'=>false, 'unique'=>[[['member_id'=>1,'post_id'=>1]]], 'index'=>[['post_id'=>1]]],
        'rb_karma'        => ['id'=>false, 'unique'=>[[['member_id'=>1,'post_id'=>1]]], 'index'=>[['post_id'=>1]]],
        'rb_notices'      => ['id'=>true,  'index'=>[['member_id'=>1,'id'=>1], ['topic_id'=>1]]],
        'rb_events3'      => ['id'=>true,  'index'=>[['event_date'=>1]]],
        'rb_presence'     => ['id'=>false, 'unique'=>[[['member_id'=>1]]], 'index'=>[['last_seen'=>1]]],
        'rb_live_sessions'=> ['id'=>false, 'unique'=>[[['member_id'=>1,'session_key'=>1]]], 'index'=>[['last_seen'=>1], ['page_kind'=>1,'page_id'=>1]]],
        'rb_shadow'       => ['id'=>false, 'unique'=>[[['forum_id'=>1,'topic_id'=>1]]], 'index'=>[['topic_id'=>1]]],
        'rb_outbox'       => ['id'=>true,  'index'=>[['sent_at'=>1,'id'=>1]]],
        'rb_spam_events'  => ['id'=>true],
    ];

    private \MongoDB\Client $client;
    private \MongoDB\Database $database;
    private ?\MongoDB\Driver\Session $session = null;
    private bool $initialized = false;

    public function __construct(string $uri, private string $databaseName, array $uriOptions = []) {
        if (!extension_loaded('mongodb') || !class_exists(\MongoDB\Client::class)) {
            problem(503, 'Installez l’extension PHP mongodb et les dépendances Composer (composer install).');
        }
        $this->client = new \MongoDB\Client($uri, $uriOptions + ['serverSelectionTimeoutMS'=>5000], [
            'typeMap'=>['root'=>'array', 'document'=>'array', 'array'=>'array'],
        ]);
        $this->database = $this->client->selectDatabase($databaseName);
    }

    /** RB_MONGODB_URI peut tout décrire ; sinon l’adresse est construite à partir de RB_HOST, RB_PORT, RB_USER et RB_PASSWORD. */
    public static function fromConfig(array $cfg): self {
        $uri = trim((string)($cfg['mongodb_uri'] ?? ''));
        $options = [];
        if ($uri === '') {
            $uri = sprintf('mongodb://%s:%d/', $cfg['host'], (int)$cfg['port']);
            if ((string)$cfg['user'] !== '') {
                $options = ['username'=>(string)$cfg['user'], 'password'=>(string)$cfg['password'], 'authSource'=>(string)$cfg['database']];
            }
            // Le forum parle directement au membre principal du jeu de réplicas créé par Docker.
            $options['directConnection'] = true;
        }
        try {
            $adapter = new self($uri, (string)$cfg['database'], $options);
            $adapter->database->command(['ping'=>1]);
            return $adapter;
        } catch (\MongoDB\Driver\Exception\Exception $e) {
            problem(503, 'Connexion à mongodb impossible. Vérifiez le service, la base de données et les identifiants dans config/config.php ou dans .env.');
        }
    }

    public function databaseName(): string { return $this->databaseName; }

    public function collection(string $name): \MongoDB\Collection {
        return $this->database->selectCollection($name);
    }

    /** Ajoute la session de la transaction en cours aux options d’une opération. */
    public function options(array $extra = []): array {
        if ($this->session) $extra['session'] = $this->session;
        return $extra;
    }

    public static function now(): string { return gmdate('Y-m-d H:i:s'); }

    // ----- Lectures -------------------------------------------------------------------------------------------

    /** Documents sans les champs techniques (_id, _lock), dans l’ordre demandé. */
    public function find(string $collection, array $filter = [], array $options = []): array {
        $rows = [];
        foreach ($this->collection($collection)->find($filter, $this->options($options)) as $row) $rows[] = self::clean($row);
        return $rows;
    }

    public function findOne(string $collection, array $filter, array $options = []): ?array {
        $row = $this->collection($collection)->findOne($filter, $this->options($options));
        return $row === null ? null : self::clean($row);
    }

    /** Valeurs entières d’un champ, dans l’ordre demandé. */
    public function column(string $collection, string $field, array $filter = [], array $options = []): array {
        $options['projection'] = [$field=>1, '_id'=>0];
        return array_map(static fn($row) => (int)($row[$field] ?? 0), $this->find($collection, $filter, $options));
    }

    public function count(string $collection, array $filter = [], array $options = []): int {
        return $this->collection($collection)->countDocuments($filter, $this->options($options));
    }

    public function exists(string $collection, array $filter, array $options = []): bool {
        return $this->findOne($collection, $filter, ['projection'=>['_id'=>1]] + $options) !== null;
    }

    public function aggregate(string $collection, array $pipeline, array $options = []): array {
        return iterator_to_array($this->collection($collection)->aggregate($pipeline, $this->options($options)), false);
    }

    /** Plus grande valeur d’un champ entier, 0 pour une collection vide. */
    public function max(string $collection, string $field, array $filter = []): int {
        $row = $this->findOne($collection, $filter, ['sort'=>[$field=>-1], 'projection'=>[$field=>1]]);
        return (int)($row[$field] ?? 0);
    }

    // ----- Écritures ------------------------------------------------------------------------------------------

    /** Insère un document et renvoie son identifiant entier, ou 0 pour une collection sans identifiant. */
    public function insert(string $collection, array $document): int {
        $id = 0;
        if (self::TABLES[$collection]['id'] ?? false) {
            $id = isset($document['id']) ? (int)$document['id'] : $this->nextId($collection);
            $document = ['_id'=>$id, 'id'=>$id] + $document;
        }
        $this->collection($collection)->insertOne($document, $this->options());
        return $id;
    }

    public function update(string $collection, array $filter, array $update, array $options = []): int {
        return $this->collection($collection)->updateMany($filter, $update, $this->options($options))->getModifiedCount() ?? 0;
    }

    public function updateOne(string $collection, array $filter, array $update, array $options = []): \MongoDB\UpdateResult {
        return $this->collection($collection)->updateOne($filter, $update, $this->options($options));
    }

    public function delete(string $collection, array $filter): int {
        return $this->collection($collection)->deleteMany($filter, $this->options())->getDeletedCount() ?? 0;
    }

    /**
     * Équivalent de SELECT … FOR UPDATE : une écriture dans la transaction rend le document indisponible
     * pour les autres transactions jusqu’au commit, qui reçoivent alors une erreur de conflit transitoire.
     */
    public function lock(string $collection, array $filter): void {
        if ($this->session) $this->collection($collection)->updateMany($filter, ['$inc'=>['_lock'=>1]], $this->options());
    }

    /**
     * Les identifiants sont distribués hors transaction, comme AUTO_INCREMENT et les séquences SQL :
     * deux transactions simultanées n’entrent jamais en conflit sur le compteur.
     */
    public function nextId(string $collection): int {
        $counter = $this->collection('rb_counters')->findOneAndUpdate(
            ['_id'=>$collection], ['$inc'=>['value'=>1]],
            ['upsert'=>true, 'returnDocument'=>\MongoDB\Operation\FindOneAndUpdate::RETURN_DOCUMENT_AFTER]
        );
        return (int)$counter['value'];
    }

    /** Place le compteur au-dessus des identifiants importés (restauration, migration depuis SQL). */
    public function raiseCounter(string $collection, int $atLeast): void {
        $this->collection('rb_counters')->updateOne(['_id'=>$collection], ['$max'=>['value'=>$atLeast]], ['upsert'=>true]);
    }

    /** Crée les collections et leurs index. L’opération est idempotente. */
    public function initialize(): void {
        if ($this->initialized) return;
        $existing = [];
        foreach ($this->database->listCollectionNames() as $name) $existing[$name] = true;
        foreach (self::TABLES as $name=>$spec) {
            if (!isset($existing[$name])) $this->database->createCollection($name);
            $collection = $this->collection($name);
            foreach ($spec['unique'] ?? [] as $unique) {
                $options = ['unique'=>true];
                if (isset($unique[1])) $options['collation'] = $unique[1];
                $collection->createIndex($unique[0], $options);
            }
            foreach ($spec['index'] ?? [] as $keys) $collection->createIndex($keys);
            if (isset($spec['text'])) {
                $collection->createIndex([$spec['text']=>'text'], ['default_language'=>'none', 'name'=>'rb_ft_'.$spec['text']]);
            }
        }
        if (!isset($existing['rb_counters'])) $this->database->createCollection('rb_counters');
        if (!isset($existing['rb_locks'])) $this->database->createCollection('rb_locks');
        $this->initialized = true;
    }

    /** Supprime toutes les collections du forum (restauration dans une base à remettre à zéro). */
    public function dropAll(): void {
        foreach (array_merge(array_keys(self::TABLES), ['rb_counters','rb_locks']) as $name) $this->collection($name)->drop();
        $this->initialized = false;
    }

    // ----- Verrous applicatifs (équivalents de GET_LOCK et pg_advisory_lock) --------------------------------

    private array $locks = [];

    public function acquireLock(string $name, int $seconds): bool {
        $token = bin2hex(random_bytes(12));
        $deadline = microtime(true) + $seconds;
        $locks = $this->collection('rb_locks');
        do {
            $expires = new \MongoDB\BSON\UTCDateTime((int)((microtime(true) + 300) * 1000));
            $now = new \MongoDB\BSON\UTCDateTime((int)(microtime(true) * 1000));
            try {
                // Reprend un verrou abandonné (processus interrompu) après cinq minutes.
                $result = $locks->updateOne(
                    ['_id'=>$name, '$or'=>[['expires'=>['$lt'=>$now]], ['owner'=>$token]]],
                    ['$set'=>['owner'=>$token, 'expires'=>$expires]], ['upsert'=>true]
                );
                if ($result->getUpsertedCount() || $result->getModifiedCount()) {
                    $this->locks[$name] = $token;
                    return true;
                }
            } catch (\MongoDB\Driver\Exception\Exception $e) {
                if (!duplicateKey($e)) throw $e;
            }
            if (microtime(true) >= $deadline) return false;
            usleep(100000);
        } while (true);
    }

    public function releaseLock(string $name): void {
        if (!isset($this->locks[$name])) return;
        $this->collection('rb_locks')->deleteOne(['_id'=>$name, 'owner'=>$this->locks[$name]]);
        unset($this->locks[$name]);
    }

    // ----- Transactions, avec la même interface que PDO ------------------------------------------------------

    public function beginTransaction(): bool {
        if ($this->session) throw new LogicException('Une transaction MongoDB est déjà ouverte.');
        $this->session = $this->client->startSession();
        $this->session->startTransaction([
            'readConcern'=>new \MongoDB\Driver\ReadConcern(\MongoDB\Driver\ReadConcern::SNAPSHOT),
            'writeConcern'=>new \MongoDB\Driver\WriteConcern(\MongoDB\Driver\WriteConcern::MAJORITY),
        ]);
        return true;
    }

    public function commit(): bool {
        if (!$this->session) throw new LogicException('Aucune transaction MongoDB à valider.');
        try { $this->session->commitTransaction(); }
        finally { $this->session->endSession(); $this->session = null; }
        $callbacks = $this->afterCommit;
        $this->afterCommit = [];
        foreach ($callbacks as $callback) $callback();
        return true;
    }

    public function rollBack(): bool {
        $this->afterCommit = [];
        if (!$this->session) return false;
        try { if ($this->session->isInTransaction()) $this->session->abortTransaction(); }
        finally { $this->session->endSession(); $this->session = null; }
        return true;
    }

    private array $afterCommit = [];

    /** Exécute l’action après la validation de la transaction en cours, ou tout de suite hors transaction. */
    public function afterCommit(callable $callback): void {
        if ($this->session) $this->afterCommit[] = $callback;
        else $callback();
    }

    public function inTransaction(): bool { return $this->session !== null; }

    /** Session de lecture qui voit toute la base au même instant, pour les sauvegardes. */
    public function snapshotSession(): \MongoDB\Driver\Session {
        return $this->client->startSession(['snapshot'=>true]);
    }

    // ----- Outils --------------------------------------------------------------------------------------------

    public static function clean(array $row): array {
        unset($row['_id'], $row['_lock']);
        return $row;
    }

    /** Traduit un motif LIKE (avec ! comme caractère d’échappement) en expression régulière ancrée, sans casse. */
    public static function likeRegex(string $pattern): \MongoDB\BSON\Regex {
        $regex = '';
        $escape = false;
        foreach (preg_split('//u', $pattern, -1, PREG_SPLIT_NO_EMPTY) as $char) {
            if ($escape) { $regex .= preg_quote($char, '/'); $escape = false; continue; }
            if ($char === '!') { $escape = true; continue; }
            $regex .= $char === '%' ? '.*' : ($char === '_' ? '.' : preg_quote($char, '/'));
        }
        if ($escape) $regex .= '!';
        return new \MongoDB\BSON\Regex('^' . $regex . '$', 'is');
    }

    /** Liste d’entiers positifs et distincts, pour les filtres $in. */
    public static function ids(array $values): array {
        return array_values(array_unique(array_filter(array_map('intval', $values), static fn($id) => $id > 0)));
    }
}
