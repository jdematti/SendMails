<?php

declare(strict_types=1);

require __DIR__ . '/app/bootstrap.php';

$pageTitle = 'Bandeja de WhatsApp';
$user = Auth::currentUser();
$branches = Auth::isAdmin() ? BranchRepository::all() : BranchRepository::forUser((int) $user['id']);
require __DIR__ . '/app/layout/header.php';
?>
<section class="wa-inbox" id="wa-inbox" data-user="<?= (int) $user['id'] ?>"
    data-admin="<?= Auth::isAdmin() ? '1' : '0' ?>" data-csrf="<?= e(csrf_token()) ?>">
    <aside class="card wa-list-panel" aria-label="Conversaciones">
        <label for="wa-branch">Sucursal</label>
        <select id="wa-branch">
            <option value="0">Todas las sucursales autorizadas</option>
            <?php foreach ($branches as $branch): ?>
                <option value="<?= (int) $branch['id'] ?>"><?= e($branch['name']) ?></option>
            <?php endforeach; ?>
        </select>
        <label for="wa-search">Buscar por tel&eacute;fono</label>
        <input id="wa-search" type="search" inputmode="tel">
        <div id="wa-list" class="wa-list"></div>
    </aside>
    <section class="card wa-thread-panel" aria-label="Conversaci&oacute;n">
        <p id="wa-error" role="alert" hidden></p>
        <h2 id="wa-title">Seleccion&aacute; una conversaci&oacute;n</h2>
        <p id="wa-state"></p>
        <div id="wa-actions" class="wa-actions" hidden></div>
        <button id="wa-older" class="btn small secondary" type="button" hidden>Ver mensajes anteriores</button>
        <ol id="wa-messages" class="wa-messages" aria-label="Mensajes" hidden></ol>
        <form id="wa-reply" hidden>
            <label for="wa-body">Respuesta</label>
            <textarea id="wa-body" maxlength="4096" rows="3" required></textarea>
            <button class="btn" type="submit">Enviar respuesta</button>
        </form>
    </section>
</section>
<script src="assets/js/whatsapp-inbox.js" defer></script>
<?php require __DIR__ . '/app/layout/footer.php'; ?>
