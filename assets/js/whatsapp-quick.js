'use strict';

window.setupQuickReplies = ({request, body, form, chat, showError}) => {
    const el = key => document.getElementById('wa-quick-' + key);
    const dialog = el('dialog'), search = el('search'), text = el('text'), branch = el('branch');
    const status = message => { el('status').textContent = message; };
    const norm = value => value.toLowerCase().normalize('NFD').replace(/[\u0300-\u036f]/g, '').trim();
    const fields = ['nombre','linea','factura','periodo','vencimiento','importe','periodo_pagado','referencia'];
    const node = (tag, label) => {
        const item = document.createElement(tag);
        item.textContent = label;
        return item;
    };
    let managing, target, catalog, index, generation = 0, saving = false, last = '', pdf = false;
    let start, end;
    function list() {
        const q = norm(search.value).replace(/^\//,'');
        const matches = catalog.rows.map((r,i) => {
            const suggested = !managing && r.keywords.split(',').some(k => norm(k) && last.includes(norm(k)));
            const score = (q && r.key.startsWith(q) ? 2 : 0) + Number(suggested);
            return {r,i,suggested,score};
        }).filter(({r}) => norm([r.key,r.title,r.keywords,r.text].join(' ')).includes(q));
        matches.sort((a,b) => b.score - a.score);
        const box = el('list');
        box.replaceChildren();
        if (!matches.length) box.append(node('p','No hay respuestas para mostrar.'));
        for (const {r,i,suggested} of matches) {
            const button = document.createElement('button');
            button.type = 'button';
            button.append(node('strong','/' + r.key + ' · ' + r.title));
            if (!r.enabled || suggested) button.append(node('small',suggested?'Sugerida':'Inactiva'));
            button.append(node('span',r.text));
            button.onclick = () => choose(i);
            box.append(button);
        }
    }

    function browse() {
        generation++;
        el('browse').hidden = false;
        el('editor').hidden = el('compose').hidden = true;
        branch.disabled = !managing;
        el('add').hidden = !managing;
        status(managing?'Los cambios se comparten solo en la sucursal elegida.':'Elegí una respuesta para revisar y editar antes de enviarla.');
        list();
        search.focus();
    }

    async function load() {
        const id = ++generation;
        catalog = null;
        search.value = '';
        el('list').replaceChildren();
        el('add').hidden = el('compose').hidden = el('editor').hidden = true;
        el('browse').hidden = false;
        status('Cargando respuestas…');
        search.focus();
        try {
            const result = await request('quick', managing ? {branch:branch.value,manage:1} : target);
            if (id !== generation || !dialog.open) return;
            catalog = result;
            browse();
        } catch (e) { if (id === generation) status(e.message); }
    }

    function open(manage, slash = false) {
        if (dialog.open || (!manage && (!chat() || form.hidden))) return;
        managing = manage;
        target = chat();
        if (slash) body.setRangeText('',body.selectionStart-1,body.selectionStart,'end');
        start = body.selectionStart;
        end = body.selectionEnd;
        el('heading').textContent = managing ? 'Configurar respuestas' : 'Respuestas rápidas';
        branch.disabled = !manage;
        const selected = manage ? Number(document.getElementById('wa-branch').value) || target?.branch : target.branch;
        if (selected) branch.value = String(selected);
        if (!branch.value && manage) branch.selectedIndex = 0;
        dialog.showModal();
        load();
    }

    function choose(i) {
        generation++;
        index = i;
        const r = catalog.rows[i] || {key:'',title:'',keywords:'',text:'',enabled:true,pdf:false};
        el('browse').hidden = el('add').hidden = true;
        el('compose').hidden = false;
        el('editor').hidden = !managing;
        branch.disabled = true;
        for (const key of ['key','title','keywords']) el(key).value = r[key];
        for (const key of ['enabled','pdf']) el(key).checked = r[key];
        text.value = r.text;
        el('name').textContent = managing ? '' : r.title;
        el('vars').hidden = !managing;
        el('invoices').replaceChildren();
        el('fill').disabled = false;
        el('fill').hidden = managing || el('open').dataset.fill !== '1' || !fields.slice(0,-1).some(k => r.text.includes('{{'+k+'}}'));
        el('hint').textContent = managing ? 'Insertá variables donde quieras completar datos al responder.' :
            'Solo modificás este borrador.' + (r.pdf?' Recordá adjuntar el PDF correcto.':'');
        el('apply').textContent = managing ? 'Guardar en sucursal' : 'Insertar borrador';
        status(managing ? 'Editando las respuestas compartidas de ' + branch.selectedOptions[0].textContent :
            'Verificá los datos y la autorización del destinatario antes de enviar.');
        (managing ? el('key') : text).focus();
    }

    function insert() {
        if (target !== chat() || form.hidden) return status('La conversación ya no está disponible para responder.');
        const value = text.value.trim();
        if (!value) return status('Escribí una respuesta.');
        if (body.value.length - (end-start) + value.length > body.maxLength) return status('El mensaje supera el límite del cuadro de respuesta.');
        pdf = pdf || el('pdf').checked;
        dialog.close();
        body.focus();
        body.setRangeText(value,start,end,'end');
        body.dispatchEvent(new Event('input',{bubbles:true}));
        const field = /\{\{[^{}]+\}\}/.exec(body.value);
        const caret = start + value.length;
        body.setSelectionRange(field ? field.index : caret, field ? field.index + field[0].length : caret);
        showError('');
    }

    async function save() {
        if (saving) return;
        const rows = catalog.rows.slice();
        const row = {};
        for (const k of ['key','title','keywords','text']) row[k] = el(k).value.trim();
        for (const k of ['enabled','pdf']) row[k] = el(k).checked;
        rows[index] = row;
        saving = true;
        for (const control of dialog.querySelectorAll('button,input,textarea')) control.disabled = true;
        try {
            catalog = await request('quick_save',{branch:branch.value},{rows:JSON.stringify(rows),revision:catalog.revision});
            search.value = '';
            browse();
            status('Respuesta guardada en ' + branch.selectedOptions[0].textContent + '.');
        } catch (e) { status(e.message); }
        finally {
            saving = false;
            for (const control of dialog.querySelectorAll('button,input,textarea')) control.disabled = false;
        }
    }

    function invoiceSelect(label, rows, paid) {
        const select = document.createElement('select');
        select.setAttribute('aria-label',label);
        select.add(new Option(label,''));
        rows.forEach((r,i) => select.add(new Option([r.factura,r.periodo || r.periodo_pagado,r.importe].filter(Boolean).join(' · '),String(i))));
        if (rows.length === 1) select.selectedIndex = 1;
        el('invoices').append(select);
        return () => {
            const row = rows[select.value];
            if (!row) return {};
            return paid ? {periodo_pagado:row.periodo_pagado} : row;
        };
    }

    el('fill').onclick = async () => {
        const id = generation;
        el('fill').disabled = true;
        status('Consultando la cuenta. Podés continuar manualmente.');
        try {
            const data = await request('quick_context',target);
            if (generation !== id || !dialog.open) return;
            status('Línea ' + data.linea + ' · Revisá el titular y el mes de emisión antes de aplicar.');
            const pending = /{{(periodo|importe|factura|vencimiento)}}/.test(text.value)
                ? invoiceSelect('Factura pendiente',data.pending,false) : () => ({});
            const paid = text.value.includes('{{periodo_pagado}}')
                ? invoiceSelect('Factura pagada',data.paid,true) : () => ({});
            const apply = node('button','Aplicar datos');
            apply.onclick = () => {
                const values = {nombre:data.nombre,linea:data.linea,...pending(),...paid()};
                text.value = text.value.replace(/\{\{(\w+)\}\}/g,(token,key) => values[key] || token);
                el('invoices').replaceChildren();
                status(text.value.includes('{{')?'Completá manualmente los campos restantes.':'Revisá los datos antes de insertar.');
            };
            el('invoices').append(apply);
        } catch {
            if (generation === id) {
                status('No se pudo verificar una cuenta única. Completá los datos manualmente.');
                el('fill').disabled = false;
            }
        }
    };

    for (const field of fields) {
        const button = node('button','{{'+field+'}}');
        button.onclick = () => {
            text.setRangeText(button.textContent,text.selectionStart,text.selectionEnd,'end');
            text.focus();
        };
        el('vars').append(button);
    }
    el('open').onclick = () => open(false);
    el('manage')?.addEventListener('click',() => open(true));
    el('add').onclick = () => choose(catalog.rows.length);
    el('back').onclick = browse;
    el('close').onclick = () => dialog.close();
    dialog.oncancel = e => { if (saving) e.preventDefault(); };
    dialog.onclose = () => { generation++; text.value=''; el('invoices').replaceChildren(); };
    el('apply').onclick = () => managing ? save() : insert();
    branch.onchange = load;
    search.oninput = () => { if (catalog) list(); };
    search.onkeydown = event => {
        if (event.key === 'Enter' && !event.isComposing) {
            event.preventDefault();
            el('list').querySelector('button')?.click();
        }
    };
    body.addEventListener('input',event => {
        if (!body.value) pdf = false;
        if (!event.isComposing && event.data === '/' && /(^|\s)\/$/.test(body.value.slice(0,body.selectionStart))) open(false,true);
    });
    return {
        incoming(item) {
            last = norm([item?.body || '', ['image','document'].includes(item?.attachment_type)?'comprobante':''].join(' '));
        },
        reset() { pdf=false; last=''; },
        ready(value,file) {
            if (value.includes('{{') || value.includes('}}')) {
                showError('Completá los campos entre llaves antes de enviar.');
                body.focus();
                return false;
            }
            return !pdf || file?.type === 'application/pdf' || window.confirm('Falta adjuntar el PDF. ¿Enviar el mensaje igualmente?');
        }
    };
};
