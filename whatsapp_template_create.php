<?php
declare(strict_types=1);
require __DIR__ . '/app/bootstrap.php';
$pageTitle = 'Nueva plantilla de WhatsApp';
$pageSubtitle = 'Prepará el mensaje, revisá la vista previa y envialo a aprobación de Meta.';
$record = null; $media = null;
try {
    if (query_string('id') !== '') $record = WhatsAppTemplateCreate::find(query_string('id'));
    if (!empty($record['input']['media_id'])) $media = CampaignMedia::metadata($record['input']['media_id'], 'template');
} catch (Throwable $e) {
    http_response_code(404); exit(e($e instanceof PDOException ? 'No se pudo consultar el borrador.' : $e->getMessage()));
}
require __DIR__ . '/app/layout/header.php';
?>
<link rel="stylesheet" href="assets/css/whatsapp-template-create.css?v=<?= (int)filemtime(__DIR__.'/assets/css/whatsapp-template-create.css') ?>">
<div class="actions"><a class="btn secondary" href="whatsapp_templates.php">Volver a plantillas</a></div>
<div id="wt-error" class="alert error" role="alert" hidden></div>
<section id="wt-editor" class="wt-editor" data-branch="<?= (int)BranchRepository::currentId() ?>" data-csrf="<?= e(csrf_token()) ?>" data-create="<?= Auth::can('templates.whatsapp.create')?'1':'0' ?>" data-publish="<?= Auth::can('templates.whatsapp.publish')?'1':'0' ?>">
    <form id="wt-form" class="card">
        <h2>Contenido de la plantilla</h2>
        <fieldset id="wt-fields">
            <label for="wt-name">Nombre</label>
            <input id="wt-name" maxlength="512" pattern="[a-z0-9_]+" required placeholder="promocion_fibra_diciembre">
            <p class="hint">Solo minúsculas, números y guion bajo. El nombre y el idioma deben ser únicos en la cuenta Meta.</p>
            <div class="wt-columns">
                <div><label for="wt-category">Uso</label><select id="wt-category"><option value="MARKETING">Campañas (Marketing)</option><option value="UTILITY">Facturas (Utility)</option></select></div>
                <div><label for="wt-language">Idioma</label><select id="wt-language"><?php foreach (WhatsAppTemplateCreate::LANGUAGES as $code=>$label): ?><option value="<?= e($code) ?>"><?= e($label) ?></option><?php endforeach; ?></select></div>
            </div>
            <p class="hint">Campañas: promociones y novedades. Facturas: información de una operación existente, sin promociones. Meta decide la categoría y la aprobación.</p>
            <label for="wt-header">Encabezado</label>
            <select id="wt-header"><option value="NONE">Sin encabezado</option><option value="TEXT">Texto fijo</option><option value="IMAGE">Imagen</option></select>
            <div id="wt-header-text-wrap" hidden><label for="wt-header-text">Texto del encabezado</label><input id="wt-header-text" maxlength="60"></div>
            <div id="wt-image-wrap" hidden>
                <label for="wt-image">Imagen de muestra para Meta</label><input id="wt-image" type="file" accept="image/jpeg,image/png">
                <p id="wt-image-name" class="hint">JPG o PNG hasta 5 MB. Esta muestra es para la aprobación; al preparar el envío elegís la imagen que recibirá el cliente.</p>
            </div>
            <label for="wt-body">Mensaje</label>
            <textarea id="wt-body" rows="7" maxlength="1024" required placeholder="Hola {{1}}, tenemos una novedad para vos. Consultanos para más información."></textarea>
            <div class="actions"><button id="wt-add-variable" class="btn small secondary" type="button">Agregar variable</button><span id="wt-count" class="hint"></span></div>
            <p class="hint">Usá {{1}}, {{2}}… en orden, hasta seis. Para cada variable elegí el dato de SendMails y un ejemplo ficticio para la revisión.</p>
            <div id="wt-variables"></div>
            <label for="wt-footer">Pie (opcional)</label><input id="wt-footer" maxlength="60" placeholder="Respondé BAJA para dejar de recibir promociones.">
            <label for="wt-button-kind">Botones</label><select id="wt-button-kind"><option value="NONE">Sin botones</option><option value="QUICK_REPLY">Respuestas rápidas (hasta tres)</option><option value="URL">Enlaces HTTPS fijos (hasta dos)</option></select>
            <div id="wt-buttons"></div>
        </fieldset>
        <button id="wt-save" class="btn" type="submit"<?= !Auth::can('templates.whatsapp.create')?' hidden':'' ?>>Guardar borrador</button>
    </form>
    <aside>
        <section class="card"><h2>Vista previa</h2><p class="hint">Usa los ejemplos ficticios. El aspecto final puede variar en WhatsApp.</p>
            <div class="wt-preview"><img id="wt-preview-image" alt="Imagen de muestra" hidden><strong id="wt-preview-header"></strong><div id="wt-preview-body"></div><small id="wt-preview-footer"></small><div id="wt-preview-buttons"></div></div>
        </section>
        <section class="card" aria-live="polite"><h2>Revisión de Meta</h2><p id="wt-status">Borrador sin guardar.</p><p id="wt-detail">Guardá y revisá el mensaje antes de enviarlo a Meta.</p>
            <button id="wt-submit" class="btn" type="button" hidden>Enviar a revisión de Meta</button>
            <button id="wt-check" class="btn secondary" type="button" hidden>Consultar estado</button>
            <a id="wt-new" class="btn secondary" href="whatsapp_template_create.php" hidden>Crear otra plantilla</a>
            <p class="hint">Crear una plantilla no envía mensajes a clientes. Solo las plantillas aprobadas pueden utilizarse en los envíos.</p>
        </section>
    </aside>
</section>
<script id="wt-initial" type="application/json"><?= json_encode(['record'=>$record,'media'=>$media,'mappings'=>['MARKETING'=>WhatsAppTemplateCreate::mappings('MARKETING'),'UTILITY'=>WhatsAppTemplateCreate::mappings('UTILITY')]],JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT|JSON_THROW_ON_ERROR) ?></script>
<script src="assets/js/whatsapp-template-create.js?v=<?= (int)filemtime(__DIR__.'/assets/js/whatsapp-template-create.js') ?>" defer></script>
<?php require __DIR__ . '/app/layout/footer.php'; ?>
