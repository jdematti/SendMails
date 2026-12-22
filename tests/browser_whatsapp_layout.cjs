const {chromium}=require(process.env.SENDMAILS_PLAYWRIGHT || 'playwright');
const assert=require('node:assert/strict'), fs=require('node:fs'), path=require('node:path'), os=require('node:os');
const {execFileSync}=require('node:child_process');
const root=path.resolve(__dirname,'..'), base='http://sendmails.test/';
(async()=>{
 const browser=await chromium.launch({headless:true,channel:'msedge'}), errors=[];
 try {
  const context=await browser.newContext({viewport:{width:1920,height:936},colorScheme:'dark'}), page=await context.newPage();
  page.on('pageerror',e=>errors.push(e.message));
  const html=execFileSync('php',[path.join(__dirname,'inbox_render.php')],{encoding:'utf8'});
  const rows=Array.from({length:80},(_,i)=>({branch_id:1,phone:'5491100'+String(i).padStart(6,'0'),branch_name:'Olavarría',clients:i%3?[{oid:i,name:i%2?'Ana Pérez':'FEDERICO LANDEYRO NOMBRE DE CLIENTE MUY LARGO'}]:[],latest_at:'2026-12-15 12:31:00',preview:i%2?'Hola, envío mi comprobante de pago.':'Documento · comprobante.pdf',unread:i%4===0?0:i%5===0?105:3}));
  let assignments=0;
  await page.route('**/*',route=>{
   const url=new URL(route.request().url());
   if(url.origin!==new URL(base).origin) return route.abort();
   if(url.pathname==='/whatsapp_inbox.php') return route.fulfill({contentType:'text/html; charset=UTF-8',body:html});
   if(url.pathname==='/favicon.png') return route.fulfill({contentType:'image/png',body:Buffer.from('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAusB9Wl6SAAAAABJRU5ErkJggg==','base64')});
   if(url.pathname.startsWith('/assets/')) return route.fulfill({contentType:url.pathname.endsWith('.css')?'text/css':'text/javascript',body:fs.readFileSync(path.join(root,url.pathname.slice(1)))});
   if(url.pathname==='/worker_control.php') return route.fulfill({json:{ok:true,service:{healthy:true,label:'Activo',enabled:true,state:'active',revision:1,message:'Proceso automático activo.',detail:'',last_activity:'2026-12-15 12:00'}}});
   if(url.pathname==='/whatsapp_inbox_api.php') {
    const action=url.searchParams.get('action');
    if(action==='list') return route.fulfill({json:rows});
    if(action==='summary') return route.fulfill({json:{unread:31,latest:1}});
    if(action==='assignees') {
     assignments++;
     return route.fulfill({json:Array.from({length:8},(_,i)=>({id:i+20,full_name:'Responsable de atención '+i}))});
    }
    if(action==='thread') return route.fulfill({json:{state:{is_closed:0,owner_id:7,owner_name:'Operador de prueba',can_reply:true},incoming:[{id:'1',created_at:'2026-12-15 12:00:00',body:'Buenas tardes, envío el comprobante. Gracias.'}],outgoing:[{id:'2',created_at:'2026-12-15 12:01:00',body:'Hola, gracias. Ya lo estamos revisando.',author:'Operador'}],more:false}});
    return route.fulfill({json:{ok:true}});
   }
   return route.fulfill({status:404,body:''});
  });
  await page.goto(base+'whatsapp_inbox.php'); await page.waitForFunction(()=>document.querySelectorAll('.wa-chat').length===80);
  async function geometry(label) {
   const failures=await page.locator('.wa-chat').evaluateAll(chats=>chats.flatMap((chat,i)=>{
    const rect=chat.getBoundingClientRect(), avatar=chat.querySelector('.wa-avatar').getBoundingClientRect(), name=chat.querySelector('strong').getBoundingClientRect(), detail=chat.querySelector('.wa-chat-details small').getBoundingClientRect(), previous=chats[i-1]?.getBoundingClientRect();
    const problems=[];
    if(rect.height<72) problems.push('fila menor a 72px: '+rect.height);
    if(previous && previous.bottom>rect.top+.5) problems.push('filas superpuestas');
    if(name.bottom>detail.top+.5) problems.push('nombre y detalle superpuestos');
    if(avatar.top<rect.top-.5 || avatar.bottom>rect.bottom+.5 || detail.bottom>rect.bottom+.5) problems.push('contenido fuera de fila');
    return problems.map(problem=>i+': '+problem);
   }));
   assert.deepEqual(failures,[],label);
   assert.ok(await page.locator('#wa-list').evaluate(list=>list.scrollHeight>list.clientHeight),label+' necesita scroll interno');
   assert.ok(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth+1),label+' sin desborde horizontal');
  }
  await geometry('1920x936 oscuro');
  await page.locator('#wa-filter-unread').click(); await page.waitForFunction(()=>document.querySelectorAll('.wa-chat').length===60);
  assert.equal(await page.locator('#wa-filter-unread').getAttribute('aria-pressed'),'true');
  await page.locator('#wa-filter-all').click(); await page.waitForFunction(()=>document.querySelectorAll('.wa-chat').length===80);
  await page.locator('.wa-chat').nth(1).click();
  await page.locator('.wa-outgoing').waitFor();
  assert.equal(await page.locator('#wa-actions').isVisible(),false,'gestión colapsada deja espacio al chat');
  assert.equal(assignments,0);
  await page.locator('#wa-tools summary').click();
  await page.getByRole('button',{name:'Reasignar',exact:true}).waitFor();
  assert.equal(assignments,1);
  assert.ok(await page.getByRole('button',{name:'Cerrar conversación',exact:true}).isVisible());
  assert.ok(await page.getByRole('button',{name:'Reasignar',exact:true}).isVisible());
  await page.keyboard.press('Escape'); assert.equal(await page.locator('#wa-actions').isVisible(),false);
  await page.screenshot({path:path.join(os.tmpdir(),'sendmails-inbox-layout-dark.png'),fullPage:true});
  const before=await page.locator('#wa-inbox').evaluate(el=>el.getBoundingClientRect().width);
  await page.locator('#sidebar-toggle').click();
  assert.equal(await page.locator('.sidebar').isVisible(),false);
  assert.equal(await page.locator('#sidebar-toggle').getAttribute('aria-expanded'),'false');
  assert.ok(await page.locator('#wa-inbox').evaluate(el=>el.getBoundingClientRect().width)>before+150);
  await page.reload(); await page.locator('.wa-chat').first().waitFor();
  assert.equal(await page.locator('.sidebar').isVisible(),false,'preferencia de menú persistida');
  await page.locator('#sidebar-toggle').focus(); await page.keyboard.press('Enter');
  assert.equal(await page.locator('.sidebar').isVisible(),true);
  for(const width of [1366,1024,820,390,320]) {
   await page.setViewportSize({width,height:844});
   if(width<=760) await page.locator('#wa-back').click().catch(()=>{});
   await geometry(width+'px');
   await page.locator('.wa-chat').last().scrollIntoViewIfNeeded();
   assert.ok(await page.locator('.wa-chat').last().isVisible());
   assert.ok(await page.locator('#wa-list').evaluate(list=>{
    const bounds=list.getBoundingClientRect(), last=list.querySelector('.wa-chat:last-child').getBoundingClientRect();
    return last.bottom<=bounds.bottom+1 && last.top>=bounds.top-1;
   }),'la última conversación queda accesible dentro del scroll');
   await page.locator('.wa-chat').nth(1).scrollIntoViewIfNeeded(); await page.locator('.wa-chat').nth(1).click();
   await page.locator('#wa-body').waitFor({state:'visible'});
   assert.ok(await page.locator('#wa-body').evaluate(el=>el.getBoundingClientRect().width)>=100,'compositor utilizable');
   assert.ok(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth+1),'chat abierto sin desborde '+width);
   if(width===390) await page.screenshot({path:path.join(os.tmpdir(),'sendmails-inbox-layout-mobile.png'),fullPage:true});
  }
  await page.setViewportSize({width:1440,height:1000}); await page.emulateMedia({colorScheme:'light'});
  await page.locator('#wa-body').fill('Línea uno\nLínea dos\nLínea tres\nLínea cuatro');
  assert.ok(await page.locator('#wa-body').evaluate(el=>el.getBoundingClientRect().height)>50);
  await page.locator('.wa-chat').nth(2).click(); await page.locator('#wa-body').waitFor({state:'visible'});
  assert.equal(await page.locator('#wa-body').inputValue(),'');
  assert.ok(await page.locator('#wa-body').evaluate(el=>el.getBoundingClientRect().height)<=50,'cambiar de chat recupera el alto del compositor');
  await page.locator('#sidebar-toggle').click();
  await page.screenshot({path:path.join(os.tmpdir(),'sendmails-inbox-layout-light.png'),fullPage:true,animations:'disabled'});
  assert.deepEqual(errors,[]);
  console.log('INBOX LAYOUT OK: 80 conversaciones sin superposición, header/footer y CSS reales, 6 anchos, claro/oscuro, controles, sidebar persistido y teclado.');
 } finally {await browser.close();}
})().catch(e=>{console.error(e);process.exit(1);});
