const {chromium}=require(process.env.SENDMAILS_PLAYWRIGHT || 'playwright');
const assert=require('assert/strict');
assert.match(process.env.SENDMAILS_TEST_DATABASE || '', /^SendMails_Agility_Test_[a-f0-9]{12}$/);
const base='http://127.0.0.1:8765/';
(async()=>{
 const browser=await chromium.launch({headless:true,channel:'msedge'});
 try {
  const admin=await browser.newContext(); const page=await admin.newPage(); const errors=[];
  page.on('pageerror',e=>errors.push(e.message));
  await page.goto(base+'login.php'); await page.locator('#identifier').fill('admin'); await page.locator('#password').fill('SmokeAdmin123!'); await page.locator('button[type=submit]').click(); await page.waitForURL(/index|branch_select/);
  if(page.url().includes('branch_select')) { await page.locator('#branch_id').selectOption('1'); await page.locator('button[type=submit]').click(); }
  await page.goto(base+'roles.php'); await page.locator('#name').fill('Consulta ACL navegador');
  for(const code of ['clients.view','campaign.prepare']) await page.locator('[name="permissions['+code+']"]').check();
  await page.getByRole('button',{name:'Guardar rol'}).click(); await page.waitForURL(/roles.php\?id=/); const roleId=new URL(page.url()).searchParams.get('id');
  assert.equal(await page.locator('.alert.error:visible').count(),0);
  await page.goto(base+'user_edit.php'); const originalRole=await page.locator('#role_id').inputValue();
  for(const [id,value] of Object.entries({username:'acl_browser_operator',full_name:'Operador ACL navegador',email:'acl-browser@example.invalid',temporary_password:'SmokeStaff123!'})) await page.locator('#'+id).fill(value);
  await page.locator('[name="branch_ids[]"][value="1"]').check();
  await page.locator('#role_id').selectOption(roleId);
  await page.getByText('Excepciones y permisos efectivos',{exact:true}).click();
  await page.locator('[name="permissions[clients.view]"]').selectOption('0');
  await page.locator('[name="permissions[invoice.export]"]').selectOption('1');
  assert.match(await page.locator('[data-effective-permission="clients.view"] [data-effective]').innerText(),/Denegado/);
  await page.getByRole('button',{name:'Guardar usuario'}).click(); await page.waitForURL(/users.php/);
  const edit=await page.locator('tr').filter({hasText:'acl_browser_operator'}).locator('a').getAttribute('href');
  const staff=await browser.newContext(); const user=await staff.newPage(); user.on('pageerror',e=>errors.push(e.message));
  await user.goto(base+'login.php'); await user.locator('#identifier').fill('acl_browser_operator'); await user.locator('#password').fill('SmokeStaff123!'); await user.locator('button[type=submit]').click(); await user.waitForURL(/change_password.php/);
  await user.locator('#current_password').fill('SmokeStaff123!'); await user.locator('#new_password').fill('SmokeStaff456!'); await user.locator('#new_password_confirm').fill('SmokeStaff456!'); await user.getByRole('button',{name:'Guardar contraseña'}).click(); await user.waitForURL(/index.php/);
  assert.equal(await user.locator('a[href="clients.php"]').count(),0);
  assert.equal(await user.locator('.activity-metrics').count(),0);
  for(const url of ['clients.php','roles.php','worker_control.php?branch_id=1','attachment_preview.php','activity.php']) assert.equal((await staff.request.get(base+url)).status(),403,url);
  await user.goto(base+'send.php'); await user.waitForFunction(()=>!document.getElementById('composeForm').hasAttribute('aria-busy'));
  const composeConfig=await user.evaluate(()=>JSON.parse(document.getElementById('composeConfig').textContent));
  const csrf=composeConfig.csrf;
  const review=await staff.request.post(base+'compose_api.php',{data:{csrf_token:csrf,kind:'campaign',action:'review',input:{name:'ACL sin envío',channel:'email',manual_emails:'acl@example.invalid',template_id:1,scheduled_at:composeConfig.now}}});
  assert.equal(review.status(),200,await review.text()); const draft=await review.json(); assert.ok(draft.id);
  const denied=await staff.request.post(base+'compose_api.php',{data:{csrf_token:csrf,kind:'campaign',action:'confirm',id:draft.id,revision:draft.revision}});
  assert.equal(denied.status(),403,await denied.text());
  // Revocation applies to an already authenticated session on its next request.
  await page.goto(base+edit); await page.locator('#role_id').selectOption(originalRole); await page.getByText('Excepciones y permisos efectivos',{exact:true}).click(); await page.locator('[name="permissions[clients.view]"]').selectOption(''); await page.locator('[name="permissions[invoice.export]"]').selectOption('');
  await page.getByRole('button',{name:'Guardar usuario'}).click(); await page.waitForURL(/users.php/);
  assert.equal((await staff.request.get(base+'clients.php')).status(),200);
  assert.deepEqual(errors,[]);
  console.log('BROWSER ACCESS OK: roles, excepciones, permisos efectivos, menú, URL/API, confirmación bloqueada y actualización sin nuevo login.');
 } finally { await browser.close(); }
})().catch(e=>{console.error(e);process.exit(1);});
