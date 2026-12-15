'use strict';
(() => {
    const byId = name => document.getElementById('wa-' + name);
    const toggle = byId('emoji-toggle'), picker = byId('emoji-picker'), body = byId('body'), form = byId('reply');
    if (!toggle || !picker || !body || !form) return;
    // Keep the floating panel out of the inbox's clipped scroll containers.
    document.body.append(picker);
    const grid = byId('emoji-grid'), search = byId('emoji-search'), status = byId('emoji-status');
    const categories = {all:'Todos',faces:'Caras',hands:'Gestos',symbols:'Símbolos',objects:'Objetos'};
    const groups = {
        faces:[
            ['😀','Sonrisa feliz'],['😃','Alegría'],['😄','Risa alegre'],['😁','Sonrisa amplia'],['😆','Risa fuerte'],['😂','Lágrimas de risa'],
            ['🤣','Mucha risa'],['😊','Sonrisa amable'],['🙂','Sonrisa leve'],['😉','Guiño'],['😍','Ojos de corazón'],['🥰','Cariño'],
            ['😘','Beso'],['😎','Gafas de sol'],['🤔','Pensando duda'],['😅','Sonrisa nerviosa'],['😇','Ángel'],['🥳','Fiesta celebración'],
            ['😮','Sorpresa'],['😢','Tristeza'],['😭','Llanto'],['😔','Pena'],['😴','Sueño'],['😷','Mascarilla'],['🤗','Abrazo'],['🤩','Entusiasmo'],
        ],
        hands:[
            ['👍','Pulgar arriba me gusta bien'],['👎','Pulgar abajo no me gusta'],['👌','Perfecto ok'],['👋','Saludo hola adiós'],
            ['👏','Aplausos felicitaciones'],['🙌','Celebrar manos arriba'],['🙏','Gracias por favor'],['🤝','Acuerdo apretón de manos'],
            ['💪','Fuerza'],['✌️','Paz victoria'],['🤞','Suerte dedos cruzados'],['👆','Arriba'],['👇','Abajo'],['👉','Derecha'],['👈','Izquierda'],['✍️','Escribir firma'],
        ],
        symbols:[
            ['❤️','Corazón rojo amor'],['💚','Corazón verde'],['💙','Corazón azul'],['💛','Corazón amarillo'],['🧡','Corazón naranja'],['💜','Corazón violeta'],
            ['✅','Correcto confirmado listo'],['✔️','Verificado'],['❌','Error cancelar'],['⚠️','Atención advertencia'],['❓','Pregunta duda'],['❗','Importante'],
            ['💯','Cien puntos'],['⭐','Estrella'],['✨','Brillo'],['🔥','Fuego promoción'],['🎉','Festejo felicitaciones'],['🎊','Confeti fiesta'],['💬','Mensaje chat'],['🔔','Aviso notificación'],
        ],
        objects:[
            ['📞','Teléfono llamada'],['📱','Celular móvil'],['💻','Computadora internet'],['👩‍💻','Operadora soporte técnico'],['📶','Señal conexión'],['🌐','Internet web'],
            ['🏠','Casa domicilio'],['📍','Ubicación dirección'],['📅','Calendario fecha'],['🕐','Hora horario'],['⏰','Alarma recordatorio'],['📌','Nota importante'],
            ['📄','Documento factura'],['🧾','Comprobante recibo'],['💰','Dinero pago'],['💳','Tarjeta pago'],['🏦','Banco transferencia'],['📧','Correo email'],
            ['🎁','Regalo'],['🚀','Lanzamiento rápido'],['🔧','Reparación técnica'],['🔒','Seguridad candado'],['☕','Café'],['🇦🇷','Argentina bandera'],
        ],
    };
    const normalize = value => value.normalize('NFD').replace(/[\u0300-\u036f]/g, '').toLowerCase();
    const emojis = Object.entries(groups).flatMap(([category, values]) => values.map(([symbol,label]) => ({category,symbol,label,query:normalize(label + ' ' + symbol)})));
    let category = 'all', start = 0, end = 0;
    function rememberSelection() { start = body.selectionStart; end = body.selectionEnd; }
    function close(focus = false) {
        picker.hidden = true;
        toggle.setAttribute('aria-expanded','false');
        if (focus && !toggle.disabled && !form.hidden) toggle.focus({preventScroll:true});
    }
    function position() {
        if (picker.hidden) return;
        const bounds = toggle.getBoundingClientRect(), available = window.visualViewport;
        const top = available?.offsetTop || 0, left = available?.offsetLeft || 0;
        const width = available?.width || innerWidth, height = available?.height || innerHeight;
        const panelWidth = Math.min(368, width - 24);
        picker.style.width = panelWidth + 'px';
        picker.style.maxHeight = Math.min(420, height - 24) + 'px';
        picker.style.left = Math.max(left + 12, Math.min(bounds.left, left + width - panelWidth - 12)) + 'px';
        const panelHeight = picker.getBoundingClientRect().height;
        picker.style.top = Math.max(top + 12, Math.min(bounds.top - panelHeight - 12, top + height - panelHeight - 12)) + 'px';
    }
    function render() {
        const query = normalize(search.value.trim());
        const shown = emojis.filter(emoji => (category === 'all' || emoji.category === category) && (!query || emoji.query.includes(query)));
        grid.replaceChildren();
        for (const [index,emoji] of shown.entries()) {
            const button = document.createElement('button');
            button.type = 'button'; button.className = 'wa-emoji-choice'; button.textContent = emoji.symbol;
            button.dataset.emoji = emoji.symbol; button.title = emoji.label;
            button.setAttribute('aria-label','Insertar emoji: ' + emoji.label);
            button.tabIndex = index === 0 ? 0 : -1;
            button.addEventListener('click', () => {
                if (body.disabled || form.hidden) { close(); return; }
                const from = Math.min(start,body.value.length), to = Math.min(end,body.value.length);
                if (body.value.length - (to - from) + emoji.symbol.length > body.maxLength) {
                    status.textContent = 'El mensaje alcanzó el límite de caracteres. Quitá texto para agregar un emoji.';
                    return;
                }
                body.setRangeText(emoji.symbol,from,to,'end');
                rememberSelection();
                body.dispatchEvent(new Event('input',{bubbles:true}));
                close(); body.focus({preventScroll:true});
            });
            grid.append(button);
        }
        status.textContent = shown.length ? shown.length + ' emojis · usá las flechas para elegir' : 'No se encontraron emojis.';
        for (const button of byId('emoji-categories').children) button.setAttribute('aria-pressed',String(button.dataset.category === category));
        position();
    }
    for (const [value,label] of Object.entries(categories)) {
        const button = document.createElement('button');
        button.type = 'button'; button.textContent = label; button.dataset.category = value;
        button.addEventListener('click', () => { category = value; render(); });
        byId('emoji-categories').append(button);
    }
    toggle.addEventListener('click', () => {
        if (!picker.hidden) { close(true); return; }
        if (body.disabled || form.hidden) return;
        rememberSelection(); category = 'all'; search.value = '';
        picker.hidden = false; toggle.setAttribute('aria-expanded','true');
        render(); position(); search.focus({preventScroll:true});
    });
    byId('emoji-close').addEventListener('click', () => close(true));
    search.addEventListener('input',render);
    search.addEventListener('keydown', event => {
        if (event.key === 'Enter') event.preventDefault();
        if (event.key === 'ArrowDown') { event.preventDefault(); grid.querySelector('button')?.focus(); }
    });
    grid.addEventListener('focusin', event => { for (const button of grid.children) button.tabIndex = button === event.target ? 0 : -1; });
    grid.addEventListener('keydown', event => {
        const buttons = [...grid.children], index = buttons.indexOf(document.activeElement);
        if (index < 0) return;
        const columns = getComputedStyle(grid).gridTemplateColumns.split(' ').length;
        const offsets = {ArrowLeft:-1,ArrowRight:1,ArrowUp:-columns,ArrowDown:columns,Home:-index,End:buttons.length-1-index};
        if (event.key in offsets) { event.preventDefault(); buttons[Math.max(0,Math.min(buttons.length-1,index+offsets[event.key]))]?.focus(); }
    });
    document.addEventListener('click', event => { if (!picker.contains(event.target) && !toggle.contains(event.target)) close(); });
    document.addEventListener('keydown', event => { if (event.key === 'Escape' && !picker.hidden) { event.preventDefault(); close(true); } });
    byId('list').addEventListener('click', () => close());
    byId('back').addEventListener('click', () => close());
    byId('branch').addEventListener('change', () => close());
    form.addEventListener('submit', () => close(), {capture:true});
    new MutationObserver(() => { if (form.hidden) close(); }).observe(form,{attributes:true,attributeFilter:['hidden']});
    for (const event of ['click','keyup','select','input']) body.addEventListener(event,rememberSelection);
    window.addEventListener('resize',position);
    window.visualViewport?.addEventListener('resize',position);
    window.visualViewport?.addEventListener('scroll',position);
    close();
})();
