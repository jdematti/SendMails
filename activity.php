<?php
declare(strict_types=1);
require __DIR__ . '/app/bootstrap.php';
$filters = ActivityRepository::filters($_GET);
$historyId=$filters['history_id']??0;
$canExportInvoices = Auth::can('invoice.export');
if (query_string('export') === 'batches' && !$historyId) ActivityRepository::exportBatches($filters);
if (query_string('export') === 'xlsx') {
    if (!$canExportInvoices && $filters['kind'] !== 'campaign') {
        http_response_code(403);
        exit('Para exportar facturas necesitás el permiso correspondiente.');
    }
    ActivityRepository::exportResults($filters);
}
$page = max(1, (int) query_string('page', '1'));
$showRecipients = $historyId || $filters['batch_id'] > 0 || $filters['status'] !== '' || query_string('recipients') === '1' || $page > 1;
$pageTitle = $filters['batch_id'] ? 'Detalle del envío' : 'Seguimiento de envíos';
$pageSubtitle = $filters['batch_id'] ? 'Consultá el resultado de cada destinatario.' : 'Elegí un envío para ver sus destinatarios y resultados.';
if ($historyId) {
    $pageTitle='Historial del teléfono';
    $pageSubtitle='Envíos de WhatsApp a este número en la sucursal actual. Elegí Todos en el estado para consultar también las entregas.';
}
$viewQuery = array_diff_key($filters, ['branch'=>true]) + ($showRecipients ? ['recipients'=>'1'] : []);
$campaignOnly = !$canExportInvoices && $filters['kind'] === '';
$detailExport = $canExportInvoices || $filters['kind'] === 'campaign' || $campaignOnly
    ? 'activity.php?' . http_build_query(($campaignOnly ? ['kind'=>'campaign'] : []) + $viewQuery + ['export'=>'xlsx'])
    : null;
