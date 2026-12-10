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
        <h2>Conversaciones</h2>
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
        <label for="wa-search">Buscar por tel&eacute;fono</label>
        <input id="wa-search" type="search" inputmode="tel">
        <div id="wa-list" class="wa-list"></div>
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
            <div id="wa-actions" class="wa-actions" hidden></div>
        </header>
        <p id="wa-error" role="alert" hidden></p>
        <p id="wa-empty" class="wa-empty">Eleg&iacute; un chat para ver sus mensajes.</p>
        <button id="wa-older" class="btn small secondary" type="button" hidden>Ver mensajes anteriores</button>
        <ol id="wa-messages" class="wa-messages" aria-label="Mensajes" tabindex="0" hidden></ol>
        <form id="wa-reply" hidden>
            <div id="wa-file-preview" class="wa-file-preview" hidden>
                <img id="wa-file-image" alt="Vista previa" hidden>
                <span id="wa-file-name"></span>
                <button id="wa-remove-file" class="btn small secondary" type="button">Quitar adjunto</button>
            </div>
            <div class="wa-composer">
                <button id="wa-attach" class="btn small secondary" type="button" title="JPG o PNG hasta 5 MB; documentos hasta 10 MB. L&iacute;mite PHP por archivo: <?= e((string) ini_get('upload_max_filesize')) ?>">Adjuntar</button>
                <input id="wa-file" type="file" accept=".jpg,.jpeg,.png,.pdf,.txt,.doc,.docx,.xls,.xlsx,.ppt,.pptx" hidden>
                <textarea id="wa-body" aria-label="Respuesta" placeholder="Escrib&iacute; un mensaje" maxlength="4096" rows="2"></textarea>
                <button class="btn" type="submit">Enviar</button>
            </div>
        </form>
    </section>
</section>
<script type="application/json" id="wa-account-phones"><?= json_encode($branchPhones, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?></script>
<script src="assets/js/whatsapp-inbox.js?v=<?= (int) filemtime(__DIR__ . '/assets/js/whatsapp-inbox.js') ?>" defer></script>
<?php require __DIR__ . '/app/layout/footer.php'; ?>
