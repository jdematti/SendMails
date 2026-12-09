<div class="table-wrap"><table><thead><tr><th>Módulo / acción</th><th>Excepción</th><th>Permiso efectivo</th></tr></thead><tbody>
<?php foreach (Access::catalog() as $code=>$meta): $value=$overrides[$code]??null; $allowed=$user['role']==='Admin' || ($value===null ? in_array($code,$grants,true) : (bool)$value); ?>
<tr data-effective-permission="<?= e($code) ?>"><td><?= e($meta['group'].' · '.$meta['label']) ?></td><td><select name="permissions[<?= e($code) ?>]" aria-label="<?= e($meta['group'].' · '.$meta['label']) ?>">
<option value=""<?= ($value===null?' selected':'') ?>>Heredar</option><option value="1"<?= ($value===1?' selected':'') ?>>Permitir</option><option value="0"<?= ($value===0?' selected':'') ?>>Denegar</option></select></td>
<td data-effective><?= $allowed?'Permitido':'Denegado' ?> · <?= $user['role']==='Admin'?'Administrador protegido':($value===null?'Rol':'Excepción') ?></td></tr>
<?php endforeach; ?></tbody></table></div>

<?php $roleGrants=[]; foreach($roles as $r) $roleGrants[$r['id']]=Access::grants((int)$r['id']); ?>
<script type="application/json" id="roleGrants"><?= json_encode($roleGrants,JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT) ?></script>
<script src="assets/js/user-permissions.js" defer></script>
