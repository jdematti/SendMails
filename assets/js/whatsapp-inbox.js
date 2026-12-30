'use strict';

(() => {
    const byId = id => document.getElementById('wa-' + id);
    const root = byId('inbox');
    const list = byId('list'), messages = byId('messages'), actions = byId('actions'), form = byId('reply');
    const body = byId('body'), error = byId('error'), search = byId('search'), branch = byId('branch');
    const accountPhones = JSON.parse(byId('account-phones')?.textContent || '{}');
    function updateAccountTitle(branchId = branch.value) {
        const phones = String(branchId) === '0' ? Object.values(accountPhones) : [accountPhones[branchId]];
        const numbers = [...new Set(phones.filter(Boolean))];
        const title = 'Bandeja de WhatsApp' + (numbers.length ? ' · ' + numbers.join(' · ') : '');
        document.querySelector('.topbar h1').textContent = title;
        document.querySelector('.topbar h1').title = title;
        document.title = title + ' | SendMails';
    }
    const older = byId('older');
    const fileInput = byId('file');
    const fileImage = byId('file-image');
    let attachment = null, previewUrl = '', listState = '';
    let active = null, busy = false, refreshId = 0, listId = 0, marked = '0', rendered = '', controls = '', limit = 50;
    let onlyUnread = false;
    const quick = window.setupQuickReplies({request, body, form, chat: () => active, showError});
    function filterChats(unread) {
        onlyUnread = unread;
        byId('filter-all').setAttribute('aria-pressed', String(!unread));
        byId('filter-unread').setAttribute('aria-pressed', String(unread));
        loadList().catch(e => showError(e.message));
    }
    byId('filter-all').addEventListener('click', () => filterChats(false));
    byId('filter-unread').addEventListener('click', () => filterChats(true));
    document.addEventListener('click', event => {
        if (!byId('tools').contains(event.target)) byId('tools').open = false;
    });
    document.addEventListener('keydown', event => { if (event.key === 'Escape') byId('tools').open = false; });
    const mediaDialog = byId('media-dialog');
    let mediaRequest = null, mediaUrl = '';
    const pdfBase = new URL('assets/vendor/pdfjs/6.5.438/', location.href).href;
    let pdfModule = null, pdfTask = null, pdfDocument = null, pdfRender = null, pdfPage = 1, pdfZoom = 1, pdfRendering = false;

    function pdfControls() {
        byId('pdf-prev').disabled = pdfRendering || pdfPage <= 1;
        byId('pdf-next').disabled = pdfRendering || !pdfDocument || pdfPage >= pdfDocument.numPages;
        byId('pdf-minus').disabled = pdfRendering || pdfZoom <= .75;
        byId('pdf-plus').disabled = pdfRendering || pdfZoom >= 2;
        byId('pdf-page').textContent = pdfDocument ? 'Página ' + pdfPage + ' de ' + pdfDocument.numPages : '';
        byId('pdf-zoom').textContent = Math.round(pdfZoom * 100) + '%';
    }

    async function renderPdf() {
        if (!pdfDocument || pdfRendering || !mediaDialog.open) return false;
        const document = pdfDocument;
        pdfRendering = true; pdfControls();
        byId('pdf-canvas').dataset.ready = 'false';
        try {
            const page = await document.getPage(pdfPage);
            if (document !== pdfDocument || !mediaDialog.open) return;
            const natural = page.getViewport({scale:1});
            const scale = Math.max(100, byId('pdf-viewer').clientWidth - 24) / natural.width * pdfZoom;
            const viewport = page.getViewport({scale});
            const outputScale = Math.min(window.devicePixelRatio || 1, 2, Math.sqrt(16000000 / (viewport.width * viewport.height)));
            const canvas = byId('pdf-canvas');
            canvas.width = Math.floor(viewport.width * outputScale);
            canvas.height = Math.floor(viewport.height * outputScale);
            canvas.style.width = Math.floor(viewport.width) + 'px';
            canvas.style.height = Math.floor(viewport.height) + 'px';
            canvas.setAttribute('aria-label','Página ' + pdfPage + ' de ' + document.numPages + ' del PDF recibido');
            pdfRender = page.render({canvasContext:canvas.getContext('2d'),viewport,
                transform:outputScale !== 1 ? [outputScale,0,0,outputScale,0,0] : null});
            await pdfRender.promise;
            if (document === pdfDocument && mediaDialog.open) {
                canvas.dataset.ready = 'true';
                byId('pdf-viewer').scrollTop = 0;
                return true;
            }
        } catch (e) {
            if (e.name !== 'RenderingCancelledException' && document === pdfDocument) byId('media-status').textContent = 'No se pudo mostrar esta página. Usá Descargar para abrir el archivo.';
            return false;
        } finally {
            if (document === pdfDocument) { pdfRendering = false; pdfRender = null; pdfControls(); }
        }
    }

    byId('pdf-prev').addEventListener('click', () => { pdfPage--; renderPdf(); });
    byId('pdf-next').addEventListener('click', () => { pdfPage++; renderPdf(); });
    byId('pdf-minus').addEventListener('click', () => { pdfZoom = Math.max(.75, pdfZoom - .25); renderPdf(); });
    byId('pdf-plus').addEventListener('click', () => { pdfZoom = Math.min(2, pdfZoom + .25); renderPdf(); });
    let resizeTimer;
    window.addEventListener('resize', () => { clearTimeout(resizeTimer); resizeTimer = setTimeout(renderPdf, 200); });

    function releaseMedia() {
        mediaRequest?.abort();
        mediaRequest = null;
        pdfRender?.cancel();
        pdfTask?.destroy().catch(() => {});
        pdfTask = null; pdfDocument = null; pdfRender = null; pdfRendering = false; pdfPage = 1; pdfZoom = 1;
        byId('pdf-canvas').width = 0;
        byId('pdf-canvas').height = 0;
        byId('pdf-canvas').dataset.ready = 'false';
        byId('media-image').removeAttribute('src');
        byId('pdf-viewer').hidden = true;
        byId('pdf-controls').hidden = true;
        byId('media-image').hidden = true;
        if (mediaUrl) URL.revokeObjectURL(mediaUrl);
        mediaUrl = '';
    }

    async function openMedia(item) {
        releaseMedia();
        const controller = new AbortController();
        mediaRequest = controller;
        byId('media-title').textContent = item.attachment_name;
        byId('media-open').href = item.attachment_url;
        const download = new URL(item.attachment_url, location.href);
        download.searchParams.set('download', '1');
        byId('media-download').href = download.href;
        const status = byId('media-status');
        let parsingPdf = false;
        status.textContent = 'Cargando adjunto…';
        if (!mediaDialog.open) mediaDialog.showModal();
        try {
            const response = await fetch(item.attachment_url, {cache:'no-store', signal:controller.signal});
            if (response.redirected) throw new Error('Tu sesión cambió. Volvé a iniciar sesión.');
            if (!response.ok) {
                const value = await response.json().catch(() => ({}));
                throw new Error(value.error || 'No se pudo recuperar el adjunto. Podés reintentar abriéndolo nuevamente.');
            }
            const mime = response.headers.get('Content-Type')?.split(';')[0].trim();
            if (!['application/pdf','image/jpeg','image/png','image/webp'].includes(mime)) {
                throw new Error('Este archivo no tiene vista previa. Usá Descargar para abrirlo en tu equipo.');
            }
            const blob = await response.blob();
            if (mediaRequest !== controller || !mediaDialog.open) return;
            if (mime === 'application/pdf') {
                parsingPdf = true;
                status.textContent = 'Preparando vista previa del PDF…';
                pdfModule ||= import(pdfBase + 'pdf.mjs').catch(error => { pdfModule = null; throw error; });
                const pdfjs = await pdfModule;
                if (mediaRequest !== controller || !mediaDialog.open) return;
                pdfjs.GlobalWorkerOptions.workerSrc = pdfBase + 'pdf.worker.mjs';
                const bytes = new Uint8Array(await blob.arrayBuffer());
                if (mediaRequest !== controller || !mediaDialog.open) return;
                const task = pdfjs.getDocument({data:bytes,isEvalSupported:false,enableXfa:false,
                    cMapUrl:pdfBase + 'cmaps/',cMapPacked:true,standardFontDataUrl:pdfBase + 'standard_fonts/',
                    wasmUrl:pdfBase + 'wasm/',iccUrl:pdfBase + 'iccs/'});
                pdfTask = task;
                const document = await task.promise;
                if (mediaRequest !== controller || !mediaDialog.open) { task.destroy().catch(() => {}); return; }
                pdfDocument = document;
                byId('pdf-viewer').hidden = false;
                byId('pdf-controls').hidden = false;
                if (!await renderPdf()) return;
                if (mediaRequest !== controller || !mediaDialog.open) return;
                status.textContent = 'PDF recibido · ' + new Intl.NumberFormat('es-AR', {maximumFractionDigits:1}).format(blob.size / 1024) + ' KB';
            } else {
                mediaUrl = URL.createObjectURL(blob);
                byId('media-image').src = mediaUrl;
                byId('media-image').alt = item.attachment_name;
                byId('media-image').hidden = false;
                status.textContent = 'Imagen recibida';
            }
        } catch (e) {
            if (e.name !== 'AbortError' && mediaRequest === controller) {
                status.textContent = e.name === 'PasswordException' ? 'El PDF está protegido con contraseña. Usá Descargar para abrirlo.' :
                    (e.name === 'InvalidPDFException' ? 'No se pudo leer el PDF. Usá Descargar para revisar el archivo.' :
                    (parsingPdf ? 'No se pudo abrir la vista previa del PDF. Podés descargarlo o volver a intentarlo.' : e.message));
            }
        }
    }

    byId('media-close').addEventListener('click', () => mediaDialog.close());
    mediaDialog.addEventListener('close', releaseMedia);
    mediaDialog.addEventListener('click', event => {
        if (event.target !== mediaDialog) return;
        const rect = mediaDialog.getBoundingClientRect();
        if (event.clientX < rect.left || event.clientX > rect.right || event.clientY < rect.top || event.clientY > rect.bottom) mediaDialog.close();
    });
    window.addEventListener('pagehide', releaseMedia);

    function dayLabel(value) {
        const day = value.slice(0, 10);
        const now = new Date(), yesterday = new Date();
        yesterday.setDate(now.getDate() - 1);
        const localDay = date => date.getFullYear() + '-' + String(date.getMonth()+1).padStart(2,'0') + '-' + String(date.getDate()).padStart(2,'0');
        if (day === localDay(now)) return 'Hoy';
        if (day === localDay(yesterday)) return 'Ayer';
        const date = new Date(day + 'T12:00:00');
        return Number.isNaN(date.getTime()) ? day : new Intl.DateTimeFormat('es-AR', {day:'numeric', month:'long', year:'numeric'}).format(date);
    }

    function element(tag, label, className) {
        const node = document.createElement(tag);
        if (label !== undefined) node.textContent = label;
        if (className) node.className = className;
        return node;
    }

    async function request(action, query = {}, data) {
        const params = new URLSearchParams({action, ...query});
        const options = {cache: 'no-store'};
        if (data) {
            options.method = 'POST';
            if (data instanceof FormData) {
                data.set('csrf_token', root.dataset.csrf);
                options.body = data;
            } else {
                options.body = new URLSearchParams({csrf_token: root.dataset.csrf, ...data});
            }
        }
        const response = await fetch('whatsapp_inbox_api.php?' + params, options);
        if (response.redirected) throw new Error('Tu sesión cambió. Volvé a iniciar sesión.');
        const value = await response.json().catch(() => ({}));
        if (!response.ok) throw new Error(value.error || 'No se pudo consultar WhatsApp.');
        return value;
    }

    function showError(message) {
        error.hidden = !message;
        error.textContent = message;
    }

    // El directorio comercial puede estar en otra red. Nunca bloquear los mensajes por sus datos.
    const contacts = new Map();
    const contactKey = row => row.branch_id + ':' + row.phone;
    let directoryPending = false, currentRows = [];
    async function loadContacts(query) {
        if (directoryPending) return;
        directoryPending = true;
        try {
            const rows = await request('list', query);
            for (const row of rows) {
                contacts.set(contactKey(row), {clients: row.clients || [], until: Date.now() + 60000});
            }
            renderList();
        } catch {
            // La próxima actualización vuelve a intentar resolver los teléfonos.
        } finally {
            directoryPending = false;
        }
    }

    async function loadList() {
        const id = ++listId;
        const query = {q: search.value, branch: branch.value, unread: onlyUnread ? '1' : '0'};
        const rows = await request('list', {...query, quick: '1'});
        if (id !== listId) return;
        currentRows = onlyUnread ? rows.filter(row => Number(row.unread) > 0) : rows;
        renderList();
        if (currentRows.some(row => !row.clients && !(contacts.get(contactKey(row))?.until > Date.now()))) {
            loadContacts(query);
        }
    }

    function renderList() {
        const shown = currentRows.map(row => ({...row, clients: row.clients || contacts.get(contactKey(row))?.clients || []}));
        const selected = shown.find(row => active?.phone === row.phone && active?.branch == row.branch_id);
        if (selected) showContact(selected);
        byId('chat-total').textContent = shown.length + (shown.length === 1 ? ' conversación' : ' conversaciones');
        const nextList = JSON.stringify([shown, active, onlyUnread]);
        if (nextList === listState) return;
        listState = nextList;
        list.replaceChildren();
        for (const row of shown) {
            const chat = element('button', undefined, 'wa-chat');
            chat.type = 'button';
            chat.setAttribute('aria-pressed', String(active?.phone === row.phone && active?.branch == row.branch_id));
            const label = contactName(row);
            chat.title = label + ' · +' + row.phone + ' · ' + row.branch_name;
            chat.classList.toggle('has-unread', Number(row.unread) > 0);
            const details = element('span', undefined, 'wa-chat-details');
            const branchPrefix = String(branch.value) === '0' && Object.keys(accountPhones).length > 1 ? row.branch_name + ' · ' : '';
            const fallback = (row.clients?.length ? '+' + row.phone + ' · ' : '') + row.branch_name;
            const previewText = row.preview ? branchPrefix + row.preview : fallback;
            const preview = element('small', previewText);
            preview.title = row.preview ? 'Último mensaje recibido: ' + row.preview : row.branch_name;
            details.append(element('strong', label), preview);
            chat.append(element('span', initials(label), 'wa-avatar'), details);
            const meta = element('span', undefined, 'wa-chat-meta');
            if (row.latest_at) {
                const day = dayLabel(row.latest_at);
                const time = element('span', day === 'Hoy' ? row.latest_at.slice(11,16) : (day === 'Ayer' ? day : row.latest_at.slice(8,10) + '/' + row.latest_at.slice(5,7)), 'wa-chat-time');
                time.title = row.latest_at;
                meta.append(time);
            }
            if (Number(row.unread)) {
                const count = element('span', Number(row.unread) > 99 ? '99+' : String(row.unread), 'wa-count');
                count.setAttribute('aria-label', row.unread + ' mensajes sin leer');
                meta.append(count);
            }
            chat.append(meta);
            chat.addEventListener('click', () => {
                root.classList.add('wa-chat-open');
                if (active?.phone === row.phone && active?.branch == row.branch_id) return;
                if (mediaDialog.open) mediaDialog.close();
                quick.reset();
                active = {branch: row.branch_id, phone: row.phone};
                updateAccountTitle(row.branch_id);
                marked = Number(row.unread) ? '0' : String(row.latest || '0');
                limit = 50;
                older.hidden = true;
                rendered = '';
                controls = '';
                byId('tools').open = false;
                byId('tools').hidden = true;
                body.value = '';
                body.style.height = '';
                setAttachment(null);
                form.hidden = true;
                actions.replaceChildren();
                messages.replaceChildren();
                messages.hidden = true;
                byId('empty').hidden = true;
                byId('state').textContent = '';
                showContact(row);
                showError('');
                renderList();
                loadThread().catch(e => showError(e.message));
            });
            list.append(chat);
        }
        if (!shown.length) list.append(element('p', onlyUnread ? 'No hay conversaciones sin leer.' : 'No hay conversaciones para mostrar.'));
    }

    function contactName(row) {
        if (row.clients?.length === 1) return row.clients[0].name || 'Cliente';
        return '+' + row.phone;
    }

    function initials(label) {
        return label.startsWith('+') ? '#' : label.trim().split(/\s+/).slice(0, 2).map(word => word[0]).join('').toUpperCase();
    }

    function showContact(row) {
        const label = contactName(row);
        byId('title').textContent = label;
        byId('avatar').textContent = initials(label);
        const details = byId('contact-details');
        const matches = (row.clients || []).map(client => 'OID ' + client.oid + (row.clients.length > 1 ? ' · ' + client.name : ''));
        details.textContent = ['+' + row.phone, row.branch_name, ...matches].join(' • ');
        details.hidden = false;
    }

    function setAttachment(file) {
        if (previewUrl) URL.revokeObjectURL(previewUrl);
        previewUrl = '';
        attachment = file;
        if (!file) fileInput.value = '';
        byId('file-preview').hidden = !file;
        fileImage.hidden = true;
        fileImage.removeAttribute('src');
        byId('file-name').textContent = file?.name || '';
        if (file && ['image/jpeg', 'image/png'].includes(file.type)) {
            previewUrl = URL.createObjectURL(file);
            fileImage.src = previewUrl;
            fileImage.hidden = false;
        }
        body.maxLength = file ? 1024 : 4096;
    }

    function actionButton(label, action, values) {
        if (window.sendMailsCan && !window.sendMailsCan('inbox.' + action)) return;
        const button = element('button', label, 'btn small secondary');
        button.type = 'button';
        button.addEventListener('click', () => act(action, values?.()));
        actions.append(button);
    }

    async function loadThread(preservePosition = false) {
        if (!active) return;
        const chat = active;
        const id = ++refreshId;
        const thread = await request('thread', {...chat, limit, quick: '1'});
        if (active !== chat || id !== refreshId || busy) return;
        const state = thread.state;
        quick.incoming(thread.incoming[0]);
        older.hidden = !thread.more;
        const closed = Number(state.is_closed);
        const owner = Number(state.owner_id);
        const mine = owner === Number(root.dataset.user);
        byId('state').textContent = closed ? 'Cerrada' : (state.owner_name ? 'Responsable: ' + state.owner_name : 'Sin asignar');
        if (!closed && state.bot_reason) byId('state').textContent += ' · ' + state.bot_reason;
        if (!closed && mine && !state.can_reply) {
            byId('state').append(' · La ventana de 24 horas para enviar texto libre venció.');
        }
        form.hidden = closed || !mine || !state.can_reply || (window.sendMailsCan && !window.sendMailsCan('inbox.reply'));
        const controlState = JSON.stringify([closed, owner, thread.assignees]);
        if (controls !== controlState) {
            controls = controlState;
            byId('tools').ontoggle = null;
            actions.replaceChildren();
            actions.hidden = Boolean(closed);
            if (!closed && !owner) actionButton('Tomar conversación', 'take');
            if (!closed && owner && (mine || root.dataset.admin === '1')) {
                actionButton('Cerrar conversación', 'close');
                if (!window.sendMailsCan || window.sendMailsCan('inbox.assign')) {
                    const tools = byId('tools');
                    let pending = false;
                    tools.ontoggle = async () => {
                        if (!tools.open || pending || active !== chat || controls !== controlState) return;
                        pending = true;
                        try {
                            const users = thread.assignees ?? await request('assignees', chat);
                            if (active !== chat || controls !== controlState) return;
                            const select = element('select');
                            select.setAttribute('aria-label', 'Nuevo responsable');
                            for (const user of users) {
                                if (Number(user.id) === owner) continue;
                                const option = element('option', user.full_name);
                                option.value = user.id;
                                select.append(option);
                            }
                            if (select.options.length) {
                                actions.append(select);
                                actionButton('Reasignar', 'assign', () => ({value: select.value}));
                            }
                            tools.ontoggle = null;
                        } catch (error) {
                            if (active === chat) showError(error.message);
                        } finally {
                            pending = false;
                        }
                    };
                    if (tools.open) tools.ontoggle();
                }
            }
            byId('tools').hidden = Boolean(closed) || actions.children.length === 0;
        }
        const items = [...thread.incoming.map(item => ({...item, incoming: true})), ...thread.outgoing]
            .sort((a, b) => a.created_at.localeCompare(b.created_at) || Number(a.incoming || false) - Number(b.incoming || false) || Number(a.id) - Number(b.id));
        const renderedState = JSON.stringify(items);
        if (rendered !== renderedState) {
            const previousHeight = messages.scrollHeight;
            const previousTop = messages.scrollTop;
            const followNewest = !rendered || previousHeight - previousTop - messages.clientHeight < 100;
            rendered = renderedState;
            messages.replaceChildren();
            let previousDay = '';
            for (const item of items) {
                const day = item.created_at.slice(0,10);
                if (day !== previousDay) {
                    const separator = element('li', dayLabel(item.created_at), 'wa-day');
                    messages.append(separator);
                    previousDay = day;
                }
                const bubble = element('li', undefined, item.incoming ? 'wa-incoming' : 'wa-outgoing');
                if (item.attachment_name) {
                    bubble.append(element('div', (item.attachment_type === 'image' ? 'Imagen · ' : 'Documento · ') + item.attachment_name, 'wa-message-file'));
                    if (item.attachment_url) {
                        const pdf = item.attachment_mime === 'application/pdf' || /\.pdf$/i.test(item.attachment_name);
                        const link = element('a', pdf ? 'PDF · Ver documento' : 'Abrir adjunto', 'wa-media-link');
                        link.href = item.attachment_url;
                        link.target = '_blank';
                        link.rel = 'noopener';
                        link.addEventListener('click', event => {
                            if (event.ctrlKey || event.metaKey || event.shiftKey || event.altKey) return;
                            event.preventDefault();
                            openMedia(item);
                        });
                        if (item.attachment_type === 'image') {
                            const image = element('img', undefined, 'wa-message-image');
                            image.alt = item.attachment_name;
                            image.loading = 'lazy';
                            image.src = item.attachment_url;
                            image.addEventListener('load', () => { if (followNewest && messages.scrollHeight - messages.scrollTop - messages.clientHeight < image.height + 100) messages.scrollTop = messages.scrollHeight; });
                            image.addEventListener('error', () => {
                                image.remove();
                                link.textContent = 'No se pudo cargar la imagen. Abrir para ver el motivo.';
                            });
                            link.replaceChildren(image);
                        }
                        bubble.append(link);
                    }
                }
                if (item.body) bubble.append(element('div', item.body, 'wa-body'));
                const stamp = element('small', (item.incoming ? '' : (item.author || 'Operador') + ' · ') + item.created_at.slice(11, 16));
                stamp.title = item.created_at;
                bubble.append(stamp);
                messages.append(bubble);
            }
            messages.hidden = false;
            messages.scrollTop = preservePosition ? previousTop + messages.scrollHeight - previousHeight : (followNewest ? messages.scrollHeight : previousTop);
        }
        const newestShown = String(thread.incoming[0]?.id || '0');
        if (!document.hidden && BigInt(newestShown) > BigInt(marked)) {
            await request('read', chat, {value: newestShown});
            if (active === chat) marked = newestShown;
            document.dispatchEvent(new Event('wa-inbox-updated'));
            await loadList();
        }
    }

    async function refresh() {
        if (busy) return;
        await Promise.all([loadList(), loadThread()]);
    }

    async function act(action, data = {}) {
        if (!active || busy) return;
        const chat = active;
        busy = true;
        showError('');
        const disabled = [...root.querySelectorAll('button, select, textarea, input')].filter(node => !node.disabled);
        disabled.forEach(node => { node.disabled = true; });
        try {
            await request(action, chat, data);
            if (action === 'reply') {
                quick.reset();
                body.value = '';
                body.style.height = '';
                setAttachment(null);
            }
        } catch (e) {
            showError(e.message);
        } finally {
            disabled.forEach(node => { node.disabled = false; });
            busy = false;
        }
        refresh().catch(e => showError(e.message));
    }

    form.addEventListener('submit', event => {
        event.preventDefault();
        const text = body.value.trim();
        if (!text && !attachment) return;
        if (!quick.ready(text,attachment)) return;
        if (attachment && [...text].length > 1024) {
            showError('El comentario del adjunto admite hasta 1024 caracteres.');
            return;
        }
        if (attachment) {
            const data = new FormData();
            data.set('body', text);
            data.set('attachment', attachment);
            act('reply', data);
        } else {
            act('reply', {body: text});
        }
    });
    body.addEventListener('keydown', event => {
        if (event.key === 'Enter' && !event.shiftKey && !event.isComposing) {
            event.preventDefault();
            form.requestSubmit();
        }
    });
    body.title = 'Enter para enviar; Shift + Enter para una nueva línea.';
    body.addEventListener('input', () => {
        body.style.height = 'auto';
        body.style.height = Math.min(body.scrollHeight,144) + 'px';
    });
    byId('attach').addEventListener('click', () => fileInput.click());
    byId('remove-file').addEventListener('click', () => setAttachment(null));
    fileInput.addEventListener('change', () => {
        const file = fileInput.files[0];
        if (!file) return;
        const max = /\.(jpe?g|png)$/i.test(file.name) ? 5 : 10;
        if (!file.size || file.size > max * 1024 * 1024) {
            setAttachment(null);
            showError('El archivo está vacío o supera ' + max + ' MB.');
            return;
        }
        showError('');
        setAttachment(file);
    });
    byId('back').addEventListener('click', () => {
        root.classList.remove('wa-chat-open');
        search.focus();
    });
    older.addEventListener('click', () => {
        limit += 50;
        loadThread(true).catch(e => showError(e.message));
    });
    let debounce;
    search.addEventListener('input', () => {
        clearTimeout(debounce);
        debounce = setTimeout(() => loadList().catch(e => showError(e.message)), 250);
    });
    branch.addEventListener('change', () => { updateAccountTitle(); loadList().catch(e => showError(e.message)); });
    const target = /^#(\d+)-(\d+)$/.exec(location.hash);
    if (target && Object.hasOwn(accountPhones, target[1])) {
        branch.value = target[1];
        search.value = target[2];
        loadList().then(() => {
            const match = [...list.querySelectorAll('.wa-chat')].find(el => el.title.includes('+' + target[2] + ' ·'));
            match?.click();
        }).catch(e => showError(e.message));
    }
    let polling = false;
    const update = async () => {
        if (polling) return;
        polling = true;
        try { await refresh(); }
        catch (error) { showError(error.message); }
        finally { polling = false; }
    };
    if (!target || !search.value) update();
    setInterval(() => { if (!document.hidden) update(); }, 8000);
    window.addEventListener('focus', update);
})();
