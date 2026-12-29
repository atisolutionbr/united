(() => {
    const entries=new Map(), pending={product:new Set(),service:new Set()}, credentials={};let timer;
    const url=(kind,code,revision,thumb=false)=>`/kflow/item-photos/${kind}/image?`+new URLSearchParams({code,v:revision,thumb:thumb?'1':'0'});
    const lightbox=document.createElement('dialog');lightbox.className='kflow-photo-lightbox';lightbox.setAttribute('aria-label','Foto ampliada — clique ou pressione Esc para voltar');
    const full=document.createElement('img');full.alt='Foto ampliada do item';lightbox.append(full);document.body.append(lightbox);
    lightbox.addEventListener('click',()=>lightbox.close());
    function enlarge(kind,code,revision){full.src=url(kind,code,revision);if(!lightbox.open)lightbox.showModal();}
    function paint(entry){entry.listeners.forEach(fn=>fn(entry.revision));}
    async function flush(){
        for(const kind of ['product','service']){
            const codes=[...pending[kind]].slice(0,100);codes.forEach(code=>pending[kind].delete(code));if(!codes.length)continue;
            const query=new URLSearchParams();codes.forEach(code=>query.append('codes[]',code));
            try{const response=await fetch(`/kflow/item-photos/${kind}/manifest?${query}`,{signal:AbortSignal.timeout(10000)});if(!response.ok)throw new Error();const data=await response.json();credentials[kind]=data;
                codes.forEach(code=>{const entry=entries.get(kind+':'+code);entry.revision=data.photos[code]||'';entry.loaded=true;entry.failures=0;paint(entry);});
            }catch{codes.forEach(code=>{const entry=entries.get(kind+':'+code);entry.loaded=false;entry.failures=(entry.failures||0)+1;if(entry.failures<3)pending[kind].add(code);paint(entry);});}
        }
        if(pending.product.size||pending.service.size)timer=setTimeout(flush,1500);
    }
    function watch(kind,code,fn){
        if(!code)return;const key=kind+':'+code;let entry=entries.get(key);
        if(!entry){entry={revision:'',listeners:new Set(),loaded:false};entries.set(key,entry);pending[kind].add(code);clearTimeout(timer);timer=setTimeout(flush,60);}
        if(!entry.loaded && entry.failures>=3){entry.failures=0;pending[kind].add(code);clearTimeout(timer);timer=setTimeout(flush,60);}
        entry.listeners.add(fn);fn(entry.revision);
    }
    function picture(container,kind,code,large=false){
        const image=document.createElement('img');image.className=large?'kflow-item-photo-large':'kflow-item-photo-thumb';image.alt=`Foto ${code}`;image.loading='lazy';image.decoding='async';image.hidden=true;image.tabIndex=0;image.setAttribute('role','button');image.setAttribute('aria-label',`Ampliar foto ${code}`);container.prepend(image);
        let revision='';watch(kind,code,value=>{revision=value;image.hidden=!value;if(value)image.src=url(kind,code,value,!large);});
        image.addEventListener('click',event=>{event.preventDefault();event.stopPropagation();if(revision)enlarge(kind,code,revision);});
        image.addEventListener('keydown',event=>{if(event.key==='Enter'||event.key===' '){event.preventDefault();event.stopPropagation();if(revision)enlarge(kind,code,revision);}});
        let imageRetries=0;
        image.addEventListener('error',()=>{image.hidden=true;if(revision && imageRetries++<2)setTimeout(()=>{image.src=url(kind,code,revision,!large)+'&retry='+imageRetries;},1500);});
        image.addEventListener('load',()=>{image.hidden=!revision;});return image;
    }
    window.kflowPhotoOption=(node,kind,code)=>picture(node,kind,code);
    window.kflowPhotoPreview=(node,kind,code)=>picture(node,kind,code,true);
    function detail(container,kind,code){
        container.querySelectorAll('[data-photo-detail]').forEach(node=>node.remove());if(!code)return;
        const preview=document.createElement('div');preview.dataset.photoDetail='1';preview.className='kflow-photo-preview';container.prepend(preview);picture(preview,kind,code,true);
        const controls=document.createElement('div');controls.dataset.photoDetail='1';controls.className='kflow-photo-upload';container.append(controls);
        const input=document.createElement('input');input.type='file';input.accept='image/jpeg,image/png,image/webp';input.hidden=true;
        const button=document.createElement('button');button.type='button';button.className='btn btn-outline-primary';button.textContent='Incluir / trocar foto';button.disabled=true;
        const status=document.createElement('small');status.setAttribute('role','status');status.textContent='Foto armazenada somente no Kflow360.';controls.append(button,input,status);
        watch(kind,code,()=>{if(!controls.isConnected)return;button.disabled=!credentials[kind]?.canUpload;controls.hidden=credentials[kind]?.canUpload===false;});
        button.addEventListener('click',()=>input.click());
        input.addEventListener('change',async()=>{
            const file=input.files[0];if(!file)return;if(file.size>5*1024*1024){status.textContent='Escolha uma foto de até 5 MB.';return;}
            button.disabled=true;status.textContent='Salvando foto no Kflow360…';
            const body=new FormData();body.append('code',code);body.append('_token',credentials[kind]?.token||'');body.append('photo',file);
            try{const response=await fetch(`/kflow/item-photos/${kind}/upload`,{method:'POST',body,signal:AbortSignal.timeout(30000)});const result=await response.json();if(!response.ok)throw new Error(result.error||'Não foi possível salvar a foto.');const entry=entries.get(kind+':'+code);entry.revision=result.revision;paint(entry);status.textContent=result.message;
            }catch(error){status.textContent=error.message;}finally{button.disabled=false;input.value='';}
        });
    }
    function scan(root){
        const buttons=[];if(root.matches?.('[data-product-select]'))buttons.push(root);root.querySelectorAll?.('[data-product-select]').forEach(node=>buttons.push(node));
        buttons.forEach(button=>{if(button.dataset.photoAttached)return;button.dataset.photoAttached='1';let record;try{record=JSON.parse(button.dataset.product);}catch{return;}
            const kind=record.CodSer!==undefined?'service':'product',code=String(record.CodSer??record.CodPro??'');const row=button.closest('tr');if(row)picture(row.querySelector('td:nth-child(2)')||row,kind,code);
            const panel=document.querySelector('.kflow-product-detail');if(panel&&!panel.dataset.photoInitialized){panel.dataset.photoInitialized='1';detail(panel,kind,code);}
            button.addEventListener('click',()=>{const panel=document.querySelector('.kflow-product-detail');if(panel)detail(panel,kind,code);});
        });
    }
    scan(document);
    new MutationObserver(records=>records.forEach(record=>record.addedNodes.forEach(node=>{if(node.nodeType===1)scan(node);}))).observe(document.querySelector('main')||document.body,{subtree:true,childList:true});
    const match=location.pathname.match(/\/erp-write\/(products|services)$/);
    if(match){const kind=match[1]==='products'?'product':'service',form=document.querySelector('.kflow-write-form'),code=form?.querySelector(`[name="data[${kind==='product'?'product_code':'service_code'}]"]`)||form?.querySelector('[name^="keys["][name$="codPro]"]')||form?.querySelector('[name^="keys["][name$="codSer]"]');
        if(code){const box=document.createElement('section');box.className='kflow-surface mt-3';form.after(box);const update=()=>detail(box,kind,code.value.trim());code.addEventListener('change',update);update();}}
})();
