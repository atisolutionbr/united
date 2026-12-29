(() => {
 document.addEventListener('click', async event => {
  const link=event.target.closest('[data-history-page]');if(!link||event.ctrlKey||event.metaKey||event.shiftKey||event.altKey)return;
  const section=link.closest('[data-daily-history]');if(!section)return;event.preventDefault();if(section.getAttribute('aria-busy')==='true')return;
  section.setAttribute('aria-busy','true');section.querySelector('[data-history-error]').hidden=true;
  const controller=new AbortController();const timer=setTimeout(()=>controller.abort(),15000);
  try {
   const response=await fetch(link.href,{credentials:'same-origin',signal:controller.signal,headers:{'X-Requested-With':'XMLHttpRequest'}});
   if(!response.ok)throw new Error('HTTP');const parsed=new DOMParser().parseFromString(await response.text(),'text/html');const next=parsed.querySelector('[data-daily-history]');
   if(!next)throw new Error('Resposta inválida');section.replaceWith(next);
  }catch(error){const message=section.querySelector('[data-history-error]');message.textContent='Não foi possível carregar esta página. Tente novamente.';message.hidden=false;}
  finally{clearTimeout(timer);section.removeAttribute('aria-busy');}
 });
})();
