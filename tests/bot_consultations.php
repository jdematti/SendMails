<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli' || !isset($demo)) exit(1);
require_once __DIR__.'/../app/WhatsAppQuickReplies.php';
$account=(new BotDemo(0))->account('demo','123456');
$fields=WhatsAppQuickReplies::fields('Alex','123456',$account);
botCheck($fields['pending'][0]['factura']==='0001' && $fields['pending'][0]['vencimiento']==='20/10/2026'
    && $fields['pending'][0]['importe']==='$110,00' && $fields['paid'][0]['factura']==='0003','Datos para respuestas rápidas');
$state=[];
$demo->reply($state,'pasame la boleta');
botCheck(isset($demo->reply($state,'30123456')['details']),'Identificación antes de facturas');
botCheck(str_contains($demo->reply($state,'1')['text'],'Elegí por número'),'Intención tras elegir servicio');
botCheck(isset($demo->reply($state,'ÚLTIMA')['pdf']),'PDF por texto libre');
$state=[];
$demo->reply($state,'cuánto debo');
botCheck(isset($demo->reply($state,'123456')['summary']),'Saldo tras validar línea');
foreach (['soy la hija del titular','es para mi vecino','quiero la factura de mi mamá','TERCERO'] as $phrase) {
    $state=[];
    $demo->reply($state,'123456');
    $private=$demo->reply($state,$phrase);
    botCheck(isset($private['buttons']['AUTORIZACION']) && !isset($state['line']) && !isset($state['verified']),'Tercero sin sesión anterior');
    botCheck(!isset($demo->reply($state,'ORIENTACION')['items']),'Ayuda general sin datos');
    botCheck(str_contains($demo->reply($state,'30123456')['handoff'],'Tercero'),'Documento ajeno sin acceso');
}
foreach (['image/jpeg','image/png','application/pdf'] as $mime) {
    $state=[];
    $file=['id'=>'demo','mime_type'=>$mime,'job'=>17];
    botCheck(isset($demo->reply($state,'',$file)['buttons']['CONFIRMAR']),'Confirmar adjunto');
    botCheck(str_contains($demo->reply($state,'sí')['text'],'DNI'),'Validar antes de imputar');
    $demo->reply($state,'30123456');
    $demo->reply($state,'1');
    $proof=$demo->reply($state,'1');
    botCheck($proof['proof']==='1' && str_contains($proof['handoff'],'#17'),'Adjunto original sin reenvío');
}
$state=[];
$demo->reply($state,'123456');
$demo->reply($state,'',$file);
botCheck(isset($demo->reply($state,'NO')['items']) && !isset($state['attachment']),'Cancelar archivo');
botCheck(isset($demo->reply($state,'',$file+['caption'=>'Pago de mi vecino'])['buttons']['AUTORIZACION']),'Tercero en epígrafe');
$state=[];
$demo->reply($state,'ya pagué y sigo sin internet');
$review=$demo->reply($state,'123456');
botCheck(str_contains($review['handoff'],'Verificar deuda') && str_contains($review['text'],'0003') && str_contains($review['text'],'sin bloqueo'),'Reconexión con historial y deuda');
$state=[];
$demo->reply($state,'654321');
botCheck(str_contains($demo->reply($state,'4')['handoff'],'Soporte técnico'),'Sin deuda ni bloqueo');
foreach (['6'=>'Soporte','7'=>'Altas','9'=>'asesor','sin wifi'=>'Soporte','cambiar de plan'=>'Altas'] as $key=>$reason) {
    $state=[];
    $demo->reply($state,'123456');
    botCheck(str_contains($demo->reply($state,(string)$key)['handoff'],$reason),"Derivación $key");
}
$state=[];
botCheck(isset($demo->reply($state,'cómo pagar')['buttons']['QR']),'Orientación sin cuenta');
botCheck(isset($demo->reply($state,'QR')['handoff']),'Pedir QR');
$state=[];
$demo->reply($state,'123456');
$demo->reply($state,'5');
$demo->reply($state,'FECHA');
botCheck(isset($demo->reply($state,'el viernes')['handoff']),'Fecha a revisión');
$state=[];
$demo->reply($state,'123456');
botCheck(str_contains($demo->reply($state,'historial')['text'],'0003'),'Historial de pagos');
$flow=BotFlow::initial(WhatsAppBot::DEFAULTS);
$flow['nodes']['n1']['active']=false;
$limited=new WhatsAppBot(new BotDemo(0),['flow'=>$flow,'version'=>23]+WhatsAppBot::DEFAULTS,$phone);
$state=[];
$limited->reply($state,'123456');
botCheck(isset($limited->reply($state,'pasame la boleta')['items']),'Sin atajo a una función deshabilitada');
$state=[];
$legacy=new WhatsAppBot(new BotDemo(0),['order'=>'1290']+WhatsAppBot::DEFAULTS,$phone);
$legacy->reply($state,'123456');
botCheck(str_contains($legacy->reply($state,'2')['text'],'Elegí por número'),'Orden anterior personalizado');
echo "CONSULTAS OK · identidad, terceros, adjuntos, menú y reconexión.\n";
