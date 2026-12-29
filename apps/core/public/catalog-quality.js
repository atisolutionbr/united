(() => {
    const jobs=new Map();
    function start(){
        if(document.querySelector('[data-catalog-preload]:not([data-ready])'))return;
        const groups=new Map();document.querySelectorAll('[data-quality-url]').forEach(node=>{const url=node.dataset.qualityUrl;if(!groups.has(url))groups.set(url,[]);groups.get(url).push(node);});
        groups.forEach((nodes,url)=>{
            if(jobs.has(url))return;
            jobs.set(url,(async()=>{
                try{
                    while(nodes.some(node=>node.isConnected)){
                        const response=await fetch(url,{headers:{Accept:'application/json'},signal:AbortSignal.timeout(65000)});
                        const result=await response.json();if(!response.ok)throw new Error(result.error||'Analise indisponivel');
                        if(result.complete){nodes.forEach(node=>{const value=result.metrics[node.dataset.qualityMetric];node.textContent=Number.isInteger(value)?new Intl.NumberFormat('pt-BR').format(value):'Verificar campo/vínculo';node.title=`Base completa: ${result.total} registros. Consulta: ${result.syncedAt}.`;});return;}
                        nodes.forEach(node=>{node.textContent='Analisando…';node.title=`${result.processed||0} registros analisados. O indicador será exibido ao concluir a base.`;});
                        await new Promise(resolve=>setTimeout(resolve,200));
                    }
                }catch(error){nodes.forEach(node=>{node.textContent='Indisponível';node.title=error.message;});}
            })());
        });
    }
    document.addEventListener('DOMContentLoaded',start);
    window.addEventListener('kflow:catalog-preloaded',start);
    window.addEventListener('kflow:dashboard-refreshed',()=>{Promise.allSettled([...jobs.values()]).then(()=>{jobs.clear();start();});});
})();
