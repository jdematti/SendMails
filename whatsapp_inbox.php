<?php

declare(strict_types=1);

require __DIR__ . '/app/bootstrap.php';

$pageTitle = 'Bandeja de WhatsApp';
$user = Auth::currentUser();
$branches = Auth::isAdmin() ? BranchRepository::active() : BranchRepository::forUser((int) $user['id']);
$branchPhones = [];
foreach ($branches as $branch) {
    $branchPhones[(int)$branch['id']] = trim((string)(Settings::whatsapp((int)$branch['id'])['display_phone'] ?? ''));
}
$accountPhones = array_values(array_unique(array_filter($branchPhones)));
if ($accountPhones) $pageTitle .= ' · ' . implode(' · ', $accountPhones);
require __DIR__ . '/app/layout/header.php';
?>
<section class="wa-inbox" id="wa-inbox" data-user="<?= (int) $user['id'] ?>"
    data-admin="<?= Auth::can('inbox.manage') ? '1' : '0' ?>" data-csrf="<?= e(csrf_token()) ?>">
    <aside class="card wa-list-panel" aria-label="Conversaciones">
        <div class="wa-list-heading"><h2>Chats</h2><span id="wa-chat-total" class="wa-chat-total" aria-label="Conversaciones disponibles"></span></div>
        <div class="wa-list-filters">
        <?php if (count($branches) > 1): ?>
        <label for="wa-branch">Sucursal</label>
        <select id="wa-branch">
            <option value="0">Todas las sucursales autorizadas</option>
            <?php foreach ($branches as $branch): ?>
                <option value="<?= (int) $branch['id'] ?>"><?= e($branch['name']) ?></option>
            <?php endforeach; ?>
        </select>
        <?php else: ?>
            <input type="hidden" id="wa-branch" value="<?= (int)($branches[0]['id'] ?? 0) ?>">
        <?php endif; ?>
        <label for="wa-search" class="wa-sr-only">Buscar por tel&eacute;fono</label>
        <div class="wa-search-field"><svg viewBox="0 0 24 24" width="19" height="19" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><circle cx="10.5" cy="10.5" r="6.5"></circle><path d="m16 16 5 5"></path></svg><input id="wa-search" type="search" inputmode="tel" placeholder="Buscar por teléfono"></div>
        <div class="wa-chat-filters" aria-label="Filtrar conversaciones"><button id="wa-filter-all" type="button" aria-pressed="true">Todos</button><button id="wa-filter-unread" type="button" aria-pressed="false">No leídos</button>
        <?php if (Auth::can('inbox.manage')): ?><button type="button" id="wa-quick-manage" title="Configurar respuestas rápidas" style="margin-left:auto">⚡ Respuestas</button><?php endif ?>
        </div>
        </div>
        <div id="wa-list" class="wa-list" aria-label="Lista de conversaciones"></div>
    </aside>
    <section class="card wa-thread-panel" aria-label="Conversaci&oacute;n">
        <header class="wa-thread-header">
            <button id="wa-back" class="btn small secondary" type="button">Volver a chats</button>
            <div class="wa-avatar" id="wa-avatar" aria-hidden="true">WA</div>
            <div class="wa-contact">
                <h2 id="wa-title">Seleccion&aacute; una conversaci&oacute;n</h2>
                <p id="wa-contact-details" hidden></p>
                <p id="wa-state"></p>
            </div>
            <details id="wa-tools" class="wa-thread-tools" hidden><summary aria-label="Gestionar conversación" title="Gestionar conversación">•••</summary><div id="wa-actions" class="wa-actions" hidden></div></details>
        </header>
        <p id="wa-error" role="alert" hidden></p>
        <div id="wa-empty" class="wa-empty"><svg viewBox="0 0 80 80" width="90" height="90" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="M15 60 9 72l18-5a29 29 0 1 0-12-7Z"></path><path d="M26 28c2 12 11 21 25 25l5-8-9-5-4 4c-5-2-9-6-11-11l4-4-5-8-5 7Z"></path></svg><h3>WhatsApp de SendMails</h3><p>Seleccioná una conversación para ver mensajes y adjuntos.</p><small>Atención compartida con responsables por conversación.</small></div>
        <button id="wa-older" class="btn small secondary" type="button" hidden>Ver mensajes anteriores</button>
        <ol id="wa-messages" class="wa-messages" aria-label="Mensajes" tabindex="0" hidden></ol>
        <form id="wa-reply" hidden>
            <div id="wa-file-preview" class="wa-file-preview" hidden>
                <img id="wa-file-image" alt="Vista previa" hidden>
                <span id="wa-file-name"></span>
                <button id="wa-remove-file" class="btn small secondary" type="button">Quitar adjunto</button>
            </div>
            <div class="wa-composer">
                <button id="wa-quick-open" type="button" title="Respuestas rápidas (/)" aria-label="Respuestas rápidas" aria-haspopup="dialog" data-fill="<?= Auth::can('clients.view') && Auth::can('invoice.view') ? '1' : '0' ?>">⚡</button>
                <button id="wa-emoji-toggle" class="btn small secondary" type="button" aria-label="Insertar emoji" title="Insertar emoji" aria-expanded="false" aria-haspopup="dialog" aria-controls="wa-emoji-picker"><svg viewBox="0 0 24 24" width="22" height="22" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><circle cx="12" cy="12" r="9"></circle><path d="M8 14a4 4 0 0 0 8 0"></path><circle cx="8.5" cy="9" r=".8" fill="currentColor"></circle><circle cx="15.5" cy="9" r=".8" fill="currentColor"></circle></svg></button>
                <button id="wa-attach" class="btn small secondary" type="button" aria-label="Adjuntar archivo" title="JPG o PNG hasta 5 MB; documentos hasta 10 MB. L&iacute;mite PHP por archivo: <?= e((string) ini_get('upload_max_filesize')) ?>"><svg viewBox="0 0 24 24" width="22" height="22" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path d="m9 17 8-8a3 3 0 0 0-4-4L4 14a5 5 0 0 0 7 7l9-9"></path></svg></button>
                <input id="wa-file" type="file" accept=".jpg,.jpeg,.png,.pdf,.txt,.doc,.docx,.xls,.xlsx,.ppt,.pptx" hidden>
                <textarea id="wa-body" aria-label="Respuesta" placeholder="Mensaje o / para respuestas" maxlength="4096" rows="1"></textarea>
                <button class="btn wa-send" type="submit" aria-label="Enviar mensaje" title="Enviar mensaje"><svg viewBox="0 0 24 24" width="22" height="22" fill="currentColor" aria-hidden="true"><path d="m3 3 19 9L3 21v-7l12-2-12-2Z"></path></svg></button>
            </div>
        </form>
    </section>
    <?php require __DIR__.'/app/layout/quick_replies.php'; ?>
