(() => {
    const requests=new Map();
    window.kflowFetchTotal=url=>{
        const key=String(url);
        if(!requests.has(key))requests.set(key,(async()=>{
            const deadline=Date.now()+24000;
            let failures=0, interval=700;
            while(Date.now()<deadline){
                let value;
                try {
                    const response=await fetch(key,{headers:{Accept:'application/json'},signal:AbortSignal.timeout(Math.max(1,Math.min(deadline-Date.now(),18000)))});
                    value=await response.json();
                    if(!response.ok){const error=new Error(value.error||'Total indisponível');error.permanent=response.status>=400&&response.status<500;throw error;}
                    failures=0;
                } catch(error) {
                    if(error.permanent || error.name==='TimeoutError' || ++failures>=2)throw error;
                    await new Promise(resolve=>setTimeout(resolve,failures*1500));
                    continue;
                }
                if(value.pending){await new Promise(resolve=>setTimeout(resolve,Math.max(0,Math.min(interval,deadline-Date.now()))));interval=Math.min(interval*2,4000);continue;}
                if(!Number.isInteger(value.total))throw new Error('A origem não confirmou o total.');
                return value;
            }
            throw new Error('A contagem ainda está em processamento.');
        })().catch(error=>{requests.delete(key);throw error;}));
        return requests.get(key);
    };
    const markUnconfirmed=node=>{
        // Mark before mutating child nodes: MutationObserver must not process its own update again.
        node.dataset.totalStarted='failed';
        if(node.textContent!=='Não confirmado')node.textContent='Não confirmado';
        node.title='A consulta dos registros falhou. Atualize os dados para tentar novamente.';
    };
    const start=()=>document.querySelectorAll('[data-catalog-total-url]:not([data-total-started])').forEach(node=>{
        if(document.querySelector('[data-catalog-preload]:not([data-ready])'))return;
        // Give the requested records priority over the independent exact-count probes.
        const sync=document.querySelector('[data-erp-sync]');
        if(sync && ['failed','error'].includes(sync.dataset.result)){markUnconfirmed(node);return;}
        if(sync && (sync.dataset.loading==='1' || sync.dataset.autoRefresh==='1'))return;
        node.dataset.totalStarted='1';const url=node.dataset.catalogTotalUrl;
        window.kflowFetchTotal(url).then(value=>{if(node.isConnected){node.textContent=new Intl.NumberFormat('pt-BR').format(value.total);node.title=value.syncedAt?`Consulta: ${value.syncedAt}`:'Total confirmado pela origem';}}).catch(()=>{if(node.isConnected){node.textContent='Indisponível';node.title='A origem não confirmou o total. Nenhuma contagem parcial foi usada.';}});
    });
    window.addEventListener('kflow:erp-refresh-failed',()=>{
        const sync=document.querySelector('[data-erp-sync]');if(sync)sync.dataset.result='failed';
        document.querySelectorAll('[data-catalog-total-url]:not([data-total-started])').forEach(markUnconfirmed);
    });
    window.addEventListener('kflow:dashboard-refreshed',()=>{requests.clear();document.querySelectorAll('[data-total-started]').forEach(node=>node.removeAttribute('data-total-started'));start();});
    window.addEventListener('kflow:catalog-preloaded',start);
    document.addEventListener('DOMContentLoaded',()=>{start();new MutationObserver(start).observe(document.body,{childList:true,subtree:true});});
})();
