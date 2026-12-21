<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli' || !isset($demo)) exit(1);
$flow=BotFlow::initial(WhatsAppBot::DEFAULTS);
BotFlow::validate($flow);
$flow['nodes']['root']['text']='Hola {{nombre}} · {{linea}}';
$flow['nodes']['root']['links'][0]['to']='support';
$flow['nodes']+=[
    'support'=>['type'=>'buttons','name'=>'Soporte','text'=>'¿Qué necesitás?','links'=>[['key'=>'1','to'=>'ask'],['key'=>'2','to'=>'root']]],
    'ask'=>['type'=>'input','key'=>'motivo','name'=>'Consulta','text'=>'Contanos el motivo','next'=>'query'],
    'query'=>['type'=>'query','name'=>'Datos de cuenta','next'=>'check'],
    'check'=>['type'=>'condition','name'=>'Saldo','rule'=>'debt','next'=>'answer','otherwise'=>'root'],
    'answer'=>['type'=>'message','name'=>'Detalle','text'=>'{{dato_motivo}} · {{deuda_total}}','next'=>'n1']
];
BotFlow::validate($flow);
$trial=new WhatsAppBot(new BotDemo(0),['flow'=>$flow,'version'=>4]+WhatsAppBot::DEFAULTS,$phone);
$st=[];
$flowTest=$flow;
$flowTest['texts']['document']='Ingresá tu documento de prueba';
$flowTest['texts']['openServices']='Elegir servicio';
$custom=new WhatsAppBot(new BotDemo(0),['flow'=>$flowTest]+WhatsAppBot::DEFAULTS,$phone);
botCheck(str_contains($custom->reply($st,'Hola')['text'],'documento de prueba'),'Personalización de ingreso');
botCheck($custom->reply($st,'30123456')['open']==='Elegir servicio','Personalización del selector');
$custom->reply($st,'1');
botCheck(isset($custom->reply($st,'8')['details']),'Cambio de servicio desde el constructor');
$st=[];
botCheck($trial->reply($st,'123456')['text']==='Hola Alex · 123456','Variables tras identificación');
botCheck($trial->reply($st,'1')['buttons'][1]==='Consulta','Submenú');
botCheck($trial->reply($st,'1')['text']==='Contanos el motivo','Pregunta');
botCheck($trial->reply($st,'Prueba')['text']==='Prueba · $195,00','Consulta condicional');
botCheck(isset($trial->reply($st,'CONTINUAR')['files'][0]),'Acción reutilizada');
botCheck(isset($trial->reply($st,'MENU')['items']),'Volver al inicio');
botCheck(isset($trial->reply($st,'9')['handoff']),'Asesor');
$st=[];
$trial->reply($st,'654321');$trial->reply($st,'1');$trial->reply($st,'1');
botCheck(isset($trial->reply($st,'Otro')['items']),'Rama sin deuda');
$trial->reply($st,'0');botCheck(!$st,'Cerrar');
foreach ([['check','next','query'],['ask','next','missing'],['ask','text','{{clave}}'],['root','active',false],['n1','action','sql']] as [$block,$prop,$invalid]){
    $bad=$flow;
    $bad['nodes'][$block][$prop]=$invalid;
    try{BotFlow::validate($bad);throw new RuntimeException('Validación ausente: '.$prop);}catch(DomainException){}
}
$v=BotFlowStore::save(1,1,0,'draft',$flow);
botCheck(!isset(BotRuntime::config(1)['flow']),'Borrador aislado');
try{BotFlowStore::save(1,2,0,'publish',[]);throw new RuntimeException('Conflicto sin detectar');}catch(DomainException){}
$pub=BotFlowStore::save(1,2,$v,'publish',[]);
botCheck(BotRuntime::config(1)['version']===$pub,'Versión activa');
$copy=BotFlowStore::save(2,1,0,'copy',[],1);
botCheck(BotFlowStore::latest(2)['flow']===$flow && !isset(BotRuntime::config(2)['flow']),'Copia sin publicar');
try{BotFlowStore::save(1,1,$pub,'restore',[],$copy);throw new RuntimeException('Restauración ajena');}catch(DomainException){}
BotFlowStore::save(1,1,$pub,'restore',[],$v);
botCheck(count(BotFlowStore::history(1))===3 && BotRuntime::config(1)['version']===$pub,'Restaurar sin publicar');
echo "FLUJO OK · validación, menú, condiciones, datos, historial, copia y publicación aislada.\n";
