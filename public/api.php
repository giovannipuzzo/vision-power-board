<?php
declare(strict_types=1);
// Point d’entrée HTTP. Les modules chargés ci-dessous partagent la connexion à la base (PDO ou MongoDB) et le membre de la session.
$started=hrtime(true);
require dirname(__DIR__).'/app/bootstrap.php';
require dirname(__DIR__).'/app/setup.php';
require dirname(__DIR__).'/app/boards.php';
require dirname(__DIR__).'/app/actions.php';
require dirname(__DIR__).'/app/community.php';
require dirname(__DIR__).'/app/suite.php';
require dirname(__DIR__).'/app/challenge.php';
require dirname(__DIR__).'/app/suite_actions.php';
require dirname(__DIR__).'/app/suite_views.php';
require dirname(__DIR__).'/app/backup.php';
require dirname(__DIR__).'/app/presence.php';

ini_set('display_errors','0');
ini_set('session.use_strict_mode','1');
ini_set('session.use_only_cookies','1');
session_name('retroboard_sid');
session_set_cookie_params(['httponly'=>true,'secure'=>!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS']!=='off','samesite'=>'Lax','path'=>rtrim(str_replace('\\','/',dirname($_SERVER['SCRIPT_NAME'])), '/').'/']);
session_start();
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
$_SESSION['csrf'] ??= bin2hex(random_bytes(24));
try {
    $cfg=configuration(); $db=connection($cfg);
    $presence=presenceRepository($db);
    $ready=installed($db);
    if ($ready) { upgradeCommunity($db); upgradeSuite($db); ipGuard($db); }
    $action=is_string($_GET['action'] ?? '') ? ($_GET['action'] ?? 'home') : 'home';
    $accounts=accountRepository($db);
    $getMe=fn()=>isset($_SESSION['uid']) ? $accounts->findForSession((int)$_SESSION['uid']) : null;
    $me=$ready ? ($action==='logout'?$getMe():vAccount($db,$getMe())) : null; $data=[];
    $method=$_SERVER['REQUEST_METHOD'];
    // Les écritures ordinaires et les mises à jour de présence passent par le même contrôle du jeton de session.
    if ($method==='POST') {
        if (!hash_equals($_SESSION['csrf'],$_SERVER['HTTP_X_CSRF_TOKEN'] ?? '')) problem(403,'Votre session a changé. Rechargez la page pour réessayer.');
        $limit=in_array($action,['create','reply','x_import'],true)?3000000:220000;
        $raw=file_get_contents('php://input',false,null,0,$limit+1);
        if (strlen($raw)>$limit) problem(413,'Le formulaire est trop volumineux.');
        $in=json_decode($raw,true);
        if (!is_array($in)) problem(400,'Formulaire invalide.');
        if (!$ready) {
            if ($action!=='install') problem(409,'Terminez d’abord l’installation du forum.');
            loginMember(installBoard($db,$cfg,$in)); $ready=true; upgradeSuite($db);
        } elseif($action==='presence'){
            $data=liveMembers($db,$presence,$me,$in,true);
        } else {
            $data=str_starts_with($action,'x_')?suiteWrite($db,$me,$action,$in):writeAction($db,$me,$action,$in,$accounts);
        }
        $me=vAccount($db,$getMe());
    } elseif ($method==='GET') {
        if ($ready) {
            if($action==='stream'){suiteStream($db,$me,$started);exit;}
            if(($_GET['page_footer']??'')==='1'&&!in_array($action,['home','category','presence'],true)){
                $footer=latestIndexTiming($db);
            }
            $data=$action==='presence'?liveMembers($db,$presence,$me,$_GET,false):($action==='plus'?suiteView($db,$me,$presence):readPage($db,$me,$action));
            if(isset($footer))$data+=$footer;
        }
    } else problem(405,'Méthode non prise en charge.');
    // Le rafraîchissement de présence est fréquent. Son contrat évite de retransmettre les métadonnées du forum.
    if($action==='presence'&&$ready){
        $response=['ok'=>true,'data'=>$data];
    }else{
        if ($me) unset($me['all_seen']);
        $response=['ok'=>true,'meta'=>['installed'=>$ready,'me'=>$me,'csrf'=>$_SESSION['csrf'],'timezone'=>$cfg['timezone']]+($ready?suiteMeta($db,$me):[]),'data'=>$data];
    }
    $json=json_encode($response,JSON_THROW_ON_ERROR);
} catch (Throwable $e) {
    if (isset($db) && $db->inTransaction()) $db->rollBack();
    $duplicate=duplicateKey($e);
    // MongoDB signale un conflit d’écriture entre deux transactions simultanées ; l’opération peut être relancée telle quelle.
    $conflict=!$duplicate && transientConflict($e);
    $status=$e instanceof BoardError ? $e->getCode() : ($duplicate||$conflict ? 409 : 500);
    $message=$e instanceof BoardError ? $e->getMessage() : ($duplicate ? 'Ce nom existe déjà. Choisissez un autre nom.' : ($conflict ? 'Une autre modification simultanée a eu lieu. Réessayez.' : 'Le forum n’a pas pu terminer cette opération.'));
    if ($status===500) error_log('Vision Power Board: '.$e->getMessage());
    http_response_code($status); $json=json_encode(['ok'=>false,'message'=>$message,'footer'=>$footer??null]);
}
header('Server-Timing: app;dur='.number_format((hrtime(true)-$started)/1e6,3,'.',''));
echo $json;
