<?php
declare(strict_types=1);
require __DIR__ . '/app/bootstrap.php';
$id=(int)query_string('id'); $error=''; $role=$id?Access::role($id):null;
if($id && !$role) { http_response_code(404); exit('Rol inexistente.'); }
$grants=$id?Access::grants($id):[];
if(query_string('copy')!=='') { $source=Access::role((int)query_string('copy')); $grants=Access::grants((int)query_string('copy')); $id=0; $role=['name'=>'Copia de '.($source['name']??''),'revision'=>0]; }
if(($_SERVER['REQUEST_METHOD']??'')==='POST') {
    verify_csrf();
    try { $saved=Access::saveRole((int)post_string('id'),post_string('name'),array_keys((array)($_POST['permissions']??[])),(int)post_string('revision')); flash('success','Rol guardado.'); redirect('roles.php?id='.$saved); }
    catch(Throwable $e) { $error=$e->getMessage(); $role=['name'=>post_string('name'),'revision'=>(int)post_string('revision')]; $grants=array_keys((array)($_POST['permissions']??[])); }
}
$pageTitle='Roles y permisos'; $pageSubtitle='Cada permiso autoriza una acción concreta en las sucursales asignadas.';
require __DIR__.'/app/layout/header.php';
?>
<?php if($error): ?><div class="alert error"><?= e($error) ?></div><?php endif; ?>
<section class="card"><h2>Roles configurables</h2><div class="actions"><a class="btn" href="roles.php">Nuevo rol</a></div>
<div class="table-wrap"><table><thead><tr><th>Rol</th><th>Acciones</th></tr></thead><tbody>
<?php foreach(Access::roles() as $item): ?><tr><td><?= e($item['name']) ?></td><td><a href="roles.php?id=<?= (int)$item['id'] ?>">Editar</a> · <a href="roles.php?copy=<?= (int)$item['id'] ?>">Duplicar</a></td></tr><?php endforeach; ?>
</tbody></table></div><p class="hint">Admin es el administrador protegido y conserva acceso total. Los roles se reutilizan entre usuarios.</p></section>
<section class="card"><h2><?= $id?'Editar rol':'Crear rol' ?></h2><form method="post">
<?= csrf_field() ?><input type="hidden" name="id" value="<?= $id ?>"><input type="hidden" name="revision" value="<?= (int)($role['revision']??0) ?>">
<div class="field"><label for="name">Nombre</label><input id="name" name="name" maxlength="100" required value="<?= e($role['name']??'') ?>"></div>
<?php $group=''; foreach(Access::catalog() as $code=>$meta): ?>
<?php if($group!==$meta['group']): ?><?php if($group!==''): ?></fieldset><?php endif; ?><fieldset><legend><?= e($meta['group']) ?></legend><?php $group=$meta['group']; endif; ?>
<label><input type="checkbox" name="permissions[<?= e($code) ?>]" value="1"<?= checked(in_array($code,$grants,true)) ?>> <?= e($meta['label']) ?></label><br>
<?php endforeach; ?></fieldset><button type="submit">Guardar rol</button></form></section>
<?php require __DIR__.'/app/layout/footer.php'; ?>
