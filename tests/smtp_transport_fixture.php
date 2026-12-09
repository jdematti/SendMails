<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli') { http_response_code(404); exit; }
$port=(int)getenv('SENDMAILS_LOCAL_SMTP_PORT');
if($port<1024 || $port>65535) throw new RuntimeException('Puerto de fixture local inválido.');
require __DIR__.'/../vendor/autoload.php';
require __DIR__.'/../app/CampaignAttachments.php';
require __DIR__.'/../app/MailerService.php';
$smtp=['host'=>'127.0.0.1','port'=>$port,'username'=>'fixture','password'=>'fixture-only','encryption'=>'',
    'from_email'=>'sender@example.invalid','from_name'=>'Envíos ficticios'];
$png='iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAusB9Wl6SAAAAABJRU5ErkJggg==';
MailerService::sendCustom($smtp,'first@example.invalid','José','Prueba áéíóú','<p>Primer mensaje</p><img src="data:image/png;base64,'.$png.'">',[
    'bcc'=>'hidden@example.invalid','reply_to'=>'reply@example.invalid','unsubscribe_url'=>'https://example.invalid/unsubscribe',
    'attachments'=>[['name'=>'prueba.txt','content'=>base64_encode('Adjunto de prueba'),'type'=>'text/plain']]]);
MailerService::sendCustom($smtp,'second@example.invalid','Segunda','Segundo mensaje','<p>Contenido independiente</p>');
$rejected=false;
try { MailerService::sendCustom($smtp,'reject@example.invalid','','Rechazado','<p>No entregar</p>'); }
catch(PHPMailer\PHPMailer\Exception $e) { $rejected=true; }
if(!$rejected) throw new RuntimeException('Se esperaba el rechazo SMTP.');
MailerService::sendCustom($smtp,'recovery@example.invalid','','Recuperación','<p>Conexión nueva</p>');
echo "SMTP CLIENT OK: envío real a receptor local, rechazo y recuperación.\n";
