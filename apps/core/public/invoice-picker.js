'use strict';
for (const button of document.querySelectorAll('[data-oc-url]')) {
    button.onclick = async () => {
        const form = button.form;
        const target = form.querySelector('[data-oc-results]');
        const input = form.elements.numbers;
        button.disabled = true;
        target.textContent = 'Consultando ordens abertas…';
        try {
            const response = await fetch(button.dataset.ocUrl, {signal:AbortSignal.timeout(20000)});
            if (!response.ok) throw Error();
            const {rows} = await response.json();
            const selected = () => new Set(input.value.split(/[\s,;]+/).filter(Boolean));
            const choices = document.createDocumentFragment();
            for (const row of rows) {
                const label = document.createElement('label');
                label.className = 'd-block py-1';
                const box = document.createElement('input');
                box.type = 'checkbox';
                const id = String(row.NUMOCP);
                box.checked = selected().has(id);
                box.onchange = () => {
                    const ids = selected();
                    if (box.checked) ids.add(id); else ids.delete(id);
                    input.value = [...ids].join(', ');
                };
                label.append(box,' OC '+id+' · '+row.DATEMI+' · R$ '+row.VLRLIQ);
                choices.append(label);
            }
            target.replaceChildren(rows.length ? choices : 'Nenhuma ordem aberta para este fornecedor na filial.');
            input.oninput = () => target.replaceChildren();
        } catch {
            target.textContent = 'Não foi possível consultar as ordens. Tente novamente ou informe os números abaixo.';
        } finally { button.disabled = false; }
    };
}

for (const box of document.querySelectorAll('[data-inbox]')) {
    const form=box.querySelector('[data-inbox-search]');
    const status=box.querySelector('[data-result]');
    const nav=box.querySelector('[data-pages]');
    const body=box.querySelector('tbody');
    let active;
    const search=async(page=1,refresh=false)=>{
        active?.abort();
        const request=active=new AbortController();
        const timer=setTimeout(()=>request.abort(),30000);
        const url=new URL(box.dataset.inbox,location.href);
        for (const [key,value] of new FormData(form)) url.searchParams.set(key,value);
        url.searchParams.set('page',page);
        if(refresh) url.searchParams.set('refresh','1');
        status.textContent='Consultando o Senior…';
        try {
            const response=await fetch(url,{signal:request.signal});
            const data=await response.json();
            if(!response.ok) {
                if(request===active)status.textContent=(data.error||'Consulta indisponível.')+(body.rows.length?' Exibindo resultado anterior.':'');
                return;
            }
            if(request!==active)return;
            const fragment=document.createDocumentFragment();
            for (const r of data.rows) {
                const tr=document.createElement('tr');
                const value=Number(String(r.VLRLIQ).replace(',','.'));
                for (const label of [r.CODEDC+' · '+r.NUMNFC+' / '+r.CODSNF,r.date,r.supplier+' · '+r.CGCFOR,
                        Number.isFinite(value)?value.toLocaleString('pt-BR',{style:'currency',currency:'BRL'}):r.VLRLIQ,
                        Number(r.NUMOCP)?r.NUMOCP:'—',r.SITNFC,r.CHVNEL]) {
                    const td=tr.insertCell();
                    td.textContent=label || '—';
                    if(label===r.CHVNEL){td.style.minWidth='14rem';td.style.overflowWrap='anywhere';}
                }
                const cell=tr.insertCell();
                if(r.href) {
                    const a=document.createElement('a');
                    a.href=r.href;a.textContent='Abrir · '+r.origin;cell.append(a);
                } else if(r.detailUrl){
                    const a=document.createElement('a');
                    a.href=r.detailUrl;a.textContent='Ver itens';
                    a.className='btn btn-sm btn-outline-primary text-nowrap';cell.append(a);
                } else cell.textContent='Sem vínculo visível';
                fragment.append(tr);
            }
            body.replaceChildren(fragment);
            status.textContent=data.total+' registros · Página '+data.page+' de '+data.pages+
                (data.missingNames?' · Nomes indisponíveis. Confira o CNPJ.':'');
            nav.replaceChildren();
            for(const p of new Set([1,data.page-2,data.page-1,data.page,data.page+1,data.page+2,data.pages])){
                if(p<1||p>data.pages)continue;
                const b=document.createElement('button');
                b.className='btn btn-sm '+(p===data.page?'btn-success':'btn-outline-primary');
                b.textContent=p;b.disabled=p===data.page;b.onclick=()=>search(p);nav.append(b);
            }
        } catch {
            if(request===active)status.textContent='Consulta não concluída. '+(body.rows.length?'Exibindo o resultado anterior. ':'')+'Confira a filial e clique em Atualizar.';
        } finally {clearTimeout(timer);}
    };
    form.onsubmit=e=>{e.preventDefault();search();};
    box.querySelector('[data-refresh]').onclick=()=>search(1,true);
    search();
}
