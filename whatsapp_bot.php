<?php
declare(strict_types=1);
require __DIR__ . '/app/bootstrap.php';
Auth::requirePermission('inbox.view');
$b=(int)BranchRepository::currentId();
if (!$b || (!Auth::isAdmin() && !BranchRepository::userCanAccess((int)Auth::currentUser()['id'],$b))) {
    http_response_code(403);
    exit('Seleccioná una sucursal habilitada.');
}
$cfg=BotRuntime::config($b);
$pageTitle='Bot WhatsApp';
header('Cache-Control: private, no-store');
$canRead=Auth::can('clients.view') && Auth::can('invoice.view') && Auth::can('invoice.prepare');
$canDownload=$canRead && Auth::can('invoice.export');
$real=query_string('source')==='branch';
require __DIR__.'/app/layout/bot_flow_request.php';
$sourceQuery=$real?'?source=branch':'';
if ($preview) $sourceQuery.=$real?'&preview=1':'?preview=1';
$demoKey='bot_chat_doc_'.(int)Auth::currentUser()['id'].'_'.$b.($real?'_branch':'_demo').($preview?'_preview':'');
if ($real && (!$canRead || empty(BranchRepository::selected()['is_active']))) {
    unset($_SESSION[$demoKey]);
    http_response_code(403);
    exit('Sin permiso para consultar esta sucursal.');
}
if (isset($_SESSION[$demoKey]) && ($_SESSION[$demoKey]['version']??0)!==($cfg['version']??0)) unset($_SESSION[$demoKey]);
if ($real && time()-($_SESSION[$demoKey]['updated']??0)>$cfg['timeout']*60) unset($_SESSION[$demoKey]);
$accounts=$real?new BotAccounts($b):new BotDemo(0);
$bot=new WhatsAppBot($accounts,$cfg,$real?'':'5491112345678',$real);
$turn=static function(array &$demo,string $input) use ($bot,$cfg,$real,$canDownload):void {
    $last=$demo['log']?end($demo['log']):[];
    $label=$last['items'][$input]??$last['buttons'][$input]??$input;
    $state=&$demo['state'];
    if (isset($state['downloads'][$input])) {
        if ($real && !$canDownload) return;
        $label=$cfg['flow']['texts']['download']??'Descargar PDF';
    }
    $demo['updated']=time();
    try {
        $reply=$bot->reply($state,$input,$input==='ADJUNTO'?['id'=>'demo','mime_type'=>'application/pdf']:[]);
        if ($real && isset($reply['pdf'])) {
            $reply['ticket']=bin2hex(random_bytes(16));
            $reply['line']=$state['line'];
            $reply['client']=$state['client'];
        }
        if ($real && isset($reply['handoff'])) $reply['text'].="\nSolo simulación. No se generó ninguna solicitud.";
    } catch (Throwable $error) {
        $state=['step'=>'line'];
        $reply=['text'=>'No se pudo consultar la sucursal. Verificá la conexión e ingresá el documento nuevamente.'];
    }
    $demo['log'][]=['sent'=>$label,'time'=>date('H:i')]+$reply;
    $demo['log']=array_slice($demo['log'],-30);
};
if (!isset($_SESSION[$demoKey])) {
    $_SESSION[$demoKey]=['state'=>[],'log'=>[],'version'=>$cfg['version']??0];
    $turn($_SESSION[$demoKey],'Hola');
}
$notice='';
$modes=['off'=>'Desactivado','pilot'=>'Piloto','live'=>'Activo'];
$fields=['welcome'=>'Bienvenida','methods'=>'Medios de pago','handoff'=>'Derivación a un asesor','hours'=>'Horario de atención'];
if ($_SERVER['REQUEST_METHOD']==='POST') {
    verify_csrf();
    if ((int)($_POST['branch']??0)!==$b) {
        http_response_code(409);
        exit('Cambió la sucursal. Actualizá la página.');
    }
    $action=post_string('action');
    if (($real || $preview) && !in_array($action,['simulate','reset'],true)) {
        http_response_code(403);
        exit('El simulador de sucursal es de solo lectura.');
    }
    if (isset($_POST['download'])) {
        if (!$real || !$canDownload) { http_response_code(403); exit('Descarga no autorizada.'); }
        $chat=$_SESSION[$demoKey];
        foreach ($chat['log'] as $message) {
            foreach ($message['files']??[$message] as $entry) {
                if (!isset($entry['ticket']) || !hash_equals($entry['ticket'],post_string('download'))) continue;
                if (($chat['state']['verified']??null)!=='operator' ||
                    $entry['line']!==$chat['state']['line'] || $entry['client']!==$chat['state']['client']) break;
                $id=(string)$entry['pdf'];
                try {
                    if (!$accounts->canDownload($entry['client'],$entry['line'],$id)) break;
                    $bytes=BotRuntime::invoiceBytes($b,$id);
                } catch (Throwable $e) {
                    http_response_code(502);
                    exit('No se pudo recuperar el PDF de esta sucursal.');
                }
                header('Content-Type: application/pdf');
                header('X-Content-Type-Options: nosniff');
                header('Content-Disposition: attachment; filename="'.WhatsAppBot::filename($entry).'"');
                echo $bytes;
                exit;
            }
        }
        http_response_code(403);
        exit('Volvé a seleccionar la factura.');
    }
    if ($action==='save') {
        Auth::requirePermission('admin.meta');
        $new=['menuVersion'=>BotFlow::legacy($cfg)?1:2,'mode'=>post_string('mode'),'timeout'=>max(5,min(60,(int)post_string('timeout'))),'order'=>post_string('order')];
        $phones=[];
        foreach (explode(',',post_string('pilot')) as $raw) {
            if (!trim($raw)) continue;
            $phone=WhatsAppPhone::normalize($raw);
            if (!$phone) exit('Número de piloto inválido.');
            $phones[]=$phone;
        }
        $new['pilot']=implode(',',array_unique($phones));
        foreach ($fields as $key=>$label) $new[$key]=mb_substr(post_string($key),0,800);
        // Formularios antiguos conservan las opciones automáticas de la sucursal.
        foreach (['autoGreeting','autoAudio','greetingHours','greetingText','audioText'] as $key) $new[$key]=$cfg[$key];
        if (isset($_POST['autoSettings'])) {
            $new['autoGreeting']=isset($_POST['autoGreeting']);
            $new['autoAudio']=isset($_POST['autoAudio']);
            $new['greetingHours']=(int)post_string('greetingHours');
            $new['greetingText']=post_string('greetingText');
            $new['audioText']=post_string('audioText');
            if (!in_array($new['greetingHours'],[0,1,4,8,12,24,48,168],true)
                || mb_strlen($new['greetingText'])>1600 || mb_strlen($new['audioText'])>1600
                || ($new['autoGreeting'] && (BotRuntime::greeting($new)==='' || mb_strlen(BotRuntime::greeting($new))>4096))
                || ($new['autoAudio'] && $new['audioText']===''))
                exit('Revisá la frecuencia y los textos de las respuestas automáticas.');
        }
        $digits=str_split($new['order']);
        if (!isset($modes[$new['mode']]) || !ctype_digit($new['order']) || count(array_unique($digits))!==count($digits)
            || !in_array('0',$digits,true) || !in_array('9',$digits,true) || ($new['mode']==='pilot' && !$phones)
            || !$new['handoff'] || !$new['welcome']) exit('Verificá los mensajes, el piloto y las opciones del menú.');
        if ($new['mode']==='live' && empty($_POST['confirm'])) exit('Confirmá la activación para clientes.');
        $json=json_encode($new,JSON_THROW_ON_ERROR);
        $db=Database::pdo();
        $db->beginTransaction();
        try {
            BotRuntime::sql('UPDATE dbo.SendMail_BotSettings WITH(UPDLOCK,SERIALIZABLE) SET config=? WHERE branch_id=?
                IF @@ROWCOUNT=0 INSERT dbo.SendMail_BotSettings(branch_id,config) VALUES(?,?)',[$json,$b,$b,$json])->closeCursor();
            if ($new['mode']!==$cfg['mode'] || $new['pilot']!==$cfg['pilot']) {
                BotRuntime::sql("UPDATE dbo.SendMail_BotQueue SET status='skipped',payload=NULL WHERE branch_id=? AND status='pending'",[$b]);
                BotRuntime::sql('DELETE dbo.SendMail_BotSessions WHERE branch_id=? AND human=0',[$b]);
            }
            $db->commit();
        } catch (Throwable $e) {
            $db->rollBack();
            throw $e;
        }
        unset($_SESSION[$demoKey]);
    } elseif ($action==='simulate') {
        $input=mb_substr(post_string('choice',post_string('input')),0,120);
        if ($input!=='') $turn($_SESSION[$demoKey],$input);
    } elseif ($action==='reset') unset($_SESSION[$demoKey]);
    header('Location: whatsapp_bot.php'.($action==='save'?'?saved=1':$sourceQuery.'#simulador'));
    exit;
}
$labels=['pending'=>'En cola','incident'=>'Incidencias','human'=>'Derivaciones','proof'=>'Comprobantes','pdf'=>'PDF enviados','sent'=>'Respuestas','failed'=>'Errores','skipped'=>'Omitidos'];
$stats=BotRuntime::sql('SELECT status,COUNT(*) total FROM dbo.SendMail_BotQueue WHERE branch_id=? AND created>=DATEADD(day,-30,SYSDATETIME()) GROUP BY status',[$b])->fetchAll(PDO::FETCH_KEY_PAIR);
$filter=query_string('filter');
$exportJobs=query_string('export')==='jobs';
$jobs=BotRuntime::sql("SELECT ".($exportJobs?'':'TOP 100 ')."id,phone,line,invoice,status,note,created FROM dbo.SendMail_BotQueue WHERE branch_id=? AND status IN ('proof','incident','human','failed') AND (?='' OR status=?) ORDER BY id DESC",[$b,$filter,$filter]);
if ($exportJobs) XlsxExport::columns('seguimiento-bot',['id'=>'N.º','created'=>'Fecha','line'=>'Línea','status'=>'Estado','note'=>'Motivo','invoice'=>'Factura','phone'=>'Chat'],$jobs);
$jobs=$jobs->fetchAll(PDO::FETCH_ASSOC);
$hidden=csrf_field().'<input type="hidden" name="branch" value="'.$b.'">';
require __DIR__.'/app/layout/header.php';
?>
<style>
.bot-wrap{display:grid;gap:18px}.bot-columns{display:grid;grid-template-columns:repeat(auto-fit,minmax(min(100%,320px),1fr));gap:16px;align-items:start}.bot-wrap .card{padding:20px;min-width:0}.bot-wrap form{display:grid;gap:12px}.bot-wrap label{display:grid;gap:5px}.bot-wrap textarea{min-height:68px}.bot-wrap pre{white-space:pre-wrap;overflow-wrap:anywhere;font:inherit;background:#eef6fa;color:#18364d;padding:14px;border-radius:12px}.bot-counts{display:flex;flex-wrap:wrap;gap:20px}.bot-counts b{display:block;font-size:1.5rem}.bot-wrap nav{display:flex;gap:14px;flex-wrap:wrap}
</style>
<div class="bot-wrap">
<section class="card">
<h2><?= e(BranchRepository::selected()['name']) ?> · <?= e($modes[$cfg['mode']]) ?></h2>
<?php if(isset($_GET['saved'])): ?><p role="status">Configuración guardada.</p><?php endif ?>
<p>Actividad de los últimos 30 días</p>
<div class="bot-counts"><?php foreach ($labels as $k=>$label): ?><div><b><?= (int)($stats[$k]??0) ?></b><?= e($label) ?></div><?php endforeach ?></div>
</section>
<?php if ($builder && !$real && !$preview) require __DIR__.'/app/layout/bot_builder.php'; ?>
<div class="bot-columns">
<?php if (!$real && !$preview && Auth::can('admin.meta')): ?>
<section class="card">
<h2>Configuración</h2>
<form method="post"><?= $hidden ?>
<label>Modo<select name="mode"><?php foreach($modes as $key=>$value): ?><option value="<?= $key ?>" <?= $cfg['mode']===$key?'selected':'' ?>><?= e($value) ?></option><?php endforeach ?></select></label>
<label>Piloto · teléfonos separados por coma<input name="pilot" value="<?= e($cfg['pilot']) ?>"></label>
<label>Inactividad en minutos<input type="number" min="5" max="60" name="timeout" value="<?= (int)$cfg['timeout'] ?>"></label>
<?php foreach ($fields as $key=>$label): ?><label><?= e($label) ?><textarea name="<?= $key ?>" maxlength="800"><?= e($cfg[$key]) ?></textarea></label><?php endforeach ?>
<fieldset style="display:grid;gap:12px;min-width:0">
<legend>Respuestas automáticas de la sucursal</legend>
<input type="hidden" name="autoSettings" value="1">
<label style="display:block"><input type="checkbox" name="autoGreeting" value="1" <?= $cfg['autoGreeting']?'checked':'' ?>> Saludar cuando el bot no atiende a este teléfono</label>
<small>Con el bot apagado o fuera del piloto. No interrumpe una atención humana.</small>
<label>Frecuencia por teléfono<select name="greetingHours">
<?php foreach ([0,1,4,8,12,24,48,168] as $hours): ?>
<option value="<?= $hours ?>" <?= (int)$cfg['greetingHours']===$hours?'selected':'' ?>><?= $hours===0?'Cada mensaje':($hours===1?'Una vez por hora':"Una vez cada $hours horas") ?></option>
<?php endforeach ?>
</select></label>
<label>Saludo<textarea name="greetingText" rows="4" maxlength="1600"><?= e($cfg['greetingText']) ?></textarea></label>
<small>{{horario}} usa el horario de atención de arriba. Si está vacío, se omite el renglón que contiene esa variable.</small>
<label style="display:block"><input type="checkbox" name="autoAudio" value="1" <?= $cfg['autoAudio']?'checked':'' ?>> Responder a los audios con este aviso</label>
<label>Aviso para audios<textarea name="audioText" maxlength="1600"><?= e($cfg['audioText']) ?></textarea></label>
<small>El audio recibe solo este aviso, incluso con el bot activo o un operador asignado. No cambia el paso de la conversación.</small>
</fieldset>
<?php if (isset($cfg['flow'])): ?><input type="hidden" name="order" value="<?= e($cfg['order']) ?>"><small>El menú se administra en el constructor.</small><?php else: ?><label>Orden del menú · quitá dígitos para ocultar opciones<input name="order" required pattern="[0-9]{2,10}" value="<?= e($cfg['order']) ?>"></label>
<small><?php foreach((BotFlow::legacy($cfg)?WhatsAppBot::LEGACY:WhatsAppBot::MENU) as $k=>$v) echo e("$k $v · "); ?>9 y 0 son obligatorios.</small><?php endif ?>
<div><input id="live" type="checkbox" name="confirm" value="1"> <label style="display:inline" for="live">Confirmo el modo activo para todos los clientes de esta sucursal.</label></div>
<button class="btn" name="action" value="save">Guardar configuración</button>
</form></section>
<?php endif ?>
<?php $demo=$_SESSION[$demoKey]; require __DIR__.'/app/layout/bot_simulator.php'; ?>
</div>
<section class="card" style="overflow:auto"><h2>Seguimiento · últimos 100 registros</h2>
<p>Abrí el chat para revisar el mensaje y su adjunto. Al cerrar la conversación, el próximo mensaje iniciará una nueva sesión.</p>
<nav><a href="?">Todos</a><?php foreach(['proof','human','incident','failed'] as $k): ?><a href="?filter=<?= $k ?>"><?= e($labels[$k]) ?></a><?php endforeach ?></nav>
<table data-export="jobs"><thead><tr><th>N.º</th><th>Fecha</th><th>Línea</th><th>Motivo</th><th>Chat</th></tr></thead><tbody>
<?php foreach($jobs as $job): ?><tr><td><?= (int)$job['id'] ?></td><td><?= e($job['created']) ?></td><td><?= e($job['line']??'—') ?></td><td><?= e($job['note']??'') ?></td><td><a href="whatsapp_inbox.php#<?= $b ?>-<?= e($job['phone']) ?>"><?= e($job['phone']) ?></a></td></tr><?php endforeach ?>
</tbody></table><?php if (!$jobs): ?><p>Sin registros para este filtro.</p><?php endif ?></section></div>
<?php require __DIR__.'/app/layout/footer.php'; ?>
