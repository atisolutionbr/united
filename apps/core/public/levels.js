(() => {
    const batch = document.querySelector('[data-batch]');
    if (batch) {
        const checks = [...document.querySelectorAll('[data-check]')];
        const all = batch.querySelector('[data-all]');
        const selected = () => checks.filter(c => c.checked);
        function refresh() {
            const n = selected().length;
            batch.querySelector('[data-count]').textContent = n + ' selecionado(s)';
            all.checked = n === checks.length;
            all.indeterminate = n > 0 && !all.checked;
            batch.querySelectorAll('button').forEach(b => b.disabled = !n);
        }
        all.onchange = () => { checks.forEach(c => c.checked = all.checked); refresh(); };
        checks.forEach(c => c.onchange = refresh);
        refresh();
        batch.onsubmit = e => {
            const n = selected().length;
            const reject = e.submitter?.value === 'rejected';
            if (reject && !batch.elements.reason.value.trim()) {
                e.preventDefault();
                batch.elements.reason.focus();
                return;
            }
            if (!n || (!reject && !confirm('Aprovar ' + n + ' documento(s) selecionado(s) neste nível?'))) e.preventDefault();
        };
    }
    const form = document.querySelector('[data-levels]');
    if (!form) return;
    const container = form.querySelector('[data-container]');
    const sim = document.querySelector('[data-sim]');
    const money = v => Math.round(Number(v.includes(',') ? v.replaceAll('.','').replace(',','.') : v) * 100);
    function refresh() {
        const levels = [...container.querySelectorAll('[data-level]')];
        let previous = 0, invalid = false, last = -1;
        levels.forEach((row,i) => {
            row.querySelector('[data-index]').textContent = i+1;
            row.querySelectorAll('[name]').forEach(field => field.name = field.name.replace(/^levels\[\d+\]/, 'levels[' + i + ']'));
            row.querySelector('[data-remove]').hidden = levels.length === 1;
            const cap = row.querySelector('[data-cap]');
            cap.required = i < levels.length-1;
            const value = cap.value.trim() ? money(cap.value.trim()) : Infinity;
            if (!(value > previous) || (cap.required && !cap.value.trim())) invalid = true;
            if (last === -1 && money(sim.value) <= value) last = i;
            previous = value;
            row.querySelector('[data-picked]').textContent = [...row.querySelectorAll(':checked')].map(c=>c.parentElement.textContent.trim()).join(' / ') || 'Selecione ao menos um aprovador.';
        });
        form.querySelector('[data-add]').disabled = levels.length >= 20;
        document.querySelector('[data-preview]').textContent = invalid ? 'Confira a ordem dos limites.' :
            !sim.value.trim() ? 'Digite um valor para testar as alçadas.' :
            !(money(sim.value)>=0) ? 'Confira o valor informado.' : last<0 ? 'O valor excede a alçada máxima.' :
            levels.slice(0,last+1).map((r,i)=>'Nível '+(i+1)+' · '+r.querySelector('[data-picked]').textContent).join(' → ');
    }
    form.querySelector('[data-add]').onclick = () => {
        container.append(form.querySelector('template').content.cloneNode(true));
        refresh();
        container.lastElementChild.querySelector('[data-cap]').focus();
    };
    container.addEventListener('click', e => { if(e.target.matches('[data-remove]')) {e.target.closest('[data-level]').remove(); refresh();} });
    container.addEventListener('input', e => {
        if (e.target.matches('[data-people]')) {
            const term = e.target.value.trim().toLowerCase();
            e.target.closest('[data-level]').querySelectorAll('.ap-people label').forEach(l=>l.hidden=!l.textContent.toLowerCase().includes(term));
        }
        refresh();
    });
    sim.oninput=refresh;
    form.onsubmit=e=>{if(e.submitter?.value==='remove' && !confirm('Excluir esta regra para os próximos envios?')) e.preventDefault();};
    refresh();
})();
