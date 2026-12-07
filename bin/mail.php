<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli')exit(1);
require dirname(__DIR__).'/app/bootstrap.php';
require dirname(__DIR__).'/app/mailer.php';
$db=connection(configuration());
$from=getenv('RB_MAIL_FROM')?:'';
if(!filter_var($from,FILTER_VALIDATE_EMAIL)||preg_match('/[\r\n]/',$from)){fwrite(STDERR,"Définissez RB_MAIL_FROM.\n");exit(1);}
// Un seul processus traite la file de cette base à la fois. Chaque tentative est comptabilisée avant l’appel au transport.
$lock=databaseLockName($db,'rb-mail-',28);
if(!acquireDatabaseLock($db,$lock,0))exit;
try{
    $queue=mailQueueRepository($db);$rows=$queue->due(50);
    foreach($rows as $job){
        $queue->markAttempt((int)$job['id']);
        try{deliverMail($from,$job['address'],$job['message']);
            $queue->markSent((int)$job['id']);}
        catch(Throwable $e){fwrite(STDERR,"Envoi #".$job['id']." différé : ".$e->getMessage()."\n");}
    }
}finally{releaseDatabaseLock($db,$lock);}
