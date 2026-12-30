(() => {
    'use strict';
    const config = JSON.parse(document.getElementById('composeConfig').textContent);
    const form = document.getElementById('composeForm');
    const $ = id => document.getElementById(id);
    const key = ['sendmails', config.user, config.branch, config.kind].join(':');
    let ids = new Set(), rows = [], page = 1, total = 0, draftId = config.draft, revision = 0, busy = false, dirty = false;
    let pendingPlans = null;
    let customValues = {}, parameterTemplate = null;
    const input = () => {
        const value = Object.fromEntries(new FormData(form));
        value.plans = pendingPlans ?? [...form.querySelectorAll('[name="plans[]"]:checked')].map(box => box.value);
        delete value['plans[]'];
        value.ids = [...ids]; value.include_sent = !!form.elements.include_sent?.checked;
        value.whatsapp_body_values = {};
        form.querySelectorAll('[data-wa-parameter]').forEach(field => {
            delete value[field.name];
            if(field.value.trim()) value.whatsapp_body_values[field.dataset.waParameter]=field.value.trim();
        });
        return value;
    };
    const notice = (message, error = false) => {
        $('composeNotice').textContent = message; $('composeNotice').className = 'alert ' + (error ? 'error' : 'success');
        $('composeNotice').hidden = !message;
    };
    function localImage() {
        const id=form.elements.whatsapp_header_media_id.value;
        $('waLocalInfo').hidden=!id;
        if(id) {
            $('waLocalThumb').src='campaign_media.php?'+new URLSearchParams({kind:config.kind,id,branch_id:config.branch});
            $('waLocalName').textContent='Imagen guardada con esta campaña';
        } else { $('waLocalThumb').removeAttribute('src'); $('waLocalName').textContent=''; }
    }
    function parameters() {
        if(!$('waParameters')) return;
        const id=form.elements.whatsapp_template_id.value;
        if(parameterTemplate===id) return;
        parameterTemplate=id; $('waParameters').replaceChildren();
        if(form.elements.whatsapp_template_id.selectedOptions[0]?.dataset.debt === '1'){
            $('waParametersHelp').textContent='Nombre, facturas vencidas y total se completan automáticamente por cliente.';
            return;
        }
        const keys=config.waBodyParameters?.[id] || [];
        for(const key of keys) {
            const field=document.createElement('div'), label=document.createElement('label'), value=document.createElement('input');
            field.className='field'; value.type='text'; value.maxLength=1024; value.dataset.waParameter=key;
            value.name='whatsapp_body_values['+key+']'; value.id='waParameter_'+key; value.value=customValues[key] || '';
            label.htmlFor=value.id; label.textContent='Variable {{'+key+'}}'; value.placeholder='Dato automático o texto de esta campaña';
            field.append(label,value); $('waParameters').append(field);
        }
        $('waParametersHelp').textContent=!id?'Seleccioná una plantilla de WhatsApp.':keys.length?'Los valores escritos se aplican a todos los destinatarios de esta campaña.':'Esta plantilla tiene texto fijo y no contiene variables. Para cambiar la promoción, necesitás una plantilla aprobada con campos variables.';
    }
    const channels = () => {
        const prospects = form.elements.recipient_source?.value === 'prospects';
        document.querySelectorAll('[data-prospect-field]').forEach(node => node.hidden = !prospects);
        document.querySelectorAll('[data-client-field]').forEach(node => node.hidden = prospects);

        const kind = config.kind;
        const channel = form.elements.channel.value;
        const canSend = ['email','whatsapp'].filter(c => channel === 'both' || channel === c).every(c => config.permissions?.[kind + '.' + c + '.send']);
        if ($('confirmSend')) { $('confirmSend').hidden = !canSend; $('confirmSend').disabled = !canSend; }

        document.querySelectorAll('[data-email-field]').forEach(node => node.hidden = form.elements.channel.value === 'whatsapp' || (prospects && node.hasAttribute('data-client-field')));
        document.querySelectorAll('[data-wa-field]').forEach(node => node.hidden = form.elements.channel.value === 'email');
        const withImage = !!config.waImageTemplates?.[form.elements.whatsapp_template_id.value];
        $('waImageField').hidden = form.elements.channel.value === 'email' || !withImage;
        $('waImageFallback').textContent = config.defaultWaImage ? 'Si no elegís imagen local ni URL se usa la imagen configurada para la sucursal.' : 'Esta plantilla requiere una imagen. Elegí un archivo local o completá su URL antes de revisar.';
        parameters();
        if($('whatsapp_text_mode')) {
            const full=$('whatsapp_text_mode').value==='full';
            $('waFullText').hidden=!full;
            $('waParametersPanel').hidden=channel==='email' || full;
        }
    };
    const persist = () => {
        try {
            const values = input();
            sessionStorage.setItem(key, JSON.stringify(values));
            const filters = {};
            for (const name of ['q','plans','due_date','status','snb','email','phone','client_name','include_sent','recipient_source','tag','channel','template_id','whatsapp_template_id']) filters[name] = values[name];
            localStorage.setItem(key + ':filters', JSON.stringify(filters));
        } catch (_) {}
    };
    const extraFilters = (reveal = false) => {
        const values = input();
        const count = Number(values.invoice_scope === 'mass') + (values.plans || []).length + ['status','snb','email','phone','client_name','include_sent'].filter(name => !!values[name]).length;
        $('extraFilterCount').textContent = count ? '· ' + count + ' seleccionados' : '';
        if (reveal && count) $('extraFilters').open = true;
        if (reveal && values.manual_emails?.trim() && $('manualRecipients')) $('manualRecipients').open = true;
    };
    const changed = () => { dirty = true; $('saveStatus').textContent = 'Cambios sin guardar'; extraFilters(); persist(); };
    const fill = value => {
        customValues=value.whatsapp_body_values || {}; parameterTemplate=null;
        if (form.elements.invoice_scope) form.elements.invoice_scope.value = 'reminder';
        for (const [name, fieldValue] of Object.entries(value)) {
            if (name === 'plans') { pendingPlans = fieldValue || []; form.querySelectorAll('[name="plans[]"]').forEach(box => box.checked = pendingPlans.includes(box.value)); continue; }
            const field = form.elements.namedItem(name);
            if (!field) continue;
            if (field.type === 'checkbox') field.checked = !!fieldValue;
            else field.value = fieldValue ?? '';
        }
        ids = new Set((value.ids || []).map(String)); channels(); localImage(); selection(); extraFilters(true);
    };
    async function api(action, extra = {}) {
        const values = input();
        // Search and select-all use filters; resending thousands of selected IDs
        // only enlarges the request and is unnecessary for these read operations.
        if (action === 'search' || action === 'select_all') values.ids = [];
        const response = await fetch('compose_api.php', {method: 'POST', headers: {'Content-Type': 'application/json', 'Accept': 'application/json'},
            body: JSON.stringify({action, kind: config.kind, csrf_token: config.csrf, id: draftId, revision, input: values, ...extra})});
        if (!(response.headers.get('Content-Type') || '').includes('application/json')) throw new Error('La sesión venció o el sistema se está actualizando. Recargá la página.');
        const data = await response.json();
        if (!response.ok || !data.ok) throw new Error(data.error || 'No se pudo completar la operación.');
        return data;
    }
    async function run(task) {
        if (busy) return;
        busy = true; form.inert = true; form.setAttribute('aria-busy', 'true');
        const controls = [...document.querySelectorAll('.compose-steps button, #composeForm input, #composeForm select, #composeForm textarea, #composeForm button, #saveDraft, #loadDraft')];
        const states = controls.map(control => control.disabled);
        $('loadDraft').disabled = true;
        // Read values before disabling only buttons: disabled fields disappear from FormData.
        controls.filter(control => control.tagName === 'BUTTON').forEach(control => control.disabled = true);
        try { notice(''); await task(); } catch (error) { notice(error.message, true); }
        finally {
            busy = false; form.inert = false; form.removeAttribute('aria-busy');
            controls.forEach((control, i) => control.disabled = states[i]);
            $('previousPage').disabled = page <= 1; $('nextPage').disabled = page * 50 >= total;
        }
    }
    function selection() {
        $('selectionCount').textContent = ids.size.toLocaleString('es-AR') + ' seleccionados';
        $('recipientRows').querySelectorAll('input[type=checkbox]').forEach(box => box.checked = ids.has(box.value));
    }
    async function search(target = 1) {
        const result = await api('search', {page: target});
        if (Array.isArray(result.plans) && $('plans')) {
            const selected = new Set(input().plans || []); $('plans').replaceChildren();
            for (const plan of result.plans) {
                const label = document.createElement('label'), box = document.createElement('input');
                box.type = 'checkbox'; box.name = 'plans[]'; box.value = plan; box.checked = selected.has(plan);
                label.append(box, ' ' + plan); $('plans').append(label);
            }
            pendingPlans = null;
        }
        rows = result.rows; page = result.page; total = result.total;
        $('recipientRows').replaceChildren();
        for (const row of rows) {
            const tr = document.createElement('tr'), td = document.createElement('td'), box = document.createElement('input');
            box.type = 'checkbox'; box.value = String(row.oid ?? row.invoice_id);
            box.setAttribute('aria-label', 'Seleccionar ' + (row.razon_social ?? row.client_name));
            box.addEventListener('change', () => { if (box.checked) ids.add(box.value); else ids.delete(box.value); selection(); changed(); });
            td.append(box); tr.append(td);
            const fields = [row.razon_social ?? row.client_name,
                config.kind === 'invoice' ? row.snb + ' · $ ' + Number(row.amount).toLocaleString('es-AR') : row.codigo_cliente + ' · ' + (row.plan_contratado || ''),
                row.email || 'Sin email', row.telefono_movil || 'Sin teléfono'];
            for (const text of fields) { const cell = document.createElement('td'); cell.textContent = text; tr.append(cell); }
            $('recipientRows').append(tr);
        }
        if (!rows.length) {
            const tr = document.createElement('tr'), td = document.createElement('td'); td.colSpan = 5;
            td.textContent = config.kind === 'invoice' && !input().due_date ? 'Elegí un vencimiento para buscar facturas.' : 'No hay resultados para estos filtros.';
            tr.append(td); $('recipientRows').append(tr);
        }
        $('pageInfo').textContent = 'Página ' + page + ' · ' + total.toLocaleString('es-AR') + ' resultados';
        document.dispatchEvent(new Event('sendmails:tables'));
        selection(); persist();
    }
    function step(number) {
        document.querySelectorAll('[data-panel]').forEach(panel => panel.hidden = panel.dataset.panel !== String(number));
        document.querySelectorAll('[data-step]').forEach(button => button.setAttribute('aria-current', button.dataset.step === String(number) ? 'step' : 'false'));
    }
    const saved = result => {
        draftId = result.id; revision = result.revision; dirty = false;
        $('saveStatus').textContent = 'Borrador #' + draftId + ' guardado · compartido con la sucursal';
        const url = new URL(location.href); url.searchParams.set('draft', draftId); history.replaceState(null, '', url);
    };
    async function review() {
        const result = await api('review'); saved(result);
        $('reviewName').textContent = input().name; $('reviewCounts').replaceChildren();
        for (const [label, value] of [['Seleccionados', result.counts.selected], ['Emails', result.counts.email], ['WhatsApp', result.counts.whatsapp]]) {
            const card = document.createElement('div'); card.className = 'stat-card'; const strong = document.createElement('strong');
            strong.textContent = value.toLocaleString('es-AR'); card.append(strong, document.createTextNode(label)); $('reviewCounts').append(card);
        }
        const c = result.counts;
        $('reviewOmissions').textContent = 'Email: ' + c.email_invalid + ' sin dirección válida, ' + c.email_excluded + ' excluidos o dados de baja, ' + c.email_duplicates + ' duplicados. WhatsApp: ' + c.phone_invalid + ' sin celular válido, ' + c.phone_excluded + ' bajas, ' + c.phone_duplicates + ' duplicados.' + ((c.email_not_authorized || c.phone_not_authorized) ? ' Sin autorización: ' + c.email_not_authorized + ' por email y ' + c.phone_not_authorized + ' por WhatsApp.' : '');
        if (c.debt_omitted !== undefined) $('reviewOmissions').textContent += ' Sin facturas vencidas o con deuda sin verificar: ' + c.debt_omitted + '.';
        $('reviewTest').hidden = !result.preview.test;
        $('reviewTest').textContent = 'Modo prueba: los emails irán a ' + result.preview.test_email + '. Las facturas reales no se marcarán como enviadas. WhatsApp, si está seleccionado, usa los destinatarios reales.';
        $('reviewSchedule').textContent = 'Inicio: ' + result.scheduled_at;
        const hasEmail = result.preview.email_enabled ?? (input().channel !== 'whatsapp');
        $('reviewSubject').hidden = !hasEmail;
        $('reviewSubject').textContent = hasEmail ? 'Asunto: ' + result.preview.subject + ' · Ejemplo: ' + result.preview.example : '';
        $('reviewFrame').srcdoc = hasEmail ? result.preview.html : ''; $('reviewFrame').hidden = !hasEmail;
        $('reviewAttachments').replaceChildren();
        $('reviewAttachments').hidden = !hasEmail;
        for (const attachment of hasEmail ? result.preview.attachments : []) {
            const li = document.createElement('li'); li.textContent = 'Adjunto: ' + attachment.name + ' (' + Math.ceil(attachment.size / 1024) + ' KB)'; $('reviewAttachments').append(li);
        }
        const wa = result.preview.whatsapp;
        window.renderWhatsAppPreview($('reviewWhatsApp'), wa);
        step(3);
    }
    document.querySelectorAll('[data-step]').forEach(button => button.addEventListener('click', () => { if (!busy) step(button.dataset.step); }));
    $('searchRows').onclick = () => run(() => search(1));
    $('previousPage').onclick = () => run(() => search(page - 1));
    $('nextPage').onclick = () => run(() => search(page + 1));
    $('selectPage').onclick = () => { rows.forEach(row => ids.add(String(row.oid ?? row.invoice_id))); selection(); changed(); };
    $('selectAll').onclick = () => run(async () => {
        notice('Seleccionando todos los resultados…');
        const data = await api('select_all');
        data.ids.forEach(id => ids.add(String(id))); selection(); changed(); notice('');
    });
    $('clearSelection').onclick = () => { ids.clear(); selection(); changed(); };
    $('saveDraft').onclick = () => run(async () => { saved(await api('save')); notice('Borrador guardado. Otro usuario de esta sucursal puede continuarlo.'); });
    $('reviewSend').onclick = $('reviewTop').onclick = () => run(review);
    $('confirmSend').onclick = () => run(async () => {
        if (dirty) throw new Error('Hay cambios posteriores a la revisión. Volvé a revisar el envío.');
        const result = await api('confirm'); dirty = false;
        try { sessionStorage.removeItem(key); } catch (_) {}
        location.href = result.url;
    });
    $('loadDraft').onchange = () => run(async () => {
        if (!$('loadDraft').value) return;
        if (dirty && !confirm('Hay cambios sin guardar. ¿Cargar el otro borrador y descartarlos?')) return;
        const loaded = await api('load', {id: Number($('loadDraft').value)});
        fill(loaded.input); saved(loaded); step(1); await search(1);
        $('loadDraft').closest('details').open = false;
    });
    $('clearFilters').onclick = () => run(async () => {
        pendingPlans = null;
        for (const name of ['q', 'tag', 'due_date', 'status', 'snb', 'email', 'phone', 'client_name']) if (form.elements[name]) form.elements[name].value = '';
        form.querySelectorAll('[name="plans[]"]').forEach(box => box.checked = false);
        if (form.elements.invoice_scope) form.elements.invoice_scope.value = 'reminder';
        if (form.elements.include_sent) form.elements.include_sent.checked = false;
        changed(); await search(1);
    });
    $('exportCampaign')?.addEventListener('click', () => run(async () => {
        const {q,plans,tag,channel,recipient_source} = input();
        const response = await fetch('compose_api.php', {method:'POST', headers:{'Content-Type':'application/json'},
            body:JSON.stringify({action:'xlsx',kind:'campaign',csrf_token:config.csrf,branch:config.branch,input:{q,plans,tag,channel,recipient_source}})});
        if (!response.ok || !response.headers.get('Content-Type')?.includes('spreadsheetml'))
            throw new Error('No se pudo exportar. Revisá la sucursal y los filtros.');
        const link=document.createElement('a');
        link.href=URL.createObjectURL(await response.blob());
        link.download='destinatarios.xlsx';
        link.click();
        setTimeout(()=>URL.revokeObjectURL(link.href),30000);
    }));
    $('exportInvoices')?.addEventListener('click', () => {
        const {due_date,client_name,include_sent,snb,email,phone,channel,template_id,status,invoice_scope}=input();
        const query = new URLSearchParams({venc:due_date, name:client_name || '', include_sent:include_sent?'1':'0',
            snb:snb || '',email:email || '',phone:phone || '',channel,template_id:template_id || '0',
            status:status || '',invoice_scope:invoice_scope || 'reminder',limit:'0'});
        location.href = 'invoice_export.php?' + query;
    });
    form.addEventListener('submit', event => { event.preventDefault(); run(() => search(1)); });
    form.addEventListener('input', changed);
    form.elements.channel.addEventListener('change', () => { channels(); run(() => search(1)); });
    form.elements.whatsapp_template_id.addEventListener('change', () => {
        customValues={}; parameterTemplate=null;
        if($('whatsapp_edit_id')) { $('whatsapp_edit_id').value=''; $('whatsapp_text').value=config.waTexts?.[form.elements.whatsapp_template_id.value] || ''; $('waApprovalStatus').textContent='Solicitá aprobación para este texto.'; }
        if (!config.waImageTemplates?.[form.elements.whatsapp_template_id.value]) { form.elements.whatsapp_header_image_url.value = ''; form.elements.whatsapp_header_media_id.value=''; localImage(); }
        channels(); changed();
    });
    $('whatsapp_text_mode')?.addEventListener('change',()=>{
        if($('whatsapp_text_mode').value==='full' && !$('whatsapp_text').value) $('whatsapp_text').value=config.waTexts?.[form.elements.whatsapp_template_id.value] || '';
        channels(); changed();
    });
    $('waSubmitText')?.addEventListener('click',()=>run(async()=>{
        if(!confirm('Se actualizará la misma plantilla en Meta para todas las sucursales que la usan. El envío quedará bloqueado hasta su aprobación. ¿Solicitar el cambio?')) return;
        saved(await api('save')); // Recoverable draft even if the external request times out.
        const result=await api('meta_submit');
        $('whatsapp_edit_id').value=result.meta_edit.id;
        $('waApprovalStatus').textContent=result.meta_edit.detail;
        changed(); saved(await api('save')); notice(result.meta_edit.detail,result.meta_edit.status==='error');
        document.dispatchEvent(new Event('wa-template-submitted'));
    }));
    $('waCheckText')?.addEventListener('click',()=>run(async()=>{
        const result=await api('meta_check');
        $('whatsapp_edit_id').value=result.meta_edit.id; changed(); saved(await api('save'));
        $('waApprovalStatus').textContent=result.meta_edit.detail;
        if(result.meta_edit.status==='approved') {
            const id=form.elements.whatsapp_template_id.value; config.waBodyParameters[id]=[]; config.waTexts[id]=$('whatsapp_text').value; parameterTemplate=null; channels();
        }
        notice(result.meta_edit.detail,result.meta_edit.status==='rejected' || result.meta_edit.status==='conflict');
    }));
    document.addEventListener('wa-template-status',event=>{
        const state=event.detail;
        if(!$('whatsapp_edit_id') || state.id!==$('whatsapp_edit_id').value || String(state.template_id)!==form.elements.whatsapp_template_id.value || $('whatsapp_text_mode').value!=='full') return;
        $('waApprovalStatus').textContent=state.body_text!==undefined && state.body_text!==$('whatsapp_text').value.replace(/\r\n?/g,'\n').trim()
            ? 'El texto escrito difiere del enviado a Meta. Necesitás solicitar aprobación para los cambios.' : state.detail;
        // Background polling never saves the draft, alters entered text or confirms a campaign.
    });
    $('waDiscardText')?.addEventListener('click',()=>run(async()=>{
        if(!$('whatsapp_edit_id').value) throw new Error('No hay una solicitud seleccionada.');
        if(!confirm('Esto descarta la solicitud en SendMails. No revierte el texto ni cancela la revisión en Meta. ¿Continuar?')) return;
        const result=await api('meta_discard');
        $('whatsapp_edit_id').value=''; $('waApprovalStatus').textContent=result.meta_edit.detail;
        changed(); saved(await api('save')); notice(result.meta_edit.detail);
    }));
    $('whatsapp_text')?.addEventListener('input',()=>{ $('waApprovalStatus').textContent='Si cambiaste el texto solicitado, necesitás una nueva revisión.'; });
    $('waLocalImage').addEventListener('change', event => {
        const file=event.target.files[0]; if(!file) return;
        run(async()=>{
            if(file.size>5*1024*1024) throw new Error('La imagen supera 5 MB.');
            const data=new FormData(); data.set('image',file); data.set('csrf_token',config.csrf);
            const response=await fetch('campaign_media.php?'+new URLSearchParams({kind:config.kind,branch_id:config.branch}),{method:'POST',body:data,headers:{Accept:'application/json'}});
            if(response.redirected || response.status===401 || response.status===419) throw new Error('La sesión venció. Recargá la campaña antes de cargar la imagen.');
            const result=await response.json().catch(()=>({error:'No se pudo cargar la imagen. Revisá el límite de carga del servidor.'}));
            if(!response.ok || !result.ok) throw new Error(result.error || 'No se pudo cargar la imagen.');
            form.elements.whatsapp_header_media_id.value=result.media.id; form.elements.whatsapp_header_image_url.value='';
            localImage(); changed(); notice('Imagen guardada de forma privada. Se subirá a Meta al enviar.');
        }).finally(()=>event.target.value='');
    });
    $('waRemoveLocal').addEventListener('click',()=>{ form.elements.whatsapp_header_media_id.value=''; localImage(); changed(); });
    form.elements.whatsapp_header_image_url.addEventListener('input',()=>{
        if(form.elements.whatsapp_header_image_url.value.trim()) { form.elements.whatsapp_header_media_id.value=''; localImage(); }
    });
    form.elements.recipient_source?.addEventListener('change', () => {
        pendingPlans = null;
        ids.clear(); form.elements.manual_emails.value = ''; form.elements.tag.value = '';
        form.querySelectorAll('[name="plans[]"]').forEach(box => box.checked = false);
        selection(); channels(); changed(); run(() => search(1));
    });
    form.elements.invoice_scope?.addEventListener('change', () => {
        ids.clear(); selection(); changed(); run(() => search(1));
    });
    form.elements.due_date?.addEventListener('change', () => {
        if (ids.size) { ids.clear(); selection(); changed(); notice('Al cambiar el vencimiento se vació la selección de facturas. Seleccioná las del nuevo vencimiento.'); }
    });
    window.addEventListener('beforeunload', event => { if (dirty) { event.preventDefault(); event.returnValue = ''; } });
    form.elements.template_id.value = config.template;
    form.elements.name.value = (config.kind === 'invoice' ? 'Facturas ' : 'Campaña ') + config.now.slice(0,10);
    channels();
    run(async () => {
        if (draftId) { const loaded = await api('load'); fill(loaded.input); saved(loaded); }
        else {
            try {
                const remembered = JSON.parse(sessionStorage.getItem(key) || localStorage.getItem(key + ':filters') || 'null');
                if (remembered) fill(remembered);
            } catch (_) {}
            if (!form.elements.scheduled_at.value) form.elements.scheduled_at.value = config.now;
        }
        if (!draftId && config.kind === 'campaign' && config.explicitSource) {
            if (form.elements.recipient_source.value !== config.source) { ids.clear(); form.elements.manual_emails.value = ''; }
            form.elements.recipient_source.value = config.source; channels(); selection();
            if(config.explicitFilters) { ids.clear(); form.elements.q.value=config.query; form.elements.tag.value=config.tag; selection(); }
        }
        await search(1);
    });
})();
