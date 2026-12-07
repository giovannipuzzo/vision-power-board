<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli')exit(1);
$root=dirname(__DIR__);
try{
    $files=new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root,FilesystemIterator::SKIP_DOTS));
    foreach($files as $file){
        if($file->getExtension()!=='php')continue;
        $output=[];$exit=0;exec(escapeshellarg(PHP_BINARY).' -l '.escapeshellarg($file->getPathname()),$output,$exit);
        if($exit!==0)throw new RuntimeException(implode("\n",$output));
    }
    foreach(['bootstrap','setup','community','boards','suite','suite_actions','suite_views','challenge','presence'] as $name)require $root.'/app/'.$name.'.php';
    $db=connection(configuration());$_SESSION=[];$_GET=[];
    if(!installed($db)||!settingsRepository($db)->has('suite_v3'))throw new RuntimeException('Installez ou mettez à jour le forum avant ce diagnostic.');
    $presence=presenceRepository($db);
    $home=boardHome($db,null);
    $_GET=['q'=>'discussion'];advancedTopics($db,null);
    foreach(['calendar','online','hub'] as $tab){$_GET=['tab'=>$tab];suiteView($db,null,$presence);}
    $admin=accountRepository($db)->firstAdministrator();
    if(!$admin)throw new RuntimeException('Compte administrateur absent.');
    foreach(['profile','inbox','notices','bookmarks','rules','security','appearance','data'] as $tab){$_GET=['tab'=>$tab];suiteView($db,$admin,$presence);}
    foreach(['dashboard','forums','people','reports','log'] as $tab){$_GET=['tab'=>$tab];controlPanel($db,$admin);}
    $cap=base64_decode(captchaPng('12345'));if(substr($cap,0,8)!=="\x89PNG\r\n\x1a\n")throw new RuntimeException('Rendu du CAPTCHA invalide.');
    echo "Syntaxe PHP, connexion à la base de données, migrations, recherche plein texte, CAPTCHA et lectures publiques, membres et administrateur : OK.\n";
    echo count($home['forums'])." rubriques visibles pour un invité. Aucune publication créée.\n";
}catch(Throwable $e){fwrite(STDERR,"Diagnostic : ".$e->getMessage()."\n");exit(1);}
