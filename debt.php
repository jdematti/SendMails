<?php
declare(strict_types=1);
require __DIR__ . '/app/bootstrap.php';
Auth::requirePermission('campaign.prepare');
$pageTitle = 'Avisos de deuda';
$pageSubtitle = 'Un aviso por abonado y canal con las facturas impagas cuyo primer vencimiento está dentro del período elegido.';
$mail = TemplateRepository::all(true, true);
$wa = array_filter(WhatsAppRepository::readyTemplates('campaign'), [WhatsAppRepository::class,'isDebtTemplate']);
$config = ['branch'=>BranchRepository::currentId(), 'csrf'=>csrf_token(),
    'permissions'=>array_filter(Access::effective(Auth::currentUser()))];
require __DIR__.'/app/layout/header.php';
?>
<div id="debtStatus" role="status" aria-live="polite"></div>
<div id="debtApp">
<section class="card" id="setup">
<form id="debtForm">
<div class="form-grid">
    <div class="field"><label for="debtFrom">Primer vencimiento desde</label>
    <input type="date" id="debtFrom" name="debt_from" required min="1753-01-01" max="<?= date('Y-m-d', strtotime('yesterday')) ?>" value="<?= DebtNotice::startDate() ?>">
    <span class="hint">Hasta ayer, inclusive. Cambiá la fecha y pulsá Actualizar deudas.</span></div>
    <div class="field"><label for="channel">Canal de envío</label>
    <select name="channel" id="channel"><option value="email">Email</option><option value="whatsapp">WhatsApp</option><option value="both">Email + WhatsApp</option></select></div>
    <div class="field"><label for="when">Cuándo enviar</label>
    <select id="when"><option value="now">Al confirmar</option><option value="later">Programar</option></select></div>
    <div class="field" id="later" hidden><label for="schedule">Fecha y hora de inicio</label>
    <input type="datetime-local" name="scheduled_at" id="schedule" min="<?= date('Y-m-d\TH:i',time()+60) ?>"></div>
    <div class="field"><label for="batchName">Nombre para seguimiento</label>
    <input id="batchName" name="name" value="Avisos de deuda · <?= date('d/m/Y H:i') ?>" required maxlength="150"></div>
    <div class="field" id="mailField"><label for="mailTemplate">Plantilla de email</label>
    <select id="mailTemplate" name="template_id"><?php foreach ($mail as $t): ?><option value="<?= (int)$t['id'] ?>"><?= e($t['name']) ?></option><?php endforeach; ?></select>
    <?php if (!$mail): ?><span class="hint">Falta publicar una plantilla con {{facturas_vencidas}}.
    <?php if (Auth::can('templates.campaign.view')): ?><a href="template_edit.php?mode=html&amp;preset=debt">Crear aviso de deuda</a><?php endif; ?></span><?php endif; ?></div>
    <div class="field" id="waField" hidden><label for="waTemplate">Plantilla de WhatsApp</label>
    <select id="waTemplate" name="whatsapp_template_id"><?php foreach ($wa as $t): ?><option value="<?= (int)$t['id'] ?>"><?= e($t['name'].' · '.$t['language']) ?></option><?php endforeach; ?></select>
    <?php if (!$wa): ?><span class="hint">Falta aprobar y sincronizar aviso_deuda_detalle en Meta (Utilidad, tres variables).</span><?php endif; ?></div>
</div>
<h2>Abonados con deuda</h2>
<p class="hint">Se seleccionan todos al cargar. El importe corresponde al segundo vencimiento. Se excluyen facturas en convenio y cuentas con inconsistencias.</p>
<div class="actions">
<input type="search" id="filter" aria-label="Buscar abonado" placeholder="Nombre, código, email o teléfono">
<button type="button" class="btn secondary" id="all">Seleccionar resultados</button>
<button type="button" class="btn secondary" id="none">Quitar resultados</button>
<button type="button" class="btn secondary" id="refresh">Actualizar deudas</button>
</div>
<p id="summary" aria-live="polite"></p>
<div class="table-wrap"><table><thead><tr><th>Incluir</th><th>Abonado</th><th>Facturas vencidas</th><th>Total</th><th>Email</th><th>WhatsApp</th></tr></thead><tbody id="debtRows"></tbody></table></div>
<div class="actions">
<button type="button" class="btn secondary" id="prev">Anterior</button><span id="page"></span>
<button type="button" class="btn secondary" id="next">Siguiente</button>
<button type="submit" id="review" disabled>Revisar envío →</button>
</div>
</form>
</section>
<section class="card" id="check" hidden>
<h2>Revisar avisos</h2>
<p id="counts"></p><p class="hint" id="omissions"></p>
<div class="field"><label for="example">Vista previa por abonado</label><select id="example"></select></div>
<p id="subject"></p>
<iframe class="preview-frame" id="mailPreview" title="Vista previa del email" sandbox=""></iframe>
<div id="waPreview"></div>
<p class="hint">Antes de enviar se vuelve a consultar la deuda. Si cambió, se bloquea ese aviso y deberá prepararse de nuevo.</p>
<p class="alert warning" id="denied" hidden>Faltan permisos para enviar o programar por los canales elegidos.</p>
<div class="actions"><button id="back" class="btn secondary">Modificar selección</button><button id="confirm">Confirmar</button></div>
</section>
</div>
<script type="application/json" id="debtConfig"><?= json_encode($config,JSON_HEX_TAG|JSON_THROW_ON_ERROR) ?></script>
<script src="assets/js/whatsapp-preview.js?v=<?= filemtime(__DIR__.'/assets/js/whatsapp-preview.js') ?>" defer></script>
<script src="assets/js/debt.js?v=<?= filemtime(__DIR__.'/assets/js/debt.js') ?>" defer></script>
<?php require __DIR__.'/app/layout/footer.php'; ?>
