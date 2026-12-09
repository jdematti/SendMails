<?php
declare(strict_types=1);
// Replace only the Meta HTTP transport; image validation and media caching are real.
final class CampaignMetaTransport
{
    public static int $uploads=0;
    public static array $messages=[];
    public static string $expectedHash='';
    public static function request(array $config,string $method,string $path,?array $payload=null,array $query=[],bool $multipart=false): array
    {
        if(str_ends_with($path,'/media')) {
            if(!$multipart || !($payload['file'] instanceof CURLFile) || hash_file('sha256',$payload['file']->getFilename())!==self::$expectedHash) throw new RuntimeException('Se intentó subir una imagen diferente.');
            return ['id'=>'media-'.(++self::$uploads)];
        }
        if(str_ends_with($path,'/messages')) { self::$messages[]=$payload; return ['messages'=>[['id'=>'wamid.local.'.count(self::$messages)]]]; }
        throw new RuntimeException('Solicitud inesperada.');
    }
}
$service=file_get_contents(__DIR__.'/../app/WhatsAppBusinessService.php');
$service=str_replace('self::request(','\\CampaignMetaTransport::request(',$service);
eval(preg_replace('/^<\?php\s*/','',$service));
require __DIR__.'/test_bootstrap.php';
function cmcheck(bool $ok,string $message): void { if(!$ok) throw new RuntimeException($message); }
function cmreject(callable $fn,string $message): void { try { $fn(); } catch(Throwable $e) { return; } throw new RuntimeException('No rechazó: '.$message); }
$pdo=Database::pdo(); Schema::ensure(); $_SESSION['auth_user_id']=1; $_SESSION['branch_id']=1; Auth::clearCache();
$file=STORAGE_PATH.'/campaign-image.png';
file_put_contents($file,base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAusB9Wl6SAAAAABJRU5ErkJggg=='));
CampaignMetaTransport::$expectedHash=hash_file('sha256',$file);
$media=CampaignMedia::store($file,'promocion.png','campaign');
cmcheck($media['id']===CampaignMedia::store($file,'repetida.png','campaign')['id'],'No deduplica la imagen.');
cmcheck(!isset($media['content_base64']) && !isset($media['meta_id']),'Metadatos privados expuestos.');
cmcheck(hash('sha256',CampaignMedia::content($media['id'],'campaign')['bytes'])===$media['sha256'],'Contenido distinto.');
cmreject(fn()=>CampaignMedia::metadata($media['id'],'invoice'),'Imagen de otro tipo de envío');
$bad=STORAGE_PATH.'/not-image.png'; file_put_contents($bad,'<html>no es imagen</html>');
cmreject(fn()=>CampaignMedia::store($bad,'imagen.png','campaign'),'Archivo no válido');
$large=STORAGE_PATH.'/large.png'; file_put_contents($large,str_repeat('x',CampaignMedia::MAX_BYTES+1));
cmreject(fn()=>CampaignMedia::store($large,'grande.png','campaign'),'Más de 5 MB');
$config=['graph_version'=>'v25.0','waba_id'=>'fixture','phone_number_id'=>'fixture-phone','access_token'=>'fixture-only','is_enabled'=>true]; Settings::saveWhatsapp($config,1);
$s=$pdo->prepare("INSERT dbo.SendMail_WhatsAppTemplates(branch_id,meta_template_id,name,language,category,status,components_json,body_variables_json,is_active) OUTPUT INSERTED.id VALUES(1,?,'campana_variables','es_AR','MARKETING','APPROVED',?,'[\"promocion\",\"precio\"]',1)");
$definition=[['type'=>'HEADER','format'=>'IMAGE'],['type'=>'BODY','text'=>'Conocé {{promocion}} por {{precio}}. Consultanos.']];
$s->execute(['media-'.bin2hex(random_bytes(5)),json_encode($definition)]); $wa=(int)$s->fetchColumn();
$input=ComposeService::input(['name'=>'Imagen local y valores','channel'=>'whatsapp','whatsapp_template_id'=>$wa,'whatsapp_header_media_id'=>$media['id'],'whatsapp_body_values'=>['promocion'=>'Fibra 100 megas','precio'=>'$15.000'],'ids'=>['1'],'scheduled_at'=>date('Y-m-d\TH:i')]);
$review=ComposeService::review('campaign',$input);
cmcheck(CampaignMetaTransport::$uploads===0,'Se contactó a Meta antes del envío.');
cmcheck(str_contains($review['preview']['whatsapp']['image_url'],'campaign_media.php?'),'Falta imagen privada en vista previa.');
cmcheck($review['preview']['whatsapp']['body']==='Conocé Fibra 100 megas por $15.000. Consultanos.','Texto variable incorrecto.');
cmcheck(json_decode($review['wa_snapshot'],true)['components_json']===json_encode($definition),'Se modificó el texto aprobado.');
cmcheck(!str_contains($review['wa_snapshot'],'content_base64'),'Snapshot duplicó bytes de imagen.');
cmreject(fn()=>ComposeService::review('campaign',array_replace($input,['whatsapp_header_image_url'=>'https://example.invalid/otro.png'])),'Imagen local y URL simultáneas');
cmreject(fn()=>ComposeService::review('campaign',array_replace($input,['whatsapp_body_values'=>['texto_inventado'=>'Otro mensaje']])),'Variable que no pertenece a la plantilla');
cmreject(fn()=>ComposeService::input(['whatsapp_body_values'=>['promocion'=>"Línea 1\nLínea 2"]]),'Variable multilínea');
$draft=DraftRepository::save(0,'campaign',$input['name'],['input'=>$input,'review'=>$review],0,'review');
$batch=ComposeService::confirm('campaign',$draft['id'],$draft['revision'])['links'][0]['id'];
$s=$pdo->prepare('SELECT q.branch_id,b.source_type,b.message_snapshot FROM dbo.SendMail_WhatsAppQueue q JOIN dbo.SendMail_WhatsAppBatches b ON b.id=q.batch_id WHERE b.id=?'); $s->execute([$batch]); $item=MessageSnapshot::apply($s->fetch());
WhatsAppBusinessService::sendTemplate($config,'+5491112345678',$item,$review['phone_rows'][0]);
WhatsAppBusinessService::sendTemplate($config,'+5491112345678',$item,$review['phone_rows'][0]);
cmcheck(CampaignMetaTransport::$uploads===1 && count(CampaignMetaTransport::$messages)===2,'No reutilizó la imagen subida.');
$sent=CampaignMetaTransport::$messages[0]['template'];
cmcheck($sent['components'][0]['parameters'][0]['image']===['id'=>'media-1'],'Se envió una URL pública en lugar del ID de Meta.');
cmcheck($sent['components'][1]['parameters'][0]['text']==='Fibra 100 megas','Cambió el texto confirmado.');
$config['phone_number_id']='otra-cuenta'; WhatsAppBusinessService::sendTemplate($config,'+5491112345678',$item,$review['phone_rows'][0]);
cmcheck(CampaignMetaTransport::$uploads===2,'Se reutilizó media de otra cuenta.');
$pdo->exec("UPDATE dbo.SendMail_CampaignMedia SET meta_uploaded_at=DATEADD(day,-2,SYSDATETIME())");
WhatsAppBusinessService::sendTemplate($config,'+5491112345678',$item,$review['phone_rows'][0]); cmcheck(CampaignMetaTransport::$uploads===3,'No renovó el ID cacheado.');
$badItem=$item; $badItem['branch_id']=987654;
cmreject(fn()=>WhatsAppBusinessService::sendTemplate($config,'+5491112345678',$badItem,$review['phone_rows'][0]),'Imagen de otra sucursal');
$originalBranches=BranchRepository::idsForUser(1);
$branch=(int)$pdo->query("INSERT dbo.SendMail_Branches(name,server,database_name,username,password_cipher) OUTPUT INSERTED.id VALUES('Media otra','fixture','fixture','fixture','fixture')")->fetchColumn();
BranchRepository::saveUserBranches(1,array_merge($originalBranches,[$branch])); $_SESSION['branch_id']=$branch;
cmreject(fn()=>CampaignMedia::metadata($media['id'],'campaign'),'Consulta de imagen ajena');
cmreject(fn()=>ComposeService::review('campaign',$input),'Revisión en otra sucursal');
$_SESSION['branch_id']=1; BranchRepository::saveUserBranches(1,$originalBranches); $pdo->exec('UPDATE dbo.SendMail_Branches SET is_active=0 WHERE id='.$branch);
$role=Access::saveRole(0,'Sin preparar imágenes',[],0); $user=UserRepository::create('media_no_permission','Sin permisos','media-no-permission@example.invalid','Usuario','Fixture123!',false); Access::saveUser($user,$role,[]); BranchRepository::saveUserBranches($user,[1]);
$_SESSION['auth_user_id']=$user; Auth::clearCache();
cmreject(fn()=>CampaignMedia::store($file,'imagen.png','campaign'),'Subir sin permiso');
cmreject(fn()=>CampaignMedia::content($media['id'],'campaign'),'Consultar sin permiso');
$_SESSION['auth_user_id']=1; Auth::clearCache();
echo "CAMPAIGN MEDIA OK: imagen local privada, integridad, deduplicación, permisos, sucursales, texto variable, snapshot y subida/caché de Meta simuladas. Sin red externa.\n";
