(() => {
    'use strict';
    const container=document.getElementById('wa-template-notices');
    if(!container) return;
    let busy=false, stopped=false, rendered='';
    async function refresh(action='poll',extra={}) {
        if(busy || stopped || document.hidden) return;
        busy=true;
        const editId=document.getElementById('whatsapp_edit_id')?.value || '';
        try {
            const response=await fetch('whatsapp_template_status.php',{method:'POST',headers:{'Content-Type':'application/json',Accept:'application/json'},
                body:JSON.stringify({action,csrf_token:container.dataset.csrf,branch_id:Number(container.dataset.branch),edit_id:editId,...extra})});
            if(response.redirected || [401,403,409,419].includes(response.status)) { stopped=true; container.replaceChildren(); container.hidden=true; return; }
            if(!response.ok) return;
            const data=await response.json(); if(!data.ok) return;
            if(data.meta_edit && editId===document.getElementById('whatsapp_edit_id')?.value)
                document.dispatchEvent(new CustomEvent('wa-template-status',{detail:data.meta_edit}));
            const signature=JSON.stringify(data.notices);
            if(signature!==rendered) {
                rendered=signature; container.replaceChildren();
                for(const item of data.notices || []) {
                    const card=document.createElement('div'), text=document.createElement('span'), link=document.createElement('a'), close=document.createElement('button');
                    card.className='alert '+(item.status==='approved'?'success':'error');
                    text.textContent='La plantilla «'+item.name+'» fue '+(item.status==='approved'?'aprobada':'rechazada')+' por Meta. '+item.detail+' ';
                    link.href='send.php'; link.textContent='Continuar un borrador'; link.className='btn small secondary';
                    close.type='button'; close.className='btn small secondary'; close.textContent='Descartar aviso';
                    close.addEventListener('click',()=>refresh('dismiss',{id:item.id,version:Number(item.notice_version)}));
                    card.append(text,link,close); container.append(card);
                }
                container.hidden=!container.childElementCount;
            }
        } catch (_) { /* El próximo ciclo reintenta; no se modifica ni se confirma la campaña. */ }
        finally { busy=false; }
    }
    refresh();
    setInterval(()=>refresh(),30000);
    window.addEventListener('focus',()=>refresh());
    document.addEventListener('visibilitychange',()=>{ if(!document.hidden) refresh(); });
    document.addEventListener('wa-template-submitted',()=>refresh());
})();
