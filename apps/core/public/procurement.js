document.querySelectorAll('[data-supplier-search]').forEach(input => {
    input.addEventListener('input', () => {
        const query = input.value.normalize('NFD').replace(/[\u0300-\u036f]/g, '').toLowerCase();
        input.closest('fieldset').querySelectorAll('[data-supplier-option]').forEach(label => {
            const digits = query.replace(/[.\/\s-]/g, '');
            label.hidden = !(/^\d+$/.test(digits) && label.textContent.replace(/\D/g,'').includes(digits)) && !label.textContent.normalize('NFD').replace(/[\u0300-\u036f]/g, '').toLowerCase().includes(query);
        });
    });
});
document.querySelectorAll('[data-proc-tab]').forEach(button => {
    const activate = () => {
        const card = button.closest('.proc-record');
        card.querySelectorAll('[data-proc-tab]').forEach(tab => { tab.setAttribute('aria-selected', String(tab === button)); tab.tabIndex = tab === button ? 0 : -1; });
        card.querySelectorAll('[data-proc-panel]').forEach(panel => { panel.hidden = panel.dataset.procPanel !== button.dataset.procTab; });
    };
    button.addEventListener('click', activate);
    button.addEventListener('keydown', event => {
        const tabs = [...button.parentElement.querySelectorAll('[data-proc-tab]')];
        if (!['ArrowLeft','ArrowRight','Home','End'].includes(event.key)) return;
        event.preventDefault();
        const index = event.key === 'Home' ? 0 : event.key === 'End' ? tabs.length - 1 : (tabs.indexOf(button) + (event.key === 'ArrowRight' ? 1 : -1) + tabs.length) % tabs.length;
        tabs[index].click(); tabs[index].focus();
    });
});
document.querySelectorAll('[data-receipt-form]').forEach(form => {
    const update = () => {
        const values = ['ok','defect','missing'].map(name => Number(form.elements.namedItem(name).value));
        const selected = form.elements.namedItem('item')?.selectedOptions?.[0];
        const remaining = Number(selected?.dataset.remaining ?? form.dataset.remaining);
        const sum = values.reduce((a,b) => a+b,0);
        const valid = values.every(v => Number.isFinite(v) && v >= 0) && sum <= remaining + 0.00001;
        form.querySelector('[data-receipt-preview]').textContent = valid ? `Recebido fisicamente: ${values[0]+values[1]} · OK: ${values[0]} · Avaria: ${values[1]} · Ausente: ${values[2]} · Saldo pendente de aceite: ${remaining-values[0]}` : 'Revise as quantidades: a soma não pode exceder o saldo pendente.';
        form.querySelectorAll('button').forEach(button => { button.disabled = !valid; });
    };
    form.addEventListener('input', update);
    form.elements.namedItem('item')?.addEventListener('change', update);
    update();
});
