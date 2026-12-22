<?php
if (!isset($demo,$hidden)) exit;
$preview=$preview??false;
$step=$demo['state']['step']??'start';
$shortcuts=match($step){
    'line'=>$real?[]:['30123456'=>'DNI · 2 servicios','28456789'=>'DNI · 1 servicio','30712345671'=>'CUIT · 154 servicios','123456'=>'123456 · Con deuda','654321'=>'654321 · Al día'],
    'start'=>['Hola'=>'Hola'],
    'selector'=>['TODOS'=>'Ver todos','ASESOR'=>'Asesor'],
    'proof'=>['ADJUNTO'=>'Adjuntar comprobante','MENÚ'=>'Menú'],
    'pdf'=>['ÚLTIMA'=>'Última','PENDIENTES'=>'Pendientes','TODAS'=>'Todas','MENÚ'=>'Menú'],
    'plans'=>['SOLICITAR'=>'Solicitar convenio','MENÚ'=>'Menú'],
    'human'=>[],
    'menu'=>empty($demo['log'][array_key_last($demo['log'])]['items'])?['MENÚ'=>'Menú']:[],
    default=>['MENÚ'=>'Menú','ASESOR'=>'Asesor']
};
if (in_array($step,['line','flow','debt','payment'],true)) $shortcuts['ADJUNTO']='Adjuntar comprobante';
if (!empty($demo['state']['more']) && in_array($step,['debt','history','pdf','payment','lines','plans'],true)) $shortcuts['MÁS']='Más';
?>
<link rel="stylesheet" href="assets/css/bot-simulator.css?v=<?= filemtime(__DIR__.'/../../assets/css/bot-simulator.css') ?>">
<section class="card" id="simulador" data-view="native">
<div class="sim-top"><h2>Simulador</h2>
<form method="post"><?= $hidden ?><button name="action" value="reset">↻ Reiniciar</button></form></div>
<?php if ($preview): ?><p>Prueba privada del borrador · <a href="whatsapp_bot.php#constructor">Volver al constructor</a></p><?php endif ?>
<?php if ($canRead): ?>
<nav class="sim-mode" aria-label="Datos del simulador">
<a href="whatsapp_bot.php<?= $preview?'?preview=1':'' ?>#simulador" <?= !$real?'aria-current="page"':'' ?>>Demo</a>
<a href="whatsapp_bot.php?source=branch<?= $preview?'&amp;preview=1':'' ?>#simulador" <?= $real?'aria-current="page"':'' ?>>Datos de la sucursal</a>
</nav>
<?php endif ?>
<p class="sim-info"><?= $real?'Solo lectura · '.e(BranchRepository::selected()['name']).' · Sin WhatsApp ni correos. Ingresá DNI, CUIT o línea. Acceso de operador.':'Vista de cliente · Datos ficticios, sin envíos' ?></p>
<?php if ($real && defined('SENDMAILS_LOCAL_FIXTURE')): ?><p class="sim-info">Entorno de prueba aislado. Solo datos ficticios, sin acceso comercial.</p><?php endif ?>
<?php if ($real && !$canDownload): ?><p>La descarga requiere el permiso de exportar facturas.</p><?php endif ?>
<div class="sim-views" role="group" aria-label="Vista del chat">
<button type="button" data-view-option="native" aria-pressed="true">WhatsApp real</button>
<button type="button" data-view-option="rich" aria-pressed="false">Enriquecida</button>
</div>
<form method="post" class="sim-phone">
<?= $hidden ?><input type="hidden" name="action" value="simulate">
<div class="sim-head"><span class="sim-avatar"><svg viewBox="0 0 24 24" width="24" fill="none" stroke="currentColor" stroke-width="1.8"><rect x="3" y="6" width="18" height="14" rx="5"/><path d="M12 6V2M8 11v2m8-2v2m-7 3h6"/></svg></span><div><strong><?= e(BranchRepository::selected()['name']) ?></strong><small><?= $step==='human'?'Esperando a un asesor':'en línea' ?></small></div></div>
<div class="sim-log" role="log" aria-label="Conversación simulada">
<span class="sim-day">Hoy</span>
<?php foreach($demo['log'] as $i=>$msg): ?>
<div class="sim-msg sim-sent"><?= e($msg['sent']==='ADJUNTO'?'📎 Comprobante.pdf':$msg['sent']) ?><small><?= e($msg['time']) ?> <span>✓✓</span></small></div>
<?php if(isset($msg['text'])): ?>
<?php $custom=isset($msg['topic']); ?>
<?php if ($custom): ?>
<?php foreach (WhatsAppBot::messages($msg) as $part): ?>
<div class="sim-msg sim-native">
<div class="sim-body"><?= preg_replace('/\*([^*\n]+)\*/u','<strong>$1</strong>',e($part['text'])) ?><small><?= e($msg['time']) ?></small></div>
<?php foreach ($part['buttons']??[] as $key=>$title):
    $pdfAction=isset($demo['state']['downloads'][$key]);
    $enabled=$pdfAction?(!$real || $canDownload):($i===array_key_last($demo['log']) ||
        ($key==='MENÚ' && $step==='debt' && isset($msg['files'][0]) && isset($demo['state']['downloads'][$msg['files'][0]['ticket']])));
