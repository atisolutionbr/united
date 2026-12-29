(()=>{
document.querySelectorAll('[data-print]').forEach(b=>b.onclick=()=>print());
const f=document.querySelector('[data-oc-filter]'),box=document.querySelector('[data-oc-panel]');
if(!f||!box)return;
let current;
async function read(n,refresh=false) {
 current?.abort();
 const call=current=new AbortController(), timer=setTimeout(()=>call.abort(),55000);
 box.setAttribute('aria-busy','true');
 const hint=document.createElement('p');hint.textContent='Consultando ordens da filial…';box.prepend(hint);
 try{
 const q=new URLSearchParams(new FormData(f));q.set('ocpage',n);q.set('remote','1');if(refresh)q.set('refresh','1');
 const res=await fetch(location.pathname+'?'+q,{signal:call.signal,headers:{'X-Requested-With':'XMLHttpRequest'}});
 if(!res.ok||res.redirected)throw Error();
 const body=await res.text();if(/<!doctype|<html/i.test(body))throw Error();if(call===current)box.innerHTML=body;
 }catch{if(current===call){const warning=document.createElement('p');warning.className='alert alert-warning';box.prepend(warning);warning.textContent='A consulta não terminou. Tente novamente com um período menor.'}}
 finally{hint.remove();clearTimeout(timer);if(current===call)box.removeAttribute('aria-busy')}
}
f.onsubmit=e=>{e.preventDefault();read(1,true)};
box.onclick=e=>{const n=e.target.closest('[data-page]')?.dataset.page;if(n)read(n)};
read(1);
})();
