const assert = require('node:assert/strict');
const crypto = require('node:crypto');
assert.match(process.env.SENDMAILS_TEST_DATABASE || '', /^SendMails_Agility_Test_[a-f0-9]{12}$/);
const url = 'http://127.0.0.1:8794/whatsapp_bot.php';
(async () => {
    const initial = await fetch(url);
    const html = await initial.text();
    assert.ok(html.includes('Simulador'),html.slice(0,350));
    const cookie = initial.headers.get('set-cookie').split(';')[0];
    const csrf_token = /name="csrf_token" value="([^"]+)"/.exec(html)[1];
    const form = async (values) => {
        const r = await fetch(url,{method:'POST',redirect:'manual',headers:{cookie},
            body:new URLSearchParams({csrf_token,branch:'1',...values})});
        assert.equal(r.status,302,(await r.text()).slice(0,200));
        return (await fetch(url,{headers:{cookie}})).text();
    };
    assert.match(await form({action:'save',mode:'pilot',pilot:'5491112345678',order:'1234567890',timeout:'15',welcome:'Hola',handoff:'Asesor'}),/· Piloto/);
    assert.match(await form({action:'simulate',input:'30-712345677-1'}),/12 dígitos/);
    await form({action:'simulate',input:'123456'});
    assert.match(await form({action:'simulate',input:'1'}),/195,00/);
    const choose=choice=>form({action:'simulate',choice});
    assert.match(await choose('MENÚ'),/class="sim-list"/);
    assert.match(await choose('facturas'),/Elegí por número/);
    assert.match(await choose('ÚLTIMA'),/Factura_0001\.pdf/);
    await choose('MENÚ');
    assert.match(await choose('0'),/Finalizamos la atención/);
    assert.doesNotMatch(await form({action:'reset'}),/Factura_0001\.pdf/);
    await choose('654321');
    assert.match(await choose('1'),/Sin importes pendientes/);
    const branch=url+'?source=branch';
    const request=values=>fetch(branch,{method:'POST',headers:{cookie},
        body:new URLSearchParams({csrf_token,branch:'1',action:'simulate',...values})});
    const ask=async input=>(await request({input})).text();
    assert.equal((await request({action:'save'})).status,403);
    assert.equal((await request({branch:'2'})).status,409);
    assert.match(await ask('30.123.456'),/San Martin/);
    assert.match(await ask('1'),/class="sim-list"/);
    const debt=await ask('1');
    assert.match(debt,/195,00/);
    assert.match(debt,/class="sim-invoice"[^]*Factura A[^]*Descargar factura A ↓/);
    assert.match(debt,/Convenio 1[^]*sim-quota sim-late[^]*Cuota 1\/1[^]*Vencida[^]*Saldo pendiente[^]*85,00/);
    assert.doesNotMatch(debt,/Descargar factura B ↓/);
    const direct=/name="download" value="([a-f0-9]+)"/.exec(debt)?.[1];
    assert.ok(direct);
    assert.match(debt,/data-view="native"/);
    assert.match(debt,/sim-native[^]*Resumen de tu cuenta[^]*Descargar PDF/);
    assert.match(await ask(direct),/Descargar factura A ↓/);
    assert.equal((await request({download:direct})).status,502,'Acceso directo al portal ausente en fixture');
    await ask('MENÚ');
    await ask('5');
    assert.match(await ask('CONVENIOS'),/Tus convenios vigentes[^]*Convenio 1[^]*Cuota 1\/1[^]*Saldo pendiente[^]*85,00/);
    await ask('MENÚ');
    await ask('facturas');
    const files=await ask('ÚLTIMA');
    assert.match(files,/Descargar factura [ABC] ↓/);
    const ticket=Array.from(files.matchAll(/name="download" value="([a-f0-9]+)"/g)).at(-1)?.[1];
    assert.notEqual(ticket,direct);
    assert.ok(ticket,'Factura seleccionada');
    assert.equal((await request({download:'invalid'})).status,403);
    assert.equal((await request({download:ticket})).status,502,'Portal ausente en fixture');
    await request({action:'reset'});
    assert.equal((await request({download:ticket})).status,403);
    const payload=JSON.stringify({entry:[{id:'smoke-waba',changes:[{value:{metadata:{phone_number_id:'smoke-phone'},
        messages:[{id:'fixture-1',timestamp:Math.floor(Date.now()/1000),from:'5491112345678',type:'text',text:{body:'Hola'}}]}}]}]});
    const hook=(signature)=>fetch(url.replace('bot.php','webhook.php'),{method:'POST',body:payload,headers:{'X-Hub-Signature-256':'sha256='+signature}});
    assert.equal((await hook('bad')).status,403);
    const sig=crypto.createHmac('sha256','smoke-secret').update(payload).digest('hex');
    for(let i=0;i<2;i++) assert.equal(await (await hook(sig)).text(),'EVENT_RECEIVED');
    const summary=await (await fetch(url,{headers:{cookie}})).text();
    assert.match(summary,/<b>0<\/b>En cola/);
    assert.match(summary,/<b>1<\/b>Respuestas/);
    const quick=async(query,values)=>{
        const endpoint=url.replace('bot.php','inbox_api.php')+'?branch=1&'+query;
        return fetch(endpoint,{headers:{cookie},...(values?{method:'POST',body:new URLSearchParams(values)}:{})});
    };
    const library=await (await quick('action=quick&manage=1')).json();
    assert.equal(library.rows?.length,13,JSON.stringify(library.error));
    library.rows[0].text='¡Gracias, {{nombre}}! 😊';
    library.rows[1].enabled=false;
    const update={rows:JSON.stringify(library.rows),revision:library.revision};
    assert.equal((await quick('action=quick_save',update)).status,403);
    const saved=await quick('action=quick_save',{...update,csrf_token});
    assert.equal(saved.status,200,await saved.text());
    const available=await (await quick('action=quick&phone=5491112345678')).json();
    assert.equal(available.rows?.length,12,JSON.stringify(available.error));
    assert.equal(available.rows[0].text,library.rows[0].text);
    assert.equal((await quick('action=quick&phone=123456789')).status,422);
    const builder=JSON.parse(/id="flow-data">([^<]+)/.exec(html)[1]);
    const graph=builder.graph;
    graph.nodes.root.text='¡Hola {{nombre}}! Probando {{linea}}';
    const op=async(operation,revision=0,origin=0)=>fetch(url,{method:'POST',headers:{cookie},
        body:new URLSearchParams({csrf_token,branch:'1',action:'flow',operation,revision,origin,graph:JSON.stringify(graph)})});
    const draft=await (await op('draft')).json();
    assert.ok(draft.ok,JSON.stringify(draft));
    assert.equal((await op('publish',0)).status,422);
    assert.equal((await op('copy',draft.revision,987654)).status,422);
    assert.ok((await (await op('preview')).json()).ok);
    const simulate=async target=>(await fetch(target,{method:'POST',headers:{cookie},
        body:new URLSearchParams({csrf_token,branch:'1',action:'simulate',input:'123456'})})).text();
    assert.match(await simulate(url+'?preview=1'),/¡Hola Alex! Probando 123456/);
    assert.doesNotMatch(await simulate(url),/¡Hola Alex! Probando 123456/);
    const published=await (await op('publish',draft.revision)).json();
    assert.ok(published.ok,JSON.stringify(published));
    assert.match(await simulate(url),/¡Hola Alex! Probando 123456/);
    assert.equal((await op('restore',published.revision,draft.revision)).status,200);
    const autoSettings={action:'save',mode:'off',order:'1234567890',timeout:'15',welcome:'Hola',handoff:'Asesor',
        autoSettings:'1',autoGreeting:'1',autoAudio:'1',greetingHours:'24',hours:'de 8 a 16',
        greetingText:'¡Hola!\nAtención {{horario}}.\n¿En qué puedo ayudarte?',audioText:'Solo texto, gracias.'};
    const configPage=await form(autoSettings);
    assert.match(configPage,/Solo texto, gracias/);
    const autoPhone='5491123456789';
    const incoming=async(id,type,body)=>{
        const data=JSON.parse(payload);
        data.entry[0].changes[0].value.messages=[{id,from:autoPhone,type,timestamp:Math.floor(Date.now()/1000),
            [type]:type==='audio'?{id:'fake-voice',voice:true}:{body}}];
        const raw=JSON.stringify(data);
        const digest=crypto.createHmac('sha256','smoke-secret').update(raw).digest('hex');
        const response=await fetch(url.replace('bot.php','webhook.php'),{method:'POST',body:raw,
            headers:{'X-Hub-Signature-256':'sha256='+digest}});
        assert.equal(await response.text(),'EVENT_RECEIVED');
    };
    await incoming('auto-hello','text','Buen día');
    await incoming('auto-hello','text','Buen día');
    await incoming('auto-next','text','Consulta');
    await incoming('auto-voice','audio');
    await incoming('auto-voice','audio');
    const readAuto=async()=> (await quick('action=thread&quick=1&phone='+autoPhone)).json();
    const history=await readAuto();
    assert.deepEqual(history.outgoing?.map(row=>row.body),['Solo texto, gracias.','¡Hola!\nAtención de 8 a 16.\n¿En qué puedo ayudarte?']);
    assert.ok(history.outgoing.every(row=>row.author==='Respuesta automática'));
    await form({...autoSettings,greetingHours:'0'});
    await incoming('auto-stop','text','STOP');
    assert.equal((await readAuto()).outgoing.length,2);
    console.log('BOT HTTP OK · configuración, simulación, firma y reintentos');
})().catch(e=>{console.error(e);process.exitCode=1;});
