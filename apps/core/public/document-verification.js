(() => {
    document.addEventListener('DOMContentLoaded', () => document.querySelectorAll('[data-document-verification]').forEach(panel => {
        const button=panel.querySelector('[data-verification-check]');
        let running=false, timer=null, attempts=0;
        const update=value=>{
            panel.dataset.state=value.state;
            const receipt=panel.querySelector('[data-verification-receipt]');
            if(receipt)receipt.className='alert mt-3 '+(value.state==='confirmed'?'alert-success':['failed','rejected'].includes(value.state)?'alert-danger':'alert-info');
            const pendingNote=panel.querySelector('[data-verification-pending-note]');
            if(pendingNote)pendingNote.hidden=value.state==='confirmed'||!(value.references||[]).length;
            const retry=panel.querySelector('[data-document-retry]');if(retry)retry.hidden=!value.can_retry;
            const number=panel.querySelector('[data-erp-number]');if(number)number.value=(value.references||[]).map(ref=>ref.number||'').filter(Boolean).join(', ');
            panel.querySelector('[data-verification-label]').textContent=value.label;
            panel.querySelector('[data-verification-message]').textContent=value.message;
            panel.querySelector('[data-verification-reference]').textContent=(value.references||[]).map(ref=>'Documento ERP: '+(ref.number||Object.values(ref).join(' / '))).join(' · ');
            if(value.checked_at)panel.querySelector('[data-verification-time]').textContent='Última consulta: '+new Date(value.checked_at).toLocaleString('pt-BR',{timeZone:'America/Sao_Paulo'});
        };
        const check=async(manual=false)=>{
            if(running||!panel.isConnected||panel.dataset.state==='confirmed')return;
            clearTimeout(timer);running=true;button.disabled=true;button.textContent='Consultando…';panel.setAttribute('aria-busy','true');
            try{
                const response=await fetch(panel.dataset.url,{method:'POST',headers:{Accept:'application/json','Content-Type':'application/x-www-form-urlencoded'},body:new URLSearchParams({_token:panel.dataset.token,manual:manual?'1':'0'}),signal:AbortSignal.timeout(85000)});
                const value=await response.json();if(!response.ok)throw new Error(value.error||'Não foi possível consultar agora.');update(value);
            }catch(error){panel.querySelector('[data-verification-message]').textContent='Consulta indisponível neste momento. O documento continua salvo e não será reenviado.';}
            finally{
                running=false;panel.removeAttribute('aria-busy');button.disabled=panel.dataset.state==='confirmed';button.textContent='Conferir no ERP';
                if(++attempts<12&&['pending','not_found','unavailable'].includes(panel.dataset.state))timer=setTimeout(check,Math.min(60000,5000*attempts));
            }
        };
        button.addEventListener('click',()=>{attempts=0;void check(true);});
        if(['pending','not_found','unavailable'].includes(panel.dataset.state))void check();
        window.addEventListener('pagehide',()=>clearTimeout(timer),{once:true});
    }));
})();
