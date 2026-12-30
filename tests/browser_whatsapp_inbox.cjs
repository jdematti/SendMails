const {chromium}=require(process.env.SENDMAILS_PLAYWRIGHT || 'playwright');
const assert=require('node:assert/strict'), fs=require('node:fs'), path=require('node:path'), os=require('node:os');
const {execFileSync}=require('node:child_process');
const root=path.resolve(__dirname,'..'), base='http://sendmails.test/';
function pdfBytes() {
    const content='BT /F1 18 Tf 50 740 Td (Comprobante de prueba SendMails) Tj ET';
    const second='BT /F1 18 Tf 50 740 Td (Segunda pagina de prueba) Tj ET';
    const objects=['<< /Type /Catalog /Pages 2 0 R >>','<< /Type /Pages /Kids [3 0 R 6 0 R] /Count 2 >>','<< /Type /Page /Parent 2 0 R /MediaBox [0 0 595 842] /Resources << /Font << /F1 4 0 R >> >> /Contents 5 0 R >>','<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>',`<< /Length ${content.length} >>\nstream\n${content}\nendstream`,'<< /Type /Page /Parent 2 0 R /MediaBox [0 0 595 842] /Resources << /Font << /F1 4 0 R >> >> /Contents 7 0 R >>',`<< /Length ${second.length} >>\nstream\n${second}\nendstream`];
    let text='%PDF-1.4\n', offsets=[0];
    objects.forEach((object,i)=>{offsets.push(Buffer.byteLength(text)); text+=`${i+1} 0 obj\n${object}\nendobj\n`;});
    const xref=Buffer.byteLength(text);
    text+=`xref\n0 ${objects.length+1}\n0000000000 65535 f \n`+offsets.slice(1).map(offset=>String(offset).padStart(10,'0')+' 00000 n \n').join('');
    text+=`trailer\n<< /Size ${objects.length+1} /Root 1 0 R >>\nstartxref\n${xref}\n%%EOF\n`;
    return Buffer.from(text);
}
(async()=>{
    const browser=await chromium.launch({headless:true,channel:'msedge'}), errors=[];
    try {
        const page=await browser.newPage({viewport:{width:1440,height:1000}});
        page.on('pageerror',error=>errors.push(error.message));
        let deny=false, badPdf=false, uploads=0, replies=0, slow=false, activeDownloads=0, mediaCalls=0;
        const replyBodies=[];
        const png=Buffer.from('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAusB9Wl6SAAAAABJRU5ErkJggg==','base64');
        const now=new Date();
        const date=offset=>{const d=new Date(now);d.setDate(d.getDate()+offset);return d.getFullYear()+'-'+String(d.getMonth()+1).padStart(2,'0')+'-'+String(d.getDate()).padStart(2,'0');};
        const mediaUrl=id=>'whatsapp_inbox_api.php?action=media&branch=1&phone=5491100000010&event='+id;
        let incoming=[
            {id:'3',created_at:date(0)+' 10:02:00',body:'Comprobante recibido',attachment_name:'comprobante.pdf',attachment_type:'document',attachment_mime:'application/pdf',attachment_url:mediaUrl(3)},
            {id:'2',created_at:date(-1)+' 19:01:00',body:'Imagen de prueba',attachment_name:'Imagen recibida',attachment_type:'image',attachment_url:mediaUrl(2)},
            {id:'1',created_at:date(-1)+' 19:00:00',body:'Hola, envío el comprobante.'},
        ];
        const defaults=JSON.parse(execFileSync('php',['-r', "require 'app/WhatsAppQuickReplies.php'; echo json_encode(WhatsAppQuickReplies::defaults());"],{cwd:root,encoding:'utf8'}));
        const catalogs={};
        let releaseDirectory;
        const directory = new Promise(resolve => { releaseDirectory = resolve; });
        await page.route('**/*',async route=>{
            const url=new URL(route.request().url());
            if (url.protocol==='blob:' || url.protocol==='data:') return route.continue();
            if (url.origin!==new URL(base).origin) return route.abort();
            if (url.pathname==='/whatsapp_inbox.php') return route.fulfill({contentType:'text/html; charset=UTF-8',body:execFileSync('php',[path.join(__dirname,'inbox_render.php')],{encoding:'utf8'})});
            if (url.pathname.startsWith('/assets/')) return route.fulfill({contentType:(/\.(js|mjs)$/.test(url.pathname)?'text/javascript':url.pathname.endsWith('.css')?'text/css':'application/octet-stream'),body:fs.readFileSync(path.join(root,url.pathname.slice(1)))});
            if (url.pathname==='/worker_control.php') return route.fulfill({json:{ok:true,service:{healthy:true,label:'Activo',enabled:true,state:'active',revision:1,message:'Proceso automático activo.',detail:'',last_activity:'2026-12-15 12:00'}}});
            if (url.pathname==='/whatsapp_inbox_api.php') {
                const action=url.searchParams.get('action');
                if (action==='media') {
                    mediaCalls++;
                    if (slow) await new Promise(resolve=>setTimeout(resolve,350));
                    if (deny) return route.fulfill({status:403,contentType:'application/json',body:JSON.stringify({error:'No tienes acceso a esta conversación.'})}).catch(()=>{});
                    const image=url.searchParams.get('event')==='2';
                    if(url.searchParams.get('download')==='1') activeDownloads++;
                    return route.fulfill({contentType:image?'image/png':'application/pdf',headers:{'Content-Disposition':url.searchParams.get('download')==='1'?'attachment; filename="comprobante.pdf"':'inline'},body:image?png:(badPdf?Buffer.from('%PDF-1.4 invalid'):pdfBytes())}).catch(()=>{});
                }
                if (action==='quick' || action==='quick_save') {
                    const branch=url.searchParams.get('branch');
                    if(action==='quick_save') catalogs[branch]=JSON.parse(new URLSearchParams(route.request().postData()).get('rows'));
                    return route.fulfill({json:{rows:catalogs[branch]||defaults,revision:'demo'}});
                }
                if(action==='quick_context') return route.fulfill({json:{nombre:'Ana',linea:'123456',pending:[{factura:'A01',periodo:'11/2026',vencimiento:'10/12/2026',importe:'$100'}],paid:[]}});
                if (action==='list') {
                    const row={branch_id:1,phone:'5491100000010',branch_name:'Olavarría',unread:1};
                    if (url.searchParams.get('quick')==='1') return route.fulfill({json:[row]});
                    await directory;
                    return route.fulfill({json:[{...row,clients:[{oid:1,name:'Ana Pérez'}]}]});
                }
                if (action==='thread') return route.fulfill({json:{state:{is_closed:0,owner_id:7,owner_name:'Operador',can_reply:true},assignees:[],incoming,outgoing:[{id:'4',body:'Gracias, lo revisamos.',author:'Operador',created_at:date(0)+' 10:03:00'}],more:false}});
                if (action==='reply') { replies++; replyBodies.push(new URLSearchParams(route.request().postData()).get('body')); }
                if (route.request().postData()?.includes('filename=')) uploads++;
                return route.fulfill({json:{ok:true}});
            }
            return route.fulfill({status:404,body:''});
        });
        await page.goto(base+'whatsapp_inbox.php');
        await page.locator('.wa-chat').click(); await page.locator('a.wa-media-link').filter({hasText:'PDF'}).waitFor();
        assert.equal(await page.locator('#wa-title').innerText(),'+5491100000010','Los mensajes deben aparecer sin esperar al directorio');
        releaseDirectory();
        await page.locator('#wa-title').filter({hasText:'Ana Pérez'}).waitFor();
        assert.equal(await page.locator('.wa-day').count(),2);
        assert.equal(await page.locator('.wa-day').last().innerText(),'Hoy');
        assert.equal(await page.locator('#wa-messages small').last().innerText(),'Operador · 10:03');
        const body=page.locator('#wa-body'), picker=page.locator('#wa-emoji-picker'), toggle=page.locator('#wa-emoji-toggle');
        const choose=symbol=>page.locator('#wa-emoji-grid button').filter({hasText:symbol}).first().click();
        const quick = key=>page.locator('#wa-quick-'+key);
        await quick('manage').click();
        await quick('branch').selectOption('2');
        await quick('list').getByText('/recibido',{exact:false}).first().click();
        await quick('text').fill('Mensaje exclusivo de Pehuajó');
        await quick('apply').click();
        await quick('list').getByText('Mensaje exclusivo de Pehuajó').waitFor();
        await quick('close').click();
        await body.fill('Buen día. ');
        await body.press('/');
        await quick('list').locator('button').first().waitFor();
        assert.match(await quick('list').locator('button').first().innerText(),/recibido.*Sugerida/s);
        assert.equal(await quick('branch').inputValue(),'1');
        await quick('search').fill('recibido');
        await quick('search').press('Enter');
        assert.match(await quick('text').inputValue(),/Recibimos el comprobante/);
        await quick('text').fill('Gracias por tu mensaje');
        await quick('apply').click();
        assert.equal(await body.inputValue(),'Buen día. Gracias por tu mensaje');
        assert.equal(await body.evaluate(el=>el.selectionStart), (await body.inputValue()).length);
        await page.keyboard.type(' de hoy');
        assert.match(await body.inputValue(),/mensaje de hoy$/);
        await body.fill('');
        await quick('open').click();
        await quick('list').getByText('/factura',{exact:false}).first().click();
        await quick('fill').click();
        await quick('invoices').getByText('Aplicar datos').click();
        assert.match(await quick('text').inputValue(),/11\/2026.*10\/12\/2026/);
        await quick('apply').click();
        let pdfWarning='';
        page.once('dialog',async d=>{pdfWarning=d.message();await d.dismiss();});
        await body.press('Enter');
        assert.match(pdfWarning,/PDF/);
        assert.equal(replies,0);
        await body.fill('');
        await body.press('/');
        await quick('close').click();
        assert.equal(await body.inputValue(),'');
        await quick('open').click();
        await quick('list').getByText('/reclamo',{exact:false}).first().click();
        await quick('apply').click();
        await body.press('Enter');
        await page.locator('#wa-error').filter({hasText:'Completá'}).waitFor();
        assert.equal(replies,0,'La selección nunca envía un mensaje');
        await body.fill('Hola mundo'); await body.evaluate(el=>el.setSelectionRange(5,10));
        await toggle.click(); assert.equal(await toggle.getAttribute('aria-expanded'),'true');
        await page.locator('#wa-emoji-search').fill('pulgar arriba'); await choose('👍');
        assert.equal(await body.inputValue(),'Hola 👍'); assert.equal(await picker.isVisible(),false);
        assert.equal(await body.evaluate(el=>el.selectionStart),7); assert.equal(replies,0,'Insertar no debe enviar automáticamente.');
        await body.fill('Hola !'); await body.evaluate(el=>el.setSelectionRange(5,5)); await toggle.click();
        await page.locator('#wa-emoji-search').fill('operadora'); await choose('👩‍💻');
        assert.equal(await body.inputValue(),'Hola 👩‍💻!'); assert.equal(await body.evaluate(el=>el.selectionStart),5+'👩‍💻'.length);
        await body.fill('Listo '); await toggle.click(); await page.locator('#wa-emoji-search').fill('confirmado');
        await page.locator('#wa-emoji-search').press('Enter'); assert.equal(replies,0);
        await page.locator('#wa-emoji-search').press('ArrowDown'); await page.keyboard.press('Enter');
        assert.equal(await body.inputValue(),'Listo ✅');
        await toggle.click(); await page.locator('#wa-emoji-search').fill('sin_resultados_123');
        assert.equal(await page.locator('#wa-emoji-grid button').count(),0); await page.keyboard.press('Escape');
        assert.equal(await picker.isVisible(),false); assert.equal(await toggle.evaluate(el=>document.activeElement===el),true);
        await body.fill('x'.repeat(4096)); await toggle.click(); await page.locator('#wa-emoji-search').fill('corazón rojo'); await choose('❤️');
        assert.equal((await body.inputValue()).length,4096); assert.match(await page.locator('#wa-emoji-status').innerText(),/límite/);
        await page.locator('#wa-emoji-close').click();
        await body.evaluate(el=>el.setSelectionRange(4094,4096)); await toggle.click(); await page.locator('#wa-emoji-search').fill('pulgar arriba'); await choose('👍');
        assert.equal((await body.inputValue()).length,4096); assert.ok((await body.inputValue()).endsWith('👍'));
        await page.locator('#wa-file').setInputFiles({name:'muestra.pdf',mimeType:'application/pdf',buffer:pdfBytes()});
        assert.equal(await body.getAttribute('maxlength'),'1024'); await body.fill('x'.repeat(1024));
        await toggle.click(); await page.locator('#wa-emoji-search').fill('sonrisa amable'); await choose('😊');
        assert.equal((await body.inputValue()).length,1024); assert.match(await page.locator('#wa-emoji-status').innerText(),/límite/);
        await page.locator('#wa-emoji-close').click(); await page.locator('#wa-remove-file').click(); await body.fill('');
        const pdf=page.locator('a.wa-media-link').filter({hasText:'PDF'});
        await pdf.click(); await page.waitForFunction(()=>document.getElementById('wa-pdf-canvas').dataset.ready==='true');
        assert.equal(await page.locator('#wa-media-title').innerText(),'comprobante.pdf');
        assert.equal(await page.locator('#wa-media-dialog').evaluate(d=>d.open),true);
        assert.equal(await page.locator('#wa-pdf-viewer').isVisible(),true);
        assert.match(await page.locator('#wa-media-download').getAttribute('href'),/download=1/);
        assert.equal(replies,0); assert.equal(uploads,0); assert.equal(activeDownloads,0);
        assert.equal(await page.locator('#wa-pdf-page').innerText(),'Página 1 de 2');
        assert.ok(await page.locator('#wa-pdf-canvas').evaluate(canvas=>{
            const pixels=canvas.getContext('2d').getImageData(0,0,canvas.width,canvas.height).data;
            let dark=0; for(let i=0;i<pixels.length;i+=4) if(pixels[i]<100 && pixels[i+1]<100 && pixels[i+2]<100 && pixels[i+3]>0) dark++;
            return dark>100;
        }),'El PDF tiene que dibujar contenido real, no solo abrir el modal.');
        const width=await page.locator('#wa-pdf-canvas').evaluate(canvas=>canvas.width);
        await page.locator('#wa-pdf-plus').click(); await page.waitForFunction(()=>document.getElementById('wa-pdf-canvas').dataset.ready==='true');
        assert.ok(await page.locator('#wa-pdf-canvas').evaluate(canvas=>canvas.width)>width);
        await page.locator('#wa-pdf-minus').click(); await page.waitForFunction(()=>document.getElementById('wa-pdf-canvas').dataset.ready==='true');
        await page.locator('#wa-pdf-next').click(); await page.waitForFunction(()=>document.getElementById('wa-pdf-canvas').dataset.ready==='true');
        assert.equal(await page.locator('#wa-pdf-page').innerText(),'Página 2 de 2');
        await page.locator('#wa-pdf-prev').click(); await page.waitForFunction(()=>document.getElementById('wa-pdf-canvas').dataset.ready==='true');
        const downloaded=page.waitForEvent('download'); await page.locator('#wa-media-download').click();
        assert.equal((await downloaded).suggestedFilename(),'comprobante.pdf'); assert.equal(activeDownloads,1);
        await page.screenshot({path:path.join(os.tmpdir(),'sendmails-inbox-pdf-desktop.png'),fullPage:true});
        await page.locator('#wa-media-close').click();
        assert.equal(await page.locator('#wa-pdf-canvas').evaluate(canvas=>canvas.width),0);
        assert.equal(await pdf.evaluate(el=>document.activeElement===el),true,'No devolvió el foco al documento.');
        await page.locator('.wa-message-image').click();
        await page.waitForFunction(()=>document.getElementById('wa-media-image').getAttribute('src')?.startsWith('blob:'));
        assert.equal(await page.locator('#wa-media-image').isVisible(),true);
        await page.keyboard.press('Escape'); assert.equal(await page.locator('#wa-media-dialog').evaluate(d=>d.open),false);
        deny=true; await pdf.click(); await page.getByText('No tienes acceso a esta conversación.').waitFor();
        assert.equal(await page.locator('#wa-pdf-viewer').isVisible(),false); await page.locator('#wa-media-close').click();
        deny=false; slow=true; await pdf.click(); await page.locator('#wa-media-close').click();
        await page.waitForTimeout(450); assert.equal(await page.locator('#wa-pdf-canvas').evaluate(canvas=>canvas.width),0); slow=false;
        badPdf=true; await pdf.click(); await page.getByText('No se pudo leer el PDF. Usá Descargar para revisar el archivo.').waitFor();
        await page.locator('#wa-media-close').click(); badPdf=false;
        await page.setViewportSize({width:390,height:844});
        assert.ok(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth+1));
        await toggle.click();
        assert.ok(await picker.evaluate(el=>{const r=el.getBoundingClientRect();return r.left>=0 && r.right<=innerWidth+1 && r.top>=0 && r.bottom<=innerHeight+1;}),'Selector visible dentro de la pantalla móvil.');
        await page.screenshot({path:path.join(os.tmpdir(),'sendmails-inbox-emoji-mobile.png'),fullPage:true});
        await page.locator('#wa-emoji-close').click();
        await pdf.click(); await page.waitForFunction(()=>document.getElementById('wa-pdf-canvas').dataset.ready==='true');
        assert.ok(await page.locator('#wa-media-dialog').evaluate(d=>d.getBoundingClientRect().width<=innerWidth));
        await page.screenshot({path:path.join(os.tmpdir(),'sendmails-inbox-pdf-mobile.png'),fullPage:true});
        await page.locator('#wa-media-close').click();
        await page.locator('#wa-body').fill('Respuesta de prueba');
        await page.locator('#wa-body').press('Shift+Enter'); assert.match(await page.locator('#wa-body').inputValue(),/\n/);
        await toggle.click(); await page.locator('#wa-emoji-search').fill('sonrisa amable'); await choose('😊');
        await page.locator('#wa-body').press('Enter'); await page.waitForFunction(()=>document.getElementById('wa-body').value==='');
        assert.equal(replies,1);
        assert.equal(replyBodies[0],'Respuesta de prueba\n😊','El emoji no viajó en el texto enviado al servidor.');
        assert.deepEqual(errors,[]);
        assert.ok(mediaCalls>=5);
        console.log('INBOX BROWSER OK: PDF e imagen en modal, permisos denegados, cancelación, limpieza de Blob, foco, Escape, móvil, fechas y teclado. API simulada.');
    } finally {await browser.close();}
})().catch(e=>{console.error(e);process.exit(1);});
