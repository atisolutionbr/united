(() => {
    const revisions=new WeakMap();
    const requests=new WeakMap();
    function details(node,item){
        node.replaceChildren();if(node.closest('[data-item-form]')){node.hidden=true;return;}if(!item)return;
        const dl=document.createElement('dl');dl.className='row mt-2';
        Object.entries({codDer:'Código',desDer:'Descrição',codBar:'Código de barras',codBa2:'Código de barras adicional',codRef:'Referência'}).forEach(([key,label])=>{
            const dt=document.createElement('dt'),dd=document.createElement('dd');dt.className='col-sm-5';dd.className='col-sm-7';dt.textContent=`${label} (${key})`;dd.textContent=item[key]!==''&&item[key]!=null?item[key]:(key==='codDer'?'Em branco no ERP':'Não informado');dl.append(dt,dd);
        });node.append(dl);
    }
    async function load(select,status,code,keys,form,original) {
        const revision=(revisions.get(select)||0)+1;revisions.set(select,revision);
        requests.get(select)?.abort();const controller=new AbortController();requests.set(select,controller);
        select.onchange=null;
        const retry=select.parentElement.querySelector('[data-derivation-retry]');if(retry)retry.hidden=true;
        select.replaceChildren(new Option(code?'Consultando derivações…':'Selecione um produto',''));
        select.disabled=true;
        let info=select.parentElement.querySelector('[data-derivation-details]');if(!info){info=document.createElement('div');info.dataset.derivationDetails='';status.after(info);}details(info,null);
        if(original?.parentElement)original.parentElement.hidden=!code;
        if(!code){if(original)original.value='';const owner=select.closest('[data-item-form]');if(owner){owner.dataset.derivationSelected='0';owner.dataset.derivationDetails='{}';owner.dataset.derivationState='choose';}status.textContent='Selecione um produto para consultar as derivações.';return;}
        const owner=select.closest('[data-item-form]');if(owner){owner.dataset.derivationState='loading';owner.dataset.derivationProduct=code;}
        status.textContent='Consultando derivações do produto…';
        const previous=original?.value||'';const wasSelected=owner?.dataset.derivationSelected==='1';if(owner){owner.dataset.derivationSelected='0';owner.dataset.derivationDetails='{}';}
        if(original){original.readOnly=true;original.hidden=true;}
        const timeout=setTimeout(()=>controller.abort(),85000);
        try {
            const url=new URL('/kflow/products/derivations',location.origin);url.searchParams.set('code',code);url.searchParams.set('form',form);
            Object.entries(keys||{}).forEach(([key,value])=>url.searchParams.set(`keys[${key}]`,String(value)));
            const response=await fetch(url,{headers:{Accept:'application/json'},signal:controller.signal});const result=await response.json();
            if(revisions.get(select)!==revision)return;
            if(!response.ok)throw new Error(result.error||'Derivações indisponíveis.');
            if(original?.parentElement)original.parentElement.hidden=!result.enabled||!(result.items||[]).length;
            select.hidden=!result.enabled;
            if(original){original.hidden=result.enabled;original.readOnly=false;}
            if(!result.enabled){status.textContent='Derivação desabilitada no vínculo.';if(owner)owner.dataset.derivationState='ready';return;}
            const options=result.items||[];select.replaceChildren();
            const missingSelection=wasSelected&&!options.some(item=>item.value===previous);
            if(options.length>1||missingSelection)select.append(new Option(missingSelection?'A derivação anterior não está disponível. Selecione novamente.':'Selecione a derivação','__choose__'));
            options.forEach(item=>select.append(new Option(`${item.value}${item.value?' · ':''}${item.label}`,item.value)));
            if(!options.length)select.append(new Option('',''));
            if((previous!==''||wasSelected)&&options.some(item=>item.value===previous))select.value=previous;
            select.disabled=options.length===0;
            if(original)original.value=select.value==='__choose__'?'':select.value;
            status.textContent=options.some(item=>item.value!==''||item.label!=='')?`${options.length} derivação(ões) vinculada(s) ao produto.`:'';
            const sync=()=>{const item=options.find(item=>item.value===select.value);details(info,item);if(owner){owner.dataset.derivationState=select.value==='__choose__'?'choose':'ready';owner.dataset.derivationSelected=item||!options.length?'1':'0';owner.dataset.derivationDetails=JSON.stringify(item||{});}if(original)original.value=item?.value||'';};
            const syncPrice=(selectionChanged=false)=>{
                sync();
                const item=options.find(entry=>entry.value===select.value);
                if(owner && !['requests','requisitions'].includes(owner.dataset.kind) && (selectionChanged || owner.dataset.averagePricePending==='1') && item?.average_price!==null && item?.average_price!==undefined && Number.isFinite(Number(item.average_price))){
                    const price=owner.elements.namedItem('estimated_unit_price');
                    if(price){price.value=String(item.average_price);price.title='Preço médio orientativo retornado pelo ERP. Pode ser alterado.';}
                    owner.dataset.averagePricePending='0';
                }
            };
            select.onchange=()=>syncPrice(true);syncPrice();
        } catch(error) {
            if(revisions.get(select)!==revision)return;
            const retry=select.parentElement.querySelector('[data-derivation-retry]');if(retry)retry.hidden=false;
            status.textContent=(error.name==='AbortError'?'A consulta demorou mais que o esperado.':error.message)+(owner?' Você pode salvar o item; a derivação será conferida antes do envio ao ERP.':'');select.replaceChildren(new Option('',''));if(owner)owner.dataset.derivationState='error';
        } finally {clearTimeout(timeout);}
    }
    function init(){
        document.querySelectorAll('[data-derivation-enable]:not([data-ready])').forEach(form=>{
            form.dataset.ready='1';const toggle=form.elements.namedItem('enabled'),status=form.querySelector('[data-derivation-enable-status]');
            toggle.addEventListener('change',async()=>{
                const selected=toggle.checked,body=new FormData(form);toggle.disabled=true;status.textContent='Salvando…';
                try {const response=await fetch(form.action,{method:'POST',body,headers:{Accept:'application/json'},signal:AbortSignal.timeout(15000)});const result=await response.json();if(!response.ok)throw new Error(result.error||'Não foi possível salvar.');toggle.checked=result.enabled;status.textContent=result.enabled?'Derivação habilitada.':'Derivação desabilitada.';}
                catch(error){toggle.checked=!selected;status.textContent=error.message+' Recarregue a página para conferir o estado salvo.';}
                finally{toggle.disabled=false;}
            });
        });
        document.querySelectorAll('[data-derivation-probe]:not([data-ready])').forEach(form=>{
            form.dataset.ready='1';form.addEventListener('submit',async event=>{
                event.preventDefault();const button=form.querySelector('button'),status=form.querySelector('[data-derivation-probe-status]'),list=form.querySelector('[data-derivation-probe-results]');
                button.disabled=true;status.textContent='Consultando derivações…';list.replaceChildren();
                try {const url=new URL(form.action);new FormData(form).forEach((value,key)=>url.searchParams.set(key,value));const response=await fetch(url,{headers:{Accept:'application/json'},signal:AbortSignal.timeout(65000)});const result=await response.json();if(!response.ok)throw new Error(result.error||'Não foi possível consultar.');
                    status.textContent=!result.enabled?'Derivação desabilitada. Habilite e salve o vínculo para consultar.':`${result.items.length} derivação(ões) encontrada(s).`;
                    (result.items||[]).forEach(item=>{const row=document.createElement('li');details(row,item);list.append(row);});
                }catch(error){status.textContent=error.message;}finally{button.disabled=false;}
            });
        });
        document.querySelectorAll('[data-derivation-toggle]:not([data-ready])').forEach(toggle=>{toggle.dataset.ready='1';toggle.addEventListener('change',()=>{document.querySelector('[data-derivation-config]').hidden=!toggle.checked;});});
        document.querySelectorAll('[data-product-derivation]:not([data-ready])').forEach(select=>{
            select.dataset.ready='1';const status=select.parentElement.querySelector('[data-product-derivation-status]');
            const first=document.querySelector('[data-product-select]');let product={};try{product=JSON.parse(first?.dataset.product||'{}');}catch{}
            void load(select,status,select.dataset.code,{family:product.CodFam||'',origin_code:product.CodOri||'',unit:product.UniMed||''},'products');
        });
        document.querySelectorAll('[data-item-form]:not([data-derivation-ready])').forEach(form=>{
            const original=form.elements.namedItem('derivation');if(!original)return;
            form.dataset.derivationReady='1';const select=document.createElement('select');select.className='form-select';const status=document.createElement('small');status.setAttribute('aria-live','polite');original.after(select,status);
            const refresh=()=>{
                if(form.elements.namedItem('type').value==='service'){revisions.set(select,(revisions.get(select)||0)+1);form.dataset.derivationState='ready';form.dataset.derivationSelected='0';form.dataset.derivationDetails='{}';return;}
                let keys={};try{keys=JSON.parse(form.dataset.derivationKeys||'{}');}catch{}
                const editor=document.querySelector('[data-document-editor]');
                void load(select,status,form.elements.namedItem('code').value.trim(),keys,editor.dataset.needMode==='1'?'product-needs':editor.dataset.kind,original);
            };
            form.elements.namedItem('estimated_unit_price')?.addEventListener('input',()=>{form.dataset.averagePricePending='0';});
            form.addEventListener('kflow:catalog-selected',event=>{if(event.detail.unit)form.elements.namedItem('unit').value=event.detail.unit;original.value='';form.dataset.averagePricePending='1';form.dataset.derivationSelected='0';refresh();});
            form.addEventListener('kflow:item-opened',()=>{form.dataset.averagePricePending='0';refresh();});form.elements.namedItem('code').addEventListener('change',()=>{form.dataset.derivationKeys='{}';form.dataset.averagePricePending='1';form.dataset.derivationSelected='0';original.value='';refresh();});form.elements.namedItem('type').addEventListener('change',refresh);
            const retry=document.createElement('button');retry.type='button';retry.hidden=true;retry.dataset.derivationRetry='';retry.className='btn btn-sm btn-outline-primary mt-2';retry.textContent='Consultar derivações novamente';status.after(retry);retry.addEventListener('click',refresh);
            form.addEventListener('submit',event=>{
                if(form.elements.namedItem('type').value==='service')return;
                const code=form.elements.namedItem('code').value.trim();
                if(!code)return; // The field validator explains the missing product.
                if(form.dataset.derivationProduct!==code)refresh();
                const state=form.dataset.derivationState;
                if(state==='choose'){
                    event.preventDefault();event.stopImmediatePropagation();
                    window.kflowDocumentFeedback?.(form,'Selecione a derivação do produto na lista.');
                }
            },true);
        });
    }
    document.addEventListener('click',event=>{
        const button=event.target.closest('[data-product-select]');if(!button)return;
        const select=document.querySelector('[data-product-derivation]');if(!select)return;
        try {const product=JSON.parse(button.dataset.product);void load(select,select.parentElement.querySelector('[data-product-derivation-status]'),product.CodPro,{family:product.CodFam||'',origin_code:product.CodOri||'',unit:product.UniMed||''},'products');}catch{}
    });
    document.addEventListener('DOMContentLoaded',()=>{init();new MutationObserver(init).observe(document.body,{childList:true,subtree:true});});
})();
