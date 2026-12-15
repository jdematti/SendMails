<?php
declare(strict_types=1);
// SQL integration against the isolated test database; all Meta calls are simulated.
final class TemplateCreateTransport
{
    public static array $remote = [];
    public static array $posts = [];
    public static bool $timeout = false;
    public static bool $readError = false;
    public static bool $reject = false;
    public static function request(array $config, string $method, string $path, ?array $payload=null, array $query=[], bool $multipart=false, ?string $raw=null): array
    {
        if ($method==='GET' && str_ends_with($path,'/message_templates')) {
            if (self::$readError) throw new WhatsAppApiException('Consulta no disponible',503);
            return ['data'=>array_values(self::$remote)];
        }
        if ($method==='POST' && str_ends_with($path,'/message_templates')) {
            self::$posts[]=$payload;
            if (self::$reject) throw new WhatsAppApiException('Nombre no disponible',400);
            $id=(string)(900000+count(self::$posts));
            self::$remote[$id]=$payload+['id'=>$id,'status'=>'PENDING'];
            if (self::$timeout) throw new WhatsAppApiException('Timeout después de crear',0);
            return ['id'=>$id,'status'=>'PENDING'];
        }
        if (str_ends_with($path,'/uploads')) return ['id'=>'upload:sample'];
        if ($path==='/upload:sample') return ['h'=>'sample-handle'];
        throw new RuntimeException('Transporte inesperado: '.$method.' '.$path);
    }
}
$service = file_get_contents(__DIR__.'/../app/WhatsAppBusinessService.php');
$service = str_replace('self::request(', '\TemplateCreateTransport::request(', $service);
eval(preg_replace('/^<\?php\s*/', '', $service));
require __DIR__.'/test_bootstrap.php';
function tccheck(bool $ok,string $message): void { if (!$ok) throw new RuntimeException($message); }
function tcdeny(callable $fn,string $fragment): void {
    try { $fn(); } catch (Throwable $e) {
        if (!str_contains($e->getMessage(),$fragment)) throw new RuntimeException('Rechazo inesperado: '.$e->getMessage());
        return;
    }
    throw new RuntimeException('No se rechazó: '.$fragment);
}
$pdo=Database::pdo(); Schema::ensure(); $_SESSION['auth_user_id']=1; $_SESSION['branch_id']=1; Auth::clearCache();
BranchRepository::saveUserBranches(1,array_unique(array_merge([1],BranchRepository::idsForUser(1))));
$config=['graph_version'=>'v25.0','app_id'=>'fixture-app','waba_id'=>'fixture-waba','phone_number_id'=>'fixture-phone','access_token'=>'fixture-token','is_enabled'=>true];
Settings::saveWhatsapp($config,1);
$base=['name'=>'create_test','category'=>'MARKETING','language'=>'es_AR','body'=>'Hola {{1}}, tenemos novedades. Consultanos.',
    'variables'=>[1=>'codigo_cliente'],'examples'=>[1=>'12345'],'header'=>'NONE','footer'=>'Respondé BAJA para salir.',
    'buttons'=>[['type'=>'QUICK_REPLY','text'=>'Consultar']]];
