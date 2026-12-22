<?php
if (empty($builder) || !isset($b,$hidden)) exit;
$latest=BotFlowStore::latest($b);
$graph=$latest['flow']??BotFlow::initial($cfg);
$graph['texts']+=BotFlow::TEXTS;
$sourceBranches=Auth::isAdmin()?BranchRepository::active():BranchRepository::forUser($actor);
$flowData=['graph'=>$graph,'revision'=>$latest['id']??0,'types'=>BotFlow::TYPES,'rules'=>BotFlow::RULES,
    'vars'=>BotFlow::VARS,'actions'=>array_combine(BotFlow::ACTIONS,array_merge(array_slice(WhatsAppBot::LEGACY,0,8),array_slice(WhatsAppBot::MENU,3,4),['Deuda y PDF','Pago e historial'])),
    'editable'=>$editor,'published'=>$cfg['version']??0];
?>
<link rel="stylesheet" href="assets/css/bot-builder.css?v=<?= filemtime(__DIR__.'/../../assets/css/bot-builder.css') ?>">
<section class="card" id="constructor">
<script type="application/json" id="flow-data"><?= json_encode($flowData,JSON_HEX_TAG|JSON_HEX_AMP|JSON_THROW_ON_ERROR) ?></script>
<form hidden id="flow-auth" style="display:none"><?= $hidden ?></form>
<div class="bf-bar"><div><h2>Constructor de conversaciones</h2>
<p><?= e(BranchRepository::selected()['name']) ?> · <?= isset($cfg['version'])?'Publicada v'.(int)$cfg['version']:'Menú original activo' ?> · <?= $latest?'Edición v'.$latest['id']:'Sin guardar' ?></p></div>
<div class="bf-tools">
<button data-op="validate">Validar</button><button data-op="preview">▷ Probar en simulador</button>
<?php if ($editor): ?><button data-op="draft">Guardar borrador</button><?php endif ?>
<?php if ($publisher): ?><button class="bf-primary" data-op="publish" <?= !$latest || $latest['event']==='publish'?'disabled':'' ?>>Publicar versión</button><?php endif ?>
</div></div>
<div class="bf-notice" role="status">La prueba usa una copia privada. Solo publicar cambia el menú del bot.</div>
<div class="bf-tools"><button data-tab="map">Flujo</button><button data-tab="texts">Mensajes y botones</button><button data-tab="history">Versiones y copias</button></div>
<div id="bf-map">
<div class="bf-tools">
<?php if ($editor): ?><select aria-label="Tipo de bloque" id="bf-type"><?php foreach(BotFlow::TYPES as $code=>$name): ?><option value="<?= $code ?>"><?= e($name) ?></option><?php endforeach ?></select>
<button data-do="add">＋ Agregar bloque</button><button data-do="clone">Duplicar rama</button><button data-do="arrange">Ordenar mapa</button><?php endif ?>
<select aria-label="Ir al bloque" id="bf-focus"></select>
</div>
<div class="bf-grid"><div class="bf-scroll" tabindex="0" aria-label="Mapa de conversación"><div id="bf-board"></div></div>
<fieldset id="bf-inspector" <?= !$editor?'disabled':'' ?>></fieldset></div>
<small>Seleccioná un bloque para editarlo. Arrastrá el encabezado para moverlo. Las conexiones se eligen en el panel de edición. MENÚ vuelve al inicio, ASESOR deriva y SALIR finaliza.</small>
</div>
<fieldset id="bf-texts" hidden <?= !$editor?'disabled':'' ?>></fieldset>
<div id="bf-history" hidden>
<?php if ($editor): ?><div class="bf-tools"><select id="bf-source" aria-label="Sucursal de origen"><option value="">Elegí otra sucursal</option>
<?php foreach ($sourceBranches as $branch): if ((int)$branch['id']===$b) continue; ?><option value="<?= (int)$branch['id'] ?>"><?= e($branch['name']) ?></option><?php endforeach ?></select>
<button data-op="copy">Copiar última versión como borrador</button></div><?php endif ?>
<table><thead><tr><th>Versión</th><th>Fecha</th><th>Acción</th><th>Usuario</th><th></th></tr></thead><tbody>
<?php foreach (BotFlowStore::history($b) as $record): ?>
<tr><td>v<?= (int)$record['id'] ?></td><td><?= e($record['stamp']) ?></td><td><?= e(['draft'=>'Borrador','publish'=>'Publicación','copy'=>'Copia de sucursal','restore'=>'Restauración de versión'][$record['event']]) ?> <?= $record['origin']?(int)$record['origin']:'' ?></td><td>#<?= (int)$record['actor'] ?></td>
<td><?php if ($editor): ?><button data-op="restore" data-id="<?= (int)$record['id'] ?>">Restaurar como borrador</button><?php endif ?></td></tr>
<?php endforeach ?></tbody></table></div>
</section>
<script src="assets/js/bot-builder.js?v=<?= filemtime(__DIR__.'/../../assets/js/bot-builder.js') ?>" defer></script>
