const {chromium}=require(process.env.SENDMAILS_PLAYWRIGHT || 'playwright');
const assert=require('assert/strict');
assert.match(process.env.SENDMAILS_TEST_DATABASE || '',/^SendMails_Agility_Test_[a-f0-9]{12}$/);
const base='http://127.0.0.1:8765/';
(async()=>{
 const browser=await chromium.launch({headless:true,channel:'msedge'}); const errors=[];
 try {
  const ctx=await browser.newContext({viewport:{width:1440,height:1000}});
  await ctx.route('**/*',r=>r.request().url().startsWith(base)?r.continue():r.abort());
  const page=await ctx.newPage(); page.on('pageerror',e=>errors.push(e.message));
  await page.goto(base+'login.php'); await page.locator('#identifier').fill('admin'); await page.locator('#password').fill('SmokeAdmin123!'); await page.locator('button[type=submit]').click(); await page.waitForURL(/index|branch_select/);
  if(page.url().includes('branch_select')) { await page.locator('#branch_id').selectOption('1'); await page.locator('button[type=submit]').click(); await page.waitForURL(/index/); }
  await page.goto(base+'prospects.php'); assert.equal(await page.locator('a[href="prospect_edit.php"]').count(),1);
  await page.goto(base+'prospect_edit.php'); await page.locator('#name').fill('Potencial navegador'); await page.locator('#email').fill('prospect-browser@example.invalid'); await page.locator('[name=allow_email]').check(); await page.locator('#tags').fill('Navegador');
  await page.getByRole('button',{name:'Guardar contacto'}).click(); await page.waitForURL(/prospects.php/); assert.match(await page.locator('body').innerText(),/Contacto guardado/);
  const edit=await page.locator('tr').filter({hasText:'Potencial navegador'}).locator('a').getAttribute('href');
  await page.goto(base+'prospect_import.php'); await page.locator('#file').setInputFiles({name:'potenciales.csv',mimeType:'text/csv',buffer:Buffer.from('nombre;email;autoriza_email\nDesde CSV navegador;prospect-import-browser@example.invalid;si\nInválido;invalido;si\n')});
  await page.getByRole('button',{name:'Revisar importación'}).click(); await page.waitForLoadState(); assert.match(await page.locator('body').innerText(),/1 contactos nuevos válidos/);
  assert.match(await page.locator('body').innerText(),/1 filas con errores/); await page.getByRole('button',{name:/Confirmar importación de 1 contactos/}).click(); await page.waitForURL(/prospects.php/);
  await page.goto(base+'send.php?source=prospects'); await page.waitForFunction(()=>!document.getElementById('composeForm').hasAttribute('aria-busy'));
  assert.equal(await page.locator('#recipient_source').inputValue(),'prospects'); assert.equal(await page.locator('#manualRecipients').isVisible(),false);
  await page.locator('#q').fill('prospect-browser@example.invalid'); await page.locator('#searchRows').click(); await page.waitForFunction(()=>!document.getElementById('composeForm').hasAttribute('aria-busy')); await page.locator('#recipientRows input[type=checkbox]').check();
  await page.locator('[data-step="2"]').first().click(); await page.locator('#name').fill('Campaña navegador potenciales'); await page.locator('#reviewSend').click(); await page.waitForFunction(()=>!document.getElementById('composeForm').hasAttribute('aria-busy'));
  assert.equal(await page.locator('#composeNotice.alert.error:visible').count(),0); assert.equal(await page.locator('#confirmSend').isVisible(),true);
  await page.locator('#confirmSend').click(); await page.waitForURL(/activity.php/);
  await page.goto(base+edit); await page.locator('[name=allow_email]').uncheck(); await page.getByRole('button',{name:'Guardar contacto'}).click(); await page.waitForURL(/prospects.php/);
  await page.setViewportSize({width:390,height:844}); assert.ok(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth+1));
  const reader=await browser.newContext(); const user=await reader.newPage(); user.on('pageerror',e=>errors.push(e.message));
  await user.goto(base+'login.php'); await user.locator('#identifier').fill('prospect_reader'); await user.locator('#password').fill('Fixture123!'); await user.locator('button[type=submit]').click(); await user.waitForURL(/index.php/);
  await user.goto(base+'prospects.php'); assert.equal(await user.locator('a[href="prospect_edit.php"]').count(),0); assert.equal(await user.locator('a[href="prospect_import.php"]').count(),0);
  for(const url of ['prospect_edit.php','prospect_import.php',edit]) assert.equal((await reader.request.get(base+url)).status(),403,url);
  assert.equal((await reader.request.post(base+'prospect_import.php',{form:{action:'confirm'}})).status(),403);
  await user.goto(base+'send.php?source=prospects'); await user.waitForFunction(()=>!document.getElementById('composeForm').hasAttribute('aria-busy'));
  assert.deepEqual(errors,[]); console.log('BROWSER PROSPECTS OK: alta, importación con revisión, compositor, envío simulado, móvil y permisos.');
 } finally { await browser.close(); }
})().catch(e=>{console.error(e);process.exit(1);});
