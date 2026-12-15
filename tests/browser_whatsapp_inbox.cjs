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
        const png=Buffer.from('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAusB9Wl6SAAAAABJRU5ErkJggg==','base64');
        const now=new Date();
        const date=offset=>{const d=new Date(now);d.setDate(d.getDate()+offset);return d.getFullYear()+'-'+String(d.getMonth()+1).padStart(2,'0')+'-'+String(d.getDate()).padStart(2,'0');};
        const mediaUrl=id=>'whatsapp_inbox_api.php?action=media&branch=1&phone=5491100000010&event='+id;
        let incoming=[
            {id:'3',created_at:date(0)+' 10:02:00',body:'Comprobante recibido',attachment_name:'comprobante.pdf',attachment_type:'document',attachment_mime:'application/pdf',attachment_url:mediaUrl(3)},
            {id:'2',created_at:date(-1)+' 19:01:00',body:'Imagen de prueba',attachment_name:'Imagen recibida',attachment_type:'image',attachment_url:mediaUrl(2)},
            {id:'1',created_at:date(-1)+' 19:00:00',body:'Hola, envío el comprobante.'},
        ];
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
                if (action==='list') return route.fulfill({json:[{branch_id:1,phone:'5491100000010',branch_name:'Olavarría',clients:[{oid:1,name:'Ana Pérez'}],unread:1}]});
                if (action==='thread') return route.fulfill({json:{state:{is_closed:0,owner_id:7,owner_name:'Operador',can_reply:true},assignees:[],incoming,outgoing:[{id:'4',body:'Gracias, lo revisamos.',author:'Operador',created_at:date(0)+' 10:03:00'}],more:false}});
                if (action==='reply') replies++;
                if (route.request().postData()?.includes('filename=')) uploads++;
                return route.fulfill({json:{ok:true}});
            }
            return route.fulfill({status:404,body:''});
        });
        await page.goto(base+'whatsapp_inbox.php');
        await page.locator('.wa-chat').click(); await page.locator('a.wa-media-link').filter({hasText:'PDF'}).waitFor();
        assert.equal(await page.locator('.wa-day').count(),2);
        assert.equal(await page.locator('.wa-day').last().innerText(),'Hoy');
        assert.equal(await page.locator('#wa-messages small').last().innerText(),'Operador · 10:03');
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
        await pdf.click(); await page.waitForFunction(()=>document.getElementById('wa-pdf-canvas').dataset.ready==='true');
        assert.ok(await page.locator('#wa-media-dialog').evaluate(d=>d.getBoundingClientRect().width<=innerWidth));
        await page.screenshot({path:path.join(os.tmpdir(),'sendmails-inbox-pdf-mobile.png'),fullPage:true});
        await page.locator('#wa-media-close').click();
        await page.locator('#wa-body').fill('Respuesta de prueba');
        await page.locator('#wa-body').press('Shift+Enter'); assert.match(await page.locator('#wa-body').inputValue(),/\n/);
        await page.locator('#wa-body').press('Enter'); await page.waitForFunction(()=>document.getElementById('wa-body').value==='');
        assert.equal(replies,1);
        assert.deepEqual(errors,[]);
        assert.ok(mediaCalls>=5);
        console.log('INBOX BROWSER OK: PDF e imagen en modal, permisos denegados, cancelación, limpieza de Blob, foco, Escape, móvil, fechas y teclado. API simulada.');
    } finally {await browser.close();}
})().catch(e=>{console.error(e);process.exit(1);});
