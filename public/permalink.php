<?php
declare(strict_types=1);
require_once dirname(__DIR__).'/app/bootstrap.php';
securityHeaders();
$id=filter_var($_GET['id']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
if(!$id){http_response_code(404);exit;}
// Le lien lisible ouvre le même client que l’index. La balise base maintient les chemins des ressources et de l’API après réécriture de l’URL.
$base=rtrim(str_replace('\\','/',dirname($_SERVER['SCRIPT_NAME'])),'/');
$kind=($_GET['section']??'')==='forum'?'forum':'topic';
header('Content-Type: text/html; charset=utf-8');
$html=file_get_contents(__DIR__.'/index.html');
$html=str_replace('<html lang="fr">','<html lang="fr" data-start="'.$kind.'/'.$id.'">',$html);
echo str_replace('<head>','<head><base href="'.htmlspecialchars($base.'/',ENT_QUOTES,'UTF-8').'">',$html);
