'use strict';
(() => {
    const el = id => document.getElementById('wt-' + id);
    const root = el('editor');
    const initial = JSON.parse(el('initial').textContent);
    let record = initial.record, media = initial.media, dirty = false, busy = false;
    const labels = {razon_social:'Nombre del cliente',codigo_cliente:'Código del cliente',plan_contratado:'Plan contratado',telefono_movil:'Teléfono móvil',localidad:'Localidad',provincia:'Provincia',client_name:'Nombre del cliente',snb:'Número de abonado',amount_label:'Importe',due_date_label:'Vencimiento',invoice_id:'Número de factura',invoice_url:'Enlace de factura'};
    const statuses = {draft:'Borrador guardado',submitting:'Enviando a Meta',unknown:'Creación por confirmar',pending:'En revisión de Meta',approved:'Aprobada por Meta',rejected:'Rechazada por Meta',blocked:'No disponible en Meta',conflict:'Requiere revisión',error:'No se pudo crear en Meta'};
    const editable = () => !record || ['draft','error'].includes(record.status);
    function node(tag, text) { const n = document.createElement(tag); if (text !== undefined) n.textContent = text; return n; }
    function error(message) { el('error').hidden = !message; el('error').textContent = message; }
    function variableValues() {
        const variables = {}, examples = {};
        el('variables').querySelectorAll('[data-variable]').forEach(row => {
            variables[row.dataset.variable] = row.querySelector('select').value;
            examples[row.dataset.variable] = row.querySelector('input').value;
        });
        return {variables, examples};
    }
    function variables(seed) {
        const values = seed || variableValues();
        const parameters = [...new Set([...el('body').value.matchAll(/\{\{([1-9][0-9]*)\}\}/g)].map(match => match[1]))].slice(0, 6);
        const allowed = initial.mappings[el('category').value];
        el('variables').replaceChildren();
        parameters.forEach(parameter => {
            const row = node('div'); row.className = 'wt-variable'; row.dataset.variable = parameter;
            const mappingLabel = node('label', 'Dato de {{' + parameter + '}}');
            const mapping = node('select'); mapping.required = true;
            const blank = node('option', 'Elegí el dato'); blank.value = ''; mapping.append(blank);
            allowed.forEach(value => { const option = node('option', labels[value] || value); option.value = value; mapping.append(option); });
            mapping.value = values.variables?.[parameter] || '';
            const exampleLabel = node('label', 'Ejemplo ficticio de {{' + parameter + '}}');
            const example = node('input'); example.required = true; example.maxLength = 1024;
            example.value = values.examples?.[parameter] || '';
            mappingLabel.append(mapping); exampleLabel.append(example); row.append(mappingLabel, exampleLabel); el('variables').append(row);
        });
    }
    function buttonValues() {
        return [...el('buttons').children].map(row => ({type:el('button-kind').value,text:row.querySelector('input').value.trim(),url:row.querySelector('input[type=url]')?.value.trim() || ''})).filter(button => button.text || button.url);
    }
    function buttons(seed = []) {
        el('buttons').replaceChildren();
        const kind = el('button-kind').value;
        if (kind === 'NONE') return;
        for (let i = 0; i < (kind === 'URL' ? 2 : 3); i++) {
            const row = node('div');
            const label = node('label', 'Botón ' + (i+1) + ' (opcional)');
            const input = node('input'); input.maxLength = 25; input.value = seed[i]?.text || ''; label.append(input); row.append(label);
            if (kind === 'URL') {
                const urlLabel = node('label', 'Enlace del botón ' + (i+1)); const url = node('input'); url.type = 'url'; url.maxLength = 2000; url.placeholder = 'https://'; url.value = seed[i]?.url || ''; urlLabel.append(url); row.append(urlLabel);
            }
            el('buttons').append(row);
        }
    }
    function input() {
        return {name:el('name').value,category:el('category').value,language:el('language').value,body:el('body').value,
            header:el('header').value,header_text:el('header-text').value,media_id:media?.id || '',footer:el('footer').value,
            ...variableValues(),buttons:buttonValues()};
    }
    function preview() {
        const data = input();
        el('header-text-wrap').hidden = data.header !== 'TEXT'; el('image-wrap').hidden = data.header !== 'IMAGE';
        el('preview-header').textContent = data.header === 'TEXT' ? data.header_text : '';
        el('preview-image').hidden = data.header !== 'IMAGE' || !media;
        if (media) el('preview-image').src = media.preview_url;
        else el('preview-image').removeAttribute('src');
        el('preview-body').textContent = data.body.replace(/\{\{([1-9][0-9]*)\}\}/g, (match, p) => data.examples[p] || match) || 'Tu mensaje aparecerá aquí.';
        el('preview-footer').textContent = data.footer;
        el('preview-buttons').replaceChildren(...data.buttons.map(button => { const n = node('div', button.text); n.className = 'wt-preview-button'; return n; }));
        el('count').textContent = [...data.body].length + '/1024';
    }
    function controls() {
        el('fields').disabled = busy || !editable() || root.dataset.create !== '1';
        el('save').hidden = !editable() || root.dataset.create !== '1'; el('save').disabled = busy;
        el('submit').hidden = !record || !editable() || root.dataset.publish !== '1';
        el('submit').disabled = busy || dirty;
        el('check').hidden = !record || editable(); el('check').disabled = busy;
        el('new').hidden = !record || editable() || root.dataset.create !== '1';
        el('status').textContent = record ? statuses[record.status] || record.status : 'Borrador sin guardar';
        el('detail').textContent = dirty ? 'Hay cambios sin guardar. Guardá el borrador antes de enviarlo a Meta.' : record?.detail || 'Guardá y revisá el mensaje antes de enviarlo a Meta.';
    }
    function changed() { dirty = true; preview(); controls(); }
    async function api(action, data = {}) {
        const response = await fetch('whatsapp_template_create_api.php?' + new URLSearchParams({branch_id:root.dataset.branch}), {
            method:'POST',headers:{Accept:'application/json'},body:new URLSearchParams({csrf_token:root.dataset.csrf,action,id:record?.id || '',revision:record?.revision || 0,...data})
        });
        const value = await response.json().catch(() => ({}));
        if (response.redirected || !response.ok || !value.ok) throw new Error(value.error || 'No se pudo completar la operación. Recargá y revisá el estado antes de reintentar.');
        return value.record;
    }
    async function run(action) {
        if (busy) return;
        busy = true; error(''); controls();
        try {
            record = await api(action, action === 'save' ? {input:JSON.stringify(input())} : {});
            if (action === 'save') { dirty = false; history.replaceState(null, '', 'whatsapp_template_create.php?id=' + record.id); }
        } catch (e) { error(e.message); }
        finally { busy = false; controls(); }
    }
    const data = record?.input;
    if (data) {
        ['name','category','language','body','header','footer'].forEach(key => { el(key).value = data[key]; });
        el('header-text').value = data.header_text;
        el('button-kind').value = data.buttons[0]?.type || 'NONE';
    }
    variables(data); buttons(data?.buttons); preview(); controls();
    el('form').addEventListener('submit', event => { event.preventDefault(); run('save'); });
    el('fields').addEventListener('input', event => {
        if (event.target === el('image')) return;
        if (event.target === el('body') || event.target === el('category')) variables();
        changed();
    });
    el('button-kind').addEventListener('change', () => { buttons(); changed(); });
    el('add-variable').addEventListener('click', () => {
        const numbers = [...el('body').value.matchAll(/\{\{([1-9][0-9]*)\}\}/g)].map(match => Number(match[1]));
        const next = Math.max(0, ...numbers) + 1;
        if (next > 6) { error('Se admiten hasta seis variables.'); return; }
        const body = el('body'); body.setRangeText('{{' + next + '}}', body.selectionStart, body.selectionEnd, 'end'); variables(); changed(); body.focus();
    });
    el('image').addEventListener('change', async () => {
        const file = el('image').files[0]; if (!file || busy) return;
        if (!['image/jpeg','image/png'].includes(file.type) || !file.size || file.size > 5*1024*1024) { error('Elegí una imagen JPG o PNG de hasta 5 MB.'); return; }
        busy = true; controls(); error('');
        try {
            const upload = new FormData(); upload.set('image',file); upload.set('csrf_token',root.dataset.csrf);
            const response = await fetch('campaign_media.php?' + new URLSearchParams({kind:'template',branch_id:root.dataset.branch}), {method:'POST',body:upload,headers:{Accept:'application/json'}});
            const value = await response.json().catch(() => ({}));
            if (response.redirected || !response.ok || !value.ok) throw new Error(value.error || 'No se pudo subir la imagen.');
            media = value.media; el('image-name').textContent = media.name; dirty = true; preview();
        } catch(e) { error(e.message); }
        finally { busy = false; controls(); }
    });
    el('submit').addEventListener('click', () => { if (!dirty && record) run('submit'); });
    el('check').addEventListener('click', () => run('check'));
    setInterval(() => { if (!document.hidden && record && ['submitting','pending','unknown'].includes(record.status)) run('check'); }, 65000);
    if (record && ['submitting','pending','unknown'].includes(record.status)) run('check');
})();
