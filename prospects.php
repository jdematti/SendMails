<?php
declare(strict_types=1);
require __DIR__ . '/app/bootstrap.php';
$pageTitle='Contactos potenciales'; $pageSubtitle='Agenda de marketing de la sucursal seleccionada.';
$q=query_string('q'); $tag=query_string('tag'); $page=max(1,(int)query_string('page','1'));
if (query_string('export')==='xlsx') {
    XlsxExport::columns('potenciales',['id'=>'ID','name'=>'Contacto','email'=>'Email','phone'=>'WhatsApp',
        'tags'=>'Etiquetas','origin'=>'Origen','is_active'=>'Activo','allow_email'=>'Permite email','allow_whatsapp'=>'Permite WhatsApp'],
        ProspectRepository::page($q,$tag,export:true));
}
$result=ProspectRepository::page($q,$tag,$page);
require __DIR__.'/app/layout/header.php';
?>
<section class="card"><div class="actions">
<?php if(Auth::can('prospects.create')): ?><a class="btn" href="prospect_edit.php">Nuevo contacto</a><?php endif; ?>
<?php if(Auth::can('prospects.import')): ?><a class="btn secondary" href="prospect_import.php">Importar CSV / Excel</a><?php endif; ?>
<?php if(Auth::can('campaign.prepare')): ?><a class="btn secondary" href="send.php?<?= e(http_build_query(['source'=>'prospects','q'=>$q,'tag'=>$tag])) ?>">Crear campaña con potenciales</a><?php endif; ?>
</div><p class="hint">Solo se envía por los canales autorizados para cada contacto. Las bajas de email y WhatsApp se respetan aunque figure autorizado.</p>
<form method="get" class="form-grid"><div class="field"><label for="q">Buscar</label><input id="q" name="q" value="<?= e($q) ?>" placeholder="Nombre, email, teléfono u origen"></div><div class="field"><label for="tag">Etiqueta</label><input id="tag" name="tag" value="<?= e($tag) ?>"></div><div class="field"><button type="submit">Buscar</button></div></form>
<div class="table-wrap"><table data-export="xlsx"><thead><tr><th>Contacto</th><th>Email</th><th>WhatsApp</th><th>Etiquetas / origen</th><th>Estado</th><th></th></tr></thead><tbody>
<?php foreach($result['rows'] as $r): ?><tr><td><?= e($r['name']) ?></td><td><?= e($r['email']??'—') ?><br><small><?= $r['allow_email']?'Autorizado':'Sin autorización' ?></small></td><td><?= e($r['phone']?:'—') ?><br><small><?= $r['allow_whatsapp']?'Autorizado':'Sin autorización' ?></small></td><td><?= e($r['tags']) ?><br><small><?= e($r['origin']) ?></small></td><td><?= $r['is_active']?'Activo':'Inactivo' ?></td><td><?php if(Auth::can('prospects.edit')): ?><a href="prospect_edit.php?id=<?= (int)$r['id'] ?>">Editar</a><?php endif; ?></td></tr><?php endforeach; ?>
<?php if(!$result['rows']): ?><tr><td colspan="6">No hay contactos para estos filtros.</td></tr><?php endif; ?></tbody></table></div>
<div class="pagination"><span><?= $result['total'] ?> contactos · Página <?= $page ?></span><?php if($page>1): ?><a class="btn secondary" href="?<?= e(http_build_query(['q'=>$q,'tag'=>$tag,'page'=>$page-1])) ?>">Anterior</a><?php endif; ?><?php if($page*50<$result['total']): ?><a class="btn secondary" href="?<?= e(http_build_query(['q'=>$q,'tag'=>$tag,'page'=>$page+1])) ?>">Siguiente</a><?php endif; ?></div></section>
<?php require __DIR__.'/app/layout/footer.php'; ?>