$error = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    try {
        ActivityRepository::change(post_string('kind'), post_string('channel'), (int) post_string('batch_id'), post_string('action'));
        flash('success', 'Estado del envío actualizado.');
        redirect('activity.php?' . http_build_query($viewQuery));
    } catch (Throwable $e) { $error = $e->getMessage(); }
}
// Background refreshes do not render/consume session flashes like the full page.
csrf_token();
if (query_string('fragment') === '1') session_write_close();
$activityStarted = microtime(true);
$summary = ActivityRepository::summary($filters);
$batches = (!$showRecipients || $filters['batch_id']) ? ActivityRepository::batches($filters) : [];
$result = $showRecipients ? ActivityRepository::page($filters, $page) : ['rows'=>[], 'total'=>0];
$worker = WorkerRuntime::status();
header(sprintf('Server-Timing: activity;dur=%.1f', (microtime(true)-$activityStarted)*1000));
$fragment = query_string('fragment') === '1';
if ($fragment) header('Cache-Control: no-store');
if (!$fragment) {
    require __DIR__ . '/app/layout/header.php';
?>
<div class="page-actions"><div class="actions"><?php if ($showRecipients): ?><a class="btn secondary" href="activity.php">← Todos los envíos</a><?php else: ?><a class="btn" href="send.php">Crear campaña</a><a class="btn secondary" href="invoices.php">Preparar facturas</a><?php endif; ?></div><details class="more-actions"><summary>Más opciones</summary><div class="actions"><a href="logs.php">Historial de correos</a><a href="campaigns.php">Administrar campañas</a><a href="invoice_sends.php">Administrar lotes de facturas</a></div></details></div>
<section class="card filter-card"><form method="get" class="compact-filters">
    <div class="field"><label for="kind">Tipo</label><select id="kind" name="kind"><option value="">Todos</option><option value="campaign"<?= selected('campaign',$filters['kind']) ?>>Campañas</option><option value="invoice"<?= selected('invoice',$filters['kind']) ?>>Facturas</option></select></div>
    <?php if ($historyId): ?>
        <input type="hidden" name="history_id" value="<?= $historyId ?>">
        <input type="hidden" name="channel" value="whatsapp">
    <?php else: ?>
        <div class="field"><label for="channel">Canal</label><select id="channel" name="channel"><option value="">Todos</option><option value="email"<?= selected('email',$filters['channel']) ?>>Email</option><option value="whatsapp"<?= selected('whatsapp',$filters['channel']) ?>>WhatsApp</option></select></div>
    <?php endif; ?>
    <div class="field"><label for="status">Estado del destinatario</label><select id="status" name="status"><option value="">Todos</option><?php foreach (['pending','sending','sent','failed','skipped','accepted','delivered','read'] as $state): ?><option value="<?= e($state) ?>"<?= selected($state,$filters['status']) ?>><?= e(ActivityRepository::label($state)) ?></option><?php endforeach; ?></select></div>
    <?php if ($filters['batch_id']): ?><input type="hidden" name="batch_id" value="<?= $filters['batch_id'] ?>"><?php endif; ?>
    <?php if ($showRecipients): ?><input type="hidden" name="recipients" value="1"><?php endif; ?>
    <div class="actions"><button>Filtrar</button><a class="btn secondary" href="activity.php<?= $historyId?'?history_id='.$historyId:'' ?>">Limpiar</a></div>
</form></section>
<?php if (!$showRecipients && $detailExport): ?>
    <a class="btn" href="<?= e($detailExport) ?>"><?= $campaignOnly ? 'Descargar detalle XLSX de campañas' : 'Descargar detalle XLSX · todas las páginas' ?></a>
<?php endif; ?>
<p class="hint" id="activityRefresh" role="status">Se actualiza automáticamente cada 10 segundos.</p>
<div id="liveActivity">
<?php } ?>
<?php if ($error): ?><div class="alert error"><?= e($error) ?></div><?php endif; ?>
<?php require __DIR__ . '/app/layout/activity_metrics.php'; ?>
<?php if (($summary['attention'] ?? 0) || (($summary['sending'] ?? 0) && empty($worker['healthy']))): ?><div class="alert warning">Hay envíos cuyo resultado necesita revisión. Abrí su detalle antes de reenviarlos: podrían haber sido entregados.</div><?php endif; ?>
<?php if (!$showRecipients || $filters['batch_id']): ?>
<section class="card"><div class="section-heading"><h2><?= $filters['batch_id'] ? 'Resumen del envío' : 'Envíos recientes' ?></h2><?php if (!$showRecipients): ?><a href="?<?= e(http_build_query($viewQuery + ['recipients'=>'1'])) ?>">Ver todos los destinatarios →</a><?php endif; ?></div><div class="table-wrap bounded-table" tabindex="0" aria-label="Envíos recientes" data-scroll-key="batches"><table data-export="batches">
    <thead><tr><th>Envío</th><th>Canal</th><th>Progreso</th><th>Estado</th><th>Acciones</th></tr></thead><tbody>
    <?php foreach ($batches as $batch): ?>
        <tr><td><a href="activity.php?<?= e(http_build_query(['kind'=>$batch['kind'],'channel'=>$batch['channel'],'batch_id'=>$batch['batch_id']])) ?>"><?= e($batch['name']) ?></a></td>
        <td><?= $batch['channel']==='email' ? 'Email' : 'WhatsApp' ?></td>
        <td><div class="batch-progress"><progress aria-label="Destinatarios procesados" max="<?= (int) $batch['total'] ?>" value="<?= (int) $batch['processed'] ?>"></progress><span><?= e(number_format((int) $batch['processed'],0,',','.')) ?> / <?= e(number_format((int) $batch['total'],0,',','.')) ?></span></div><?php if ($batch['failed']): ?><span class="hint"><?= (int) $batch['failed'] ?> con error</span><?php endif; ?></td>
        <td><span class="status <?= e($batch['batch_status']) ?>"><?= e(ActivityRepository::label($batch['batch_status'])) ?></span></td><td>
        <?php if (!$filters['batch_id']): ?><a class="btn small secondary" data-batch-detail href="activity.php?<?= e(http_build_query(['kind'=>$batch['kind'],'channel'=>$batch['channel'],'batch_id'=>$batch['batch_id']])) ?>">Ver detalle</a><?php else: ?>
        <form method="post" data-access-activity class="actions"><?= csrf_field() ?><input type="hidden" name="kind" value="<?= e($batch['kind']) ?>"><input type="hidden" name="channel" value="<?= e($batch['channel']) ?>"><input type="hidden" name="batch_id" value="<?= (int) $batch['batch_id'] ?>">
            <?php if (in_array($batch['batch_status'],['queued','processing'],true)): ?><button name="action" value="pause" class="btn secondary">Pausar</button><?php endif; ?>
            <?php if ($batch['batch_status']==='paused'): ?><button name="action" value="resume">Continuar</button><?php endif; ?>
            <?php if (in_array($batch['batch_status'],['queued','processing','paused'],true)): ?><button name="action" value="stop" class="btn danger" data-confirm-stop>Detener</button><?php endif; ?>
        </form><?php endif; ?></td></tr>
    <?php endforeach; ?>
    <?php if (!$batches): ?><tr><td colspan="5">No hay envíos para estos filtros.</td></tr><?php endif; ?>
    </tbody></table></div><?php if (count($batches) === 100 && !$filters['batch_id']): ?><p class="hint">Se muestran los 100 envíos más recientes. Usá los filtros o las opciones de administración para consultar más historial.</p><?php endif; ?></section>
