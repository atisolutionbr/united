(() => {
    document.querySelectorAll('[data-requester-profile]').forEach(async (field) => {
        const message = field.closest('.purchase-field, label, .kflow-field')?.querySelector('[data-requester-profile-message]') || document.querySelector('[data-requester-profile-message]');
        field.setAttribute('aria-busy', 'true');
        try {
            const response = await fetch(field.dataset.requesterProfile, {credentials: 'same-origin', cache: 'no-store', signal: AbortSignal.timeout(50000)});
            if (!response.ok) throw new Error('Consulta indisponível');
            const profile = await response.json();
            const text = profile.unavailable ? 'Consulta ao ERP indisponível' : (profile.cost_center || 'Não informado no ERP');
            if (field instanceof HTMLInputElement) field.value = text;
            else field.textContent = text;
            if (message) message.textContent = profile.unavailable ? 'Não foi possível consultar o centro de custo. O documento continua disponível.' : 'Centro de custo obtido do cadastro do requisitante no ERP.';
        } catch {
            if (field instanceof HTMLInputElement) field.value = 'Consulta ao ERP indisponível';
            else field.textContent = 'Consulta ao ERP indisponível';
            if (message) message.textContent = 'A consulta não foi concluída. Você pode continuar preenchendo o documento.';
        } finally { field.removeAttribute('aria-busy'); }
    });
})();
