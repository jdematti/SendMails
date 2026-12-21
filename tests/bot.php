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
botCheck(str_contains(sendBot('1','Hola'),'línea'),'Bienvenida');
botCheck(sendBot('2','123456')==='menu','Menú');
sendBot('3','1');
$parts=array_slice(WhatsAppBusinessService::$messages,2);
botCheck(count($parts)===3 && str_contains($parts[0],'195,00') && str_contains($parts[1],'Factura A')
    && str_contains($parts[2],'Saldo pendiente: $85,00'),'Resumen, factura y convenio');
sendBot('4','menu');
botCheck(str_contains(sendBot('5','6'),'Factura A'),'Selección pago');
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
$bot=new WhatsAppBot($acc,WhatsAppBot::DEFAULTS,'5491122222222',static function($email,$token)use(&$code){$code=$token;});
$prompt=$bot->reply($s,'123456');
$buttons=['OTP_UNKNOWN'=>'No lo reconozco','ASESOR'=>'Hablar con un asesor'];
botCheck(str_contains($prompt['text'],'de***@example.com') && !str_contains(json_encode([$prompt,$s]),'demo@example.com'),'Correo oculto');
botCheck(WhatsAppBot::messages($prompt)[0]['buttons']===$buttons && max(array_map('mb_strlen',$buttons))<=20,'Botones de verificación');
foreach (['OTP_UNKNOWN'=>'Correo no reconocido por el cliente','ASESOR'=>'Solicitud de atención'] as $action=>$reason) {
    $copy=$s;
    $result=$bot->reply($copy,$action);
    botCheck($result['handoff']===$reason && $copy['step']==='human' && !isset($copy['hash']) && $bot->reply($copy,$code)===[],'Derivación segura '.$action);
}
$retry=$bot->reply($s,'MENU');
botCheck($s['step']==='otp' && !isset($retry['items']) && $retry['buttons']===$buttons,'OTP requerido');
botCheck(isset($bot->reply($s,$code)['items']),'OTP válido');
$bot->reply($s,'8');
$bot->reply($s,'2');
botCheck($s['line']==='654321','Otra línea del titular');
$s=[];
$demo=new WhatsAppBot(new BotDemo(0),WhatsAppBot::DEFAULTS,$phone,static function(){throw new Exception('OTP inesperado');});
$demo->reply($s,'123456');
$debt=$demo->reply($s,'1');
botCheck(count($debt['files'])===1 && $debt['files'][0]['number']==='0001','Solo factura pendiente, sin cuotas');
$token=$debt['files'][0]['ticket'];
botCheck($demo->reply($s,$token)['pdf']==='1' && $s['step']==='debt','PDF directo desde deuda');
$demo->reply($s,'MENÚ');
$demo->reply($s,'2');
botCheck(isset($demo->reply($s,'ÚLTIMA')['pdf']),'Última factura');
$demo->reply($s,'2');
botCheck(!str_contains($demo->reply($s,'2025-12')['text'],'0001'),'Filtro por período');
$demo->reply($s,'pendientes');
botCheck($demo->reply($s,'1')['pdf']==='1','PDF pendiente');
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
    $chat=new WhatsAppBot($source,WhatsAppBot::DEFAULTS,$phone,static function(){throw new Exception('OTP inesperado');});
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
require __DIR__.'/bot_flow.php';
$db->exec('DROP TABLE GMS_CuotasCnvP,GMS_Convenios,FacturasTel,Lineas,Clientes,SendMail_WhatsAppReplies,SendMail_WhatsAppChats,SendMail_BotQueue,SendMail_BotSessions,SendMail_BotFlows,SendMail_BotSettings');
echo "BOT OK · SQL local, deuda, cuotas, menú, identificación, cola, comprobante y derivación sin red.\n";
