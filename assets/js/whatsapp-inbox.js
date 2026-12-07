'use strict';

(() => {
    const byId = id => document.getElementById('wa-' + id);
    const root = byId('inbox');
    const list = byId('list'), messages = byId('messages'), actions = byId('actions'), form = byId('reply');
    const body = byId('body'), error = byId('error'), search = byId('search'), branch = byId('branch');
    const older = byId('older');
    let active = null, busy = false, refreshId = 0, listId = 0, marked = '0', rendered = '', controls = '', limit = 50;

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
            options.body = new URLSearchParams({csrf_token: root.dataset.csrf, ...data});
        }
        const response = await fetch('whatsapp_inbox_api.php?' + params, options);
        if (response.redirected) throw new Error('Tu sesión cambió. Volvé a iniciar sesión.');
        const value = await response.json();
        if (!response.ok) throw new Error(value.error || 'No se pudo consultar WhatsApp.');
        return value;
    }

    function showError(message) {
        error.hidden = !message;
        error.textContent = message;
    }

    async function loadList() {
        const id = ++listId;
        const rows = await request('list', {q: search.value, branch: branch.value});
        if (id !== listId) return;
        list.replaceChildren();
        for (const row of rows) {
            const chat = element('button', undefined, 'wa-chat');
            chat.type = 'button';
            chat.setAttribute('aria-pressed', String(active?.phone === row.phone && active?.branch == row.branch_id));
            chat.append(element('strong', '+' + row.phone),
                element('span', row.branch_name + ' · ' + (Number(row.is_closed) ? 'Cerrada' : row.owner_name || 'Sin asignar')));
            if (Number(row.unread)) chat.append(element('small', row.unread + ' sin leer'));
            chat.addEventListener('click', () => {
                if (active?.phone === row.phone && active?.branch == row.branch_id) return;
                active = {branch: row.branch_id, phone: row.phone};
                marked = '0';
                limit = 50;
                older.hidden = true;
                rendered = '';
                controls = '';
                body.value = '';
                form.hidden = true;
                actions.replaceChildren();
                messages.replaceChildren();
                byId('title').textContent = '+' + row.phone + ' · ' + row.branch_name;
                showError('');
                refresh().catch(e => showError(e.message));
            });
            list.append(chat);
        }
        if (!rows.length) list.append(element('p', 'No hay conversaciones para mostrar.'));
    }

    function actionButton(label, action, values) {
        const button = element('button', label, 'btn small secondary');
        button.type = 'button';
        button.addEventListener('click', () => act(action, values?.()));
        actions.append(button);
    }

    async function loadThread(preservePosition = false) {
        if (!active) return;
        const chat = active;
        const id = ++refreshId;
        const thread = await request('thread', {...chat, limit});
        if (active !== chat || id !== refreshId || busy) return;
        const state = thread.state;
        older.hidden = !thread.more;
        const closed = Number(state.is_closed);
        const owner = Number(state.owner_id);
        const mine = owner === Number(root.dataset.user);
        byId('state').textContent = closed ? 'Cerrada' : (state.owner_name ? 'Responsable: ' + state.owner_name : 'Sin asignar');
        if (!closed && mine && !state.can_reply) {
            byId('state').append(' · La ventana de 24 horas para enviar texto libre venció.');
        }
        form.hidden = closed || !mine || !state.can_reply;
        const controlState = JSON.stringify([closed, owner, thread.assignees]);
        if (controls !== controlState) {
            controls = controlState;
            actions.replaceChildren();
            actions.hidden = Boolean(closed);
            if (!closed && !owner) actionButton('Tomar conversación', 'take');
            if (!closed && owner && (mine || root.dataset.admin === '1')) {
                actionButton('Cerrar conversación', 'close');
                const select = element('select');
                select.setAttribute('aria-label', 'Nuevo responsable');
                for (const user of thread.assignees) {
                    if (Number(user.id) === owner) continue;
                    const option = element('option', user.full_name);
                    option.value = user.id;
                    select.append(option);
                }
                if (select.options.length) {
                    actions.append(select);
                    actionButton('Reasignar', 'assign', () => ({value: select.value}));
                }
            }
        }
        const items = [...thread.incoming.map(item => ({...item, incoming: true})), ...thread.outgoing]
            .sort((a, b) => a.created_at.localeCompare(b.created_at) || Number(a.incoming || false) - Number(b.incoming || false) || Number(a.id) - Number(b.id));
        const renderedState = JSON.stringify(items);
        if (rendered !== renderedState) {
            const previousHeight = messages.scrollHeight;
            const previousTop = messages.scrollTop;
            rendered = renderedState;
            messages.replaceChildren();
            for (const item of items) {
                const bubble = element('li', undefined, item.incoming ? 'wa-incoming' : 'wa-outgoing');
                bubble.append(element('small', (item.incoming ? 'Cliente' : item.author || 'Operador') + ' · ' + item.created_at),
                    element('div', item.body, 'wa-body'));
                messages.append(bubble);
            }
            messages.hidden = false;
            messages.scrollTop = preservePosition ? previousTop + messages.scrollHeight - previousHeight : messages.scrollHeight;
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
            if (action === 'reply') body.value = '';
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
        if (body.value.trim()) act('reply', {body: body.value});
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
    branch.addEventListener('change', () => loadList().catch(e => showError(e.message)));
    const update = () => refresh().catch(e => showError(e.message));
    update();
    setInterval(() => { if (!document.hidden) update(); }, 8000);
    window.addEventListener('focus', update);
})();