?>
<button class="sim-reply" name="choice" value="<?= e((string)$key) ?>" <?= $enabled?'':'disabled' ?>><?= e($title) ?></button>
<?php endforeach ?>
</div>
<?php endforeach; endif ?>
<?php $summary=$msg['summary']??null; $rows=$msg['planRows']??[]; ?>
<div class="sim-msg<?= $custom?' sim-rich':'' ?><?= ($summary || $rows)?' sim-debt':'' ?>">
<?php if ($summary): ?>
<div class="sim-total"><strong>Total pendiente</strong><strong><?= e($summary['total']) ?></strong></div>
<div class="sim-dates"><span>Vencido <?= e($summary['late']) ?></span><span>A vencer <?= e($summary['future']) ?></span></div>
<?php elseif ($rows): ?>
<strong class="sim-plan-title">Tus convenios vigentes</strong>
<?php else: ?>
<div class="sim-body"><?= e($msg['text']) ?><small><?= e($msg['time']) ?></small></div>
<?php endif ?>
<?php foreach ($msg['files']??(isset($msg['pdf'])?[$msg]:[]) as $file): ?>
<?php if ($summary): $detail=$file['details']; ?>
<div class="sim-invoice">
<div class="sim-total"><strong>Factura <?= e($file['number']) ?></strong><strong><?= e($detail['amount']) ?></strong></div>
<div class="sim-dates"><span>Emisión <?= e($detail['issued']) ?></span><span>Vto. <?= e($detail['due']) ?></span></div>
<?php endif ?>
<?php if ($real && $canDownload && isset($file['ticket']) && ($demo['state']['verified']??null)==='operator' && $file['line']===$demo['state']['line'] && $file['client']===$demo['state']['client']): ?>
<button type="submit" class="sim-file" name="download" value="<?= e($file['ticket']) ?>"><b>PDF</b> Descargar factura <?= e($file['number']??'') ?> ↓</button>
<?php else: ?>
<div class="sim-file"><b>PDF</b> <?= e(WhatsAppBot::filename($file)) ?> · <?= $real?'No disponible':'Demo' ?></div>
<?php endif ?>
<?php if ($summary): ?></div><?php endif ?>
<?php endforeach ?>
<?php if ($summary || $rows): ?>
<?php foreach ($summary['plans']??[] as $plan): ?><div class="sim-body"><?= e($plan) ?></div><?php endforeach ?>
<?php $previous=null; foreach ($rows as $row): ?>
<?php if ($previous!==$row['id']): $previous=$row['id']; ?>
<div class="sim-plan-id">Convenio <?= e((string)$previous) ?></div>
<?php endif ?>
<?php if (isset($row['balance'])): ?>
<div class="sim-balance"><span>Saldo pendiente</span><strong><?= e($row['balance']) ?></strong></div>
<?php else: $tone=match($row['status']){'Pagada'=>'paid','Vencida'=>'late',default=>'pending'}; ?>
<div class="sim-quota sim-<?= $tone ?>">
<div><strong>Cuota <?= e($row['quota']) ?></strong><span>Vto. <?= e($row['due']) ?></span></div>
<div><strong><?= e($row['amount']) ?></strong><span class="sim-badge"><?= e($row['status']) ?></span></div>
</div>
<?php endif; endforeach ?>
<?php if (!$summary): ?><div class="sim-plan-hint">Para pedir un convenio, escribí SOLICITAR.</div><?php endif ?>
<div class="sim-body"><small><?= e($msg['time']) ?></small></div>
<?php endif ?>
<?php foreach ($msg['buttons']??[] as $key=>$title): ?>
<button class="sim-reply" name="choice" value="<?= e((string)$key) ?>" <?= $i===array_key_last($demo['log'])?'':'disabled' ?>><?= e($title) ?></button>
<?php endforeach ?>
<?php if (!empty($msg['items'])): ?>
<button type="button" class="sim-open" aria-haspopup="dialog" <?= $i===array_key_last($demo['log'])?'':'disabled' ?>>☷ &nbsp; <?= e($msg['open']??'Ver opciones') ?></button>
<?php endif ?>
</div>
<?php endif; endforeach ?>
</div>
<?php if ($step==='human'): ?>
<div class="sim-stop">Atención derivada. Reiniciá para probar otra consulta.</div>
<?php else: ?>
<div class="sim-foot">
<?php if ($shortcuts): ?><div class="sim-chips<?= in_array($step,['proof','line','start'],true)?'':' sim-rich' ?>"><?php foreach($shortcuts as $key=>$value): ?><button name="choice" value="<?= e((string)$key) ?>"><?= e($value) ?></button><?php endforeach ?></div><?php endif ?>
<div class="sim-compose"><input name="input" aria-label="Mensaje" placeholder="<?= $step==='line'?'DNI o CUIT':'Mensaje' ?>" maxlength="120" autocomplete="off" <?= $step==='line'?'inputmode="numeric"':'' ?>>
<button type="submit" aria-label="Enviar mensaje"><svg width="23" height="23" viewBox="0 0 24 24" fill="currentColor"><path d="M3 3 23 12 3 21 5 13 16 12 5 11Z"/></svg></button></div></div>
<?php endif ?>
<?php if(!empty($msg['items'])): ?>
<div class="sim-overlay" hidden><div role="dialog" aria-modal="true" aria-label="<?= e($msg['open']??'Menú') ?>" class="sim-sheet"><div class="sim-title"><button type="button" aria-label="Cerrar menú">×</button><?= e($msg['open']??'Menú') ?></div>
<div class="sim-list"><?php foreach ($msg['items'] as $key=>$item): ?><button name="choice" value="<?= e((string)$key) ?>"><?php if(is_numeric($key)): ?><span><?= (int)$key ?></span><?php endif ?><div><?= e($item) ?><?php if(isset($msg['details'][$key])): ?><small style="display:block;color:#52646d;margin-top:3px"><?= e($msg['details'][$key]) ?></small><?php endif ?></div></button><?php endforeach ?></div>
</div></div>
<?php endif ?>
</form>
<p class="sim-info"><span class="sim-native">Vista previa de los mensajes y botones del bot. La apariencia puede variar según el celular.</span><span class="sim-rich">Tarjetas y accesos rápidos exclusivos del simulador.</span></p>
<div class="sim-error" role="alert"></div>
</section>
<script defer src="assets/js/bot-simulator.js?v=<?= filemtime(__DIR__.'/../../assets/js/bot-simulator.js') ?>"></script>
