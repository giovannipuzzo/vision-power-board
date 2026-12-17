<?php
declare(strict_types=1);

$composerAutoload=dirname(__DIR__).'/vendor/autoload.php';
if(is_file($composerAutoload))require_once $composerAutoload;
require_once __DIR__ . '/persistence/mongodb/adapter.php';
require_once __DIR__ . '/database.php';
// Interfaces et implémentations PDO, puis implémentations MongoDB et choix de l’implémentation.
foreach (['accounts','metadata','presence','board_index','board_home','forum_catalog','publication','community',
          'member_services','administration','attachments','topic_list','topic_page','moderation','feeds','platform'] as $module) {
    require_once __DIR__ . "/persistence/$module.php";
}
foreach (glob(__DIR__ . '/persistence/mongodb/*.php') ?: [] as $mongoModule) require_once $mongoModule;
require_once __DIR__ . '/persistence/factories.php';

final class BoardError extends RuntimeException {}

function problem(int $status, string $message): never {
    throw new BoardError($message, $status);
}

// Les variables RB_* ont priorité sur config/config.php, puis viennent les valeurs par défaut.
function configuration(): array {
    $file = dirname(__DIR__) . '/config/config.php';
    $local = is_file($file) ? require $file : [];
    $defaults = ['driver'=>'mysql', 'host'=>'127.0.0.1', 'port'=>null, 'database'=>'retroboard', 'user'=>'retroboard', 'password'=>'', 'mongodb_uri'=>'', 'install_key'=>'', 'timezone'=>'Europe/Brussels'];
    foreach ($defaults as $key => $default) {
        $env = getenv('RB_' . strtoupper($key));
        $defaults[$key] = $env !== false ? $env : ($local[$key] ?? $default);
    }
    $defaults['driver'] = strtolower((string)$defaults['driver']);
    if ($defaults['driver'] === 'postgresql') $defaults['driver'] = 'pgsql';
    if ($defaults['driver'] === 'mongo') $defaults['driver'] = 'mongodb';
    if (!in_array($defaults['driver'], ['mysql','mariadb','pgsql','mongodb'], true)) {
        problem(503, 'Moteur de base de données inconnu. Choisissez mysql, mariadb, pgsql ou mongodb.');
    }
    $defaults['port'] ??= ['pgsql'=>5432, 'mongodb'=>27017][$defaults['driver']] ?? 3306;
    return $defaults;
}

