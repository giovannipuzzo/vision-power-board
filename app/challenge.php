<?php
declare(strict_types=1);
function captchaPng(string $code):string {
    $digits=['111101101101111','010110010010111','111001111100111','111001111001111','101101111001001','111100111001111','111100111101111','111001010010010','111101111101111','111101111001111'];
    $w=116;$h=34;$img=array_fill(0,$h,array_fill(0,$w,248));
    for($i=0;$i<110;$i++)$img[random_int(0,$h-1)][random_int(0,$w-1)]=random_int(140,210);
    foreach(str_split($code) as $j=>$d){
        $shape=$digits[(int)$d];$oy=random_int(4,8);$ox=6+$j*21;
        for($a=0;$a<15;$a++)if($shape[$a]==='1'){
            for($y=0;$y<4;$y++)for($x=0;$x<4;$x++)$img[$oy+intdiv($a,3)*4+$y][$ox+$a%3*4+$x]=random_int(38,70);
        }
    }
    $raw='';foreach($img as $row)$raw.="\0".pack('C*',...$row);
    $chunk=fn($type,$data)=>pack('N',strlen($data)).$type.$data.pack('N',crc32($type.$data));
    return base64_encode("\x89PNG\r\n\x1a\n".$chunk('IHDR',pack('NNC5',$w,$h,8,0,0,0,0)).$chunk('IDAT',gzcompress($raw)).$chunk('IEND',''));
}
// Prépare le défi demandé par la configuration d’inscription. La vérification ultérieure se fait dans checkRegistration() sur la même session.
function publicChallenge(PDO|MongoAdapter $db): array {
    $s=vsec($db);
    if(!isset($_SESSION['challenge'])||$_SESSION['challenge']['expires']<time()){
        $digits=(string)random_int(10000,99999);
        $_SESSION['challenge']=['expires'=>time()+600,'hash'=>hash('sha256',$digits),'png'=>captchaPng($digits)];
    }
    return ['png'=>$s['captcha']?$_SESSION['challenge']['png']:'','question'=>$s['qa']?$s['question']:''];
}
function checkRegistration(PDO|MongoAdapter $db,array $in):void{
    $s=vsec($db);$c=$_SESSION['challenge']??[];
    if($s['captcha']&&(!isset($c['expires'])||$c['expires']<time()||!hash_equals($c['hash'],hash('sha256',trim((string)($in['captcha']??''))))))problem(422,'Code visuel incorrect ou expiré. Rechargez la page pour obtenir le code actuel.');
    if($s['qa']&&strcasecmp(trim($s['answer']),trim((string)($in['answer']??'')))!==0)problem(422,'La réponse à la question est incorrecte.');
    foreach(vlist($s['blacklist']) as $word)if(stripos((string)($in['username']??''),$word)!==false)problem(422,'Ce pseudo figure sur la liste noire.');
    unset($_SESSION['challenge']);
}
