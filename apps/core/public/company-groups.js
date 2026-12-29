document.querySelector('[data-company-group-search]')?.addEventListener('input', (event) => {
    const normalize = (text) => text.normalize('NFD').replace(/[\u0300-\u036f]/g, '').toLocaleLowerCase('pt-BR');
    const query = normalize(event.target.value).trim();
    document.querySelectorAll('[data-company-group-option]').forEach((option) => {
        option.hidden = !normalize(option.textContent).includes(query);
    });
});
