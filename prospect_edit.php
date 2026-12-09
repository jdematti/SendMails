<?php
declare(strict_types=1);
require __DIR__ . '/app/bootstrap.php';
$id=max(0,(int)query_string('id')); $error='';
try { $contact=$id?ProspectRepository::find($id):['name'=>'','email'=>'','phone'=>'','tags'=>'','origin'=>'','notes'=>'','allow_email'=>0,'allow_whatsapp'=>0,'is_active'=>1,'revision'=>0]; } catch(RuntimeException $e) { http_response_code(404); exit(e('Contacto no encontrado en esta sucursal.')); }
if(($_SERVER['REQUEST_METHOD']??'')==='POST') {
    verify_csrf();
    $contact=[]; foreach(['name','email','phone','tags','origin','notes'] as $key) $contact[$key]=post_string($key);
    foreach(['allow_email','allow_whatsapp','is_active'] as $key) $contact[$key]=isset($_POST[$key])?1:0;
    $contact['revision']=(int)post_string('revision');
    try { ProspectRepository::save($id,$contact,$contact['revision']); flash('success','Contacto guardado.'); redirect('prospects.php'); }
    catch(Throwable $e) { $error=$e instanceof PDOException?'No se pudo guardar. Revisá si ya existe un contacto con ese email o teléfono.':$e->getMessage(); }
}
$pageTitle=$id?'Editar contacto potencial':'Nuevo contacto potencial'; $pageSubtitle='Los datos y autorizaciones pertenecen únicamente a esta sucursal.';
require __DIR__.'/app/layout/header.php';
?>
<?php if($error): ?><div class="alert error"><?= e($error) ?></div><?php endif; ?>
<section class="card"><form method="post" class="form-grid" data-wait-form><?= csrf_field() ?><input type="hidden" name="revision" value="<?= (int)$contact['revision'] ?>">
<?php foreach(['name'=>'Nombre (opcional)','email'=>'Email','phone'=>'Teléfono / WhatsApp','tags'=>'Etiquetas','origin'=>'Origen del contacto'] as $key=>$label): ?><div class="field"><label for="<?= $key ?>"><?= e($label) ?></label><input id="<?= $key ?>" name="<?= $key ?>" type="<?= $key==='email'?'email':'text' ?>" maxlength="<?= ['name'=>150,'email'=>320,'phone'=>60,'tags'=>150,'origin'=>100][$key] ?>" value="<?= e($contact[$key]??'') ?>"></div><?php endforeach; ?>
<div class="field full"><p class="hint">Ingresá al menos teléfono o email. Para números de otro país, usá + y el código internacional.</p><label for="notes">Observaciones / detalle de autorización</label><textarea id="notes" name="notes" maxlength="1000"><?= e($contact['notes']) ?></textarea></div>
<div class="field full"><label><input type="checkbox" name="allow_email" value="1"<?= checked((bool)$contact['allow_email']) ?>> Tiene autorización para recibir marketing por email</label><br><label><input type="checkbox" name="allow_whatsapp" value="1"<?= checked((bool)$contact['allow_whatsapp']) ?>> Tiene autorización para recibir marketing por WhatsApp</label><p class="hint">Cargar un contacto no lo autoriza automáticamente. Las bajas existentes continúan bloqueando los envíos.</p></div>
<div class="field full"><label><input type="checkbox" name="is_active" value="1"<?= checked((bool)$contact['is_active']) ?>> Contacto activo</label></div><div class="actions"><button type="submit">Guardar contacto</button><a class="btn secondary" href="prospects.php">Volver</a></div></form></section>
<?php require __DIR__.'/app/layout/footer.php'; ?>
