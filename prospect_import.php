<?php
declare(strict_types=1);
require __DIR__ . '/app/bootstrap.php';
$error=''; $preview=null;
if(($_SERVER['REQUEST_METHOD']??'')==='POST') {
    verify_csrf();
    try {
        if(in_array(post_string('action'),['confirm','xlsx'],true)) {
            $stored=$_SESSION['prospect_import']??null;
            if(!$stored || !hash_equals($stored['token'],post_string('token'))) throw new RuntimeException('La vista previa ya no está disponible. Volvé a cargar el archivo.');
            if (post_string('action')==='xlsx') {
                $preview=$stored['preview'];
                if ($preview['branch']!==ProspectRepository::branch() || $preview['user']!==(int)Auth::currentUser()['id'] || $preview['expires']<time())
                    throw new RuntimeException('La vista previa venció o cambió la sucursal. Volvé a importar.');
                XlsxExport::columns('contactos-validos',['name'=>'Nombre','email'=>'Email','phone'=>'WhatsApp',
                    'allow_email'=>'Permite email','allow_whatsapp'=>'Permite WhatsApp'],$preview['rows']);
            }
            $result=ProspectImport::commit($stored['preview']); unset($_SESSION['prospect_import']);
            flash('success','Importación completada: '.$result['added'].' agregados y '.$result['duplicates'].' duplicados omitidos al guardar.'); redirect('prospects.php');
        }
        if(post_string('action')!=='preview') throw new InvalidArgumentException('Acción inválida.');
        unset($_SESSION['prospect_import']);
        $file=$_FILES['file']??null;
        if(!$file || ($file['error']??UPLOAD_ERR_NO_FILE)!==UPLOAD_ERR_OK || !is_uploaded_file($file['tmp_name'])) throw new InvalidArgumentException('No se recibió el archivo. Revisá los límites de carga del servidor.');
        $rows=ProspectImport::read($file['tmp_name'],(string)$file['name']);
        $preview=ProspectImport::preview($rows,['tags'=>post_string('tags'),'origin'=>post_string('origin'),'allow_email'=>isset($_POST['allow_email'])?1:0,'allow_whatsapp'=>isset($_POST['allow_whatsapp'])?1:0]);
        $_SESSION['prospect_import']=['token'=>bin2hex(random_bytes(24)),'preview'=>$preview];
    } catch(Throwable $e) { $error=$e instanceof PDOException?'No se pudo importar. No se confirmaron cambios.':$e->getMessage(); }
}
$pageTitle='Importar contactos potenciales'; $pageSubtitle='Primero revisá los datos; después confirmá cuáles se incorporan a esta sucursal.';
require __DIR__.'/app/layout/header.php';
?>
<?php if($error): ?><div class="alert error"><?= e($error) ?></div><?php endif; ?>
<section class="card"><form method="post" enctype="multipart/form-data" class="form-grid" data-wait-form><?= csrf_field() ?><input type="hidden" name="action" value="preview">
<div class="field full"><label for="file">CSV / Excel (.csv, .xlsx, .xls)</label><input type="file" id="file" name="file" accept=".csv,.xlsx,.xls" required><p class="hint">Máximo 5 MB y 5.000 contactos. Excel: primera hoja, sin fórmulas. Límite PHP por archivo: <?= e((string)ini_get('upload_max_filesize')) ?>. Guardá teléfonos como texto para conservar códigos y ceros.</p>
<p>La primera fila debe contener encabezados. Columnas admitidas: <code>nombre, email, telefono, etiquetas, origen, observaciones, autoriza_email, autoriza_whatsapp</code>. Solo teléfono o email es obligatorio. Las autorizaciones usan sí/no o 1/0.</p><pre style="white-space:pre-wrap;overflow-wrap:anywhere">nombre;email;telefono;autoriza_email;autoriza_whatsapp
Contacto de ejemplo;;+5491112345678;no;si</pre></div>
<div class="field"><label for="tags">Etiqueta por defecto</label><input id="tags" name="tags" maxlength="150"></div><div class="field"><label for="origin">Origen por defecto</label><input id="origin" name="origin" maxlength="100"></div>
<div class="field full"><label><input type="checkbox" name="allow_email" value="1"> Los contactos tienen autorización para email</label><br><label><input type="checkbox" name="allow_whatsapp" value="1"> Los contactos tienen autorización para WhatsApp</label><p class="hint">Estos valores se usan si el archivo no trae la columna correspondiente. Una columna explícita tiene prioridad. No se actualizan contactos existentes ni sus autorizaciones.</p></div><button type="submit">Revisar importación</button></form></section>
<?php if($preview): ?><section class="card"><h2>Vista previa</h2><p><?= count($preview['rows']) ?> contactos nuevos válidos · <?= $preview['duplicates'] ?> duplicados omitidos · <?= $preview['invalid'] ?> filas con errores · <?= $preview['blank'] ?> vacías.</p><p class="hint">Se guardarán solamente los contactos válidos mostrados como nuevos. Los existentes se conservan sin modificaciones. La vista previa vence en 15 minutos.</p>
<?php if($preview['errors']): ?><details open><summary>Errores (hasta 100)</summary><ul><?php foreach($preview['errors'] as $item): ?><li>Fila <?= $item['line'] ?>: <?= e($item['error']) ?></li><?php endforeach; ?></ul></details><?php endif; ?>
<?php if($preview['rows']): ?><form method="post"><?= csrf_field() ?><input type="hidden" name="token" value="<?= e($_SESSION['prospect_import']['token']) ?>"><button name="action" value="xlsx" class="btn secondary small">Exportar todo a XLSX</button></form><?php endif; ?>
<div class="table-wrap"><table data-xlsx="native"><thead><tr><th>Nombre</th><th>Email</th><th>WhatsApp</th><th>Autorizaciones</th></tr></thead><tbody><?php foreach(array_slice($preview['rows'],0,30) as $r): ?><tr><td><?= e($r['name']) ?></td><td><?= e($r['email']) ?></td><td><?= e($r['phone']) ?></td><td>Email: <?= $r['allow_email']?'Sí':'No' ?> · WhatsApp: <?= $r['allow_whatsapp']?'Sí':'No' ?></td></tr><?php endforeach; ?></tbody></table></div><p class="hint">Se muestran los primeros 30 contactos válidos.</p>
<?php if($preview['rows']): ?><form method="post" data-wait-form><?= csrf_field() ?><input type="hidden" name="action" value="confirm"><input type="hidden" name="token" value="<?= e($_SESSION['prospect_import']['token']) ?>"><button type="submit">Confirmar importación de <?= count($preview['rows']) ?> contactos</button></form><?php endif; ?></section><?php endif; ?>
<p><a href="prospects.php">Volver a contactos potenciales</a></p>
<?php require __DIR__.'/app/layout/footer.php'; ?>
