(() => {
    const root=document.querySelector('#constructor');
    if (!root) return;
    const $=s=>root.querySelector(s), data=JSON.parse($('#flow-data').textContent);
    const graph=data.graph, nodes=graph.nodes, board=$('#bf-board'), inspector=$('#bf-inspector');
    let selected='root', dirty=false, busy=false, drag;
    const note=(text,error=false)=>{ const n=$('.bf-notice'); n.textContent=text; n.classList.toggle('bf-error',error); };
    const el=(tag,text='',className='')=>{const n=document.createElement(tag); n.textContent=text;n.className=className;return n;};
    const button=(label,fn)=>{const b=el('button',label);b.type='button';b.onclick=fn;return b;};
    const label=id=>nodes[id] ? [nodes[id].icon,nodes[id].name].filter(Boolean).join(' ') : 'Sin conectar';
    const uid=()=> 'b'+crypto.randomUUID().replaceAll('-','').slice(0,16);
    const changed=()=>{
        dirty=true;
        const pub=$('[data-op=publish]'); if(pub) pub.disabled=true;
        note('Cambios sin guardar · Podés probarlos antes de guardar.');
    };
    const links=n=>['menu','buttons'].includes(n.type)?n.links||[]:
        ['message','input','query','condition'].includes(n.type)?[{key:n.type==='condition'?'Sí':'→',to:n.next},...(n.type==='condition'?[{key:'No',to:n.otherwise}]:[])]:[];
    const destinations=()=>Object.fromEntries([['','Elegir destino…'],...Object.keys(nodes).map(id=>[id,label(id)+(nodes[id].active===false?' · inactivo':'')])]);
    function options(select,values,value) {
        select.replaceChildren(...Object.entries(values).map(([id,text])=>new Option(text,id)));
        select.value=value??'';
    }
    function field(parent,title,obj,key,values=null,refresh=false) {
        const wrap=el('label',title), input=el(values && typeof values==='object'?'select':values==='area'?'textarea':'input');
        input.setAttribute('aria-label',title);
        if (input.tagName==='SELECT') options(input,values,obj[key]);
        else if(values==='check'){input.type='checkbox';input.checked=obj[key]!==false;}
        else {input.value=obj[key]??'';input.maxLength=key==='icon'?8:key==='name'?80:800;}
        input.addEventListener('input',()=>{
            obj[key]=values==='check'?input.checked:input.value; changed();
            if(refresh) render(); else if(parent!==$('#bf-texts')) draw();
        });
        wrap.append(input);parent.append(wrap);return input;
    }
    function draw() {
        board.replaceChildren();
        const depths={root:0},queue=['root'],levels={},positions={};
        for(const id of queue) for(const edge of links(nodes[id])) {
            if(nodes[edge.to] && !Object.hasOwn(depths,edge.to)) {depths[edge.to]=depths[id]+1;queue.push(edge.to);}
        }
        let width=0,height=0;
        for(const id of [...queue,...Object.keys(nodes).filter(k=>!queue.includes(k))]) {
            const n=nodes[id],depth=depths[id]??0;
            const y=levels[depth]||24;
            levels[depth]=y+114;
            const pos=positions[id]={x:n.x??(24+depth*286),y:n.y??y};
            width=Math.max(width,pos.x+246);height=Math.max(height,pos.y+114);
        }
        board.style.width=width+'px';board.style.height=height+'px';
        const svg=document.createElementNS('http://www.w3.org/2000/svg','svg');
        svg.setAttribute('width',width);svg.setAttribute('height',height);board.append(svg);
        for(const [id,n] of Object.entries(nodes)){
            const {x,y}=positions[id];
            const edges=links(n);
            edges.forEach(({to},i)=>{
                if(!positions[to]) return;
                const dest=positions[to],start=x+210,top=y+16+(i+1)*60/(edges.length+1);
                const path=document.createElementNS(svg.namespaceURI,'path');
                const back=dest.x<=x;
                path.setAttribute('d',back?
                    'M '+(x+100)+' '+(y+90)+' C '+(x+120)+' '+(y+117)+' '+(dest.x-10)+' '+(dest.y+102)+' '+(dest.x+30)+' '+(dest.y+90):
                    'M '+start+' '+top+' C '+(start+42)+' '+top+' '+(dest.x-42)+' '+(dest.y+45)+' '+dest.x+' '+(dest.y+45));
                if(id===selected||to===selected) path.classList.add('bf-hot');
                svg.append(path);
            });
            const card=el('button','','bf-node');card.type='button';card.dataset.id=id;
            card.style.left=x+'px';card.style.top=y+'px';card.classList.toggle('bf-off',n.active===false);
            card.setAttribute('aria-pressed',String(id===selected));
            const head=el('span',(data.editable?'⠿  ':'')+data.types[n.type]+(n.active===false?' · Inactivo':''));
            card.append(head,el('strong',label(id)),el('small',edges.length?edges.length+' conexiones':data.actions[n.action]||'Fin de rama'));
            card.onclick=()=>{selected=id;render();};
            if(data.editable)head.onpointerdown=e=>{
                if(e.button!==0)return;
                drag={id,x,y,startX:e.clientX,startY:e.clientY,card};e.preventDefault();
            };
            board.append(card);
        }
        options($('#bf-focus'),Object.fromEntries(Object.keys(nodes).map(id=>[id,label(id)])),selected);
    }
    window.addEventListener('pointermove',e=>{
        if(!drag)return;
        const n=nodes[drag.id];
        n.x=Math.max(8,Math.round(drag.x+e.clientX-drag.startX));
        n.y=Math.max(8,Math.round(drag.y+e.clientY-drag.startY));
        drag.card.style.left=n.x+'px';drag.card.style.top=n.y+'px';changed();
    });
    const stop=()=>{if(drag){selected=drag.id;drag=null;render();}};
    window.addEventListener('pointerup',stop);window.addEventListener('pointercancel',stop);
    function reveal(id) {
        selected=id;render();
        const card=board.querySelector('[data-id="'+id+'"]');
        card?.scrollIntoView({block:'nearest',inline:'nearest'});
    }
    function render(){
        draw();inspector.replaceChildren();
        const n=nodes[selected], main=selected==='root';
        inspector.append(el('strong',main?'Inicio · después de validar DNI o CUIT y elegir servicio':'Editar bloque'));
        field(inspector,'Nombre',n,'name');
        if(!main){
            field(inspector,'Ícono',n,'icon');
            field(inspector,'Activo',n,'active','check',true);
            field(inspector,'Tipo',n,'type',data.types,true);
        }
        if(!['condition','query','action'].includes(n.type)){
            const text=field(inspector,'Mensaje',n,'text','area');
            const vars=el('div','','bf-vars');
            for(const v of new Set([...data.vars,...Object.values(nodes).filter(n=>n.type==='input' && n.key).map(n=>'dato_'+n.key)]))vars.append(button(v,()=>{
                text.setRangeText('{{'+v+'}}',text.selectionStart,text.selectionEnd,'end');
                text.dispatchEvent(new Event('input'));text.focus();
            }));
            inspector.append(vars);
        }
        if(['menu','buttons'].includes(n.type)){
            n.links??=[];
            inspector.append(el('small','Cada opción toma el nombre e ícono del destino. 9 deriva y 0 finaliza.'));
            n.links.forEach((edge,i)=>{
                const row=el('div','','bf-edge');
                const key=field(row,'Nº',edge,'key');key.maxLength=1;
                field(row,'Destino',edge,'to',destinations(),true);
                const up=button('↑',()=>{if(i){n.links.splice(i-1,0,...n.links.splice(i,1));changed();render();}});
                up.title='Subir opción';
                const remove=button('×',()=>{n.links.splice(i,1);changed();render();});remove.title='Desconectar';
                row.append(up,remove);inspector.append(row);
                if(nodes[edge.to] && !['9','0'].includes(edge.key)){
                    const wrap=button('Insertar submenú',()=>{
                        const id=uid();
                        nodes[id]={type:'menu',name:'Nuevo submenú',text:'¿Qué querés consultar?',links:[{key:'1',to:edge.to}]};
                        edge.to=id; changed();reveal(id);
                    });
                    wrap.className='bf-wrap';row.append(wrap);
                }
            });
            if(n.links.length<(n.type==='buttons'?3:10))inspector.append(button('＋ Conectar opción',()=>{
                n.links.push({key:[...'1234567890'].find(k=>!n.links.some(l=>l.key===k))||'',to:''});changed();render();
            }));
        }
        if(n.type==='input'){
            field(inspector,'Campo para la respuesta',n,'key');
            inspector.append(el('small','Usá {{respuesta}} en el siguiente bloque. Nunca pidas claves ni datos de tarjetas.'));
        }
        if(n.type==='condition'){
            field(inspector,'Condición',n,'rule',{'':'Elegir…',...data.rules},true);
            if(n.rule==='equals')field(inspector,'Valor esperado',n,'value');
            field(inspector,'Si se cumple',n,'next',destinations(),true);
            field(inspector,'Si no se cumple',n,'otherwise',destinations(),true);
        }
        if(n.type==='query') inspector.append(el('small','Consulta la cuenta de la línea verificada y carga las variables de deuda y convenios. Ante inconsistencias deriva a revisión.'));
        if(['query','message','input'].includes(n.type))field(inspector,n.type==='message'?'Al pulsar Continuar':'Siguiente bloque',n,'next',destinations(),true);
        if(n.type==='action')field(inspector,'Función',n,'action',{'':'Elegir…',...data.actions});
        if(!main)inspector.append(button('Eliminar bloque',()=>{
            if(!confirm('¿Quitar el bloque y sus conexiones de esta edición?'))return;
            delete nodes[selected];
            for(const node of Object.values(nodes)){
                if(node.links)node.links=node.links.filter(e=>e.to!==selected);
                for(const k of ['next','otherwise'])if(node[k]===selected)node[k]='';
            }
            changed();reveal('root');
        }));
    }
    $('#bf-focus').onchange=e=>reveal(e.target.value);
    root.querySelectorAll('[data-tab]').forEach(b=>b.onclick=()=>{
        root.querySelectorAll('[data-tab]').forEach(t=>{
            $('#bf-'+t.dataset.tab).hidden=t!==b;t.setAttribute('aria-pressed',String(t===b));
        });
    });
    root.querySelector('[data-tab=map]').click();
    root.querySelectorAll('[data-do]').forEach(b=>b.onclick=()=>{
        if(b.dataset.do==='arrange'){
            Object.values(nodes).forEach(n=>{delete n.x;delete n.y;});changed();reveal(selected);return;
        }
        let id=uid();
        if(b.dataset.do==='clone'){
            const copies=new Map();
            function duplicate(k){
                if(!nodes[k] || (k==='root' && selected!=='root'))return k;
                if(copies.has(k))return copies.get(k);
                const nid=uid(),copy=structuredClone(nodes[k]);copies.set(k,nid);nodes[nid]=copy;
                delete copy.x;delete copy.y;
                for(const edge of copy.links||[])edge.to=duplicate(edge.to);
                for(const key of ['next','otherwise'])if(copy[key])copy[key]=duplicate(copy[key]);
                return nid;
            }
            id=duplicate(selected);nodes[id].name='Copia '+nodes[id].name;
        }else{
            const type=$('#bf-type').value;
            nodes[id]={name:data.types[type],type,text:'',links:[],next:'root',otherwise:'root',key:'consulta',rule:'debt',action:'debt'};
        }
        changed();reveal(id);note('Bloque nuevo. Para conectarlo, seleccioná el menú de origen y elegí el destino.');
    });
    const names={document:'Ingreso · DNI o CUIT',documentLength:'Cantidad de dígitos · {{digitos}}',documentFormat:'Formato de DNI o CUIT',cuitCheck:'Dígito verificador del CUIT',invalidDocument:'Celular sin autorización',searchService:'Buscar por domicilio o línea',addresses:'Selección de domicilio',openAddresses:'Botón de domicilios',openServices:'Botón de servicios',noService:'Sin coincidencias',continue:'Continuar',lines:'Selección de servicio',paid:'Historial',noPayments:'Sin pagos',noDebt:'Sin deuda',noPlan:'Sin convenio',proof:'Comprobante',payment:'Informar pago',pdf:'Listado de facturas',summary:'Resumen de deuda',invoice:'Factura',plan:'Convenio',quota:'Cuota',balance:'Saldo del convenio',download:'Descarga',back:'Menú',more:'Más',request:'Solicitud de convenio',open:'Abrir lista',close:'Despedida'};
    $('#bf-texts').append(el('small','Conservá las variables de cada texto. Los botones admiten hasta 20 caracteres.'));
    for(const [key,title] of Object.entries(names))field($('#bf-texts'),title,graph.texts,key,['summary','invoice','plan','quota','balance','close','pdf','proof','noDebt'].includes(key)?'area':null);
    window.addEventListener('beforeunload',e=>{if(dirty){e.preventDefault();e.returnValue='';}});
    root.querySelectorAll('[data-op]').forEach(b=>b.onclick=async()=>{
        if(busy)return;
        const op=b.dataset.op;
        if(op==='publish' && (dirty||!confirm('¿Publicar la versión guardada en esta sucursal? Las conversaciones automáticas se reiniciarán en la próxima interacción.')))return;
        if(['copy','restore'].includes(op) && !confirm('¿Crear un borrador nuevo y descartar cambios sin guardar?'))return;
        const body=new FormData($('#flow-auth'));
        body.set('action','flow');body.set('operation',op);body.set('revision',data.revision);
        body.set('origin',b.dataset.id||(op==='copy'?$('#bf-source').value:''));
        if(['validate','preview','draft'].includes(op))body.set('graph',JSON.stringify(graph));
        const target=op==='preview'?window.open('about:blank','_blank'):null;
        if(target)target.opener=null;
        busy=true;root.inert=true;
        try{
            const res=await fetch('whatsapp_bot.php',{method:'POST',body});
            const result=await res.json();
            if(!result.ok)throw new Error(result.error);
            if(op==='preview'){
                const url='whatsapp_bot.php?preview=1#simulador';
                if(target)target.location.href=url;
                else note('Habilitá las ventanas emergentes para abrir la prueba.',true);
            }else if(op==='validate') note('Flujo válido. Podés probarlo en el simulador.');
            else {dirty=false;location.replace('whatsapp_bot.php?version='+result.revision+'#constructor');}
        }catch(e){target?.close();note(e instanceof SyntaxError?'Revisá tu sesión y permisos.':e.message,true);}
        finally{busy=false;root.inert=false;}
    });
    render();
})();
