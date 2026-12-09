const {chromium}=require(process.env.SENDMAILS_PLAYWRIGHT || 'playwright');
const assert=require('assert/strict'), fs=require('fs'), path=require('path'), os=require('os');
const database=process.env.SENDMAILS_TEST_DATABASE || '';
assert.match(database,/^SendMails_Agility_Test_[a-f0-9]{12}$/);
const fixture=JSON.parse(fs.readFileSync(path.join(os.tmpdir(),database,'whatsapp-preview-fixture.json'),'utf8'));
const base='http://127.0.0.1:8765/';
(async()=>{
 const browser=await chromium.launch({headless:true,channel:'msedge'}), errors=[];
 try {
  const page=await browser.newPage({viewport:{width:1366,height:1000}});
  page.on('pageerror',e=>errors.push(e.message));
  await page.route('**/*',route=>{
   if(route.request().url().startsWith(base)) return route.continue();
   if(route.request().url().startsWith('https://images.example.invalid/')) return route.fulfill({contentType:'image/png',body:Buffer.from('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAusB9Wl6SAAAAABJRU5ErkJggg==','base64')});
   return route.abort();
  });
  const ready=()=>page.waitForFunction(()=>!document.getElementById('composeForm').hasAttribute('aria-busy'));
  await page.goto(base+'login.php'); await page.locator('#identifier').fill('admin'); await page.locator('#password').fill('SmokeAdmin123!'); await page.locator('button[type=submit]').click(); await page.waitForURL(/index|branch_select/);
  if(page.url().includes('branch_select')) { await page.locator('#branch_id').selectOption('1'); await page.locator('button[type=submit]').click(); await page.waitForURL(/index/); }
  await page.goto(base+'send.php'); await ready();
  await page.locator('#channel').selectOption('whatsapp'); await ready();
  await page.locator('#q').fill('Cliente 00001'); await page.locator('#searchRows').click(); await ready(); await page.locator('#recipientRows input').first().check();
  await page.locator('[data-step="2"]').first().click();
  await page.locator('#template_id').selectOption(String(fixture.mail_id),{force:true});
  await page.locator('#whatsapp_template_id').selectOption(String(fixture.wa_id));
  assert.equal(await page.locator('#waImageField').isVisible(),true);
  await page.locator('#whatsapp_header_image_url').fill('https://images.example.invalid/promo-browser.png');
  await page.locator('#saveDraft').click(); await ready();
  await page.reload(); await ready(); assert.equal(await page.locator('#whatsapp_header_image_url').inputValue(),'https://images.example.invalid/promo-browser.png');
  await page.locator('[data-step="2"]').first().click(); await page.locator('#reviewSend').click(); await ready();
  assert.equal(await page.locator('#composeNotice.alert.error:visible').count(),0);
  assert.equal(await page.locator('#reviewSubject').isVisible(),false);
  assert.equal(await page.locator('#reviewAttachments li').count(),0);
  assert.equal(await page.locator('#reviewFrame').isVisible(),false);
  await page.locator('.wa-preview-image').waitFor();
  assert.equal(await page.locator('.wa-preview-image').getAttribute('src'),'https://images.example.invalid/promo-browser.png');
  assert.match(await page.locator('.wa-preview-body strong').innerText(),/Cliente/);
  assert.doesNotMatch(await page.locator('.wa-preview-body').innerText(),/\{\{/);
  assert.match(await page.locator('.wa-preview-footer').innerText(),/BAJA/);
  assert.equal(await page.locator('.wa-preview-button').innerText(),'Ver promoción');
  await page.setViewportSize({width:390,height:844}); assert.ok(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth+1));
  await page.locator('[data-step="1"]').first().click(); await page.locator('#channel').selectOption('both'); await ready();
  await page.locator('[data-step="2"]').first().click(); await page.locator('#reviewSend').click(); await ready();
  assert.match(await page.locator('#reviewSubject').innerText(),/Asunto exclusivo del email/);
  assert.equal(await page.locator('#reviewAttachments li').count(),1); assert.equal(await page.locator('.wa-campaign-preview').isVisible(),true);
  await page.locator('[data-step="1"]').first().click(); await page.locator('#channel').selectOption('email'); await ready();
  await page.locator('[data-step="2"]').first().click(); await page.locator('#reviewSend').click(); await ready();
  assert.equal(await page.locator('#reviewWhatsApp').isVisible(),false); assert.equal(await page.locator('#reviewSubject').isVisible(),true);
  assert.deepEqual(errors,[]);
  console.log('BROWSER WHATSAPP PREVIEW OK: sin email en WhatsApp, imagen dinámica guardada, burbuja, variables, botones, móvil y canales mixtos. Sin envíos.');
 } finally { await browser.close(); }
})().catch(error=>{console.error(error);process.exit(1);});