</section>
<section id="wa-emoji-picker" class="wa-emoji-picker" role="dialog" aria-labelledby="wa-emoji-title" hidden>
    <header class="wa-emoji-head"><h2 id="wa-emoji-title">Emojis</h2><button id="wa-emoji-close" type="button" aria-label="Cerrar selector de emojis">×</button></header>
    <label for="wa-emoji-search">Buscar emoji</label><input id="wa-emoji-search" type="search" placeholder="Sonrisa, pulgar, corazón…" autocomplete="off">
    <div id="wa-emoji-categories" class="wa-emoji-categories" aria-label="Categorías de emojis"></div>
    <p id="wa-emoji-status" class="wa-emoji-status" role="status" aria-live="polite"></p>
    <div id="wa-emoji-grid" class="wa-emoji-grid" role="group" aria-label="Emojis disponibles"></div>
</section>
<dialog id="wa-media-dialog" class="wa-media-dialog" aria-labelledby="wa-media-title">
    <header class="wa-media-header">
        <h2 id="wa-media-title">Adjunto recibido</h2>
        <div class="actions">
            <a id="wa-media-open" class="btn small secondary" target="_blank" rel="noopener">Abrir en otra pestaña</a>
            <a id="wa-media-download" class="btn small secondary">Descargar</a>
            <button id="wa-media-close" class="btn small secondary" type="button" autofocus>Cerrar</button>
        </div>
    </header>
    <p id="wa-media-status" role="status" aria-live="polite">Cargando adjunto…</p>
    <nav id="wa-pdf-controls" class="wa-pdf-controls" aria-label="Controles del PDF" hidden>
        <button id="wa-pdf-prev" class="btn small secondary" type="button">Anterior</button>
        <span id="wa-pdf-page" aria-live="polite"></span>
        <button id="wa-pdf-next" class="btn small secondary" type="button">Siguiente</button>
        <button id="wa-pdf-minus" class="btn small secondary" type="button" aria-label="Reducir PDF">−</button>
        <span id="wa-pdf-zoom"></span>
        <button id="wa-pdf-plus" class="btn small secondary" type="button" aria-label="Ampliar PDF">+</button>
    </nav>
    <div class="wa-media-content">
        <div id="wa-pdf-viewer" class="wa-pdf-viewer" role="region" aria-label="Vista previa del PDF recibido" tabindex="0" hidden>
            <canvas id="wa-pdf-canvas" role="img" aria-label="Página del PDF"></canvas>
        </div>
        <img id="wa-media-image" alt="" hidden>
    </div>
    <p class="wa-media-hint">Si el navegador no muestra el PDF, usá Abrir en otra pestaña o Descargar.</p>
</dialog>
<script type="application/json" id="wa-account-phones"><?= json_encode($branchPhones, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?></script>
<script src="assets/js/whatsapp-quick.js?v=<?= (int)filemtime(__DIR__.'/assets/js/whatsapp-quick.js') ?>" defer></script>
<script src="assets/js/whatsapp-inbox.js?v=<?= (int) filemtime(__DIR__ . '/assets/js/whatsapp-inbox.js') ?>" defer></script>
<script src="assets/js/whatsapp-emoji.js?v=<?= (int)filemtime(__DIR__.'/assets/js/whatsapp-emoji.js') ?>" defer></script>
<?php require __DIR__ . '/app/layout/footer.php'; ?>
