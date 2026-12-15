<?php
declare(strict_types=1);
require __DIR__.'/../app/WhatsAppTemplateCreate.php';
require __DIR__.'/../app/WhatsAppBusinessService.php';
require __DIR__.'/../app/WhatsAppRepository.php';
require __DIR__.'/../app/WhatsAppPhone.php';
require __DIR__.'/../app/WhatsAppTemplateEdit.php';
function ccheck(bool $ok, string $message): void { if (!$ok) throw new RuntimeException($message); }
function creject(array $data): void {
    try { WhatsAppTemplateCreate::definition($data); } catch (InvalidArgumentException) { return; }
    throw new RuntimeException('Se aceptó una definición inválida: '.json_encode($data));
}
$base = ['name'=>'promo_diciembre','category'=>'MARKETING','language'=>'es_AR','body'=>'Hola {{1}}, tu plan es {{2}}. Consultanos.',
    'variables'=>[1=>'razon_social',2=>'plan_contratado'],'examples'=>[1=>'Ana',2=>'Fibra 100'],
    'header'=>'TEXT','header_text'=>'Novedades','footer'=>'Respondé BAJA para salir.',
    'buttons'=>[['type'=>'QUICK_REPLY','text'=>'Consultar']]];
$definition = WhatsAppTemplateCreate::definition($base); $payload = $definition['payload'];
ccheck($payload['components'][1]['example']['body_text'] === [['Ana','Fibra 100']], 'Ejemplos fuera de orden.');
$template = ['name'=>$payload['name'],'language'=>$payload['language'],'category'=>'MARKETING','components_json'=>json_encode($payload['components']),
    'body_variables_json'=>json_encode(array_values($definition['input']['variables']))];
$send = WhatsAppBusinessService::buildTemplatePayload([], $template, ['razon_social'=>'Cliente real','plan_contratado'=>'Plan real']);
ccheck($send['components'][0]['parameters'][0]['text'] === 'Cliente real' && $send['components'][0]['parameters'][1]['text'] === 'Plan real', 'La plantilla no es compatible con el envío actual.');
ccheck(WhatsAppBusinessService::templatePreview([], $template, ['razon_social'=>'Cliente real','plan_contratado'=>'Plan real'])['body'] === 'Hola Cliente real, tu plan es Plan real. Consultanos.', 'Vista previa incompatible.');
foreach ([['name'=>'MAYUSCULAS'],['name'=>'nombre con espacios'],['category'=>'AUTHENTICATION'],['language'=>'xx'],['body'=>''],['body'=>str_repeat('a',1025)],
    ['body'=>'Hola {{2}}, consultanos.'],['body'=>'Hola {{nombre}}, consultanos.'],['body'=>'Hola {{1}'],['body'=>'{{1}} hola.'],['body'=>'Hola {{1}}'],['body'=>'Hola {{1}}{{2}}.'],
    ['variables'=>[1=>'invoice_url',2=>'plan_contratado']],['examples'=>[1=>'Ana']],['examples'=>[1=>"Ana\nMaría",2=>'Plan']],['variables'=>'invalid'],
    ['header_text'=>'Hola {{1}}'],['header'=>'VIDEO'],['media_id'=>'../../imagen','header'=>'IMAGE'],['footer'=>str_repeat('a',61)],
    ['buttons'=>[['type'=>'URL','text'=>'Ver','url'=>'javascript:alert(1)']]],['buttons'=>[['type'=>'URL','text'=>'Ver','url'=>'https://example.com/{{1}}']]],
    ['buttons'=>[['type'=>'URL','text'=>'Ver','url'=>'https://user:pass@example.com/']]],
    ['buttons'=>[['type'=>'QUICK_REPLY','text'=>'A'],['type'=>'URL','text'=>'B','url'=>'https://example.com']]],
    ['buttons'=>[['type'=>'QUICK_REPLY','text'=>'Igual'],['type'=>'QUICK_REPLY','text'=>'Igual']]],['buttons'=>array_fill(0,4,['type'=>'QUICK_REPLY','text'=>'A'])]
] as $change) creject(array_replace($base,$change));
$plain = WhatsAppTemplateCreate::definition(array_replace($base,['body'=>'Hola, conocé nuestras novedades.','variables'=>[],'examples'=>[],'header'=>'NONE','buttons'=>[]]));
ccheck(!isset($plain['payload']['components'][0]['example']), 'Texto sin variables agregó ejemplos.');
$utility = WhatsAppTemplateCreate::definition(array_replace($base,['category'=>'UTILITY','variables'=>[1=>'client_name',2=>'amount_label'],
    'buttons'=>[['type'=>'URL','text'=>'Portal','url'=>'https://example.com/portal']]]));
ccheck($utility['payload']['category']==='UTILITY', 'Categoría perdida.');
$image = WhatsAppTemplateCreate::definition(array_replace($base,['header'=>'IMAGE','media_id'=>str_repeat('a',64)]));
ccheck($image['payload']['components'][0] === ['type'=>'HEADER','format'=>'IMAGE'], 'La imagen envía una URL privada a Meta.');
echo "TEMPLATE CREATE VALIDATION OK: formatos, variables, ejemplos, categorías, botones y compatibilidad de envío.\n";
