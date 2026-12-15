<?php
declare(strict_types=1);
final class TemplateEditTransport
{
    public static array $remote=[];
    public static array $edits=[];
    public static array $messages=[];
    public static bool $timeout=false;
    public static bool $readError=false;
    public static int $reads=0;
    public static function request(array $config,string $method,string $path,?array $payload=null,array $query=[],bool $multipart=false,?string $raw=null): array
    {
        if(str_ends_with($path,'/message_templates')) { self::$reads++; if(self::$readError) throw new WhatsAppApiException('Red no disponible',503); return ['data'=>[self::$remote]]; }
        if(str_ends_with($path,'/uploads')) return ['id'=>'upload:test?sig=local'];
        if(str_starts_with($path,'/upload:')) {
            if($raw===null || !str_starts_with($raw,"\x89PNG")) throw new RuntimeException('Faltan bytes de la muestra.');
            return ['h'=>'sample-handle'];
        }
        if(str_ends_with($path,'/messages')) { self::$messages[]=$payload; return ['messages'=>[['id'=>'wamid.edit.test']]]; }
        if($method==='POST' && $path==='/'.self::$remote['id']) {
            self::$edits[]=$payload; self::$remote['components']=$payload['components']; self::$remote['status']='PENDING';
            if(self::$timeout) throw new WhatsAppApiException('Timeout después de aplicar el cambio.',0);
            return ['success'=>true];
        }
        throw new RuntimeException('HTTP inesperado: '.$method.' '.$path);
    }
}
$service=file_get_contents(__DIR__.'/../app/WhatsAppBusinessService.php');
$service=str_replace('self::request(','\TemplateEditTransport::request(',$service);
eval(preg_replace('/^<\?php\s*/','',$service));
require __DIR__.'/test_bootstrap.php';
function techeck(bool $ok,string $message): void { if(!$ok) throw new RuntimeException($message); }
function tereject(callable $fn,string $fragment): void {
    try { $fn(); } catch(Throwable $e) { if(!str_contains($e->getMessage(),$fragment)) throw new RuntimeException('Rechazo inesperado: '.$e->getMessage()); return; }
    throw new RuntimeException('No rechazó: '.$fragment);
}
$pdo=Database::pdo(); Schema::ensure(); $_SESSION['auth_user_id']=1; $_SESSION['branch_id']=1; Auth::clearCache();
$config=['graph_version'=>'v25.0','app_id'=>'fixture-app','waba_id'=>'fixture-waba','phone_number_id'=>'fixture-phone','access_token'=>'fixture-only','is_enabled'=>true]; Settings::saveWhatsapp($config,1);
$remoteId='edit-'.bin2hex(random_bytes(6));
$components=[['type'=>'HEADER','format'=>'IMAGE','example'=>['header_handle'=>['old-example']]],['type'=>'BODY','text'=>'Hola {{nombre}}, tenemos una promoción para vos.'],['type'=>'FOOTER','text'=>'Respondé BAJA para salir.'],['type'=>'BUTTONS','buttons'=>[['type'=>'QUICK_REPLY','text'=>'Consultar']]]];
TemplateEditTransport::$remote=['id'=>$remoteId,'name'=>'edit_test','language'=>'es_AR','category'=>'MARKETING','status'=>'APPROVED','components'=>$components];
$s=$pdo->prepare("INSERT dbo.SendMail_WhatsAppTemplates(branch_id,meta_template_id,name,language,category,status,components_json,body_variables_json,is_active) OUTPUT INSERTED.id VALUES(1,?,'edit_test','es_AR','MARKETING','APPROVED',?,'[\"razon_social\"]',1)"); $s->execute([$remoteId,json_encode($components)]); $template=(int)$s->fetchColumn();
$otherConnection=new PDO('sqlsrv:Server='.(getenv('SENDMAILS_TEST_SERVER')?:'.\\SQLEXPRESS').';Database='.getenv('SENDMAILS_TEST_DATABASE').';Encrypt=no;TrustServerCertificate=yes',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
$lockResource='SendMails:MetaTemplate:'.hash('sha256',$remoteId);
$lock=$otherConnection->prepare("DECLARE @r int; EXEC @r=sp_getapplock @Resource=?,@LockMode='Exclusive',@LockOwner='Session',@LockTimeout=0; SELECT @r");$lock->execute([$lockResource]);techeck((int)$lock->fetchColumn()>=0,'No tomó bloqueo de prueba.');
try { tereject(fn()=>WhatsAppTemplateEdit::withLock($remoteId,fn()=>true),'está siendo utilizada'); }
finally { $release=$otherConnection->prepare("EXEC sp_releaseapplock @Resource=?,@LockOwner='Session'"); $release->execute([$lockResource]); }
$otherConnection=null;
$file=STORAGE_PATH.'/edit-sample.png'; file_put_contents($file,base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAusB9Wl6SAAAAABJRU5ErkJggg==')); $media=CampaignMedia::store($file,'sample.png','campaign');
$text="¡Hola! 👋\n\nConocé Fibra 100 megas.\nPrecio: $15.000 durante tres meses.\n\nConsultanos. Respondé BAJA para salir.";
$input=ComposeService::input(['name'=>'Edición completa','channel'=>'whatsapp','whatsapp_template_id'=>$template,'whatsapp_header_image_url'=>'https://example.invalid/image.png','whatsapp_text_mode'=>'full','whatsapp_text'=>$text,'ids'=>['1'],'scheduled_at'=>date('Y-m-d\TH:i')]);
// Review of the old method must not remain confirmable after changing the shared remote template.
$legacy=$input; $legacy['whatsapp_text_mode']='variables';
$legacyReview=ComposeService::review('campaign',$legacy);
$legacyDraft=DraftRepository::save(0,'campaign','Antes del cambio',['input'=>$legacy,'review'=>$legacyReview],0,'review');
tereject(fn()=>WhatsAppTemplateEdit::submit($template,'{{detalle}}',$media['id']),'sin variables');
tereject(fn()=>WhatsAppTemplateEdit::submit($template,$text),'imagen local');
$request=WhatsAppTemplateEdit::submit($template,$text,$media['id']); $input['whatsapp_edit_id']=$request['id'];
techeck($request['status']==='pending' && count(TemplateEditTransport::$edits)===1,'No quedó pendiente.');
$sent=TemplateEditTransport::$edits[0]['components'];
techeck(count($sent)===4 && $sent[0]['example']['header_handle']===['sample-handle'] && $sent[1]['text']===$text && $sent[2]===$components[2] && $sent[3]===$components[3],'Se perdieron encabezado, párrafos, pie o botones.');
techeck(WhatsAppTemplateEdit::submit($template,$text,$media['id'])['id']===$request['id'] && count(TemplateEditTransport::$edits)===1,'Solicitud repetida duplicó POST.');
tereject(fn()=>ComposeService::review('campaign',$input),'Esperando aprobación');
tereject(fn()=>ComposeService::confirm('campaign',$legacyDraft['id'],$legacyDraft['revision']),'sin aprobación');
tereject(fn()=>WhatsAppTemplateEdit::submit($template,'Otro texto',$media['id']),'Ya existe');
TemplateEditTransport::$remote['status']='REJECTED'; techeck(WhatsAppTemplateEdit::check($request['id'])['status']==='rejected','Rechazo no visible.');
tereject(fn()=>ComposeService::review('campaign',$input),'rechazó');
$request=WhatsAppTemplateEdit::submit($template,$text,$media['id']); $input['whatsapp_edit_id']=$request['id'];
TemplateEditTransport::$remote['status']='APPROVED';
techeck(WhatsAppTemplateEdit::check($request['id'])['status']==='approved','No reconoce aprobación.');
tereject(fn()=>ComposeService::review('campaign',array_replace($input,['whatsapp_text'=>'Texto cambiado'])),'texto cambió');
$review=ComposeService::review('campaign',$input); techeck($review['preview']['whatsapp']['body']===$text,'Vista previa perdió párrafos.');
$snapshot=json_decode($review['wa_snapshot'],true); techeck($snapshot['template_edit_id']===$request['id'] && $snapshot['meta_template_id']===$remoteId,'Falta referencia de versión.');
$draft=DraftRepository::save(0,'campaign','Texto aprobado',['input'=>$input,'review'=>$review],0,'review');
$result=ComposeService::confirm('campaign',$draft['id'],$draft['revision']); $batch=$result['links'][0]['id'];
tereject(fn()=>WhatsAppTemplateEdit::submit($template,'Próxima campaña',$media['id']),'campañas pendientes');
$s=$pdo->prepare('SELECT q.*,t.meta_template_id,b.source_type,b.message_snapshot FROM dbo.SendMail_WhatsAppQueue q JOIN dbo.SendMail_WhatsAppBatches b ON b.id=q.batch_id JOIN dbo.SendMail_WhatsAppTemplates t ON t.id=q.template_id WHERE b.id=?');$s->execute([$batch]);$item=MessageSnapshot::apply($s->fetch());
WhatsAppBusinessService::sendTemplate($config,'+5491112345678',$item,$review['phone_rows'][0]); techeck(count(TemplateEditTransport::$messages)===1,'No envió texto aprobado.');
TemplateEditTransport::$remote['components'][1]['text']='Cambio externo';
tereject(fn()=>WhatsAppBusinessService::sendTemplate($config,'+5491112345678',$item,$review['phone_rows'][0]),'contenido confirmado');
techeck(count(TemplateEditTransport::$messages)===1,'Envió contenido diferente.');
$pdo->prepare("UPDATE dbo.SendMail_WhatsAppBatches SET status='stopped' WHERE id=?")->execute([$batch]);
$pdo->prepare("UPDATE dbo.SendMail_WhatsAppQueue SET status='skipped' WHERE batch_id=? AND status='pending'")->execute([$batch]);
TemplateEditTransport::$timeout=true;
$unknown=WhatsAppTemplateEdit::submit($template,'Nuevo texto con aprobación incierta.',$media['id']);
techeck($unknown['status']==='unknown','Timeout no quedó incierto.');
$posts=count(TemplateEditTransport::$edits);
techeck(WhatsAppTemplateEdit::submit($template,'Nuevo texto con aprobación incierta.',$media['id'])['id']===$unknown['id'] && count(TemplateEditTransport::$edits)===$posts,'Timeout duplicó edición.');
TemplateEditTransport::$remote['status']='APPROVED';
techeck(WhatsAppTemplateEdit::check($unknown['id'])['status']==='approved','No recuperó timeout aplicado.');
$otherBranch=(int)$pdo->query("INSERT dbo.SendMail_Branches(name,server,database_name,username,password_cipher) OUTPUT INSERTED.id VALUES('Edición otra','fixture','fixture','fixture','fixture')")->fetchColumn();
$s=$pdo->prepare("INSERT dbo.SendMail_WhatsAppTemplates(branch_id,meta_template_id,name,language,category,status,components_json,body_variables_json,is_active) OUTPUT INSERTED.id VALUES(?,?,'edit_test','es_AR','MARKETING','APPROVED',?,'[]',1)");
$s->execute([$otherBranch,$remoteId,json_encode(TemplateEditTransport::$remote['components'])]); $otherTemplate=(int)$s->fetchColumn();
$s=$pdo->prepare("INSERT dbo.SendMail_WhatsAppBatches(branch_id,source_type,template_id,name,status) OUTPUT INSERTED.id VALUES(?,'campaign',?,'Pausada otra sucursal','paused')");$s->execute([$otherBranch,$otherTemplate]);$otherBatch=(int)$s->fetchColumn();
tereject(fn()=>WhatsAppTemplateEdit::submit($template,'Otro cambio',$media['id']),'campañas pendientes');
$pdo->prepare("UPDATE dbo.SendMail_WhatsAppBatches SET status='stopped' WHERE id=?")->execute([$otherBatch]);
$pdo->prepare('UPDATE dbo.SendMail_Branches SET is_active=0 WHERE id=?')->execute([$otherBranch]);
$discard=WhatsAppTemplateEdit::discard($unknown['id']); techeck($discard['status']==='cancelled','No descartó solicitud local.');
techeck(TemplateEditTransport::$remote['status']==='APPROVED','Descartar cambió Meta.');
techeck(WhatsAppTemplateEdit::latest($template)===$unknown['id'],'No recuperó solicitud por plantilla.');
techeck(WhatsAppTemplateEdit::check($unknown['id'])['status']==='approved','No recuperó estado después de descartar.');
// Automatic background polling has no dependency on a web user or the sending switch.
$pdo->prepare("UPDATE dbo.SendMail_WhatsAppTemplateEdits SET status='pending',checked_at=DATEADD(minute,-2,SYSDATETIME()) WHERE id=?")->execute([$unknown['id']]);
$reads=TemplateEditTransport::$reads; $posts=count(TemplateEditTransport::$edits);
$_SESSION['auth_user_id']=null; Auth::clearCache();
WhatsAppTemplateEdit::pollWorker(1);
techeck(TemplateEditTransport::$reads===$reads+1 && count(TemplateEditTransport::$edits)===$posts,'Polling no consultó o volvió a publicar.');
WhatsAppTemplateEdit::pollWorker(1); techeck(TemplateEditTransport::$reads===$reads+1,'Repitió consulta terminal.');
$_SESSION['auth_user_id']=1; Auth::clearCache();
$notices=WhatsAppTemplateEdit::notifications($unknown['id']);
techeck(count($notices['notices'])===1 && $notices['meta_edit']['status']==='approved','Falta aviso de aprobación.');
$version=(int)$notices['meta_edit']['notice_version'];
WhatsAppTemplateEdit::check($unknown['id']); techeck(WhatsAppTemplateEdit::notifications($unknown['id'])['meta_edit']['notice_version']===$version,'Duplicó aviso aprobado.');
WhatsAppTemplateEdit::dismissNotice($unknown['id'],$version); techeck(WhatsAppTemplateEdit::notifications()['notices']===[],'No descartó aviso del usuario.');
// Transient errors retain pending state, are throttled, and do not create rejection notices.
$pdo->prepare("UPDATE dbo.SendMail_WhatsAppTemplateEdits SET status='pending',checked_at=DATEADD(minute,-2,SYSDATETIME()) WHERE id=?")->execute([$unknown['id']]);
TemplateEditTransport::$readError=true; WhatsAppTemplateEdit::pollCurrent();
$state=WhatsAppTemplateEdit::notifications($unknown['id']);
techeck($state['meta_edit']['status']==='pending' && $state['notices']===[] && str_contains($state['meta_edit']['detail'],'reintentará'),'Error de red se interpretó como rechazo.');
$reads=TemplateEditTransport::$reads; WhatsAppTemplateEdit::pollCurrent(); techeck(TemplateEditTransport::$reads===$reads,'No limitó los reintentos.');
TemplateEditTransport::$readError=false; TemplateEditTransport::$remote['status']='REJECTED';
$pdo->prepare("UPDATE dbo.SendMail_WhatsAppTemplateEdits SET checked_at=DATEADD(minute,-2,SYSDATETIME()) WHERE id=?")->execute([$unknown['id']]);
WhatsAppTemplateEdit::pollCurrent();
$state=WhatsAppTemplateEdit::notifications($unknown['id']); techeck($state['meta_edit']['status']==='rejected' && count($state['notices'])===1 && (int)$state['meta_edit']['notice_version']>$version,'Falta aviso de rechazo después de aprobar.');
$_SESSION['branch_id']=99999; Auth::clearCache();
techeck(WhatsAppTemplateEdit::notifications()['notices']===[],'Avisos de otra sucursal expuestos.');
tereject(fn()=>WhatsAppTemplateEdit::dismissNotice($unknown['id'],1),'esta sucursal');
tereject(fn()=>WhatsAppTemplateEdit::check($unknown['id']),'esta sucursal');
$_SESSION['branch_id']=1; Auth::clearCache();
// A user who can prepare campaigns does not automatically get remote publishing permission.
$role=Access::saveRole(0,'Preparar sin publicar Meta',['campaign.prepare'],0);
$user=UserRepository::create('edit_no_publish','Operador de campaña','edit-no-publish@example.invalid','Usuario','Fixture123!',false);
Access::saveUser($user,$role,[]); BranchRepository::saveUserBranches($user,[1]);
$_SESSION['auth_user_id']=(int)$user; Auth::clearCache();
techeck(count(WhatsAppTemplateEdit::notifications()['notices'])===1,'El descarte ocultó el aviso a otro usuario.');
tereject(fn()=>WhatsAppTemplateEdit::submit($template,'Sin permiso',$media['id']),'permiso');
$_SESSION['auth_user_id']=1; $_SESSION['branch_id']=1; Auth::clearCache();
Access::saveUser($user,$role,['campaign.prepare'=>0]);
$_SESSION['auth_user_id']=$user; Auth::clearCache(); tereject(fn()=>WhatsAppTemplateEdit::notifications(),'permiso');
$_SESSION['auth_user_id']=1; Auth::clearCache();
// Retire this fixture request so later browser and worker fixtures stay independent.
$pdo->prepare('UPDATE dbo.SendMail_WhatsAppTemplateEdits SET is_current=0 WHERE id=?')->execute([$unknown['id']]);
echo "TEMPLATE EDIT OK: párrafos, solicitud idempotente, pendiente/rechazo/aprobación, permisos, sucursal, imagen de muestra, snapshot, confirmación y bloqueo de cambios externos. consulta automática, avisos persistentes por usuario, reintentos y límite de frecuencia. Meta simulado.\n";
