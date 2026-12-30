(() => {
    'use strict';
    const $ = id => document.getElementById(id);
    const config = JSON.parse($('debtConfig').textContent);
    const form = $('debtForm'), picked = new Set(), size = 50;
    const money = n => '$' + (n/100).toLocaleString('es-AR',{minimumFractionDigits:2,maximumFractionDigits:2});
    let loadedFrom = '', rows = [], matches = [], page = 0, omitted = 0, id = 0, revision = 0;
    const status = $('debtStatus');
    const modal = $('waitModal'), messageBox = modal.querySelector('.wait-dialog span:last-child');
    const defaultMessage = messageBox.textContent;
    async function request(action, extra = {}) {
        const response = await fetch('compose_api.php', {
            method:'POST', headers:{'Content-Type':'application/json',Accept:'application/json'},
            body:JSON.stringify({action,kind:'campaign',branch:config.branch,csrf_token:config.csrf,id,revision,...extra})
        });
        const data = await response.json().catch(()=>null);
        if (!data?.ok) throw new Error(data?.error || 'No se pudo completar la operación. Revisá la sesión.');
        return data;
    }
    async function run(message, task) {
        const app = $('debtApp');
        if (app.inert) return;
        app.inert = true;
        app.setAttribute('aria-busy','true');
        status.className = '';
        status.textContent = '';
        messageBox.textContent = 'Espere… ' + message;
        modal.classList.add('show');
        modal.setAttribute('aria-hidden','false');
        try { await task(); }
        catch (error) {
            status.className = 'alert error';
            status.textContent = error.message;
            status.scrollIntoView({block:'center'});
        } finally {
            modal.classList.remove('show');
            modal.setAttribute('aria-hidden','true');
            messageBox.textContent = defaultMessage;
            app.removeAttribute('aria-busy');
            app.inert = false;
        }
    }
    function options() {
        const channel = $('channel').value;
        $('mailField').hidden = channel === 'whatsapp';
        $('waField').hidden = channel === 'email';
        $('later').hidden = $('when').value === 'now';
        $('schedule').required = !$('later').hidden;
        $('schedule').disabled = $('later').hidden;
        const stale = loadedFrom !== $('debtFrom').value;
        $('review').disabled = stale || !picked.size || (!$('mailField').hidden && !$('mailTemplate').value)
            || (!$('waField').hidden && !$('waTemplate').value);
        let total = 0, invoices = 0;
        for (const r of rows) if (picked.has(r.oid)) { total += r.total; invoices += r.lines.length - 1; }
        $('summary').textContent = stale && loadedFrom ? 'Fecha modificada. Actualizá las deudas para aplicar el nuevo período.' : picked.size+' de '+rows.length+' abonados seleccionados · '+invoices+' facturas · '+money(total)
            + (omitted ? ' · '+omitted+' cuentas sin deuda verificable o sin ficha de cliente' : '');
    }
    function draw() {
        const body = $('debtRows');
        body.replaceChildren();
        for (const r of matches.slice(page*size,(page+1)*size)) {
            const tr = body.insertRow(), box = document.createElement('input');
            box.type = 'checkbox'; box.checked = picked.has(r.oid);
            box.setAttribute('aria-label','Incluir '+r.razon_social);
            box.onchange = () => { if (box.checked) picked.add(r.oid); else picked.delete(r.oid); options(); };
            tr.insertCell().append(box);
            tr.insertCell().textContent = r.codigo_cliente+' · '+r.razon_social;
            const detail = document.createElement('details'), label = document.createElement('summary');
            label.textContent = 'Ver detalle ('+(r.lines.length-1)+')';
            detail.append(label);
            for (const line of r.lines.slice(0,-1)) {
                const p = document.createElement('p'); p.textContent = line; detail.append(p);
            }
            tr.insertCell().append(detail);
            tr.insertCell().textContent = money(r.total);
            tr.insertCell().textContent = r.email || 'Sin email';
            tr.insertCell().textContent = r.telefono_movil || 'Sin teléfono';
        }
        $('prev').disabled = !page;
        $('next').disabled = (page+1)*size >= matches.length;
        $('page').textContent = matches.length ? 'Página '+(page+1)+' de '+Math.ceil(matches.length/size)+' · '+matches.length+' resultados' : 'Sin resultados';
        options();
    }
    function filter() {
        const q = $('filter').value.trim().toLowerCase();
        matches = rows.filter(r => [r.razon_social,r.codigo_cliente,r.email,r.telefono_movil].join(' ').toLowerCase().includes(q));
        page = 0; draw();
    }
    function load() {
        if (!$('debtFrom').reportValidity()) return;
        run('Consultando facturas y convenios de la sucursal…',async () => {
            const from = $('debtFrom').value;
            const data = await request('debt_list',{input:{debt_from:from}});
            const previousRows = new Set(rows.map(r=>r.oid));
            rows = data.rows; omitted = data.omitted;
            const previous = new Set(picked);
            picked.clear();
            for (const r of rows) if (previous.has(r.oid) || (!previousRows.has(r.oid) && (loadedFrom !== from || !previousRows.size))) picked.add(r.oid);
            loadedFrom = from;
            filter();
        });
    }
    function preview(data) {
        $('subject').textContent = data.email ? data.subject+' · '+data.email : '';
        $('mailPreview').hidden = !data.email;
        $('mailPreview').srcdoc = data.html;
        window.renderWhatsAppPreview($('waPreview'),data.whatsapp);
    }
    form.onsubmit = event => {
        event.preventDefault();
        if ($('review').disabled || loadedFrom !== $('debtFrom').value) return;
        run('Revalidando saldos y destinatarios…',async () => {
            const input = Object.fromEntries(new FormData(form));
            input.ids = [...picked];
            const immediate = $('when').value === 'now';
            const result = await request('debt_review',{input,immediate});
            id = result.id; revision = result.revision;
            const emails = new Set(result.emailIds), phones = new Set(result.phoneIds);
            const byId = new Map(rows.map(r=>[r.oid,r]));
            const recipients = new Set([...emails,...phones]);
            $('example').replaceChildren();
            for (const oid of recipients) {
                const r = byId.get(oid);
                const channel = emails.has(oid) ? (phones.has(oid) ? 'Email + WhatsApp' : 'Email') : 'WhatsApp';
                $('example').add(new Option(r.codigo_cliente+' · '+r.razon_social+' · '+channel,oid));
            }
            const c = result.counts;
            $('counts').textContent = input.name+' · Vencimientos desde '+loadedFrom.split('-').reverse().join('/')+' · '+recipients.size+' abonados · '+emails.size+' emails · '+phones.size+' WhatsApp · '
                +(immediate ? 'Al confirmar' : 'Inicio '+result.scheduled_at);
            $('omissions').textContent = (picked.size-recipients.size)+' abonados sin envío. Email: '+c.email_invalid+' inválidos, '+c.email_excluded+' excluidos, '+c.email_duplicates+' duplicados. WhatsApp: '+c.phone_invalid+' inválidos, '+c.phone_excluded+' excluidos, '+c.phone_duplicates+' duplicados.'
                + (result.attachments.length ? ' Adjuntos: '+result.attachments.map(f=>f.name).join(', ') : '');
            preview(result.example);
            const allowed = ['email','whatsapp'].filter(k=>input.channel==='both'||input.channel===k)
                .every(k=>config.permissions['campaign.'+k+'.send'] && (immediate || config.permissions['campaign.'+k+'.schedule']));
            $('denied').hidden = allowed;
            $('confirm').disabled = !allowed;
            $('confirm').textContent = immediate ? 'Confirmar y enviar' : 'Confirmar y programar';
            $('setup').hidden = true; $('check').hidden = false;
            $('check').scrollIntoView();
        });
    };
    $('example').onchange = () => run('Cargando vista previa…',async ()=>{
        preview({html:'',whatsapp:null});
        preview(await request('debt_preview',{oid:$('example').value}));
    });
    $('confirm').onclick = () => run('Registrando los avisos…',async ()=>{
        const result = await request('confirm');
        $('confirm').disabled = true;
        location.assign(result.url);
    });
    $('back').onclick = () => { $('setup').hidden = false; $('check').hidden = true; };
    $('all').onclick = () => { matches.forEach(r=>picked.add(r.oid)); draw(); };
    $('none').onclick = () => { matches.forEach(r=>picked.delete(r.oid)); draw(); };
    $('prev').onclick = () => { page--; draw(); };
    $('next').onclick = () => { page++; draw(); };
    $('refresh').onclick = () => load();
    $('debtFrom').oninput = options;
    $('filter').oninput = filter;
    $('channel').onchange = $('when').onchange = options;
    if (!$('mailTemplate').value && $('waTemplate').value) $('channel').value = 'whatsapp';
    options(); load();
})();
