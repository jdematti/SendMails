const {chromium}=require(process.env.SENDMAILS_PLAYWRIGHT || 'playwright');
const assert=require('node:assert/strict');
assert.match(process.env.SENDMAILS_TEST_DATABASE || '',/^SendMails_Agility_Test_[a-f0-9]{12}$/);
const base='http://127.0.0.1:8765/';
(async()=>{
    const browser=await chromium.launch({headless:true,channel:'msedge'}), errors=[];
    try {
        const page=await browser.newPage({viewport:{width:1366,height:1000}});
        page.on('pageerror',e=>errors.push(e.message));
        await page.route('**/*',route=>route.request().url().startsWith(base)?route.continue():route.abort());
        await page.goto(base+'login.php');
        await page.locator('#identifier').fill('admin'); await page.locator('#password').fill('SmokeAdmin123!');
        await page.locator('button[type=submit]').click(); await page.waitForURL(/index|branch_select/);
        if(page.url().includes('branch_select')) { await page.locator('#branch_id').selectOption('1'); await page.locator('button[type=submit]').click(); }
        await page.goto(base+'whatsapp_templates.php');
        await page.getByRole('link',{name:'Nueva plantilla',exact:true}).click();
        await page.locator('#wt-name').fill('http_validation_'+Date.now());
        await page.locator('#wt-body').fill('Hola {{1}}, conocé nuestras novedades. Consultanos.');
        await page.locator('[data-variable="1"] select').selectOption('razon_social');
        await page.locator('[data-variable="1"] input').fill('Cliente de prueba');
        const save=page.waitForResponse(response=>response.url().includes('whatsapp_template_create_api.php') && response.request().method()==='POST');
        await page.locator('#wt-save').click(); const result=await save;
        assert.equal(result.status(),200); const record=(await result.json()).record;
        assert.equal(record.status,'draft'); assert.equal(record.input.variables['1'],'razon_social');
        await page.waitForFunction(()=>!document.getElementById('wt-submit').disabled);
        await page.reload();
        assert.match(await page.locator('#wt-preview-body').innerText(),/Hola Cliente de prueba/);
        const root=page.locator('#wt-editor'), csrf=await root.getAttribute('data-csrf'), branch=await root.getAttribute('data-branch');
        const wrongBranch=await page.request.post(base+'whatsapp_template_create_api.php?branch_id=0',{headers:{Accept:'application/json'},form:{action:'save',csrf_token:csrf,id:record.id,revision:record.revision,input:JSON.stringify(record.input)}});
        assert.equal(wrongBranch.status(),409);
        const wrongCsrf=await page.request.post(base+'whatsapp_template_create_api.php?branch_id='+branch,{headers:{Accept:'application/json'},form:{action:'save',csrf_token:'wrong',id:record.id,revision:record.revision,input:JSON.stringify(record.input)}});
        assert.equal(wrongCsrf.status(),419);
        const conflict=await page.request.post(base+'whatsapp_template_create_api.php?branch_id='+branch,{headers:{Accept:'application/json'},form:{action:'save',csrf_token:csrf,id:record.id,revision:0,input:JSON.stringify(record.input)}});
        assert.equal(conflict.status(),403); assert.match((await conflict.json()).error,/cambió/);
        assert.deepEqual(errors,[]);
        console.log('TEMPLATE CREATE HTTP OK: login real, pantalla, guardado SQL, recarga, vista previa, CSRF, sucursal y revisión obsoleta. Sin Meta.');
    } finally {await browser.close();}
})().catch(e=>{console.error(e);process.exit(1);});
