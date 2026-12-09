(() => {
    const role = document.getElementById('role_id');
    if (!role) return;
    const grants = JSON.parse(document.getElementById('roleGrants').textContent);
    function update() {
        const admin = role.value === '-1';
        document.querySelectorAll('[data-effective-permission]').forEach(row => {
            const select = row.querySelector('select');
            const code = row.dataset.effectivePermission;
            select.disabled = admin;
            const inherited = (grants[role.value] || []).includes(code);
            const allowed = admin || (select.value === '' ? inherited : select.value === '1');
            row.querySelector('[data-effective]').textContent = (allowed ? 'Permitido' : 'Denegado') + ' · ' + (admin ? 'Administrador protegido' : (select.value === '' ? 'Rol' : 'Excepción'));
        });
    }
    role.addEventListener('change', update);
    document.querySelectorAll('[data-effective-permission] select').forEach(select => select.addEventListener('change', update));
    update();
})();
