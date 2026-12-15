<?php
declare(strict_types=1);
require __DIR__.'/../app/WhatsAppInbox.php';
function mediaCheck(bool $ok, string $message): void { if (!$ok) throw new RuntimeException($message); }
$pdf = ['type'=>'document','mime'=>'application/pdf','bytes'=>"%PDF-1.4\nfixture",'name'=>'comprobante.pdf'];
$inline = WhatsAppInbox::mediaPresentation($pdf,false);
mediaCheck($inline === ['mime'=>'application/pdf','disposition'=>'inline','pdf'=>true], 'El PDF recibido no se puede mostrar dentro de la bandeja.');
$download = WhatsAppInbox::mediaPresentation($pdf,true);
mediaCheck($download['disposition']==='attachment' && !$download['pdf'], 'La descarga no fuerza adjunto.');
$fake = array_replace($pdf,['bytes'=>'<html><script>alert(1)</script></html>']);
mediaCheck(WhatsAppInbox::mediaPresentation($fake,false)['mime']==='application/octet-stream','Se mostró como PDF un contenido inválido.');
foreach (['text/html','image/svg+xml','text/plain','application/msword'] as $mime) {
    mediaCheck(WhatsAppInbox::mediaPresentation(array_replace($pdf,['mime'=>$mime]),false)['disposition']==='attachment','Un documento activo o no compatible quedó embebido.');
}
$image = ['type'=>'image','mime'=>'image/png','bytes'=>"\x89PNG",'name'=>'imagen.png'];
mediaCheck(WhatsAppInbox::mediaPresentation($image,false)['mime']==='image/png','Se perdió la vista previa de imágenes.');
mediaCheck(WhatsAppInbox::messagePreview(json_encode(['type'=>'text','text'=>['body'=>"Hola\n envío comprobante"]]))==='Hola envío comprobante','El resumen no normalizó los saltos de línea.');
mediaCheck(WhatsAppInbox::messagePreview(json_encode(['type'=>'document','document'=>['filename'=>'comprobante.pdf']]))==='Documento · comprobante.pdf','Falta el nombre del documento en la lista.');
mediaCheck(WhatsAppInbox::messagePreview(json_encode(['type'=>'image','image'=>['caption'=>'Comprobante']]))==='Foto · Comprobante','Falta el resumen de la imagen.');
mediaCheck(WhatsAppInbox::messagePreview('invalid')==='Mensaje recibido','Un payload inválido rompió la lista.');
echo "INBOX MEDIA OK: PDF inline, descarga explícita, imágenes y rechazo de contenido activo/no PDF.\n";
