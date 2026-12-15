const {chromium} = require(process.env.SENDMAILS_PLAYWRIGHT || 'playwright');
const assert = require('node:assert/strict');
const fs = require('node:fs'), path = require('node:path'), os = require('node:os');
const {execFileSync} = require('node:child_process');
const root = path.resolve(__dirname, '..'), base = 'http://sendmails.test/';
(async () => {
    const browser = await chromium.launch({headless:true,channel:'msedge'}), errors = [];
    try {
        const page = await browser.newPage({viewport:{width:1366,height:1050}});
        page.on('pageerror', e => errors.push(e.message));
        let role = 'publisher', saved = null, writes = 0;
        await page.route('**/*', async route => {
            const url = new URL(route.request().url());
            if (url.origin !== new URL(base).origin) return route.abort();
            if (url.pathname === '/whatsapp_template_create.php') {
                const args = [path.join(__dirname,'template_create_render.php'),role];
                if (url.searchParams.has('id')) args.push(JSON.stringify(saved));
                return route.fulfill({contentType:'text/html; charset=UTF-8',body:execFileSync('php',args,{encoding:'utf8'})});
            }
            if (url.pathname.startsWith('/assets/')) {
                const file = path.join(root, url.pathname.slice(1));
                return route.fulfill({contentType:file.endsWith('.js')?'text/javascript':'text/css',body:fs.readFileSync(file)});
            }
            if (url.pathname === '/whatsapp_template_create_api.php') {
                const data = new URLSearchParams(route.request().postData());
                assert.equal(data.get('csrf_token'),'browser-fixture'); assert.equal(url.searchParams.get('branch_id'),'1');
                if (data.get('action') === 'save') {
                    writes++; saved = {id:'a'.repeat(64),revision:writes,status:'draft',input:JSON.parse(data.get('input'))};
                    if (saved.input.header !== 'IMAGE') saved.input.media_id = '';
                } else if (data.get('action') === 'submit') {
                    writes++; assert.equal(data.get('id'),saved.id); saved = {...saved,status:'pending',revision:writes,detail:'Esperando revisión de Meta.'};
                } else { saved = {...saved,status:'approved',detail:'Meta aprobó la plantilla.'}; }
                return route.fulfill({contentType:'application/json',body:JSON.stringify({ok:true,record:saved})});
            }
            if (url.pathname === '/campaign_media.php') {
                assert.equal(url.searchParams.get('kind'),'template');
                assert.equal(url.searchParams.get('branch_id'),'1');
                if (route.request().method()==='POST') return route.fulfill({contentType:'application/json',body:JSON.stringify({ok:true,media:{id:'b'.repeat(64),name:'muestra.png',preview_url:'campaign_media.php?kind=template&branch_id=1&id='+'b'.repeat(64)}})});
                return route.fulfill({contentType:'image/png',body:Buffer.from('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAusB9Wl6SAAAAABJRU5ErkJggg==','base64')});
            }
            return route.fulfill({status:404,body:''});
        });
        await page.goto(base+'whatsapp_template_create.php');
        assert.equal(await page.locator('#wt-submit').isVisible(), false);
        assert.equal(await page.locator('#wt-preview-image').isVisible(), false);
        await page.locator('#wt-name').fill('promo_nueva');
        await page.locator('#wt-body').fill('Hola {{1}}, tenemos una novedad para vos. Consultanos.');
        await page.locator('[data-variable="1"] select').selectOption('razon_social');
        await page.locator('[data-variable="1"] input').fill('Ana de prueba');
        assert.match(await page.locator('#wt-preview-body').innerText(),/Hola Ana de prueba/);
        await page.locator('#wt-header').selectOption('TEXT');
        await page.locator('#wt-header-text').fill('Novedades');
        await page.locator('#wt-header').selectOption('IMAGE');
        const upload = page.waitForResponse(response => response.url().includes('campaign_media.php') && response.request().method()==='POST');
        await page.locator('#wt-image').setInputFiles({name:'muestra.png',mimeType:'image/png',buffer:Buffer.from('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAusB9Wl6SAAAAABJRU5ErkJggg==','base64')});
        await upload; await page.locator('#wt-preview-image').waitFor({state:'visible'});
        assert.match(await page.locator('#wt-preview-image').getAttribute('src'),/kind=template/);
        await page.locator('#wt-header').selectOption('TEXT');
        await page.locator('#wt-footer').fill('Respondé BAJA para salir.');
        await page.locator('#wt-button-kind').selectOption('URL');
        await page.locator('#wt-buttons input').nth(0).fill('Ver planes');
        await page.locator('#wt-buttons input[type=url]').first().fill('https://example.com/planes');
        assert.equal(await page.locator('.wt-preview-button').innerText(),'Ver planes');
        await page.locator('#wt-save').click();
        await page.waitForFunction(() => document.getElementById('wt-submit').disabled === false);
        assert.equal(saved.input.variables['1'],'razon_social'); assert.equal(saved.input.examples['1'],'Ana de prueba');
        await page.reload();
        assert.equal(await page.locator('[data-variable="1"] select').inputValue(),'razon_social');
        assert.equal(await page.locator('[data-variable="1"] input').inputValue(),'Ana de prueba');
        assert.equal(await page.locator('#wt-name').inputValue(),'promo_nueva');
        await page.locator('#wt-footer').fill('Consultanos.');
        assert.equal(await page.locator('#wt-submit').isDisabled(),true);
        await page.locator('#wt-save').click();
        await page.waitForFunction(() => document.getElementById('wt-submit').disabled === false);
        await page.setViewportSize({width:390,height:844});
        assert.ok(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth+1),'El editor desborda en móvil.');
        await page.screenshot({path:path.join(os.tmpdir(),'sendmails-template-create-mobile.png'),fullPage:true});
        await page.locator('#wt-submit').click();
        await page.waitForFunction(() => document.getElementById('wt-status').textContent === 'En revisión de Meta', null, {timeout:5000}).catch(async e => { throw new Error(e.message + ' Estado: ' + await page.locator('#wt-status').innerText() + ' Error: ' + await page.locator('#wt-error').textContent() + ' Requests: ' + writes + ' JS: ' + errors.join(',')); });
        assert.equal(await page.locator('#wt-name').isDisabled(),true);
        assert.equal(await page.locator('#wt-save').isVisible(),false);
        await page.locator('#wt-check').click();
        await page.waitForFunction(() => document.getElementById('wt-status').textContent === 'Aprobada por Meta');
        assert.equal(writes,3,'La consulta de estado repitió la creación.');
        role = 'drafter'; await page.goto(base+'whatsapp_template_create.php');
        await page.locator('#wt-name').fill('solo_borrador'); await page.locator('#wt-body').fill('Mensaje de prueba.');
        await page.locator('#wt-save').click();
        await page.waitForFunction(() => document.getElementById('wt-status').textContent === 'Borrador guardado');
        assert.equal(await page.locator('#wt-submit').isVisible(),false,'Usuario sin publicación puede enviar a Meta.');
        await page.locator('#wt-body').fill('<img src=x onerror=alert(1)>');
        assert.equal(await page.locator('#wt-preview-body img').count(),0,'La vista previa interpreta HTML.');
        role = 'readonly'; await page.goto(base+'whatsapp_template_create.php');
        assert.equal(await page.locator('#wt-name').isDisabled(),true); assert.equal(await page.locator('#wt-save').isVisible(),false);
        assert.deepEqual(errors,[]);
        console.log('TEMPLATE CREATE BROWSER OK: vista previa, variables, botones, guardado, permisos visuales, envío explícito, bloqueo, estados y móvil. Transporte simulado; sin SQL ni Meta.');
    } finally { await browser.close(); }
})().catch(e => { console.error(e); process.exit(1); });
