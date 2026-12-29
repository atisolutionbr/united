(() => {
    'use strict';

    const parseItems = (value) => {
        try {
            const parsed = JSON.parse(value || '[]');
            return Array.isArray(parsed) ? parsed : [];
        } catch (_) {
            return [];
        }
    };

    const asNumber = (value, fallback = 0) => {
        if (value === null || value === undefined || String(value).trim() === '') return fallback;
        const normalized = String(value ?? '').replace(',', '.');
        const number = Number(normalized);
        return Number.isFinite(number) ? number : fallback;
    };

    const text = (value) => String(value ?? '').trim();
    const money = (value) => new Intl.NumberFormat('pt-BR', { style: 'currency', currency: 'BRL' }).format(asNumber(value));
    const quantity = (value) => new Intl.NumberFormat('pt-BR', { maximumFractionDigits: 5 }).format(asNumber(value));

    document.addEventListener('DOMContentLoaded', () => {
        const editor = document.querySelector('[data-document-editor]');
        if (!editor) {
            const list=document.querySelector('#draft-list');
            document.querySelector('[data-list-drafts]')?.addEventListener('click',()=>list?.showModal());
            list?.querySelector('[data-close-drafts]')?.addEventListener('click',()=>list.close());
            return;
        }

        const registration=document.querySelector('#registration-window');
        editor.querySelector('[data-register-item]')?.addEventListener('click',()=>registration.showModal());
        document.querySelector('[data-registration-close]')?.addEventListener('click',()=>registration.close());
        registration?.addEventListener('close',()=>catalogCaches.clear());
        const hiddenItems = editor.querySelector('[data-items-json]');
        const body = editor.querySelector('[data-items-body]');
        const message = editor.querySelector('[data-item-message]');
        const dialog = document.querySelector('[data-item-dialog]');
        const itemForm = dialog?.querySelector('[data-item-form]');
        const draftKey = editor.dataset.draftKey;
        const kind = editor.dataset.kind || '';
        const userSelect = editor.querySelector('[data-erp-application-user]');
        userSelect?.addEventListener('change', () => { editor.querySelector('[data-erp-application-token]').value = userSelect.selectedOptions[0]?.dataset.token || ''; });
        userSelect?.addEventListener('focus', async () => {
            if (userSelect.dataset.loading || userSelect.dataset.loaded) return;
            userSelect.dataset.loading = '1';
            const status = editor.querySelector('[data-erp-application-status]');
            const initial = userSelect.value;
            try {
                let page = 1, more = true, total = 0;
                while (more) {
                    status.textContent = `Consultando usuários… ${total} carregados`;
                    const url = new URL(userSelect.dataset.url, location.origin); url.searchParams.set('page', String(page++));
                    const response = await fetch(url, {headers: {Accept:'application/json'}, signal:AbortSignal.timeout(65000)});
                    const result = await response.json(); if (!response.ok) throw new Error(result.error || 'Consulta indisponível.');
                    for (const user of result.items) {
                        if (Array.from(userSelect.options).some(option => option.value === user.value)) continue;
                        const option = new Option(`${user.value} · ${user.label}`, user.value);
                        option.dataset.token = user.token; userSelect.append(option);
                    }
                    total += result.items.length; more = result.more;
                }
                if (!userSelect.value) userSelect.value = initial;
                status.textContent = `${total} usuários encontrados no ERP.`; userSelect.dataset.loaded = '1';
            } catch (error) { status.textContent = error.message; }
            finally { delete userSelect.dataset.loading; }
        });
        let items = parseItems(editor.dataset.items);
        let editingIndex = -1;

        const showMessage = (value, level = '') => {
            if (!message) return;
            message.textContent = value;
            message.className = `purchase-items__message${level ? ` is-${level}` : ''}`;
        };

        const normalizeItem = (raw, index) => ({
            type: raw?.type === 'service' ? 'service' : 'product',
            code: text(raw?.code || raw?.product_code || raw?.service_code),
            description: text(raw?.description),
            derivation: text(raw?.derivation),
            derivation_selected: raw?.derivation_selected===true || raw?.derivation_selected==='1',
            derivation_details: raw?.derivation_details && typeof raw.derivation_details==='object'?raw.derivation_details:{},
            derivation_keys: raw?.derivation_keys && typeof raw.derivation_keys==='object' ? raw.derivation_keys : {},
            warehouse: text(raw?.warehouse),
            unit: text(raw?.unit || 'UN').toUpperCase(),
            quantity: asNumber(raw?.quantity, 1),
            estimated_unit_price: asNumber(raw?.estimated_unit_price,1),
            department_choice: text(raw?.department_choice),
            priority: text(raw?.priority === '0' ? '1' : raw?.priority ?? '1'),
            transaction_code: text(raw?.transaction_code),
            cost_center: text(raw?.cost_center),
            accounting_account: text(raw?.accounting_account),
            financial_account: text(raw?.financial_account),
            erp_requester_code: text(raw?.erp_requester_code),
            application_user_code: text(raw?.application_user_code),
            requester_approval: text(raw?.requester_approval),
            purchase_group: text(raw?.purchase_group),
            stock_group: text(raw?.stock_group),
            buyer_code: text(raw?.buyer_code),
            customer_code: text(raw?.customer_code),
            asset_code: text(raw?.asset_code),
            main_asset_code: text(raw?.main_asset_code),
            sales_branch: text(raw?.sales_branch),
            sales_order_number: text(raw?.sales_order_number),
            sales_order_item: text(raw?.sales_order_item),
            requested_date: text(raw?.requested_date),
            delivery_date: text(raw?.delivery_date),
            notes: text(raw?.notes),
            sequence: index + 1,
        });

        items = items.map(normalizeItem);

        const documentField = (name) => editor.querySelector(`[name="data[${name}]"]`);
        const documentValue = (name) => text(documentField(name)?.value);
        const itemDefault = (type, field) => {
            const values = {
                transaction_code: kind === 'requests'
                    ? documentValue(type === 'service' ? 'service_transaction' : 'product_transaction')
                    : kind === 'requisitions'
                        ? documentValue('default_transaction')
                        : kind === 'purchase-orders'
                            ? documentValue(type === 'service' ? 'purchase_transaction_service' : 'purchase_transaction_product')
                            : '',
                cost_center: documentValue('cost_center'),
                accounting_account: documentValue('accounting_account'),
                financial_account: documentValue('financial_account'),
                erp_requester_code: documentValue('erp_requester_code'),
                application_user_code: documentValue('application_user_code'),
                requester_approval: documentValue('requester_approval'),
                notes: documentValue('notes'),
                requested_date: documentValue('request_date'),
            };
            return values[field] || '';
        };

        const applyVisibleDefaults = (item) => {
            ['transaction_code', 'cost_center', 'accounting_account', 'financial_account', 'erp_requester_code', 'application_user_code', 'requester_approval', 'notes', 'requested_date', 'delivery_date'].forEach((field) => {
                if (!item[field]) item[field] = itemDefault(item.type, field);
            });
            if (['requests', 'requisitions'].includes(kind)) {
                item.warehouse = item.type === 'product' ? editor.dataset.managedWarehouse : '';
                item.transaction_code = editor.dataset.managedTransaction;
                item.cost_center = item.accounting_account = item.financial_account = '';
                item.application_user_code = documentValue('application_user_code');
            }
            return item;
        };

        const button = (label, icon, className, handler) => {
            const element = document.createElement('button');
            element.type = 'button';
            element.className = className;
            element.setAttribute('aria-label', label);
            element.title = label;
            element.innerHTML = `<i class="bi bi-${icon}" aria-hidden="true"></i>`;
            element.addEventListener('click', handler);
            return element;
        };

        const priorityLabels = ['', 'Normal', 'Urgente', 'Manutenção/Obras', 'Serviços', 'Contratos'];
        const render = () => {
            items = items.map(applyVisibleDefaults);
            hiddenItems.value = JSON.stringify(items.map((item, index) => ({ ...item, sequence: index + 1 })));
            body.replaceChildren();

            if (!items.length) {
                const row = document.createElement('tr');
                row.dataset.emptyRow = '';
                const cell = document.createElement('td');
                cell.colSpan = 9;
                cell.textContent = 'Nenhum item adicionado. Inclua um produto ou serviço para continuar.';
                row.appendChild(cell);
                body.appendChild(row);
            }

            items.forEach((item, index) => {
                const row = document.createElement('tr');
                const cells = [
                    String(index + 1),
                    '',
                    '',
                    priorityLabels[Number(item.priority)] || 'Normal',
                    quantity(item.quantity),
                    item.unit,
                    money(item.estimated_unit_price),
                    item.delivery_date ? new Date(`${item.delivery_date}T12:00:00`).toLocaleDateString('pt-BR') : '—',
                ];
                cells.forEach((value, cellIndex) => {
                    const cell = document.createElement('td');
                    if (cellIndex === 1) {
                        const pill = document.createElement('span');
                        pill.className = `purchase-item-type${item.type === 'service' ? ' purchase-item-type--service' : ''}`;
                        pill.innerHTML = `<i class="bi bi-${item.type === 'service' ? 'wrench-adjustable' : 'box-seam'}" aria-hidden="true"></i>`;
                        pill.append(` ${item.type === 'service' ? 'Serviço' : 'Produto'}`);
                        cell.appendChild(pill);
                    } else if (cellIndex === 2) {
                        const strong = document.createElement('strong');
                        strong.textContent = item.code || 'Sem código';
                        const detail = document.createElement('small');
                        detail.textContent = (item.description || 'Sem descrição complementar')+(item.type==='product'&&item.derivation_selected?` · Derivação: ${item.derivation||'(em branco)'} · ${item.derivation_details.desDer||item.derivation_details.label||'Sem descrição'}`:'');
                        cell.append(strong, detail);
                        window.kflowPhotoOption?.(cell,item.type,item.code);
                    } else {
                        if(cellIndex===6 && kind==='purchase-orders'){
                            const price=document.createElement('input');
                            price.className='form-control form-control-sm';price.type='number';price.min='0.000001';price.required=true;
                            price.step='any';price.style.width='8rem';price.value=item.estimated_unit_price||'';
                            price.setAttribute('aria-label','Preço de '+item.code);
                            price.addEventListener('input',()=>{
                                item.estimated_unit_price=Number(price.value);
                                hiddenItems.value=JSON.stringify(items);
                                editor.querySelectorAll('[data-estimated-total],[data-review-total]').forEach(el=>el.textContent=money(items.reduce((sum,i)=>sum+i.quantity*i.estimated_unit_price,0)));
                            });
                            cell.append(price);
                        } else if (cellIndex===4 && kind!=='purchase-orders') {
                            const qty=document.createElement('input');
                            qty.className='form-control form-control-sm';qty.type='number';
                            qty.min='0.00001';qty.step='any';qty.value=item.quantity;qty.style.width='7rem';
                            qty.setAttribute('aria-label','Quantidade de '+item.code);
                            qty.addEventListener('keydown',ev=>{
                                if(!['ArrowUp','ArrowDown'].includes(ev.key)) return;
                                ev.preventDefault();
                                qty.value=Math.max(0.00001,Number(qty.value)+(ev.key==='ArrowUp'?1:-1)).toFixed(5).replace(/\.?0+$/,'');
                                qty.dispatchEvent(new Event('input'));
                            });
                            qty.addEventListener('input',()=>{
                                item.quantity=Number(qty.value);
                                hiddenItems.value=JSON.stringify(items);
                                const total=money(items.reduce((sum,i)=>sum+i.quantity*i.estimated_unit_price,0));
                                editor.querySelectorAll('[data-estimated-total],[data-review-total]').forEach(el=>el.textContent=total);
                            });
                            cell.append(qty);
                        } else cell.textContent = value;
                    }
                    row.appendChild(cell);
                });
                const actions = document.createElement('td');
                actions.className = 'text-end text-nowrap';
                actions.append(
                    button('Editar item', 'pencil', 'btn btn-sm btn-outline-primary me-1', () => openItem(item, index)),
                    button('Excluir item', 'trash3', 'btn btn-sm btn-outline-danger', () => {
                        items.splice(index, 1);
                        render();
                        showMessage('Item removido do documento.', 'success');
                    }),
                );
                row.appendChild(actions);
                body.appendChild(row);
            });

            const summary=editor.querySelector('[data-need-summary]');
            if(summary)summary.value=items.map(it=>it.notes).filter(Boolean).join(' · ');
            const totals = items.reduce((sum, item) => sum + item.quantity * item.estimated_unit_price, 0);
            const products = items.filter((item) => item.type === 'product').length;
            const services = items.length - products;
            const setMetric = (selector, value) => {
                const target = editor.querySelector(selector);
                if (target) target.textContent = value;
            };
            setMetric('[data-item-count]', String(items.length));
            setMetric('[data-product-count]', String(products));
            setMetric('[data-service-count]', String(services));
            setMetric('[data-estimated-total]', money(totals));
            setMetric('[data-review-items]', `${items.length} item(ns)`);
            setMetric('[data-review-total]', money(totals));
            setMetric('[data-review-ready]', items.length ? 'Itens prontos para salvar' : 'Inclua os itens');
        };

        const syncItemType = () => {
            if (!itemForm) return;
            const type = itemForm.elements.namedItem('type')?.value === 'service' ? 'service' : 'product';
            const isProduct = type === 'product';
            const codeLabel = dialog?.querySelector('[data-item-code-label]');
            if (codeLabel) codeLabel.textContent = isProduct ? 'Código do produto no ERP' : 'Código do serviço no ERP';
            dialog?.querySelectorAll('[data-product-only]').forEach((field) => {
                field.hidden = !isProduct;
                field.querySelectorAll('input, select, textarea').forEach((input) => { input.disabled = !isProduct; });
            });
            const transaction = itemForm.querySelector('[data-item-transaction]');
            if (transaction) transaction.placeholder = itemDefault(type, 'transaction_code') || 'Use a transação deste item';
        };

        const catalogResults = dialog?.querySelector('[data-item-catalog-results]');
        const catalogSearch = dialog?.querySelector('[data-item-catalog-search]');
        let catalogController;
        let catalogTimer;
        let catalogPager;
        const catalogCaches = new Map();
        const catalogWarmers = new Map();
        const catalogCounters = new Map();
        const catalogTotal = document.createElement('p');
        catalogTotal.className = 'kflow-input-help';
        catalogTotal.setAttribute('aria-live', 'polite');
        catalogResults?.before(catalogTotal);
        const updateCatalogTotal = () => {
            if (!catalogPager) return;
            const count = catalogPager.matches(catalogSearch?.value || '').length;
            const term=catalogSearch?.value.trim()||'';
            const total=(!term || catalogPager.filtered) && catalogPager.total!==null ? catalogPager.total : (!catalogPager.more ? count : null);
            catalogTotal.textContent = total===null ? 'Total de registros: consultando a origem…' : `Total de registros: ${new Intl.NumberFormat('pt-BR').format(total)}`;
        };
        let catalogRevision = 0;
        const cancelCatalog = () => {
            clearTimeout(catalogTimer);
            catalogRevision++;
            catalogController?.abort();
        };
        const renderCatalog = (entries, target = catalogResults) => {
            target.replaceChildren();
            entries.forEach((entry) => {
                const option = document.createElement('button');
                option.type = 'button';
                option.className = 'purchase-item-catalog__option';
                const codeLabel = document.createElement('strong');
                codeLabel.textContent = entry.value;
                const descriptionLabel = document.createElement('span');
                descriptionLabel.textContent = entry.label || 'Sem descrição';
                option.append(codeLabel, descriptionLabel);
                window.kflowPhotoOption?.(option,entry.itemType || itemForm.elements.namedItem('type').value,entry.value);
                option.addEventListener('click', () => {
                    cancelCatalog();
                    if (entry.itemType) {
                        itemForm.elements.namedItem('type').value=entry.itemType;
                        syncItemType();
                    }
                    catalogTotal.textContent='';
                    const code = itemForm.elements.namedItem('code');
                    const description = itemForm.elements.namedItem('description');
                    if (code && 'value' in code) code.value = entry.value || '';
                    if (description && 'value' in description) description.value = entry.label || '';
                    if (entry.unit) itemForm.elements.namedItem('unit').value = entry.unit;
                    const average=Number(entry.average_price);
                    if(kind==='purchase-orders' && entry.average_price!==null && entry.average_price!==undefined && Number.isFinite(average) && average>=0) itemForm.elements.namedItem('estimated_unit_price').value=String(average);
                    if (catalogSearch) catalogSearch.value = `${entry.value} · ${entry.label || ''}`;
                    catalogResults.replaceChildren();
                    const selected = document.createElement('div');
                    selected.className = 'purchase-item-selected';
                    const selectedLabel = document.createElement('strong');
                    selectedLabel.textContent = `${entry.value} · ${entry.label || ''}`;
                    selected.append(selectedLabel);
                    window.kflowPhotoPreview?.(selected,itemForm.elements.namedItem('type')?.value==='service'?'service':'product',entry.value);
                    catalogResults.append(selected);
                    itemForm.dataset.derivationKeys=JSON.stringify({family:entry.family||'',origin_code:entry.origin||'',unit:entry.unit||''});
                    itemForm.dispatchEvent(new CustomEvent('kflow:catalog-selected',{bubbles:true,detail:entry}));
                });
                target.appendChild(option);
            });
        };
        const renderCatalogPage = (payload, page, error = '') => {
            renderCatalog(payload.items);
            if (!payload.items.length && !error) catalogResults.textContent = payload.partial ? 'Nenhum resultado neste trecho do catálogo. Continue a busca para consultar os próximos itens.' : 'Nenhum item encontrado nesta pesquisa.';
            if (error) {
                const message = document.createElement('p');
                message.className = 'kflow-input-help';
                message.setAttribute('role', 'status');
                message.textContent = error;
                const retry = document.createElement('button');
                retry.type = 'button'; retry.className = 'btn btn-sm btn-outline-primary';
                retry.textContent = 'Tentar novamente';
                retry.addEventListener('click', () => void loadCatalog(page));
                catalogResults.append(message, retry);
            }
            const navigation = document.createElement('nav');
            navigation.className = 'purchase-item-catalog__pagination';
            navigation.setAttribute('aria-label', 'Páginas do catálogo');
            // Only advance past a full page. A partial scan resumes on the same page.
            const more = payload.more && !payload.partial && !error;
            window.kflowPages(navigation, page, page + (more ? 1 : 0), target => void loadCatalog(target));
            if (payload.partial && payload.more && !error) {
                const resume = document.createElement('button');
                resume.type = 'button';
                resume.className = 'btn btn-sm btn-outline-primary';
                resume.textContent = 'Buscar mais resultados';
                resume.addEventListener('click', () => void loadCatalog(page));
                navigation.append(resume);
            }
            navigation.append('Até 20 itens por página');
            catalogResults.append(navigation);
        };
        const combinedSearch = async (term, signal) => {
            catalogResults.replaceChildren();
            catalogTotal.textContent='Escolha um produto ou serviço';
            await Promise.all(['product','service'].map(async type=>{
                const url=editor.dataset[type+'LookupUrl'];
                if(!url)return;
                const group=document.createElement('section'),heading=document.createElement('strong'),
                    results=document.createElement('div'),nav=document.createElement('nav');
                group.style.gridColumn='1 / -1';group.append(heading,results,nav);catalogResults.append(group);
                const label=type==='product'?'Produtos':'Serviços';
                const id=type+':'+term;
                if(catalogCaches.size>=16 && !catalogCaches.has(id))catalogCaches.delete(catalogCaches.keys().next().value);
                if(!catalogCaches.has(id))catalogCaches.set(id,new KFlowCatalogPager(async (page,requestSignal)=>{
                    const target=new URL(url,location.origin);
                    target.searchParams.set('q',term); target.searchParams.set('catalog','1');target.searchParams.set('page',page);
                    const timeout=AbortSignal.timeout(28000);
                    const response=await fetch(target,{headers:{Accept:'application/json'},signal:AbortSignal.any && requestSignal instanceof AbortSignal?AbortSignal.any([requestSignal,timeout]):timeout});
                    const data=await response.json();
                    if(!response.ok)throw new Error(data.error||'Consulta indisponível');
                    return data;
                }));
                const pager=catalogCaches.get(id);
                const show=rows=>{if(!signal.aborted)renderCatalog(rows.map(row=>({...row,itemType:type})),results);};
                const go=async page=>{
                    nav.replaceChildren();heading.textContent=label+' · Buscando…';
                    try {
                        const result=await pager.page(page,signal,show,term,2);
                        if(signal.aborted)return;
                        show(result.items);
                        heading.textContent=label+' · '+(result.items.length?'Página '+page:result.more?'Busca parcial':'Nenhum resultado');
                        window.kflowPages(nav,page,page+(result.more&&!result.partial?1:0),go);
                        if(!result.more||!result.partial)return;
                    }catch(e){
                        if(signal.aborted)return;
                        heading.textContent=label+' · Não foi possível consultar';
                        catalogCaches.delete(id);
                    }
                    const retry=document.createElement('button');retry.type='button';retry.className='btn btn-outline-primary btn-sm';
                    retry.textContent='Buscar mais';retry.onclick=()=>go(page);nav.append(retry);
                };
                await go(1);
            }));
        };
        const loadCatalog = async (page = 1) => {
            if (!itemForm || !catalogResults) return;
            cancelCatalog();
            const revision = catalogRevision;
            catalogController = new AbortController();
            const signal = catalogController.signal;
            const type = itemForm.elements.namedItem('type')?.value === 'service' ? 'service' : 'product';
            const url = editor.dataset[type === 'service' ? 'serviceLookupUrl' : 'productLookupUrl'];
            if (!url) return;
            const term = catalogSearch?.value.trim() || '';
            if (editor.dataset.process && typeof combinedSearch==='function') return combinedSearch(term,signal);
            const cacheId = term ? type + ':' + term : type;
            catalogResults.classList.toggle('purchase-item-catalog__results--suggestions', Boolean(term));
            if (!catalogCaches.has(cacheId) && catalogCaches.size >= 16) catalogCaches.delete(catalogCaches.keys().next().value);
            if (!catalogCaches.has(cacheId)) catalogCaches.set(cacheId, new KFlowCatalogPager(async (sourcePage, requestSignal) => {
                const target = new URL(url, location.origin);
                target.searchParams.set('q', term);
                target.searchParams.set('catalog', '1');
                target.searchParams.set('page', String(sourcePage));
                const response = await fetch(target, {signal: term && requestSignal instanceof AbortSignal && AbortSignal.any ? AbortSignal.any([requestSignal,AbortSignal.timeout(18000)]) : AbortSignal.timeout(85000), headers: {Accept: 'application/json'}});
                const payload = await response.json().catch(() => { throw new Error('A consulta foi interrompida. Tente novamente para continuar de onde parou.'); });
                if (!response.ok) throw new Error(payload.error || 'Não foi possível consultar o catálogo.');
                return payload;
            }));
            catalogPager = catalogCaches.get(cacheId);
            const activePager = catalogPager;
            if (catalogPager.matches(term).length < (page - 1) * 20 + 1) catalogResults.textContent = 'Consultando catálogo vinculado…';
            try {
                const payload = await activePager.page(page, signal, (entries, sourcePage) => {
                    if (revision !== catalogRevision) return;
                    renderCatalog(entries);
                    const status = document.createElement('small');
                    status.className = 'purchase-item-catalog__pagination';
                    status.textContent = `Consultando catálogo… página de origem ${sourcePage}. Você pode selecionar um resultado ou alterar a pesquisa.`;
                    catalogResults.append(status);
                }, term, 2);
                if (revision !== catalogRevision) return;
                renderCatalogPage(payload, page);
            if (!term && !catalogCounters.has(cacheId)) {
                const counterUrl=new URL(url,location.origin);counterUrl.searchParams.set('total','1');if(type==='service')counterUrl.searchParams.set('q',term);
                const currentPager=catalogPager;
                catalogCounters.set(cacheId,window.kflowFetchTotal(counterUrl).then(result=>{
                    currentPager.total=result.total;if(catalogPager===currentPager)updateCatalogTotal();
                }).catch(()=>{catalogCounters.delete(cacheId);if(catalogPager===currentPager && currentPager.more)catalogTotal.textContent='Total de registros: indisponível na origem.';}));
            }
                updateCatalogTotal();
                if (!term && activePager.more && !catalogWarmers.has(cacheId)) {
                    // Yield to typing, changing item type or closing the editor. Retain
                    // downloaded pages, but never monopolize ERP workers in the background.
                    const warmSignal={throwIfAborted(){if(revision!==catalogRevision||!dialog.open||document.hidden)throw new DOMException('Pesquisa priorizada','AbortError');}};
                    const warming = activePager.next(warmSignal).then(() => { if (catalogPager === activePager) updateCatalogTotal(); })
                        .catch(error => { if (error.name!=='AbortError' && catalogPager === activePager) catalogTotal.textContent += ' A carga foi interrompida; os itens já consultados foram preservados.'; })
                        .finally(() => catalogWarmers.delete(cacheId));
                    catalogWarmers.set(cacheId, warming);
                }
            } catch (error) {
                if (revision !== catalogRevision || signal.aborted) return;
                renderCatalogPage(activePager.cachedPage(page, term), page, error instanceof Error ? error.message : 'Não foi possível consultar o catálogo. Tente novamente.');
                updateCatalogTotal();
                if(activePager.total===null && activePager.more) catalogTotal.textContent='Total de registros: não confirmado. A consulta não foi concluída.';
            }
        };

        const delivery = itemForm?.elements.namedItem('delivery_date');
        const priority = itemForm?.elements.namedItem('priority');
        const terms={1:7,2:1,3:20,4:10,5:30};
        if(priority && editor.dataset.priorities && kind!=='purchase-orders'){
            const readTerms=async()=>{
                try{
                    const response=await fetch(editor.dataset.priorities,{signal:AbortSignal.timeout(10000)});
                    if(!response.ok)return;
                    const {rows}=await response.json();
                    for(const [code,row] of Object.entries(rows)){
                        const option=priority.querySelector('option[value="'+code+'"]');
                        if(!option||!Number.isInteger(row.days)||row.days<1)continue;
                        priorityLabels[code]=row.label;
                        terms[code]=row.days;
                        option.textContent=code+' - '+row.label+' · '+row.days+' dias';
                    }
                    if (items.length) render();
                    if(dialog.open && delivery?.dataset.suggested===delivery?.value)suggestDelivery();
                }catch{/* Keep the five configured deadlines if the directory is unavailable. */}
            };
            void readTerms();
        }
        function suggestDelivery() {
            if (!delivery || !priority) return;
            const days = terms[priority.value];
            if (days === undefined) {
                if (delivery.dataset.suggested === delivery.value) delivery.value = '';
                delete delivery.dataset.suggested;
                return;
            }
            const date = new Date();
            date.setDate(date.getDate() + days);
            delivery.value = delivery.dataset.suggested = [date.getFullYear(), date.getMonth()+1, date.getDate()]
                .map(n => String(n).padStart(2,'0')).join('-');
        }
        priority?.addEventListener('change', suggestDelivery);
        delivery?.addEventListener('input', () => delete delivery.dataset.suggested);
        const openItem = (item = null, index = -1, type = 'product') => {
            if (!dialog || !itemForm) return;
            editingIndex = index;
            itemForm.reset();
            const feedback = itemForm.querySelector('[data-form-feedback]');
            if (feedback) feedback.hidden = true;
            itemForm.dataset.derivationKeys=JSON.stringify(item?.derivation_keys||{});
            itemForm.dataset.derivationSelected=item?.derivation_selected?'1':'0';
            itemForm.dataset.derivationDetails=JSON.stringify(item?.derivation_details||{});
            if (catalogSearch) catalogSearch.value = '';
            const values = normalizeItem(item || { type }, index >= 0 ? index : items.length);
            applyVisibleDefaults(values);
            Object.entries(values).forEach(([key, value]) => {
                const field = itemForm.elements.namedItem(key === 'code' ? 'code' : key);
                if (field && 'value' in field) field.value = String(value ?? '');
            });
            const allocation=itemForm.elements.namedItem('department_choice');
            if(allocation){
                allocation.replaceChildren(new Option('Padrão · '+center.textContent,''));
                for(const opt of dept.options) if(opt.value) allocation.append(new Option(opt.text,opt.value));
                if(values.department_choice){
                    if(![...allocation.options].some(o=>o.value===values.department_choice))allocation.append(new Option('Confirme o centro anterior',values.department_choice));
                    allocation.value=values.department_choice;
                }
            }
            const typeField = itemForm.elements.namedItem('type');
            if (typeField && 'value' in typeField) typeField.value = values.type;
            syncItemType();
            if(item?.description) {
                const caption=document.createElement('strong');
                caption.textContent=item.code+' · '+item.description;
                catalogResults.before(caption);
                dialog.addEventListener('close',()=>caption.remove(),{once:true});
            }
            const title = dialog.querySelector('[data-item-dialog-title]');
            if (title) {
                const context=editor.dataset.needMode==='1' ? '' : ({requests:' à solicitação',requisitions:' à requisição'}[editor.dataset.kind]||'');
                title.textContent = (index >= 0 ? 'Editar item' : `Adicionar ${values.type === 'service' ? 'serviço' : 'produto'}`)+context;
            }
            if (delivery) delete delivery.dataset.suggested;
            if (!values.delivery_date) suggestDelivery();
            dialog.showModal();
            itemForm.dispatchEvent(new Event('kflow:item-opened',{bubbles:true}));
            void loadCatalog();
        };

        editor.querySelectorAll('[data-add-item]').forEach((element) => element.addEventListener('click', () => openItem(null, -1, element.dataset.addItem)));
        document.querySelectorAll('[data-close-item-dialog]').forEach((element) => element.addEventListener('click', () => dialog?.close()));
        itemForm?.elements.namedItem('type')?.addEventListener('change', () => { syncItemType(); void loadCatalog(); });
        dialog?.querySelector('[data-item-catalog-search-button]')?.addEventListener('click', () => void loadCatalog());
        dialog?.addEventListener('close', cancelCatalog);
        catalogSearch?.addEventListener('input', () => {
            cancelCatalog();
            const cached=catalogPager?.cachedPage(1,catalogSearch.value.trim());
            if(cached?.items.length) renderCatalog(cached.items);
            else catalogResults.textContent = 'Pesquisando…';
            catalogTimer = setTimeout(() => void loadCatalog(), 240);
        });
        catalogSearch?.addEventListener('keydown', (event) => { if (event.key === 'Enter') { event.preventDefault(); void loadCatalog(); } });

        itemForm?.addEventListener('submit', (event) => {
            event.preventDefault();
            const formData = new FormData(itemForm);
            const item = normalizeItem(Object.fromEntries(formData.entries()), editingIndex >= 0 ? editingIndex : items.length);
            item.derivation_keys=JSON.parse(itemForm.dataset.derivationKeys||'{}');
            item.derivation_selected=itemForm.dataset.derivationSelected==='1';
            item.derivation_details=JSON.parse(itemForm.dataset.derivationDetails||'{}');
            applyVisibleDefaults(item);
            if (item.type === 'service') {
                item.derivation = '';
                item.warehouse = '';
                item.purchase_group = '';
                item.buyer_code = '';
            }
            if (!item.code || item.quantity <= 0 || !item.unit) {
                window.kflowDocumentFeedback?.(itemForm, 'Informe código, unidade e quantidade maior que zero para o item.');
                return;
            }
            if (item.description.length > 250 || item.notes.length > 1000) {
                window.kflowDocumentFeedback?.(itemForm, 'A descrição ou a observação do item excede o tamanho permitido.');
                return;
            }
            const observationError=globalThis.KFlowObservationQuality?.error(item.notes);
            if(observationError){window.kflowDocumentFeedback?.(itemForm,observationError);return;}
            if (editingIndex < 0) items.push(item);
            else items[editingIndex] = item;
            render();
            dialog?.close();
            showMessage(editingIndex < 0 ? 'Item incluído no documento.' : 'Item atualizado.', 'success');
        });

        const saved = editor.querySelector('[data-saved-draft]');
        const info = saved.querySelector('[data-draft-info]');
        const dept = editor.querySelector('[data-department]');
        const center = editor.querySelector('[data-selected-center]');
        const browse = editor.querySelector('[data-centers]');
        const centerStatus = editor.querySelector('[data-centers-status]');
        const syncCenter = () => center.textContent = dept.selectedOptions[0]?.dataset.center || center.dataset.default || 'Selecione';
        dept.addEventListener('change',syncCenter);
        syncCenter();
        let centerPage=1;
        browse.onclick=async()=>{
            browse.disabled=true;
            centerStatus.textContent='Consultando…';
            try {
                const response=await fetch(browse.dataset.centers+'&page='+centerPage,{signal:AbortSignal.timeout(25000)});
                const data=await response.json();
                if(!response.ok)throw Error(data.error);
                for(const row of data.items) {
                    const option = new Option(row.label+' · '+row.code,'erp:'+row.choice);
                    option.dataset.center=row.code;
                    dept.append(option);
                }
                centerStatus.textContent=data.items.length?'Escolha na lista de departamentos.':'Nenhum outro centro encontrado.';
                if(data.more){centerPage++;browse.textContent='Carregar mais centros';}
                else browse.hidden=true;
                dept.focus();
            }catch{centerStatus.textContent='Consulta não concluída. Tente novamente.';}
            finally{browse.disabled=false;}
        };
        document.querySelector('[data-purchase-error]')?.focus();
        let serverDraft=JSON.parse(saved.dataset.content);
        if(!serverDraft)try{
            if(localStorage.getItem(draftKey)){saved.hidden=false;info.textContent='Rascunho anterior neste navegador';}
        }catch{}
        const saveDraft=async(event)=>{
            const btn=event.currentTarget;
            btn.disabled=true;
            const fd=new FormData(editor);
            fd.set('save_draft','1');
            fd.set('items_json',JSON.stringify(items));
            try {
                const r=await fetch(location.href,{method:'POST',body:fd,signal:AbortSignal.timeout(15000)});
                const out=await r.json();
                if(!r.ok||!out.revision)throw Error(out.error||'Não foi possível salvar.');
                const previous=editor.elements.draft_revision.value;
        const target=new URL(location.href);target.searchParams.set('draft',out.revision);
        history.replaceState(null,'',target);
        const row=document.createElement('a');row.className='kf-draft';row.href=target.href;row.dataset.draftRef=out.revision;
        row.textContent='Agora · '+(items[0]?.description || 'Sem itens')+' · '+items.length+' itens · Editar →';
        document.querySelectorAll('[data-draft-ref]').forEach(a=>{if(a.dataset.draftRef===previous)a.remove()});
        document.querySelectorAll('[data-empty-draft]').forEach(a=>a.remove());
        document.querySelectorAll('[data-draft-list],[data-today-drafts]').forEach(a=>a.prepend(row.cloneNode(true)));
        document.querySelector('[data-draft-count]').textContent=document.querySelectorAll('[data-draft-list] a').length;
        editor.elements.draft_revision.value=out.revision;
                editor.elements.draft_used.value='1';
                const values=Object.fromEntries([...fd].filter(([k])=>k.startsWith('data[')||k==='department'));
                serverDraft={values,items:JSON.parse(fd.get('items_json'))};
                saved.hidden=false;
                info.textContent='Rascunho salvo agora nesta filial';
                showMessage('Rascunho salvo no KFlow360. Ao voltar, clique em Retomar rascunho.','success');
                try{localStorage.removeItem(draftKey);}catch{}
            }catch(err){showMessage(err instanceof SyntaxError?'Sessão expirada. Reabra o portal.':err.message,'error');}
            finally{btn.disabled=false;}
        };
        const loadDraft = () => {
            if (!draftKey) return;
            try {
                const draft = serverDraft || JSON.parse(localStorage.getItem(draftKey) || 'null');
                if (!draft || !draft.values || !Array.isArray(draft.items)) throw new Error('missing');
                Object.entries(draft.values).forEach(([name, value]) => {
                    if (name==='department' && value && ![...dept.options].some(o=>o.value===value)) {dept.required=true;info.textContent='Confirme novamente o departamento ou centro do ERP.';}
                    const escapedName = window.CSS?.escape
                        ? window.CSS.escape(name)
                        : name.replace(/["\\]/g, '\\$&');
                    const fields = editor.querySelectorAll(`[name="${escapedName}"]`);
                    fields.forEach((field) => {
                        if (field.type === 'checkbox') field.checked = String(value) === '1';
                        else field.value = value;
                    });
                });
                editor.elements.draft_used.value=serverDraft?'1':'0';syncCenter();
                items = draft.items.map(normalizeItem);
                render();
                syncNewProduct();
                showMessage('Rascunho carregado. Revise os dados antes de salvar.', 'success');
            } catch (_) {
                showMessage('Nenhum rascunho válido foi encontrado neste navegador.', 'error');
            }
        };

        editor.querySelector('[data-save-draft]')?.addEventListener('click', saveDraft);
        saved.querySelector('[data-resume]').addEventListener('click', loadDraft);
        const picker=document.querySelector('#draft-list');
    document.querySelector('[data-list-drafts]')?.addEventListener('click',()=>picker.showModal());
    picker?.querySelector('[data-close-drafts]')?.addEventListener('click',()=>picker.close());
    if(saved.dataset.open==='1')queueMicrotask(loadDraft);

        const newProductToggle = editor.querySelector('[data-new-product-toggle]');
        const syncNewProduct = () => {
            const isEnabled = Boolean(newProductToggle?.checked);
            editor.querySelectorAll('input[type="hidden"][name="data[new_product]"]').forEach(input=>input.value='0');
            editor.querySelectorAll('[data-new-product-field]').forEach((field) => {
                field.hidden = !isEnabled;
                field.querySelectorAll('input,select,textarea').forEach(input=>{input.disabled=!isEnabled;input.required=isEnabled&&['data[new_product_name]','data[new_product_unit]'].includes(input.name);});
            });
        };
        newProductToggle?.addEventListener('change', syncNewProduct);

        editor.addEventListener('submit', (event) => {
            if (!items.length) {
                event.preventDefault();
                showMessage('Inclua ao menos um produto ou serviço antes de salvar.', 'error');
                window.kflowDocumentFeedback?.(editor,'Inclua ao menos um produto ou serviço antes de salvar.');
                editor.querySelector('[data-add-item]')?.focus();
                return;
            }
            hiddenItems.value = JSON.stringify(items.map((item, index) => ({ ...item, sequence: index + 1 })));
            if(editor.dataset.process && kind!=='purchase-orders'){
                const consent=editor.querySelector('[name="confirmed_direct"]');
                if(consent) consent.value='0';
                const send=editor.dataset.direct==='1' && !newProductToggle?.checked && !items.some(i=>i.new_product==='1');
                const centers=[...new Set(items.map(i=>[...(dept?.options||[])].find(o=>i.department_choice && o.value===i.department_choice)?.dataset.center || center?.textContent || 'Não informado'))];
                const question='Conferiu os dados? Deseja fazer a '+editor.dataset.process+(send?' e enviar ao ERP?':' e encaminhar para validação?');
                if(!window.confirm(question+'\n\nEmpresa '+editor.dataset.company+' · Filial '+editor.dataset.branch+'\nCentros de custo · '+centers.join(', ')+'\nItens · '+items.length+' ('+items.filter(i=>i.type==='service').length+' serviços)')){
                    event.preventDefault();return;
                }
                if (send && consent) consent.value='1';
            }
            const submit=event.submitter;if(submit){submit.disabled=true;submit.textContent='Salvando documento…';}
        });

        render();
        syncNewProduct();
    });
})();

// Labels remain visible; titles add guidance without new configuration controls.
document.querySelectorAll('.purchase-field').forEach(label=>{const field=label.querySelector('input:not([type=hidden]),select,textarea');if(!field||field.title)return;const text=(label.querySelector('.purchase-field__label')?.textContent||label.firstChild?.textContent||'').trim();if(text)field.title=field.readOnly?'Preenchido automaticamente conforme a empresa, filial e vínculo do usuário.':(field.hasAttribute('data-meaningful-observation')?'Descreva a aplicação com pelo menos 20 caracteres e 15 letras ou números.':`Informe ${text.replace(/\*/g,'').trim().toLocaleLowerCase('pt-BR')}.`);});

// One selection fills both fields. Editing either invalidates the previous pair.
(() => {
    const form=document.querySelector('[data-vendor-search]');
    if (!form) return;
    const code=form.elements.namedItem('data[supplier_code]');
    const name=form.elements.namedItem('data[supplier_name]');
    if (!code || !name) return;
    const panel=document.createElement('div');
    panel.className='purchase-field purchase-field--wide d-grid gap-1';
    panel.setAttribute('aria-live','polite');
    name.closest('label').after(panel);
    name.placeholder='Nome, código, CPF ou CNPJ';
    let timer, controller, revision=0;
    function stop(){
        revision++;
        clearTimeout(timer);
        controller?.abort();
        panel.replaceChildren();
    }
    const button=(text,action)=>{
        const b=document.createElement('button');
        b.type='button';
        b.className='btn btn-outline-primary text-start text-wrap';
        b.textContent=text;
        b.addEventListener('click',action);
        panel.append(b);
    };
    async function search(term,page=1){
        stop();
        const current=revision;
        controller=new AbortController();
        const timeout=setTimeout(()=>controller.abort(),15000);
        panel.textContent='Procurando fornecedor…';
        const url=new URL(form.dataset.vendorSearch,location.origin);
        url.searchParams.set('q',term);
        url.searchParams.set('page',page);
        try {
            const response=await fetch(url,{signal:controller.signal,headers:{Accept:'application/json'}});
            const data=await response.json();
            if(current!==revision)return;
            if(!response.ok)throw new Error();
            panel.textContent=data.items.length?'Selecione o fornecedor':'Nenhum fornecedor ativo encontrado.';
            for(const row of data.items)button([row.value,row.label,row.document].filter(Boolean).join(' · '),()=>{
                stop();
                code.value=row.value;
                name.value=row.label;
                form.dispatchEvent(new Event('change',{bubbles:true}));
            });
            if(page>1)button('Anterior',()=>search(term,page-1));
            if(data.more)button('Próxima',()=>search(term,page+1));
        } catch {
            if(current===revision)panel.textContent='Consulta indisponível. Confira a conexão da filial.';
        } finally {clearTimeout(timeout);}
    }
    for(const field of [code,name]){
        field.autocomplete='off';
        field.addEventListener('input',()=>{
            stop();
            (field===name?code:name).value='';
            const term=field.value.trim();
            if(term.length>=2 || /^[0-9]$/.test(term)) timer=setTimeout(()=>search(term),280);
            else if(term) panel.textContent='Digite mais uma letra para pesquisar.';
        });
        field.addEventListener('keydown',e=>{
            if(e.key==='Escape')stop();
            if(e.key==='Enter'){e.preventDefault();if(field.value.trim())search(field.value.trim());}
        });
    }
})();
