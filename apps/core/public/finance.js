(() => {
    const form = document.querySelector('[data-fin-entry]');
    if (!form) return;
    const company = form.querySelector('[data-company]');
    const branch = form.querySelector('[data-branch]');
    const go = () => {
        if (!branch.value) return;
        form.setAttribute('aria-busy', 'true');
        form.querySelector('button[type=submit]').disabled = true;
        location.assign(branch.value);
    };
    company?.addEventListener('change', () => {
        for (const opt of branch.options) {
            opt.hidden = opt.disabled = opt.dataset.company !== company.value;
        }
        const first = [...branch.options].find(o => !o.disabled);
        if (first) {
            branch.value = first.value;
            go();
        }
    });
    branch?.addEventListener('change', go);
    function fill() {
        for (const select of form.querySelectorAll('[data-link]')) {
            const output = form.querySelector('[data-derived="' + select.dataset.link + '"]');
            output.value = select.selectedOptions[0]?.dataset.label || '';
            output.title = output.value;
            if (select.dataset.link === 'type') {
                const missing = form.querySelector('[data-missing-type]');
                missing.hidden = !select.value.startsWith('erp:');
                select.setCustomValidity(missing.hidden ? '' : 'Configure a conta e a transação deste tipo de título.');
                const link = missing.querySelector('a');
                if (link && !missing.hidden) {
                    const target = new URL(link.href);
                    target.searchParams.set('typeChoice', select.value.slice(4));
                    link.href = target.href;
                }
            }
        }
    }
    form.addEventListener('change', fill);
    fill();

    const note = form.querySelector('[data-list-note]');
    async function loadOptions(select) {
        const types = select.dataset.link === 'type';
        const url = new URL(select.dataset.source, location.href);
        const known = new Set([...select.options].map(o => o.dataset.code));
        const progress = document.createElement('span');
        const hint = select.options[0];
        hint.textContent = 'Carregando do ERP…';
        note.append(progress);
        progress.textContent = types ? 'Consultando tipos de título… ' : 'Consultando departamentos… ';
        let page = 1;
        async function next() {
            url.searchParams.set('page', page);
            const response = await fetch(url, {signal:AbortSignal.timeout(25000)});
            if (!response.ok) throw new Error();
            const data = await response.json();
            const options = document.createDocumentFragment();
            for (const row of data.items) {
                if (known.has(row.code)) continue;
                known.add(row.code);
                const label = row.code + ' - ' + row.label;
                const option = new Option(label, 'erp:' + row.choice);
                option.dataset.code = row.code;
                option.dataset.label = label;
                option.selected = false;
                options.append(option);
            }
            select.append(options);
            if (data.more) {
                page++;
                return next();
            }
        }
        try {
            await next();
            hint.textContent = select.options.length > 1 ? 'Selecione' : 'Sem opções disponíveis';
            progress.textContent = !types && select.options.length === 1 ? 'Nenhum departamento disponível nesta filial. ' : '';
        } catch {
            hint.textContent = 'Consulta incompleta';
            progress.textContent = 'Consulta incompleta de ' + (types ? 'tipos de título. ' : 'departamentos. ');
            const retry = document.createElement('button');
            retry.type = 'button';
            retry.className = 'btn btn-link btn-sm';
            retry.textContent = 'Tentar novamente';
            retry.onclick = () => { progress.remove(); loadOptions(select); };
            progress.append(retry);
        }
    }
    form.querySelectorAll('[data-source][data-link]').forEach(loadOptions);

    const display = row => 'document' in row && form.querySelector('[name=category]')
        ? [row.code, row.document, row.label].filter(Boolean).join(' · ') || row.code
        : row.code + (row.label ? ' · ' + row.label : '');
    const box = form.querySelector('[data-directory]');
    const input = box.querySelector('input[type=search]');
    const choice = box.querySelector('[name=selection]');
    const popup = box.querySelector('.fin-popup');
    const status = box.querySelector('[role=status]');
    const list = box.querySelector('[role=listbox]');
    const pager = box.querySelector('[data-page]');
    let request, timer, generation = 0, page = 1, index = -1, term = '';
    const label = () => input.value.trim();
    let selected = choice.value ? label() : '';
    function stop() {
        generation++;
        clearTimeout(timer);
        request?.abort();
    }
    function reset() {
        index = -1;
        input.removeAttribute('aria-activedescendant');
        list.replaceChildren();
        pager.textContent = '';
    }
    function close() {
        stop();
        popup.hidden = true;
        input.setAttribute('aria-expanded','false');
        reset();
    }
    function select(row) {
        selected = display(row);
        input.value = selected;
        choice.value = row.choice;
        input.setCustomValidity('');
        close();
        input.focus();
    }
    async function read(n) {
        stop();
        const seq = generation;
        reset();
        popup.hidden = false;
        input.setAttribute('aria-expanded','true');
        status.textContent = 'Consultando o ERP…';
        const url = new URL(box.dataset.directory, location.href);
        url.searchParams.set('q', term);
        url.searchParams.set('page', n);
        const controller = request = new AbortController();
        const limit = setTimeout(() => controller.abort(), 25000);
        try {
            const response = await fetch(url, {headers: {Accept:'application/json'}, signal:controller.signal});
            const data = await response.json();
            if (seq !== generation) return;
            if (!response.ok || !Array.isArray(data.items)) {
                status.textContent = data.error || 'Lista indisponível. Tente de novo.';
                return;
            }
            page = n;
            window.kflowPages(pager, page, page + (data.more ? 1 : 0), read);
            status.textContent = data.items.length ? 'Selecione um resultado' : data.more ?
                'Sem correspondência nesta página. Consulte a próxima.' : 'Nenhum resultado nesta página.';
            for (const row of data.items) {
                const option = document.createElement('button');
                option.type = 'button';
                option.id = 'fin-opt-' + list.children.length;
                option.role = 'option';
                option.textContent = display(row);
                option.addEventListener('click', () => select(row));
                list.append(option);
            }
        } catch {
            if (seq === generation) status.textContent = 'Consulta indisponível. Clique na lupa para tentar novamente.';
        } finally { clearTimeout(limit); }
    }
    function start(showAll) {
        term = showAll ? '' : label();
        read(1);
    }
    input.addEventListener('input', () => {
        close();
        choice.value = selected = '';
        input.setCustomValidity('');
        if (label()) timer = setTimeout(() => start(false), 350);
    });
    box.querySelector('[data-browse]').addEventListener('click', () => start(!!choice.value));
    box.querySelector('[data-close]').addEventListener('click', close);
    input.addEventListener('keydown', e => {
        if (e.key === 'Escape') { e.preventDefault(); close(); }
        if (e.key === 'Enter') {
            e.preventDefault();
            if (index >= 0) list.children[index]?.click();
            else if (list.children.length === 1) list.firstElementChild.click();
            else start(!!choice.value);
        }
        if (['ArrowUp','ArrowDown'].includes(e.key)) {
            e.preventDefault();
            if (popup.hidden) { start(!!choice.value); return; }
            if (!list.children.length) return;
            index = Math.max(0, Math.min(list.children.length - 1, index + (e.key === 'ArrowDown' ? 1 : -1)));
            [...list.children].forEach((el, i) => el.setAttribute('aria-selected',String(index === i)));
            const active = list.children[index];
            input.setAttribute('aria-activedescendant', active.id);
            active.scrollIntoView({block:'nearest'});
        }
    });
    document.addEventListener('click', e => { if (!popup.hidden && !box.contains(e.target)) close(); });
    form.addEventListener('submit', e => {
        if (!choice.value || label() !== selected) {
            e.preventDefault();
            input.setCustomValidity('Selecione uma opção encontrada no ERP.');
            input.reportValidity();
        } else if (form.getAttribute('aria-busy') === 'true') {
            e.preventDefault();
        } else {
            form.setAttribute('aria-busy','true');
            if (e.submitter) e.submitter.textContent = 'Salvando…';
        }
    });
    window.addEventListener('pageshow', event => { if (event.persisted) location.reload(); });
})();
