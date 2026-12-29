(() => {
    if(!window.HTMLDialogElement) return;
    const reasons = 'button[value="portal-reject"],button[value="rejected"],button[value="reject"]';
    for (const button of document.querySelectorAll(reasons)) {
        const form = button.form, field = form?.elements.namedItem('reason');
        if(!field || !['action','decision'].includes(button.name)) continue;
        field.hidden=true;
        field.required=false;
        let ready=false;
        button.addEventListener('click',e=>{
            if(ready) return;
            e.preventDefault();
            const dialog=document.createElement('dialog');
            dialog.style.cssText='border:1px solid #c1d2de;border-radius:1rem;padding:1.4rem;width:min(94vw,30rem);box-shadow:0 1rem 5rem #14354b55';
            dialog.innerHTML='<form method="dialog"><h2 class="h4">Justificar recusa</h2><label class="w-100">Motivo obrigatório<textarea rows="4" class="form-control my-2" maxlength="500" required autofocus></textarea></label><div class="d-flex gap-2 justify-content-end"><button type="button" class="btn btn-outline-secondary">Cancelar</button><button class="btn btn-danger" value="confirm">Confirmar recusa</button></div></form>';
            const reason=dialog.querySelector('textarea');
            reason.value=field.value;
            dialog.querySelector('button').onclick=()=>dialog.close();
            reason.oninput=()=>reason.setCustomValidity('');
            dialog.querySelector('form').onsubmit=ev=>{
                if(!reason.value.trim()){
                    ev.preventDefault();
                    reason.setCustomValidity('Explique por que o documento deve ser revisado.');
                    reason.reportValidity();
                }
            };
            dialog.onclose=()=>{
                if(dialog.returnValue==='confirm'){
                    field.value=reason.value.trim();
                    ready=true;
                    form.requestSubmit(button);
                    ready=false;
                }
                dialog.remove();
            };
            document.body.append(dialog);
            dialog.showModal();
        });
    }
})();
