<?php
declare(strict_types=1);
/** Returns after the configured mail transport accepts the message. */
function deliverMail(string $from,string $to,string $body):void {
    if(!filter_var($to,FILTER_VALIDATE_EMAIL)||preg_match('/[\r\n]/',$to.$from))throw new RuntimeException('Adresse invalide.');
    $host=getenv('RB_SMTP_HOST')?:'';
    if($host===''){
        if(!mail($to,'Vision Power Board',$body,['From'=>$from,'Content-Type'=>'text/plain; charset=UTF-8']))throw new RuntimeException('Transport mail() indisponible.');
        return;
    }
    $mode=getenv('RB_SMTP_MODE')?:'starttls';
    if(!in_array($mode,['starttls','tls'],true)||!preg_match('/^[a-z0-9.-]+$/iD',$host))throw new RuntimeException('Configuration SMTP invalide.');
    $port=(int)(getenv('RB_SMTP_PORT')?:($mode==='tls'?465:587));
    $ctx=stream_context_create(['ssl'=>['verify_peer'=>true,'verify_peer_name'=>true,'peer_name'=>$host]]);
    $s=stream_socket_client(($mode==='tls'?'tls':'tcp').'://'.$host.':'.$port,$errno,$msg,8,STREAM_CLIENT_CONNECT,$ctx);
    if(!$s)throw new RuntimeException('Connexion SMTP indisponible.');
    stream_set_timeout($s,8);
    $answer=function(array $ok)use($s):void{
        do{$line=fgets($s,2048);if($line===false||strlen($line)<4)throw new RuntimeException('Réponse SMTP incomplète.');}while($line[3]==='-');
        if(!in_array((int)substr($line,0,3),$ok,true))throw new RuntimeException('Réponse SMTP '.(int)substr($line,0,3));
    };
    $send=function(string $line,array $codes)use($s,$answer):void{if(fwrite($s,$line."\r\n")===false)throw new RuntimeException('Écriture SMTP impossible.');$answer($codes);};
    try{
        $answer([220]);$send('EHLO retroboard.local',[250]);
        if($mode==='starttls'){$send('STARTTLS',[220]);if(!stream_socket_enable_crypto($s,true,STREAM_CRYPTO_METHOD_TLS_CLIENT))throw new RuntimeException('TLS refusé.');$send('EHLO retroboard.local',[250]);}
        $user=getenv('RB_SMTP_USER')?:'';
        if($user!=='')$send('AUTH PLAIN '.base64_encode("\0".$user."\0".(getenv('RB_SMTP_PASSWORD')?:'')),[235]);
        $send('MAIL FROM:<'.$from.'>',[250]);$send('RCPT TO:<'.$to.'>',[250,251]);
        $send('DATA',[354]);
        $mime="From: ".$from."\r\nTo: ".$to."\r\nDate: ".date(DATE_RFC2822)."\r\nSubject: Vision Power Board\r\nMIME-Version: 1.0\r\nContent-Type: text/plain; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n".chunk_split(base64_encode($body),76,"\r\n").'.';
        $send($mime,[250]);fwrite($s,"QUIT\r\n");
    }finally{fclose($s);}
}
