(() => {
    function feedback(form,text,invalid=[]){
        let box=form.querySelector('[data-form-feedback]');
        if(!box){box=document.createElement('div');box.dataset.formFeedback='';box.className='alert alert-danger';box.setAttribute('role','alert');box.tabIndex=-1;form.prepend(box);}
        box.replaceChildren();const title=document.createElement('strong');title.textContent=text;box.append(title);
        if(invalid.length){const list=document.createElement('ul');invalid.forEach(field=>{const item=document.createElement('li');const label=field.closest('label')?.childNodes[0]?.textContent?.trim()||field.name;item.textContent=`${label}: ${field.validationMessage}`;list.append(item);field.classList.add('is-invalid');field.setAttribute('aria-invalid','true');});box.append(list);}
        box.hidden=false;box.focus();box.scrollIntoView({behavior:'smooth',block:'center'});
    }
    window.kflowDocumentFeedback=feedback;
    document.addEventListener('DOMContentLoaded',()=>{
        document.querySelectorAll('[data-document-editor], [data-document-send], [data-item-form]').forEach(form=>{
            form.noValidate=true;
            form.addEventListener('input',event=>{event.target.classList.remove('is-invalid');event.target.removeAttribute('aria-invalid');});
            form.addEventListener('submit',event=>{
                const invalid=Array.from(form.elements).filter(field=>field.willValidate&&!field.validity.valid);
                if(invalid.length){event.preventDefault();event.stopImmediatePropagation();feedback(form,'Preencha ou corrija os campos abaixo para continuar.',invalid);return;}
                const box=form.querySelector('[data-form-feedback]');if(box)box.hidden=true;
                if(form.hasAttribute('data-document-send')){form.setAttribute('aria-busy','true');if(event.submitter){if(event.submitter.name){const action=document.createElement('input');action.type='hidden';action.name=event.submitter.name;action.value=event.submitter.value;form.append(action);}event.submitter.disabled=true;event.submitter.textContent='Processando...';}}
            },true);
        });
    });
})();
