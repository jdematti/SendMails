<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli' || !isset($db,$phone)) exit(1);

$autoPhone='5491122222222';
$configBefore=BotRuntime::sql('SELECT config FROM SendMail_BotSettings WHERE branch_id=1')->fetchColumn();
$settings=static function(array $values):void {
    BotRuntime::sql('UPDATE SendMail_BotSettings SET config=? WHERE branch_id=1',[json_encode($values,JSON_THROW_ON_ERROR)]);
};
$receive=static function(string $id,string $type='text',?string $sender=null) use($autoPhone):?array {
    $sender??=$autoPhone;
    BotRuntime::enqueue(1,$sender,['id'=>'auto-'.$id,'timestamp'=>time(),'type'=>$type,'text'=>['body'=>'Hola']],'demo');
    return BotRuntime::process(1,$sender);
};
$lastMessage=static function():string { return end(WhatsAppBusinessService::$messages); };
botCheck($receive('pilot-outside')['sent']===1 && str_contains($lastMessage(),'Infracom Coopelectric')
    && !str_contains($lastMessage(),'horario'),'Sin horario ni bot para teléfonos fuera del piloto');
botCheck($receive('pilot-outside')===null,'Reintento del mismo webhook');
botCheck($receive('next')['skipped']===1,'No repetir saludo');
botCheck($receive('reaction','reaction')===null,'Ignorar reacción');
$sessionBefore=BotRuntime::sql('SELECT data FROM SendMail_BotSessions WHERE phone=?',[$phone])->fetchColumn();
botCheck($receive('pilot-audio','audio',$phone)['sent']===1 && str_contains($lastMessage(),'texto'),'Solo aviso de audio en piloto');
botCheck($sessionBefore && BotRuntime::sql('SELECT data FROM SendMail_BotSessions WHERE phone=?',[$phone])->fetchColumn()===$sessionBefore,'No avanzar el bot con audio');
$options=['mode'=>'off','hours'=>'de 8 a 15','greetingText'=>"Buen día\nAtendemos {{horario}}.",'audioText'=>'Escribinos por favor.'];
$settings($options);
BotRuntime::sql("UPDATE SendMail_BotQueue SET created=DATEADD(hour,-25,SYSDATETIME()) WHERE provider='auto-pilot-outside'");
botCheck($receive('later')['sent']===1 && $lastMessage()==="Buen día\nAtendemos de 8 a 15.",'Horario de sucursal y frecuencia');
$settings(['greetingHours'=>0]+$options);
botCheck($receive('every')['sent']===1,'Saludo por mensaje');
BotRuntime::sql('INSERT SendMail_WhatsAppChats VALUES(1,?,1)',[$autoPhone]);
botCheck($receive('assigned')['skipped']===1,'Sin saludo al atender un operador');
botCheck($receive('voice','audio')['sent']===1 && $lastMessage()==='Escribinos por favor.','Audio con operador');
botCheck($receive('voice','audio')===null,'Audio duplicado');
BotRuntime::sql('DELETE FROM SendMail_WhatsAppChats WHERE phone=?',[$autoPhone]);
botCheck(!BotRuntime::sql('SELECT 1 FROM SendMail_BotSessions WHERE phone=?',[$autoPhone])->fetchColumn(),'Sin sesión automática');
BotRuntime::enqueue(1,$autoPhone,['id'=>'disabled','type'=>'text','timestamp'=>time()],'demo');
$settings(['autoGreeting'=>false,'autoAudio'=>false]+$options);
botCheck(BotRuntime::process(1)['skipped']===1 && $receive('off')===null && $receive('offaudio','audio')===null,'Desactivar cada respuesta');
BotRuntime::sql('UPDATE SendMail_BotSettings SET config=? WHERE branch_id=1',[$configBefore]);
echo "AUTO OK · saludo, horarios, audios, frecuencia, piloto, operador y reintentos.\n";
