(() => {
    const permissions = JSON.parse(document.getElementById('accessPermissions')?.textContent || '{}');
    window.sendMailsCan = code => permissions[code] === true;
    const hide = element => { element.hidden = true; if ('disabled' in element) element.disabled = true; };
    const allowed = code => permissions[code] === true;
    function update() {
        document.querySelectorAll('[data-permission]').forEach(el => { if (!allowed(el.dataset.permission)) hide(el); });
        document.querySelectorAll('form[data-access-activity]').forEach(form => {
            const kind = form.querySelector('[name=kind]')?.value;
            const channel = form.querySelector('[name=channel]')?.value;
            form.querySelectorAll('button[name=action]').forEach(button => { if (!allowed(kind + '.' + channel + '.' + button.value)) hide(button); });
        });
        document.querySelectorAll('form[data-access-module]').forEach(form => {
            const prefix = form.dataset.accessModule;
            const actionPermission = action => {
                if (prefix === 'clients') return 'clients.exclude';
                if (prefix.startsWith('templates.')) {
                    const suffix = prefix === 'templates.whatsapp' ? (action === 'sync' ? 'sync' : 'edit') : ({save_draft:'draft',send_preview:'test'}[action] || 'publish');
                    return prefix + '.' + suffix;
                }
                const channel = form.querySelector('[name="channel"]')?.value || 'email';
                return prefix + '.' + channel + '.' + action;
            };
            const hiddenAction = form.querySelector('input[name="action"]')?.value;
            form.querySelectorAll('button[type="submit"],button[name="action"],input[type="submit"]').forEach(button => {
                const action = button.name === 'action' ? button.value : hiddenAction;
                if (action && !allowed(actionPermission(action))) hide(button);
            });
        });
    }
    update();
    new MutationObserver(update).observe(document.body, {childList:true,subtree:true});
})();
