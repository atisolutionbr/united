(() => {
    const initializePlatformUsers = () => {
        const form = document.querySelector('[data-platform-user-form]');
        if (!(form instanceof HTMLFormElement) || form.dataset.userEditorInitialized === '1') return;
        form.dataset.userEditorInitialized = '1';

        const accountSelect = form.querySelector('[data-platform-user-select]');
        const accountId = form.querySelector('[data-platform-user-id]');
        const username = form.querySelector('[data-platform-user-username]');
        const name = form.querySelector('[data-platform-user-name]');
        const email = form.querySelector('[data-platform-user-email]');
        const password = form.querySelector('[data-platform-user-password]');
        const userType=form.querySelector('[data-platform-user-type]');
        const approverBox=form.querySelector('[data-approver-users]');
        const approvalInputs=()=>Array.from(form.querySelectorAll('[name="approval_users[]"]'));
        const managedInputs=()=>Array.from(form.querySelectorAll('[name="managed_users[]"]'));
        const showApprovers=()=>{ if(approverBox)approverBox.hidden=userType?.value!=='approver'; approvalInputs().forEach(input=>{input.disabled=input.value===accountId?.value; if(input.disabled)input.checked=false;}); };
        userType?.addEventListener('change',showApprovers);
        form.querySelector('[data-approver-search]')?.addEventListener('input',event=>{const q=event.target.value.toLocaleLowerCase();form.querySelectorAll('[data-approver-option]').forEach(row=>{row.classList.toggle('d-none',!row.textContent.toLocaleLowerCase().includes(q));});});
        const passwordLabel = form.querySelector('[data-platform-user-password-label]');
        const passwordHelp = form.querySelector('[data-platform-user-password-help]');
        const heading = form.closest('.kflow-surface')?.querySelector('[data-platform-user-heading]');
        const cards = () => Array.from(form.querySelectorAll('[data-connection-card]'));
        const permissionInputs = () => Array.from(form.querySelectorAll('[data-platform-permission]')).filter((input) => input instanceof HTMLInputElement);
        const defaultPermissions = new Set(permissionInputs().filter((input) => input.checked).map((input) => input.value));
        const identityKeys = ['identifier', 'name', 'email', 'cost_center_code', 'cost_center_name'];

        const connectionCard = (connectionId) => cards().find((card) => String(card.dataset.connectionId) === String(connectionId));
        const valueFor = (source, key) => {
            if (source instanceof HTMLOptionElement) return source.getAttribute(`data-${key}`) || '';
            if (!source || typeof source !== 'object') return '';
            const camelCase = key.replace(/_([a-z])/g, (_match, letter) => letter.toUpperCase());
            return source[key] ?? source[camelCase] ?? '';
        };
        const updateMode = card => {
            const local = card.querySelector('[data-platform-only]').checked;
            const enabled = card.querySelector('[data-connection-checkbox]').checked;
            card.querySelector('[data-erp-directory]').hidden = local;
            for (const field of card.querySelectorAll('[data-erp-user-select], [data-erp-identity]')) {
                const key = field.dataset.erpIdentity;
                if (key?.startsWith('cost_center')) continue;
                field.parentElement.hidden = local;
                if (key) field.disabled = local;
            }
            const center = card.querySelector('[data-erp-identity="cost_center_code"]');
            const dept=card.querySelector('[data-department-mode]');
            card.querySelector('[data-department-mode-wrap]').hidden=!local;
            dept.disabled=!enabled || !local;
            card.querySelectorAll('[data-allowed-dept]').forEach(field=>field.disabled=!enabled);
        center.required = enabled && local && !dept.checked && !card.querySelector('[data-allowed-dept]:checked');
            center.maxLength = local ? (card.dataset.erpName.toLowerCase()==='senior' ? 9 : 30) : 80;
            center.placeholder = center.required ? 'Centro de custo obrigatório' : 'Código do centro de custo';
        };
        const fillIdentity = (card, identity = {}) => {
            for (const key of identityKeys) {
                const field = card.querySelector(`[data-erp-identity="${key}"]`);
                if (field instanceof HTMLInputElement) field.value = String(valueFor(identity, key) || '');
            }
            card.querySelectorAll('[data-allowed-dept]').forEach(field=>field.checked=(identity.departments||[]).map(String).includes(field.value));
        card.querySelector('[data-platform-only]').checked = !!identity.platformOnly;
            card.querySelector('[data-department-mode]').checked=!!identity.departmentMode;
            updateMode(card);
        };
        cards().forEach(card => {
            const mode = card.querySelector('[data-platform-only]');
            const check = card.querySelector('[data-connection-checkbox]');
            card.querySelector('[data-department-mode]').addEventListener('change',()=>updateMode(card));
            mode.addEventListener('change', () => {
                if (mode.checked) check.checked = true;
                updateMode(card);
            });
            card.querySelectorAll('[data-allowed-dept]').forEach(field=>field.addEventListener('change',()=>updateMode(card)));
        check.addEventListener('change', () => updateMode(card));
        });
        const clearConnections = () => cards().forEach((card) => {
            const checkbox = card.querySelector('[data-connection-checkbox]');
            if (checkbox instanceof HTMLInputElement) checkbox.checked = false;
            fillIdentity(card);
        });
        const setPermissions = (permissions) => {
            const effective = permissions;
            permissionInputs().forEach((input) => { input.checked = effective.has(input.value); });
        };
        const resetToNew = () => {
            if (accountSelect instanceof HTMLSelectElement) accountSelect.value = '';
            if (accountId instanceof HTMLInputElement) accountId.value = '';
            if(userType)userType.value='normal';
            approvalInputs().forEach(input=>input.checked=false);showApprovers();
            managedInputs().forEach(input=>{input.checked=false;input.disabled=false;});
            if (username instanceof HTMLInputElement) { username.value = ''; username.readOnly = false; }
            if (name instanceof HTMLInputElement) name.value = '';
            if (email instanceof HTMLInputElement) email.value = '';
            if (password instanceof HTMLInputElement) { password.value = ''; password.required = true; }
            if (passwordLabel) passwordLabel.textContent = 'Senha inicial';
            if (passwordHelp) passwordHelp.textContent = 'Use ao menos oito caracteres.';
            if (heading) heading.textContent = 'Nova conta';
            clearConnections();
            setPermissions(defaultPermissions);
        };
        const loadAccount = () => {
            if (!(accountSelect instanceof HTMLSelectElement) || !accountSelect.value) { resetToNew(); return; }
            const option = accountSelect.selectedOptions[0];
            if (!(option instanceof HTMLOptionElement)) return;
            if (accountId instanceof HTMLInputElement) accountId.value = option.value;
            if(userType)userType.value=option.dataset.userType||'normal';
            const managed=JSON.parse(option.dataset.managedUsers||'[]').map(String);managedInputs().forEach(input=>{input.checked=managed.includes(input.value);input.disabled=input.value===accountId.value;});
            const assigned=JSON.parse(option.dataset.approvalUsers||'[]').map(String);approvalInputs().forEach(input=>input.checked=assigned.includes(input.value));showApprovers();
            if (username instanceof HTMLInputElement) { username.value = option.dataset.username || ''; username.readOnly = true; }
            if (name instanceof HTMLInputElement) name.value = option.dataset.name || '';
            if (email instanceof HTMLInputElement) email.value = option.dataset.email || '';
            if (password instanceof HTMLInputElement) { password.value = ''; password.required = false; }
            if (passwordLabel) passwordLabel.textContent = 'Nova senha (opcional)';
            if (passwordHelp) passwordHelp.textContent = 'Deixe em branco para manter a senha atual.';
            if (heading) heading.textContent = `Editar conta: ${option.dataset.name || option.dataset.username || 'usuário'}`;

            let memberships = [];
            try { memberships = JSON.parse(option.dataset.memberships || '[]'); } catch { memberships = []; }
            if (!Array.isArray(memberships)) memberships = [];
            clearConnections();
            const permissions = new Set();
            memberships.forEach((membership) => {
                if (!membership?.connectionId) return;
                const card = connectionCard(membership.connectionId);
                if (!card) return;
                const checkbox = card.querySelector('[data-connection-checkbox]');
                if (checkbox instanceof HTMLInputElement) checkbox.checked = true;
                fillIdentity(card, membership);
                if (Array.isArray(membership.permissions)) membership.permissions.forEach((permission) => permissions.add(String(permission)));
            });
            setPermissions(permissions);
        };

        accountSelect?.addEventListener('change', loadAccount);
        const companyFilter=form.querySelector('[data-company-filter]'),branchFilter=form.querySelector('[data-branch-filter]');
        const branches=Array.from(form.querySelectorAll('[data-branch-card]'));
        const companyLabels=new Map(branches.map(row=>[row.dataset.companyKey,row.dataset.companyLabel]));
        companyLabels.forEach((label,key)=>companyFilter?.add(new Option(label,key)));
        const filterBranches=()=>branches.forEach(row=>row.hidden=Boolean((companyFilter.value&&row.dataset.companyKey!==companyFilter.value)||(branchFilter.value&&row.dataset.branchId!==branchFilter.value)));
        const refreshBranches=()=>{branchFilter.replaceChildren(new Option('Todas as filiais',''));branches.filter(row=>!companyFilter.value||row.dataset.companyKey===companyFilter.value).forEach(row=>branchFilter.add(new Option(row.dataset.companyLabel+' · '+row.dataset.branchLabel,row.dataset.branchId)));filterBranches();};
        companyFilter?.addEventListener('change',refreshBranches);branchFilter?.addEventListener('change',filterBranches);if(companyFilter&&branchFilter)refreshBranches();
        // Show an invalid branch even when a company or branch filter hid its inputs.
        form.addEventListener('invalid', event => {
            const branch=event.target.closest('[data-branch-card]');
            if (!branch?.hidden || !companyFilter || !branchFilter) return;
            companyFilter.value='';
            refreshBranches();
        }, true);
        form.querySelectorAll('[data-copy-company]').forEach(button=>button.addEventListener('click',()=>{
            const source=button.closest('[data-connection-card]'),group=source.closest('[data-branch-card]').dataset.companyKey;
            const identity={departmentMode:source.querySelector('[data-department-mode]').checked,platformOnly:source.querySelector('[data-platform-only]').checked};identityKeys.forEach(key=>identity[key]=source.querySelector(`[data-erp-identity="${key}"]`)?.value||'');
            const links=[...source.querySelectorAll('[data-allowed-dept]:checked')].map(x=>x.dataset.link);
    const missing=[];
    branches.filter(row=>row.dataset.companyKey===group).forEach(row=>row.querySelectorAll('[data-connection-card]').forEach(card=>{
        if(card.dataset.erpName!==source.dataset.erpName)return;
        const departments=[...card.querySelectorAll('[data-allowed-dept]')].filter(x=>links.includes(x.dataset.link)).map(x=>x.value);
        if(departments.length!==links.length){missing.push(row.dataset.companyBranch||card.dataset.connectionId);return;}
        card.querySelector('[data-connection-checkbox]').checked=true;fillIdentity(card,{...identity,departments});
    }));
    if(missing.length)alert('Filiais sem departamento correspondente. Dados preservados. Confira '+missing.join(', '));
        }));
        document.querySelector('[data-new-platform-user]')?.addEventListener('click', resetToNew);
        document.querySelectorAll('[data-edit-platform-user]').forEach((button) => button.addEventListener('click', () => {
            if (!(accountSelect instanceof HTMLSelectElement)) return;
            const option = Array.from(accountSelect.options).find((candidate) => candidate.value === button.dataset.userId);
            if (!option) return;
            accountSelect.value = option.value;
            loadAccount();
            form.scrollIntoView({ behavior: 'smooth', block: 'start' });
        }));

        form.querySelectorAll('[data-erp-directory]').forEach((button) => button.addEventListener('click', async () => {
            if (!(button instanceof HTMLButtonElement) || !button.dataset.url) return;
            const card = button.closest('[data-connection-card]');
            const select = card?.querySelector('[data-erp-user-select]');
            const status = card?.querySelector('[data-erp-directory-status]');
            if (!(card instanceof HTMLElement) || !(select instanceof HTMLSelectElement)) return;
            const original = button.innerHTML;
            button.disabled = true;
            button.innerHTML = '<span class="spinner-border spinner-border-sm" aria-hidden="true"></span> Consultando';
            if (status) status.textContent = 'Consultando usuários no ERP…';
            try {
                const response = await fetch(button.dataset.url, { headers: { Accept: 'application/json' }, credentials: 'same-origin', signal: AbortSignal.timeout(15000) });
                const result = await response.json();
                if (!response.ok || !result.ok) throw new Error(result.message || 'Não foi possível consultar os usuários do ERP.');
                const users = Array.isArray(result.users) ? result.users : [];
                select.replaceChildren(new Option(users.length ? 'Selecione um usuário retornado pelo ERP' : 'Nenhum usuário retornado', ''));
                users.forEach((erpUser) => {
                    const option = new Option([erpUser.name || erpUser.identifier || 'Usuário', erpUser.email || ''].filter(Boolean).join(' · '), String(erpUser.identifier || ''));
                    identityKeys.forEach((key) => option.setAttribute(`data-${key}`, String(valueFor(erpUser, key) || '')));
                    select.append(option);
                });
                select.disabled = users.length === 0;
                if (status) status.textContent = users.length ? `${users.length} usuário(s) retornado(s). Selecione um para preencher o vínculo.` : 'A operação foi consultada, mas não retornou usuários.';
            } catch (error) {
                if (status) status.textContent = error instanceof Error ? error.message : 'Não foi possível consultar os usuários do ERP.';
            } finally {
                button.disabled = false;
                button.innerHTML = original;
            }
        }));
        form.querySelectorAll('[data-erp-user-select]').forEach((select) => select.addEventListener('change', () => {
            if (!(select instanceof HTMLSelectElement)) return;
            const card = select.closest('[data-connection-card]');
            const option = select.selectedOptions[0];
            if (!(card instanceof HTMLElement) || !(option instanceof HTMLOptionElement) || !option.value) return;
            fillIdentity(card, option);
            const checkbox = card.querySelector('[data-connection-checkbox]');
            if (checkbox instanceof HTMLInputElement) checkbox.checked = true;
        }));
    };

    if ('loading' === document.readyState) document.addEventListener('DOMContentLoaded', initializePlatformUsers, { once: true });
    else initializePlatformUsers();
})();