$draft=WhatsAppTemplateCreate::save('',0,$base);
tccheck($draft['status']==='draft' && TemplateCreateTransport::$posts===[], 'Guardar contactó a Meta.');
$saved=WhatsAppTemplateCreate::save($draft['id'],1,$base);
tcdeny(fn()=>WhatsAppTemplateCreate::save($draft['id'],1,$base),'cambió');
tcdeny(fn()=>WhatsAppTemplateCreate::submit($draft['id'],1),'cambió');
$sent=WhatsAppTemplateCreate::submit($saved['id'],(int)$saved['revision']);
tccheck($sent['status']==='pending' && count(TemplateCreateTransport::$posts)===1,'La solicitud no quedó pendiente.');
WhatsAppTemplateCreate::submit($saved['id'],(int)$saved['revision']);
tccheck(count(TemplateCreateTransport::$posts)===1,'El doble clic duplicó la creación.');
tcdeny(fn()=>WhatsAppTemplateCreate::save($sent['id'],(int)$sent['revision'],$base),'ya fue enviado');
$pending=WhatsAppTemplateCreate::check($sent['id']);
$local=$pdo->prepare('SELECT * FROM dbo.SendMail_WhatsAppTemplates WHERE branch_id=1 AND meta_template_id=?');
$local->execute([$pending['meta_template_id']]); $t=$local->fetch();
tccheck($t && !WhatsAppRepository::isTemplateReady($t),'Una plantilla pendiente está habilitada para envío.');
tccheck(json_decode($t['body_variables_json'],true)===['codigo_cliente'],'Se perdió la asignación elegida.');
TemplateCreateTransport::$remote[$pending['meta_template_id']]['status']='APPROVED';
$pdo->exec('UPDATE dbo.SendMail_WhatsAppTemplateCreates SET checked_at=DATEADD(minute,-2,SYSDATETIME())');
$approved=WhatsAppTemplateCreate::check($sent['id']);
$local->execute([$approved['meta_template_id']]); tccheck(WhatsAppRepository::isTemplateReady($local->fetch()),'La aprobación no habilitó la plantilla.');
WhatsAppRepository::updateTemplateMapping((int)$t['id'],['razon_social'],true);
$pdo->exec('UPDATE dbo.SendMail_WhatsAppTemplateCreates SET checked_at=DATEADD(minute,-2,SYSDATETIME())');
WhatsAppTemplateCreate::check($sent['id']);
$local->execute([$approved['meta_template_id']]); tccheck(json_decode($local->fetch()['body_variables_json'],true)===['razon_social'],'Consultar sobrescribió un mapeo editado después.');
$duplicate=WhatsAppTemplateCreate::save('',0,$base);
tcdeny(fn()=>WhatsAppTemplateCreate::submit($duplicate['id'],1),'Ya existe');
TemplateCreateTransport::$timeout=true;
$uncertain=WhatsAppTemplateCreate::save('',0,array_replace($base,['name'=>'create_timeout']));
$uncertain=WhatsAppTemplateCreate::submit($uncertain['id'],1);
tccheck($uncertain['status']==='unknown','El timeout se trató como rechazo definitivo.');
$posts=count(TemplateCreateTransport::$posts); WhatsAppTemplateCreate::submit($uncertain['id'],(int)$uncertain['revision']);
tccheck(count(TemplateCreateTransport::$posts)===$posts,'El timeout repitió el POST.');
TemplateCreateTransport::$timeout=false; $pdo->exec('UPDATE dbo.SendMail_WhatsAppTemplateCreates SET checked_at=DATEADD(minute,-2,SYSDATETIME())');
$uncertain=WhatsAppTemplateCreate::check($uncertain['id']); tccheck($uncertain['status']==='pending','No se reconcilió el timeout.');
TemplateCreateTransport::$remote[$uncertain['meta_template_id']]['status']='REJECTED';
$pdo->exec('UPDATE dbo.SendMail_WhatsAppTemplateCreates SET checked_at=DATEADD(minute,-2,SYSDATETIME())');
tccheck(WhatsAppTemplateCreate::check($uncertain['id'])['status']==='rejected','No se detectó el rechazo.');
TemplateCreateTransport::$reject=true;
$error=WhatsAppTemplateCreate::save('',0,array_replace($base,['name'=>'create_error']));
tccheck(WhatsAppTemplateCreate::submit($error['id'],1)['status']==='error','Un error definitivo quedó incierto.');
TemplateCreateTransport::$reject=false;
$sample=STORAGE_PATH.'/create-sample.png'; file_put_contents($sample,base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAusB9Wl6SAAAAABJRU5ErkJggg=='));
$media=CampaignMedia::store($sample,'sample.png','template');
$imageDraft=WhatsAppTemplateCreate::save('',0,array_replace($base,['name'=>'create_image','header'=>'IMAGE','media_id'=>$media['id']]));
WhatsAppTemplateCreate::submit($imageDraft['id'],1);
tccheck(end(TemplateCreateTransport::$posts)['components'][0]['example']['header_handle']===['sample-handle'],'La imagen no se subió como muestra para revisión.');
TemplateCreateTransport::$readError=true; $pdo->exec('UPDATE dbo.SendMail_WhatsAppTemplateCreates SET checked_at=DATEADD(minute,-2,SYSDATETIME())');
tccheck(WhatsAppTemplateCreate::check($sent['id'])['status']==='approved','Un error de red se trató como rechazo.');
TemplateCreateTransport::$readError=false;
$other=(int)$pdo->query("INSERT dbo.SendMail_Branches(name,server,database_name,username,password_cipher) OUTPUT INSERTED.id VALUES('Template otra','fixture','fixture','fixture','fixture')")->fetchColumn();
BranchRepository::saveUserBranches(1,array_unique(array_merge([$other],BranchRepository::idsForUser(1))));
$_SESSION['branch_id']=$other;
tcdeny(fn()=>WhatsAppTemplateCreate::find($saved['id']),'esta sucursal');
$_SESSION['branch_id']=1;
$config['waba_id']='changed-waba'; Settings::saveWhatsapp($config,1);
tcdeny(fn()=>WhatsAppTemplateCreate::check($sent['id']),'cuenta Meta cambió');
$config['waba_id']='fixture-waba'; Settings::saveWhatsapp($config,1);
// A stale request for a different WABA must not stop the worker's other sends.
$config['waba_id']='changed-waba'; Settings::saveWhatsapp($config,1);
$pdo->exec('UPDATE dbo.SendMail_WhatsAppTemplateCreates SET checked_at=DATEADD(minute,-2,SYSDATETIME())');
WhatsAppTemplateCreate::pollWorker(1);
$imageState=WhatsAppTemplateCreate::find($imageDraft['id']);
tccheck($imageState['status']==='conflict','Una cuenta cambiada dejó bloqueado el sondeo del worker.');
$config['waba_id']='fixture-waba'; Settings::saveWhatsapp($config,1);
Schema::migrate(); tccheck(WhatsAppTemplateCreate::find($sent['id'])['status']==='approved','La migración alteró la solicitud.');
echo "TEMPLATE CREATE SQL OK: borradores, revisiones, duplicados, timeout, aprobación, rechazo, importación, mapeos y sucursal.\n";
