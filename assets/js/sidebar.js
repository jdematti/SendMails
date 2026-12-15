'use strict';
(() => {
    const key = 'sendmails.sidebar.hidden';
    const root = document.documentElement;
    let hidden = false;
    try { hidden = localStorage.getItem(key) === '1'; } catch {}
    // Runs in the head so a saved preference is applied before the sidebar is painted.
    root.classList.toggle('sidebar-hidden', hidden);
    function init() {
        const button = document.getElementById('sidebar-toggle');
        const sidebar = document.getElementById('appSidebar');
        if (!button || !sidebar) return;
        function render() {
            root.classList.toggle('sidebar-hidden', hidden);
            button.setAttribute('aria-expanded', String(!hidden));
            const label = hidden ? 'Mostrar menú lateral' : 'Ocultar menú lateral';
            button.setAttribute('aria-label', label);
            button.title = label;
            button.querySelector('span').textContent = hidden ? 'Mostrar menú' : 'Ocultar menú';
            if (hidden) {
                document.body.classList.remove('menu-open');
                const mobile = document.querySelector('.menu-toggle');
                mobile?.setAttribute('aria-expanded', 'false');
                mobile?.setAttribute('aria-label', 'Abrir menu');
            }
        }
        button.addEventListener('click', () => {
            hidden = !hidden;
            render();
            try { localStorage.setItem(key, hidden ? '1' : '0'); } catch {}
            window.dispatchEvent(new Event('resize'));
        });
        render();
    }
    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', init, {once:true});
    else init();
})();
