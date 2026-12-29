(() => {
    'use strict';

    document.addEventListener('DOMContentLoaded', () => {
        const form = document.querySelector('[data-approval-bulk]');
        if (!form) return;

        const checks = () => [...form.querySelectorAll('[data-approval-check]')];
        const count = form.querySelector('[data-approval-count]');
        const all = form.querySelector('[data-approval-toggle-all]');
        const filter = document.querySelector('[data-approval-filter]');

        const visibleChecks = () => checks().filter((check) => !check.closest('[data-approval-record]')?.hidden);
        const update = () => {
            const selected = checks().filter((check) => check.checked).length;
            if (count) count.textContent = `${selected} selecionada(s)`;
            if (all) {
                const visible = visibleChecks();
                all.checked = visible.length > 0 && visible.every((check) => check.checked);
                all.indeterminate = visible.some((check) => check.checked) && !all.checked;
            }
        };

        checks().forEach((check) => check.addEventListener('change', update));
        all?.addEventListener('change', () => {
            visibleChecks().forEach((check) => { check.checked = all.checked; });
            update();
        });
        filter?.addEventListener('input', () => {
            const term = filter.value.trim().toLocaleLowerCase('pt-BR');
            form.querySelectorAll('[data-approval-record]').forEach((record) => {
                record.hidden = Boolean(term) && !record.dataset.approvalText.includes(term);
            });
            update();
        });
        form.addEventListener('submit', (event) => {
            if (!checks().some((check) => check.checked)) {
                event.preventDefault();
                window.alert('Selecione ao menos uma pendência para aplicar a decisão.');
            }
        });
        update();
    });
})();