<?php endif; ?>
<?php if ($showRecipients): ?>
<section class="card" id="recipientResults">
    <div class="section-heading"><h2><?= $historyId?'Historial de WhatsApp':'Destinatarios y resultados' ?></h2><span class="hint"><?= e(number_format($result['total'],0,',','.')) ?> resultados</span></div>
    <?php if ($detailExport): ?>
        <div class="actions">
            <a class="btn secondary small" href="<?= e($detailExport) ?>"><?= $campaignOnly ? 'Exportar destinatarios de campañas a XLSX' : 'Exportar destinatarios a XLSX' ?></a>
            <span class="hint">Todas las páginas con los filtros aplicados</span>
        </div>
    <?php endif; ?>
    <div class="table-wrap bounded-table recipient-results" tabindex="0" aria-label="Destinatarios y resultados" data-scroll-key="recipients"><table data-xlsx="native">
    <thead><tr><th>Cliente</th><th>Destino</th><th>Envío</th><th>Programado</th><th>Resultado</th></tr></thead><tbody>
    <?php foreach ($result['rows'] as $row): ?><tr><td><?= e($row['client_name']) ?></td><td><?= e($row['recipient']) ?><br><small><?= $row['channel']==='email' ? 'Email' : 'WhatsApp' ?></small>
        <?php if (!$historyId && $row['channel']==='whatsapp'): ?>
            <br><a href="activity.php?history_id=<?= (int)$row['id'] ?>&amp;status=failed">Historial de fallos<?= isset($row['diagnostic'])?' ('.(int)$row['diagnostic']['failures'].')':'' ?></a>
        <?php endif; ?></td>
        <td><?= e($row['name']) ?></td><td><?= e(format_datetime($row['scheduled_at'])) ?></td><td><?= e(ActivityRepository::label($row['status'])) ?><?= $row['is_test'] ? ' · PRUEBA' : '' ?>
        <?php if (isset($row['diagnostic'])): $d=$row['diagnostic']; ?>
            <div class="wa-diagnostic">
                <strong><?= $d['code']!==''?'Meta '.e($d['code']).' · ':'' ?><?= e($d['category']) ?></strong>
                <div><?= e($d['description']) ?></div>
                <?php if ($d['warning']): ?><strong class="wa-warning"><?= e($d['warning']) ?> · <?= (int)$d['campaigns'] ?> campañas con 131026</strong><?php endif; ?>
                <details><summary>Ver detalle y recomendación</summary>
                    <p><b>Acción recomendada</b><br><?= e($d['action']) ?></p>
                    <p><b>Detalle técnico original</b><br><?= e($d['technical']) ?></p>
                    <small>Fallos registrados para este teléfono en la sucursal: <?= (int)$d['failures'] ?>.
                    Campañas con 131026 desde la última entrega confirmada: <?= (int)$d['campaigns'] ?>.</small>
                </details>
            </div>
        <?php elseif ($row['last_error']): ?><details><summary>Ver detalle</summary><?= e($row['last_error']) ?></details><?php endif; ?></td></tr><?php endforeach; ?>
    <?php if (!$result['rows']): ?><tr><td colspan="5">No hay destinatarios para estos filtros.</td></tr><?php endif; ?>
    </tbody></table></div><div class="pagination">
    <?php if ($page>1): ?><a class="btn secondary" href="?<?= e(http_build_query($viewQuery+['page'=>$page-1])) ?>">Anterior</a><?php endif; ?>
    <span>Página <?= $page ?> · <?= $result['total'] ?> resultados</span>
    <?php if ($page*50<$result['total']): ?><a class="btn secondary" href="?<?= e(http_build_query($viewQuery+['page'=>$page+1])) ?>">Siguiente</a><?php endif; ?>
</div></section>
<?php endif; ?>
<?php if (!$fragment): ?>
</div>
<script src="assets/js/activity.js" defer></script>
<?php require __DIR__ . '/app/layout/footer.php'; endif; ?>
