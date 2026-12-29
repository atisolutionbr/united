(() => {
    const labels = {products:'Produtos', services:'Serviços', customers:'Clientes', suppliers:'Fornecedores', carriers:'Transportadoras'};
    const format = new Intl.NumberFormat('pt-BR');
    async function json(url, options, ms) {
        const controller = new AbortController();
        let timer;
        try {
            return await Promise.race([
                (async () => {
                    const response = await fetch(url, {...options, headers:{Accept:'application/json'}, signal:controller.signal});
                    const data = await response.json();
                    if (!response.ok || data.ok === false) throw new Error(data.error || 'Consulta indisponível.');
                    return data;
                })(),
                new Promise((_, reject) => {
                    timer = setTimeout(() => { reject(new Error('Tempo de consulta excedido.')); controller.abort(); }, ms);
                })
            ]);
        } finally { clearTimeout(timer); }
    }

    function initialize() {
        const root = document.querySelector('[data-catalog-preload]');
        if (!root) return;
        root.dataset.ready='1';
        const note = root.querySelector('[role=status]');
        const list = root.querySelector('ul');
        const details = root.querySelector('details');
        const button = root.querySelector('button');
        let running=false;
        function issue(type, reason) {
            const row=document.createElement('li');
            row.textContent=(labels[type] ? labels[type]+' · ' : '')+reason;
            list.append(row);
            details.hidden=false;
        }
        async function run(manual) {
            if (running) return;
            running=true;
            button.disabled=true;
            list.replaceChildren();
            details.hidden=true;
            note.textContent='Atualizando em segundo plano. Você já pode usar o sistema.';
            const deadline=Date.now()+(manual ? 60000 : 25000);
            try {
                const ctx=await json('/kflow/catalog-preload', {}, 4000);
                if (!ctx.context || !ctx.types.length) { note.textContent='Sem cadastros para atualizar.'; return; }
                // Session storage only suppresses repeated probes, never stores ERP records.
                const queue=[];
                for (const type of ctx.types) {
                    const key='kflow.warm.'+ctx.context+'.'+type;
                    let recent;
                    try { recent=JSON.parse(sessionStorage.getItem(key)); } catch {}
                    if (!manual && recent?.until>Date.now()) {
                        if (recent.warning) issue(type, recent.warning);
                        continue;
                    }
                    queue.push({type,key});
                }
                const counts=[];
                const analyses=[];
                for (const {type,key} of queue) {
                    if (Date.now()>=deadline || document.hidden) { issue('', 'Atualização parcial. Consulte o cadastro desejado para atualizar.'); break; }
                    let warning='';
                    try {
                        const body=new URLSearchParams({_token:ctx.token, connection:ctx.connection, refresh:manual?'1':'0'});
                        const result=await json('/kflow/catalog-preload/'+type, {method:'POST',body}, Math.min(deadline-Date.now(),20000));
                        const total=document.querySelector('[data-dashboard-count="'+type+'"]');
                        if (result.busy) warning='Atualização já em andamento.';
                        else if (result.skipped) warning=result.message;
                        else {
                            if (total && Number.isInteger(result.total)) total.textContent=format.format(result.total);
                            else if (total) counts.push({total,type});
                            if (manual && total) analyses.push(type);
                        }
                    } catch (error) { warning=error.message; }
                    if (warning) issue(type, warning);
                    try { sessionStorage.setItem(key, JSON.stringify({until:Date.now()+(warning?60000:240000),warning})); } catch {}
                }
                // An exact count may require many Senior offsets. Only take a bounded step;
                // progress is persisted by the server, never substitute the current page size.
                for (const {total,type} of counts) {
                    if (Date.now()>=deadline || document.hidden) { issue(type,'Total pendente.'); continue; }
                    try {
                        const value=await json(total.dataset.countUrl, {}, Math.min(18000,deadline-Date.now()));
                        if (Number.isInteger(value.total)) total.textContent=format.format(value.total);
                        else issue(type,'Contagem em andamento. Os itens já disponíveis podem ser consultados.');
                    } catch { issue(type,'Total ainda não confirmado.'); }
                }
                for (const type of analyses) {
                    const nodes=Array.from(document.querySelectorAll('[data-dashboard-quality="'+type+'"]'));
                    if (!nodes.length) continue;
                    if (Date.now()>=deadline || document.hidden) { issue(type,'Análise pendente.'); continue; }
                    try {
                        const result=await json(nodes[0].dataset.analysisUrl, {}, Math.min(15000,deadline-Date.now()));
                        if (!result.complete) { issue(type,'Análise parcial salva.'); continue; }
                        for (const node of nodes) {
                            const value=result.metrics[node.dataset.qualityMetric];
                            if (Number.isInteger(value)) node.textContent=format.format(value);
                        }
                    } catch { issue(type,'Análise pendente.'); }
                }
            } catch (error) { issue('',error.message); }
            finally {
                note.textContent=details.hidden ? 'Indicadores da última consulta disponível.' : 'Atualização parcial. Dados salvos podem estar desatualizados.';
                running=false;
                button.disabled=false;
            }
        }
        button.addEventListener('click',()=>run(true));
        return run(false);
    }
    if (document.readyState==='loading') document.addEventListener('DOMContentLoaded',initialize,{once:true});
    else void initialize();
})();
