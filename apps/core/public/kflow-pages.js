// Lists backed by an ERP cursor can only offer pages that the connector has reached.
window.kflowPages = (root, current, last, visit) => {
    const start = Math.max(1, Math.min(current - 2, last - 4));
    const compactStart = Math.max(1, Math.min(current - 1, last - 2));
    const strip = document.createElement('div');
    strip.className = 'kf-pages__strip';
    strip.setAttribute('role', 'group');
    strip.setAttribute('aria-label', 'Paginação');
    function add(n, step) {
        const control = document.createElement('button');
        control.type = 'button';
        control.className = 'kf-page';
        control.textContent = step || n;
        const label = step ? (n < current ? 'Anterior' : 'Próxima') : 'Página ' + n;
        control.title = label;
        control.setAttribute('aria-label', label);
        if (step) control.classList.add('kf-page--step');
        else if (n < compactStart || n > compactStart + 2) control.classList.add('kf-page--extra');
        if (n === current) control.setAttribute('aria-current', 'page');
        control.disabled = n === current || n < 1 || n > last;
        if (!control.disabled) control.addEventListener('click', () => visit(n));
        strip.append(control);
    }
    add(current - 1, '‹');
    for (let n = start; n <= Math.min(last, start + 4); n++) add(n);
    add(current + 1, '›');
    root.replaceChildren(strip);
};
