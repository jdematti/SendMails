(() => {
    const token = document.currentScript.dataset.token;

    function text(cell) {
        const copy = cell.cloneNode(true);
        copy.querySelectorAll('button,script,style,[hidden],input,textarea,select').forEach(node => node.remove());
        copy.querySelectorAll('br,div,p,small').forEach(node => node.before(' '));
        const values = [copy.textContent];
        cell.querySelectorAll('select,input[type=checkbox]').forEach(control => {
            if (control.tagName === 'SELECT') values.push(control.selectedOptions[0]?.textContent || '');
            else values.push(control.checked ? 'Sí' : 'No');
        });
        return values.join(' ').replace(/\s+/g, ' ').trim();
    }

    async function download(table, button) {
        if (table.dataset.export) {
            const url = new URL(location.href);
            for (const key of ['page','limit','fragment']) url.searchParams.delete(key);
            url.searchParams.set('export', table.dataset.export);
            location.assign(url);
            return;
        }
        const header = table.tHead?.rows[0] || table.rows[0];
        if (!header) return;
        const columns = [...header.cells].map((cell, i) => ({i, title:text(cell)}))
            .filter(c => c.title && !/^(acciones|seleccionar)$/i.test(c.title));
        const rows = [columns.map(c => c.title)];
        for (const body of table.tBodies) {
            for (const row of body.rows) {
                if (row === header || row.cells.length !== header.cells.length) continue;
                rows.push(columns.map(c => text(row.cells[c.i])));
            }
        }
        if (rows.length === 1) return alert('No hay filas para exportar.');
        button.disabled = true;
        try {
            const body = new FormData();
            body.set('csrf_token', token);
            body.set('rows', JSON.stringify(rows));
            const response = await fetch('grid_export.php', {method:'POST', body});
            if (!response.ok || !response.headers.get('Content-Type')?.includes('spreadsheetml')) {
                throw new Error('No se pudo exportar. Revisá la sesión o reducí la cantidad de filas.');
            }
            const link = document.createElement('a');
            link.href = URL.createObjectURL(await response.blob());
            const title = table.closest('section')?.querySelector('h2')?.textContent || document.querySelector('h1')?.textContent || 'Grilla';
            link.download = title.trim().replace(/[^\p{L}\d]+/gu, '-') + '.xlsx';
            link.click();
            setTimeout(() => URL.revokeObjectURL(link.href), 30000);
        } catch (error) {
            alert(error.message);
        } finally {
            button.disabled = false;
        }
    }

    function install() {
        document.querySelectorAll('main table:not([data-xlsx])').forEach(table => {
            if (!table.querySelector('th')) return;
            table.dataset.xlsx = '1';
            const button = document.createElement('button');
            button.type = 'button';
            if (table.dataset.export) button.dataset.exportButton = table.dataset.export;
            button.className = 'btn secondary small';
            button.textContent = table.dataset.export === 'batches' && document.getElementById('recipientResults')
                ? 'Exportar resumen a XLSX' : 'Exportar todo a XLSX';
            button.addEventListener('click', () => download(table, button));
            (table.closest('.table-wrap') || table).before(button);
        });
    }
    install();
    document.addEventListener('sendmails:tables', install);
})();
