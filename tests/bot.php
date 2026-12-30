<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') exit(1);
final class Settings {
    public static function whatsapp(int $b):array { return ['phone_number_id'=>'demo']; }
}
final class BranchRepository {
    public static function find(int $b):array { return ['is_active'=>$b===1]; }
    public static function pdo(int $b):PDO { return Database::pdo(); }
}
final class WhatsAppBusinessService {
    public static array $messages=[];
    public static function sendInboxReply($cfg,$phone,$text):string {
        self::$messages[]=$text;
        return 'reply-'.count(self::$messages);
    }
    public static function sendInboxMessage($cfg,$phone,$type,$payload):string {
        if ($type==='interactive' && $payload['type']==='button') {
            $buttons=$payload['action']['buttons'];
            botCheck(count($buttons)>=1 && count($buttons)<=3,'Máximo de tres botones');
            if (str_contains($payload['body']['text'],'Factura A'))
                botCheck($buttons[0]['reply']['title']==='Descargar PDF' && strlen($buttons[0]['reply']['id'])===32,'Botón de factura pendiente');
            return self::sendInboxReply($cfg,$phone,$payload['body']['text']);
        }
        if ($type==='interactive' && $payload['type']==='list' && $payload['action']['button']==='Mis servicios') {
            $rows=$payload['action']['sections'][0]['rows'];
            botCheck(count($rows)===2 && str_contains($rows[0]['description'],'San Martin'),'Domicilio en WhatsApp');
            foreach ($rows as $row) botCheck(mb_strlen($row['title'])<=24 && mb_strlen($row['description'])<=72,'Límites de lista');
            return self::sendInboxReply($cfg,$phone,$rows[0]['id']);
        }
        if ($type!=='interactive' || count($payload['action']['sections'][0]['rows'])!==10) throw new Exception('Lista');
        return self::sendInboxReply($cfg,$phone,'menu');
    }
}
require __DIR__.'/test_bootstrap.php';
function botCheck(bool $ok,string $why):void { if (!$ok) throw new RuntimeException($why); }
$db=Database::pdo();
botCheck(!$db->query("SELECT COUNT(*) FROM sys.tables WHERE is_ms_shipped=0")->fetchColumn(),'Requiere base temporal vacía');
BotRuntime::migrate($db);
BotRuntime::migrate($db);
$db->exec("CREATE TABLE SendMail_WhatsAppChats(branch_id int,phone varchar(32),owner_id int);
CREATE TABLE SendMail_WhatsAppReplies(branch_id int,phone varchar(32),user_id int,body nvarchar(max),provider_id varchar(50),attachment_name varchar(50),attachment_type varchar(50));
");
$db->exec(file_get_contents(__DIR__."/bot_accounts.sql"));
$acc=new BotAccounts(1);
botCheck($acc->canDownload('a','123456','1'),'Factura de la línea');
botCheck(!$acc->canDownload('a','123456','3') && !$acc->canDownload('a','123456','4')
    && !$acc->canDownload('b','123456','4') && !$acc->canDownload('a','654321','1'),'Aislamiento de descarga');
$a=$acc->account('a','123456');
botCheck($a['late']===19500 && !$a['issues'] && count($a['pdf'])===2,'Deuda, convenios y aislamiento');
$db->exec("UPDATE FacturasTel SET Estado='I' WHERE Id=2");
botCheck((bool)$acc->account('a','123456')['issues'],'Superposición convenio');
$db->exec("UPDATE FacturasTel SET Estado='C' WHERE Id=2");
$phone='5491112345678';
botCheck(!BotRuntime::enabled(BotRuntime::config(1),$phone),'Inactivo');
BotRuntime::sql('INSERT SendMail_BotSettings VALUES(?,?)',[1,json_encode(['mode'=>'pilot','pilot'=>$phone])]);
function sendBot(string $id,string $input,array $extra=[]):string {
    global $phone;
    $message=$extra+['id'=>$id,'timestamp'=>time(),'text'=>['body'=>$input]];
    BotRuntime::enqueue(1,$phone,$message,'demo');
    BotRuntime::enqueue(1,$phone,$message,'demo');
    $result=BotRuntime::process(1);
    botCheck($result['sent']===1 && BotRuntime::process(1)===null,"Entrega $id");
    return end(WhatsAppBusinessService::$messages);
}
botCheck(str_contains(sendBot('1','Hola'),'DNI o CUIT'),'Bienvenida');
$serviceId=sendBot('document','30.123.456');
botCheck(str_starts_with($serviceId,'SVC_'),'Identificador de lista');
botCheck(sendBot('2','',['type'=>'interactive','interactive'=>['list_reply'=>['id'=>$serviceId]]])==='menu','Menú');
sendBot('3','1');
$parts=array_slice(WhatsAppBusinessService::$messages,3);
botCheck(count($parts)===3 && str_contains($parts[0],'195,00') && str_contains($parts[1],'Factura A')
    && str_contains($parts[2],'Saldo pendiente: $85,00'),'Resumen, factura y convenio');
sendBot('4','menu');
botCheck(str_contains(sendBot('5','2'),'Factura A'),'Selección pago');
sendBot('6','1');
botCheck(str_contains(sendBot('7','',['type'=>'document','document'=>['id'=>'abc','mime_type'=>'application/pdf']]),'Seguimiento'),'Comprobante');
BotRuntime::enqueue(1,$phone,['id'=>'8','timestamp'=>time()],'demo');
botCheck(BotRuntime::process(1)['skipped']===1,'Pausa humana');
BotRuntime::reset(1,$phone);
$before=count(WhatsAppBusinessService::$messages);
BotRuntime::enqueue(1,$phone,['id'=>'9','timestamp'=>time(),'text'=>['body'=>'Hola']],'demo');
BotRuntime::dispatch(1,'5491122222222');
$revision=WorkerControl::read(1)['revision'];
WorkerControl::set(1,false,1,$revision);
BotRuntime::dispatch(1,$phone);
botCheck(count(WhatsAppBusinessService::$messages)===$before,'Respeta teléfono y pausa');
WorkerControl::set(1,true,1,$revision+1);
BotRuntime::dispatch(1,$phone);
botCheck(count(WhatsAppBusinessService::$messages)===$before+1 && BotRuntime::process(1)===null,'Entrega inmediata sin duplicar en el worker');
$s=[];
require __DIR__.'/bot_automatic.php';
$bot=new WhatsAppBot($acc,WhatsAppBot::DEFAULTS,'5491122222222');
$bad=$bot->reply($s,'307123456771');
botCheck(str_contains($bad['text'],'12 dígitos') && str_contains($bad['text'],'11') && !str_contains($bad['text'],'celular'),'Longitud del CUIT');
$denied=$bot->reply($s,'30.123.456');
botCheck(str_contains($denied['text'],'autorizar este celular') && isset($denied['buttons']['ASESOR']),'Celular sin autorización');
$unknown=[];
botCheck($bot->reply($unknown,'29345789')===$denied,'No revelar si existe un documento');
foreach (['30A123456','11111111','30-123-456-7'] as $badInput) {
    $invalid=[];
    $error=$bot->reply($invalid,$badInput);
    botCheck(!isset($error['items']) && !str_contains($error['text'],'celular') && str_contains($error['text'],'DNI'),'Formato inválido');
}
$s=[];
foreach (['30123456','123456','30123456'] as $input) {
    $denied=$bot->reply($s,$input);
    botCheck(!isset($denied['items']) && !str_contains($denied['text'],'example.com'),'Sin exposición de datos');
}
botCheck($s['step']==='human','Validación manual sin correo');
$s=[];
$bot=new WhatsAppBot($acc,WhatsAppBot::DEFAULTS,$phone);
$list=$bot->reply($s,'30.123.456');
botCheck(count($list['items'])===2 && str_contains(reset($list['details']),'San Martin'),'Selector por DNI');
botCheck(isset($bot->reply($s,array_key_first($list['items']))['items']) && $s['line']==='123456','Selección de servicio');
$bot->reply($s,'8');
$bot->reply($s,'2');
botCheck($s['line']==='654321','Otra línea del titular');
$db->exec("INSERT Clientes (OId,DNI,TelMovil,Apellidos) VALUES ('b','30123456','5491122222222','Otro');
    INSERT Lineas (Oid_Cliente,SNB_asignado,Activo,Calle) VALUES ('b','888888',1,'Privada')");
$other=$bot->reply($s,'8');
botCheck(count($other['items'])===2 && !str_contains(json_encode($other),'Privada'),'Otra ficha con otro celular excluida');
$db->exec("UPDATE Clientes SET TelMovil='5491112345678',Apellidos='Alex' WHERE OId='b'");
$other=$bot->reply($s,'TODOS');
botCheck(count($other['items'])===3,'Agrupar fichas autorizadas');
$bot->reply($s,'888888');
$bot->reply($s,'1');
botCheck($s['client']==='b' && $s['line']==='888888','Cambio de ficha y línea');
$db->exec("UPDATE Clientes SET TelMovil=NULL WHERE OId='b'");
botCheck(isset($bot->reply($s,'1')['handoff']),'Revocación del contacto');
$db->exec("DELETE FROM Lineas WHERE Oid_Cliente='b'; DELETE FROM Clientes WHERE OId='b'");
$s=[];
$demo=new WhatsAppBot(new BotDemo(0),WhatsAppBot::DEFAULTS,$phone);
$one=$demo->reply($s,'28.456.789');
botCheck($s['line']==='456789' && !isset($one['items'][8]),'Un servicio directo');
$s=[];
botCheck(str_contains($demo->reply($s,'30-71234567-2')['text'],'dígito verificador'),'Error de verificador');
botCheck($s['step']==='line','CUIT incorrecto');
$large=$demo->reply($s,'30-71234567-1');
botCheck(count($large['items'])===9 && str_contains($large['text'],'154'),'CUIT con 154 servicios');
$next=$demo->reply($s,'SIGUIENTE');
botCheck(count($next['items'])===10 && str_contains($next['text'],'2/5'),'Página intermedia');
botCheck(str_contains($large['text'],'39') && $large['open']==='Ver domicilios','Agrupar domicilios');
$atAddress=$demo->reply($s,array_key_first($next['items']));
botCheck(count($atAddress['items'])===4 && $atAddress['open']==='Mis servicios','Servicios en un mismo domicilio');
$filtered=$demo->reply($s,'san martin');
botCheck(str_contains(reset($filtered['details']),'San Martín'),'Buscar sin tildes');
botCheck(isset($demo->reply($s,'inexistente')['buttons']['TODOS']),'Filtro vacío');
$demo->reply($s,'TODOS');
$match=$demo->reply($s,'700154');
botCheck(count($match['items'])===1,'Filtro por línea');
$demo->reply($s,array_key_first($match['items']));
botCheck($s['line']==='700154','Elegir servicio filtrado');
$s=[];
$demo->reply($s,'123456');
$debt=$demo->reply($s,'1');
botCheck(count($debt['files'])===1 && $debt['files'][0]['number']==='0001','Solo factura pendiente, sin cuotas');
$token=$debt['files'][0]['ticket'];
botCheck($demo->reply($s,$token)['pdf']==='1' && $s['step']==='debt','PDF directo desde deuda');
$demo->reply($s,'MENÚ');
$demo->reply($s,'facturas');
botCheck(isset($demo->reply($s,'ÚLTIMA')['pdf']),'Última factura');
$demo->reply($s,'facturas');
botCheck(!str_contains($demo->reply($s,'2025-12')['text'],'0001'),'Filtro por período');
$demo->reply($s,'pendientes');
botCheck($demo->reply($s,'1')['pdf']==='1','PDF pendiente');
$db->exec("UPDATE Lineas SET BloqueadoBA=1 WHERE SNB_asignado='654321'");
$state=[];
$bot->reply($state,'654321');
botCheck(str_contains($bot->reply($state,'4')['handoff'],'desbloqueo sin deuda'),'Bloqueo real sin deuda');
botCheck((int)$db->query("SELECT BloqueadoBA FROM Lineas WHERE SNB_asignado='654321'")->fetchColumn()===1,'Solo lectura');
$db->exec("UPDATE Lineas SET BloqueadoBA=0 WHERE SNB_asignado='654321'");
$db->exec("UPDATE GMS_CuotasCnvP SET Estado='P' WHERE IdCnvP=1");
botCheck($acc->account('a','123456')['late']===11000,'Convenio vigente pagado');
$db->exec("UPDATE GMS_Convenios SET Estado=4");
botCheck((bool)$acc->account('a','123456')['issues'],'Factura C huérfana');
$db->exec("UPDATE Lineas SET Activo=0;
    UPDATE FacturasTel SET FPago='19000101' WHERE Id=1;
    UPDATE FacturasTel SET Autorizada=0 WHERE Id=2");
foreach ([1,2,3] as $branch) {
    $source=new BotAccounts($branch);
    $result=$source->account('a','123456');
    botCheck(!$result['issues'] && $result['late']===11000 && !isset($result['pdf'][2]),'C histórica y fecha ficticia');
    $chat=new WhatsAppBot($source,WhatsAppBot::DEFAULTS,$phone);
    $state=[];
    $chat->reply($state,'123456');
    botCheck(str_contains($chat->reply($state,'1')['text'],'110,00'),'Consultar línea inactiva');
}
$db->exec("UPDATE FacturasTel SET Autorizada=1 WHERE Id=2;
    UPDATE GMS_Convenios SET Estado=3 WHERE IdCnvP=1");
$result=$acc->account('a','123456');
botCheck(!$result['issues'] && !$result['plans'] && $result['late']===11000,'C de convenio cerrado y pagado');
$db->exec("UPDATE GMS_Convenios SET NCuotas=2 WHERE IdCnvP=1");
botCheck((bool)$acc->account('a','123456')['issues'],'Cierre con cuota faltante');
$db->exec("UPDATE GMS_Convenios SET NCuotas=1 WHERE IdCnvP=1;
    UPDATE GMS_CuotasCnvP SET Estado='X' WHERE IdCnvP=1");
botCheck((bool)$acc->account('a','123456')['issues'],'Cierre con cuota caída');
$db->exec("UPDATE GMS_CuotasCnvP SET Estado='P' WHERE IdCnvP=1;
    UPDATE GMS_CuotasCnvP SET FactsAfectadas='2' WHERE IdCnvP=2");
botCheck((bool)$acc->account('a','123456')['issues'],'Referencia ambigua entre cerrado y caído');
$db->exec("UPDATE GMS_CuotasCnvP SET FactsAfectadas='1' WHERE IdCnvP=2;
    UPDATE GMS_CuotasCnvP SET FactsAfectadas=NULL WHERE IdCnvP=1;
    UPDATE FacturasTel SET Estado='P',FPago='19000101',Autorizada=1 WHERE Id=3");
$result=$acc->account('a','123456');
botCheck(!$result['issues'] && str_contains($result['history'][0],'Fecha no informada'),'Cierre por encabezado e historial sin fecha ficticia');
$db->exec("UPDATE GMS_Convenios SET Estado=1 WHERE IdCnvP=1");
botCheck((bool)$acc->account('a','123456')['issues'],'Generado con cuotas pagadas requiere revisión');
$db->exec("DELETE FROM GMS_Convenios WHERE IdCnvP=1");
botCheck((bool)$acc->account('a','123456')['issues'],'C autorizada sin referencias');
require __DIR__.'/bot_consultations.php';
require __DIR__.'/bot_flow.php';
$db->exec('DROP TABLE GMS_CuotasCnvP,GMS_Convenios,FacturasTel,Lineas,Clientes,SendMail_WhatsAppReplies,SendMail_WhatsAppChats,SendMail_BotQueue,SendMail_BotSessions,SendMail_BotFlows,SendMail_BotSettings');
echo "BOT OK · SQL local, deuda, cuotas, menú, identificación, cola, comprobante y derivación sin red.\n";