// Derrière un serveur intermédiaire (Nginx, Caddy, Traefik…), REMOTE_ADDR est l’adresse de cet intermédiaire.
// Les en-têtes X-Forwarded-* ne sont crus que si la requête vient d’une adresse listée dans RB_TRUSTED_PROXIES.
function trustedProxy(): bool {
    $remote = $_SERVER['REMOTE_ADDR'] ?? '';
    $packed = @inet_pton($remote);
    if ($packed === false) return false;
    foreach (preg_split('/[\s,]+/', (string)getenv('RB_TRUSTED_PROXIES'), -1, PREG_SPLIT_NO_EMPTY) as $proxy) {
        if ($proxy === '*' || @inet_pton($proxy) === $packed) return true;
    }
    return false;
}
// Adresse du visiteur : la plus à droite de X-Forwarded-For qui n’est pas un intermédiaire de confiance.
function clientIp(): string {
    $remote = $_SERVER['REMOTE_ADDR'] ?? 'local';
    if (!trustedProxy()) return $remote;
    $trusted = preg_split('/[\s,]+/', (string)getenv('RB_TRUSTED_PROXIES'), -1, PREG_SPLIT_NO_EMPTY);
    $chain = array_reverse(array_map('trim', explode(',', (string)($_SERVER['HTTP_X_FORWARDED_FOR'] ?? ''))));
    foreach ($chain as $ip) {
        if (filter_var($ip, FILTER_VALIDATE_IP) === false) break;
        if (!in_array($ip, $trusted, true) || in_array('*', $trusted, true)) return $ip;
    }
    return $remote;
}
// HTTPS direct, HTTPS signalé par un intermédiaire de confiance, ou adresse publique déclarée en https://.
function requestIsHttps(): bool {
    if (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') return true;
    if (trustedProxy() && strtolower((string)($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https') return true;
    return str_starts_with(strtolower((string)getenv('RB_PUBLIC_URL')), 'https://');
}
// En-têtes communs à toutes les réponses : interdiction d’afficher le forum dans un cadre et politique de contenu stricte.
function securityHeaders(): void {
    header("Content-Security-Policy: default-src 'self'; script-src 'self'; style-src 'self'; img-src 'self' data:; connect-src 'self'; object-src 'none'; base-uri 'self'; form-action 'self'; frame-ancestors 'none'");
    header('X-Frame-Options: DENY');
    header('X-Content-Type-Options: nosniff');
    header('Referrer-Policy: same-origin');
    if (requestIsHttps()) header('Strict-Transport-Security: max-age=31536000');
}

function connection(array $cfg): PDO|MongoAdapter {
    $engine = $cfg['driver'] ?? 'mysql';
    if ($engine === 'mongodb') return MongoAdapter::fromConfig($cfg);
    $pg = $engine === 'pgsql';
    $driver = $pg ? 'pgsql' : 'mysql';
    if (!in_array($driver, PDO::getAvailableDrivers(), true)) {
        problem(503, "Activez l’extension pdo_$driver dans PHP, puis rechargez cette page.");
    }
    $dsn = sprintf('%s:host=%s;port=%d;dbname=%s', $driver, $cfg['host'], $cfg['port'], $cfg['database']);
    if (!$pg) $dsn .= ';charset=utf8mb4';
    try {
        $db = new PDO($dsn, $cfg['user'], $cfg['password'], [
            PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_EMULATE_PREPARES=>false,
            PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,
        ]);
        if ($pg) {
            $db->exec("SET TIME ZONE 'UTC'");
            $db->exec("SET client_encoding TO 'UTF8'");
            $db->exec("SET standard_conforming_strings TO on");
        } else $db->exec("SET time_zone = '+00:00'");
        return $db;
    } catch (PDOException $e) {
        problem(503, "Connexion à $engine impossible. Vérifiez le service, la base de données et les identifiants dans config/config.php ou dans .env.");
    }
}

function sql(PDO $db, string $query, array $values = []): PDOStatement {
    $s = $db->prepare($query);
    $s->execute($values);
    return $s;
}
function one(PDO $db, string $query, array $values = []): ?array {
    return sql($db, $query, $values)->fetch() ?: null;
}
function countSql(PDO $db, string $query, array $values = []): int {
    return (int)sql($db, $query, $values)->fetchColumn();
}
function installed(PDO|MongoAdapter $db): bool {
    return settingsRepository($db)->has('installed');
}
function inputText(array $input, string $key, int $min, int $max, string $label): string {
    $v = $input[$key] ?? '';
    $value = is_string($v) ? trim(str_replace("\r\n", "\n", $v)) : '';
    $length = preg_match_all('/./us', $value);
    if ($length === false || $length < $min || $length > $max) {
        problem(422, "$label doit contenir entre $min et $max caractères.");
    }
    return $value;
}
function memberName(array $input): string {
    $name = inputText($input, 'username', 3, 32, 'Le pseudo');
    if (!preg_match('/^[\p{L}\p{N}][\p{L}\p{N}_. -]*$/u', $name)) {
        problem(422, 'Utilisez des lettres, des chiffres, des espaces ou les caractères point, tiret et soulignement pour le pseudo.');
    }
    return $name;
}
function newHash(array $input): string {
    $p = $input['password'] ?? '';
    if (!is_string($p) || str_contains($p, "\0") || preg_match_all('/./us', $p) < 10 || strlen($p) > 72) {
        problem(422, 'Choisissez un mot de passe d’au moins 10 caractères, dans la limite de 72 octets.');
    }
    return password_hash($p, PASSWORD_DEFAULT);
}
function loginMember(int $id): void {
    session_regenerate_id(true);
    $_SESSION = ['uid'=>$id, 'csrf'=>bin2hex(random_bytes(24))];
}
function needMember(?array $me): array {
    if (!$me) problem(401, 'Connectez-vous pour participer à la discussion.');
    return $me;
}
function needAdmin(?array $me): void {
    if ((needMember($me)['role'] ?? '') !== 'admin') problem(403, 'Cette commande est réservée à l’administration.');
}
function throttle(PDO|MongoAdapter $db, string $action, int $limit, int $seconds, string $subject): void {
    $now = time();
    $limits = rateLimitRepository($db);
    $hits = $limits->hit(hash('sha256', $action . '/' . $subject), $now, $now - $seconds);
    if (random_int(1,100) === 1) $limits->prune($now - 86400);
    if ($hits > $limit) problem(429, 'Trop de tentatives rapprochées. Réessayez dans quelques minutes.');
}
function pager(int $total, int $size = 15, ?int $targetPage = null): array {
    $pages = max(1, (int)ceil($total / $size));
    $requested = $targetPage ?? $_GET['page'] ?? 1;
    $page = $requested === 'last' ? $pages : max(1,min($pages,(int)$requested));
    return ['page'=>$page,'pages'=>$pages,'total'=>$total,'size'=>$size,'offset'=>($page-1)*$size];
}
function boundId($v): int {
    if (!is_scalar($v) || !ctype_digit((string)$v) || (int)$v < 1) problem(404, 'Élément introuvable.');
    return (int)$v;
}
// Avance le marqueur du sujet jusqu’au dernier message affiché. Une relecture d’une ancienne page ne doit pas le faire reculer.
function recordRead(PDO|MongoAdapter $db, ?array $me, int $tid, int $post): void {
    if ($me) {
        topicPageRepository($db)->recordRead((int)$me['id'], $tid, $post);
    } else {
        $_SESSION['read'][$tid] = max((int)($_SESSION['read'][$tid] ?? 0), $post);
        if (count($_SESSION['read']) > 500) $_SESSION['read'] = array_slice($_SESSION['read'], -500, null, true);
    }
}
