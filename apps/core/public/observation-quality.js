((root)=>{
    const error=text=>{
        text=String(text||'').replace(/[\s\p{Cf}]+/gu,' ').trim();
        if([...text].length<20)return 'Descreva a aplicação do item com pelo menos 20 caracteres.';
        const lower=text.toLocaleLowerCase('pt-BR'),content=lower.replace(/[^\p{L}\p{N}]/gu,'');
        if([...content].length<15)return 'A observação precisa conter pelo menos 15 letras ou números; espaços e pontuação não completam esse mínimo.';
        const words=lower.match(/[\p{L}\p{N}]+/gu)||[],unique=new Set(words),frequency={};
        for(const letter of content)frequency[letter]=(frequency[letter]||0)+1;
        if(unique.size<3||unique.size/Math.max(1,words.length)<0.6||Math.max(...Object.values(frequency))/[...content].length>0.45||/(.)\1{5,}/u.test(content)||/\b(?:bla(?:bla)+|blá(?:blá)+|asdf\w*|qwerty\w*|lorem|ipsum)\b|\bbl[aá]\s+bl[aá]/u.test(lower))return 'Explique a aplicação do item com palavras variadas. Não use letras, frases repetidas ou textos de preenchimento como blablabla.';
        return '';
    };
    root.KFlowObservationQuality={error};
    if(typeof module!=='undefined')module.exports={error};
    if(typeof document!=='undefined'){
        const update=field=>{
            if(!field.matches('[data-meaningful-observation]'))return;
            let counter=field.parentElement.querySelector('[data-observation-counter]');
            if(!counter){counter=document.createElement('small');counter.dataset.observationCounter='1';counter.setAttribute('aria-live','polite');field.after(counter);}
            const text=field.value.replace(/[\s\p{Cf}]+/gu,' ').trim();
            const remaining=Math.max(0,20-[...text].length), useful=Math.max(0,15-[...text.replace(/[^\p{L}\p{N}]/gu,'')].length);
            const invalid=error(text);
            counter.classList.toggle('text-danger', !!field.value && !!invalid);
            field.setAttribute('aria-invalid',String(!!field.value && !!invalid));
            if (/(.)\1{5,}/u.test(text)) {counter.textContent='Remova as repetições de números ou letras e explique o uso do item.';return;}
            counter.textContent=remaining ? `Faltam ${remaining} caracteres (mínimo 20).` : (useful ? `Faltam ${useful} letras ou números para completar o conteúdo mínimo.` : error(text) || 'Observação preenchida.');
        };
        document.addEventListener('input',event=>update(event.target));
        document.addEventListener('DOMContentLoaded',()=>document.querySelectorAll('[data-meaningful-observation]').forEach(update));
        document.addEventListener('kflow:item-opened',event=>event.target.querySelectorAll('[data-meaningful-observation]').forEach(update));
    }
    if(typeof document!=='undefined')document.addEventListener('submit',event=>{
        for(const field of event.target.querySelectorAll('[data-meaningful-observation]')){
            const message=error(field.value);if(!message)continue;
            event.preventDefault();event.stopImmediatePropagation();field.setCustomValidity(message);field.reportValidity();field.setCustomValidity('');field.focus();break;
        }
    },true);
})(globalThis);
