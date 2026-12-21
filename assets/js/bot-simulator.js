(() => {
    const panel = document.getElementById('simulador');
    const find = selector => panel.querySelector(selector);
    const showReply = () => {
        const log = find('.sim-log');
        log.scrollTop = log.scrollHeight;
        const sent = log.querySelectorAll('.sim-sent');
        const first = sent[sent.length-1]?.nextElementSibling;
        if (panel.dataset.view==='native' && first?.classList.contains('sim-native')) {
            const delta = first.getBoundingClientRect().top - log.getBoundingClientRect().top - 8;
            if (delta<0) log.scrollTop += delta;
        }
    };
    showReply();
    function menu(open) {
        const overlay = find('.sim-overlay');
        if (!overlay) return;
        overlay.hidden = !open;
        find('.sim-foot').inert = open;
        find('.sim-log').inert = open;
        find(open ? '.sim-title button' : '.sim-open:enabled').focus({preventScroll:true});
    }
    panel.addEventListener('click', event => {
        const view = event.target.closest('[data-view-option]');
        if (view) {
            panel.dataset.view = view.dataset.viewOption;
            for (const option of panel.querySelectorAll('[data-view-option]'))
                option.setAttribute('aria-pressed',String(option===view));
            showReply();
            return;
        }
        if (event.target.closest('.sim-open')) menu(true);
        if (event.target.closest('.sim-title button') || event.target.matches('.sim-overlay')) menu(false);
    });
    panel.addEventListener('keydown', event => {
        if (event.key === 'Enter' && event.target.matches('input[name=input]')) {
            event.preventDefault();
            find('.sim-phone').requestSubmit(find('.sim-compose button'));
        }
        if (!find('.sim-overlay:not([hidden])')) return;
        if (event.key === 'Escape') menu(false);
        if (event.key === 'Tab') {
            const buttons = [...panel.querySelectorAll('.sim-overlay button')];
            const next = buttons.indexOf(document.activeElement) + (event.shiftKey ? -1 : 1);
            event.preventDefault();
            buttons[(next + buttons.length) % buttons.length].focus();
        }
    });
    let busy = false;
    panel.addEventListener('submit', async event => {
        event.preventDefault();
        if (busy) return;
        const data = new FormData(event.target);
        const button = event.submitter;
        if (button?.name) data.set(button.name,button.value);
        if (data.get('action')==='simulate' && !data.has('choice') && !data.has('download') && !data.get('input').trim()) return;
        busy = true;
        panel.setAttribute('aria-busy','true');
        const status = document.createElement('div');
        status.setAttribute('role','status');
        status.className = 'sim-info';
        status.textContent = data.has('download') ? 'Descargando factura…' : 'Procesando consulta…';
        (find('.sim-compose') || find('.sim-error')).before(status);
        const typing = document.activeElement.matches('input[name=input]');
        try {
            const res = await fetch(location.pathname + location.search,{method:'POST',body:data,cache:'no-store'});
            if (data.has('download')) {
                if (!res.ok || !res.headers.get('Content-Type')?.startsWith('application/pdf')) {
                    find('.sim-error').textContent = res.status===502?'No se pudo recuperar el PDF. Verificá el portal de la sucursal.':'Volvé a seleccionar la factura y verificá tus permisos.';
                    return;
                }
                const link=document.createElement('a');
                link.href=URL.createObjectURL(await res.blob());
                link.download=res.headers.get('Content-Disposition')?.match(/Factura(?:_[A-Za-z0-9_-]+)?\.pdf/)?.[0] || 'Factura.pdf';
                link.click();
                setTimeout(()=>URL.revokeObjectURL(link.href),30000);
                find('.sim-error').textContent='';
                return;
            }
            const html = new DOMParser().parseFromString(await res.text(),'text/html');
            const next = html.querySelector('#simulador .sim-phone');
            if (!res.ok || !next) throw new Error();
            find('.sim-phone').replaceWith(next);
            find('.sim-error').textContent = '';
            showReply();
            if (typing) find('input[name=input]')?.focus({preventScroll:true});
        } catch {
            find('.sim-error').textContent = 'No se pudo actualizar el simulador. Recargá la página para verificar el chat.';
        } finally {
            status.remove();
            busy = false;
            panel.removeAttribute('aria-busy');
        }
    });
})();
