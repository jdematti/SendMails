<?php
declare(strict_types=1);
require __DIR__.'/test_bootstrap.php';
function wpcheck(bool $ok,string $message): void { if(!$ok) throw new RuntimeException($message); }
function wpreject(callable $fn,string $message): void { try { $fn(); } catch(RuntimeException $e) { return; } throw new LogicException($message); }
$pdo=Database::pdo(); $_SESSION['auth_user_id']=1; $_SESSION['branch_id']=1; Auth::clearCache();
Settings::saveWhatsapp(['graph_version'=>'v25.0','waba_id'=>'fixture','phone_number_id'=>'fixture','access_token'=>'fixture-only','is_enabled'=>true,'template_header_image_url'=>'https://images.example.invalid/default.png'],1);
$s=$pdo->prepare("INSERT dbo.SendMail_WhatsAppTemplates(branch_id,meta_template_id,name,language,category,status,components_json,body_variables_json,is_active) OUTPUT INSERTED.id VALUES(1,?,'preview_promo','es_AR','MARKETING','APPROVED',?,'[\"razon_social\"]',1)");
$definition=[['type'=>'HEADER','format'=>'IMAGE'],['type'=>'BODY','text'=>'Hola *{{nombre}}*. Promo de bienvenida.'],['type'=>'FOOTER','text'=>'Respondé BAJA para no recibir novedades.'],['type'=>'BUTTONS','buttons'=>[['type'=>'URL','text'=>'Ver promoción','url'=>'https://example.invalid/promo']]]];
$s->execute(['preview-'.bin2hex(random_bytes(6)),json_encode($definition)]); $waId=(int)$s->fetchColumn();
$input=ComposeService::input(['name'=>'Promo imagen propia','channel'=>'whatsapp','whatsapp_template_id'=>$waId,'template_id'=>999999,'scheduled_at'=>date('Y-m-d\TH:i'),'ids'=>['1'],'whatsapp_header_image_url'=>'https://images.example.invalid/promo-a.png']);
$review=ComposeService::review('campaign',$input);
wpcheck($review['preview']['email_enabled']===false && $review['preview']['subject']==='' && $review['preview']['html']==='' && $review['preview']['attachments']===[] && $review['snapshot']===null,'WhatsApp arrastró contenido de email.');
wpcheck($review['preview']['whatsapp']['image_url']===$input['whatsapp_header_image_url'],'La vista previa no usa la imagen de campaña.');
wpcheck(!str_contains($review['preview']['whatsapp']['body'],'{{') && str_contains($review['preview']['whatsapp']['body'],'Cliente'),'Variables sin sustituir.');
wpcheck($review['preview']['whatsapp']['footer']===$definition[2]['text'] && $review['preview']['whatsapp']['buttons'][0]['text']==='Ver promoción','Faltan pie o botones.');
$draft=DraftRepository::save(0,'campaign',$input['name'],['input'=>$input,'review'=>$review],0,'review');
$config=Settings::whatsapp(); $config['template_header_image_url']='https://images.example.invalid/changed.png'; Settings::saveWhatsapp($config,1);
$links=ComposeService::confirm('campaign',$draft['id'],$draft['revision'])['links'];
wpcheck(count($links)===1 && $links[0]['channel']==='whatsapp','Se creó un envío de email.');
$s=$pdo->query('SELECT message_snapshot FROM dbo.SendMail_WhatsAppBatches WHERE id='.(int)$links[0]['id']);
$snapshot=MessageSnapshot::apply(['message_snapshot'=>$s->fetchColumn()]);
$payload=WhatsAppBusinessService::buildTemplatePayload(Settings::whatsapp(),$snapshot,$review['phone_rows'][0]);
wpcheck($payload['components'][0]['parameters'][0]['image']['link']===$input['whatsapp_header_image_url'],'Cambió la imagen al cambiar la configuración global.');
$fallback=ComposeService::review('campaign',array_replace($input,['whatsapp_header_image_url'=>'']));
wpcheck($fallback['preview']['whatsapp']['image_url']===$config['template_header_image_url'],'Cambió la compatibilidad con la imagen por defecto.');
foreach(['http://example.invalid/a.jpg','javascript:alert(1)','https://user:pass@example.invalid/image.png'] as $url) {
    wpreject(fn()=>ComposeService::review('campaign',array_replace($input,['whatsapp_header_image_url'=>$url])),'Se aceptó una URL inválida.');
}
$files=json_encode([['name'=>'ultimo-email.txt','type'=>'text/plain','content'=>base64_encode('Solo email')]]);
$s=$pdo->prepare("INSERT dbo.SendMail_Templates(branch_id,name,subject,html_body,attachments_json,is_active) OUTPUT INSERTED.id VALUES(1,'Preview mail','Asunto exclusivo del email','<p>Email</p>',?,1)"); $s->execute([$files]); $mailId=(int)$s->fetchColumn();
$mixed=ComposeService::review('campaign',array_replace($input,['channel'=>'both','template_id'=>$mailId]));
wpcheck($mixed['preview']['email_enabled'] && $mixed['preview']['subject']==='Asunto exclusivo del email' && count($mixed['preview']['attachments'])===1,'Se perdió la revisión de email en el envío mixto.');
$noImage=$definition; array_shift($noImage);
$s=$pdo->prepare('UPDATE dbo.SendMail_WhatsAppTemplates SET components_json=? WHERE id=?'); $s->execute([json_encode($noImage),$waId]);
wpreject(fn()=>ComposeService::review('campaign',$input),'Se aceptó una imagen para una plantilla sin encabezado de imagen.');
$s->execute([json_encode($definition),$waId]);
file_put_contents(STORAGE_PATH.'/whatsapp-preview-fixture.json',json_encode(['wa_id'=>$waId,'mail_id'=>$mailId],JSON_THROW_ON_ERROR));
echo "WHATSAPP PREVIEW OK: sin restos de email, imagen por campaña, snapshot fijo, variables, pie, botones, URLs y compatibilidad mixta. Sin red.\n";
