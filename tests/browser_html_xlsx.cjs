// Run against tests/fixture_router.php with an isolated, migrated SQL database.
const {chromium} = require(process.env.SENDMAILS_PLAYWRIGHT || 'playwright');
const assert = require('node:assert/strict');
const {execFileSync} = require('node:child_process');
const path = require('node:path');

(async () => {
    const baseURL = 'http://127.0.0.1:' + Number(process.env.SENDMAILS_FIXTURE_PORT || 8765);
    const browser = await chromium.launch({channel:'msedge'});
    try {
        const page = await browser.newPage({baseURL});
        const errors = [];
        page.on('pageerror', e => errors.push(e.message));
        await page.goto('/templates.php');
        await page.getByText('Nueva desde HTML').click();
        const html = '\n<!doctype html>\n<!-- Ã© -->\n<html><body>  Ñ á 😀 &amp; {{razon_social}} </body></html>  \n';
        assert.equal(await page.inputValue('#html_body'), '');
        assert.equal(await page.locator('[data-template-builder]').count(), 0);
        await page.fill('#name', 'QA HTML ' + Date.now());
        await page.fill('#subject', 'Prueba');
        await page.fill('#html_body', html);
        await page.click('button[value=save_draft]');
        await page.waitForURL(/draft=/);
        assert.equal(await page.inputValue('#html_body'), html);
        await page.click('button[value=save]');
        await page.waitForURL(/id=/);
        const id = new URL(page.url()).searchParams.get('id');
        assert.ok(id);
        await page.goto('/templates.php');
        await page.locator('a[href="template_edit.php?id=' + id + '"]').click();
        assert.equal(await page.inputValue('#html_body'), html);

        for (const [url, selector] of [
            ['/send.php', '#exportCampaign'],
            ['/clients.php?limit=20', 'button:has-text("Exportar todo a XLSX")'],
            ['/prospects.php', 'button:has-text("Exportar todo a XLSX")'],
            ['/campaigns.php?limit=20', 'button:has-text("Exportar todo a XLSX")'],
            ['/invoice_sends.php?limit=20', 'button:has-text("Exportar todo a XLSX")'],
            ['/invoice_sends.php?limit=20', '[data-export-button="whatsapp"]'],
            ['/activity.php?kind=campaign', 'button:has-text("Exportar todo a XLSX")'],
            ['/templates.php', 'button:has-text("XLSX")'],
            ['/activity.php?recipients=1&page=2', '#recipientResults a[href*="export=xlsx"]'],
            ['/activity.php?kind=campaign&channel=email&status=failed', '#recipientResults a[href*="export=xlsx"]'],
            ['/logs.php?email=qa', 'a[href*="export=xlsx"]'],
        ]) {
            await page.goto(url);
            assert.doesNotMatch(await page.locator('main').innerText(),/Â· filas visibles/);
            if (url==='/send.php') await page.waitForFunction(()=>document.querySelector('#pageInfo')?.textContent.includes('4.000'));
            const expected = url.startsWith('/send.php') ? 4000 : selector.startsWith('#recipientResults') ?
                Number((await page.locator('#recipientResults .section-heading .hint').innerText()).replace(/\D/g,'')) :
                url.startsWith('/templates') ? await page.locator('table tbody tr').count() : -1;
            const [download] = await Promise.all([page.waitForEvent('download'), page.locator(selector).first().click()]);
            // Stream the worksheet so large activity exports fit the default CLI memory limit.
            const check = `
                $xml = new XMLReader();
                if (!$xml->open("zip://".$argv[1]."#xl/worksheets/sheet1.xml", null, LIBXML_NONET)) exit(1);
                $rows = 0;
                $filter = $freeze = false;
                libxml_use_internal_errors(true);
                while ($xml->read()) {
                    if ($xml->nodeType !== XMLReader::ELEMENT) continue;
                    if ($xml->localName === 'row') $rows++;
                    if ($xml->localName === 'autoFilter') $filter = (bool)$xml->getAttribute('ref');
                    if ($xml->localName === 'pane') $freeze = $xml->getAttribute('topLeftCell') === 'A2'
                        && $xml->getAttribute('state') === 'frozen';
                }
                if (!$filter || !$freeze || !$rows || libxml_get_errors()) exit(1);
                echo $rows-1;`;
            const rows = Number(execFileSync('php', ['-r', check, await download.path()], {cwd:path.resolve(__dirname,'..')}));
            if (url.startsWith('/clients.php')) assert.ok(rows > 20,'Debe exportar más que el límite de pantalla');
            if (expected >= 0) assert.equal(rows, expected);
            console.log(url, rows);
        }
        assert.deepEqual(errors, []);
    } finally {
        await browser.close();
    }
})().catch(error => { console.error(error); process.exitCode = 1; });
