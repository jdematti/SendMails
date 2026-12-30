<?php if (!isset($branches)) exit; ?>
<dialog id="wa-quick-dialog" aria-labelledby="wa-quick-heading">
    <div class="wa-qr-bar">
        <h2 id="wa-quick-heading">Respuestas rápidas</h2>
        <button type="button" id="wa-quick-close" aria-label="Cerrar respuestas rápidas">✕</button>
    </div>
    <div class="wa-qr-bar">
        <select id="wa-quick-branch" aria-label="Sucursal de las respuestas">
            <?php foreach ($branches as $b): ?>
                <option value="<?= (int)$b['id'] ?>"><?= e($b['name']) ?></option>
            <?php endforeach ?>
        </select>
        <button type="button" id="wa-quick-add" hidden>+ Nueva</button>
    </div>
    <p id="wa-quick-status" role="status"></p>
    <section id="wa-quick-browse">
        <input id="wa-quick-search" type="search" placeholder="Buscar por atajo, tema o texto" aria-label="Buscar respuesta rápida" autocomplete="off">
        <div id="wa-quick-list"></div>
    </section>
    <section id="wa-quick-editor" hidden>
        <label>Atajo sin barra<input id="wa-quick-key" maxlength="30"></label>
        <label>Título<input id="wa-quick-title" maxlength="70"></label>
        <label>Palabras para sugerirla, separadas por comas<input id="wa-quick-keywords" maxlength="250"></label>
        <label><input type="checkbox" id="wa-quick-enabled"> Activa</label>
        <label><input type="checkbox" id="wa-quick-pdf"> Avisar si falta el PDF</label>
    </section>
    <section id="wa-quick-compose" hidden>
        <h3 id="wa-quick-name"></h3>
        <div id="wa-quick-vars"></div>
        <button type="button" id="wa-quick-fill" hidden>Consultar datos del cliente</button>
        <div id="wa-quick-invoices"></div>
        <label>Mensaje<textarea id="wa-quick-text" maxlength="4096" rows="5"></textarea></label>
        <small id="wa-quick-hint"></small>
        <div class="wa-qr-bar">
            <button type="button" id="wa-quick-back">Volver</button>
            <button type="button" id="wa-quick-apply"></button>
        </div>
    </section>
</dialog>
