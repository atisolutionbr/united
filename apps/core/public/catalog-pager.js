/* Ati Solution — progressive catalog pagination. */
class KFlowCatalogPager {
    constructor(fetchPage) {
        this.fetchPage = fetchPage;
        this.items = [];
        this.sourcePage = 1;
        this.more = true;
        this.inFlight = null;
        this.total = null;
        this.searchText = [];
        this.matchCache = new Map();
    }

    async next(signal) {
        if (!this.inFlight) this.inFlight = (async () => {
            signal?.throwIfAborted();
            const result = await this.fetchPage(this.sourcePage, signal);
            if (!Array.isArray(result.items)) throw new Error('O catálogo retornou uma lista inválida.');
            this.filtered = Boolean(result.filtered);
            this.items.push(...result.items);
            this.searchText.push(...result.items.map(item => KFlowCatalogPager.normalize(`${item.value} ${item.label} ${item.barcode || ''}`)));
            if (Number.isInteger(result.total) && result.total >= 0) this.total=result.total;
            this.more = Boolean(result.more);
            this.sourcePage++;
        })().finally(() => { this.inFlight = null; });
        await this.inFlight;
    }

    matches(term = '') {
        const query = KFlowCatalogPager.normalize(term.trim());
        if (!query) return this.items;
        let cached = this.matchCache.get(query);
        if (!cached) {
            cached = {cursor: 0, items: []};
            if (this.matchCache.size >= 16) this.matchCache.delete(this.matchCache.keys().next().value);
            this.matchCache.set(query, cached);
        }
        // Normalize each ERP row once, and scan only rows added after this search.
        for (; cached.cursor < this.items.length; cached.cursor++) {
            const index = cached.cursor;
            if (this.searchText[index].includes(query)) cached.items.push(this.items[index]);
        }
        return cached.items;
    }

    static normalize(value) {
        return String(value).normalize('NFD').replace(/\p{M}/gu, '').toLocaleLowerCase('pt-BR');
    }

    async warm(signal, progress = () => {}) {
        while (this.more) { signal?.throwIfAborted(); await this.next(signal); progress(this.items.length, !this.more); }
    }

    cachedPage(number, term = '') {
        const matches = this.matches(term);
        const end = number * 20;
        return {items: matches.slice((number - 1) * 20, end), more: this.more || matches.length > end, total: !term && this.total !== null ? this.total : (this.more ? null : matches.length)};
    }

    async page(number, signal, progress = () => {}, term = '', maxSourcePages = Infinity) {
        const end = number * 20;
        let fetched = 0;
        signal?.throwIfAborted();
        // A cached match is selectable immediately, even while the rest is loading.
        progress(this.cachedPage(number, term).items, this.sourcePage - 1);
        while (this.more && this.matches(term).length < end) {
            // A rare match must not require scanning the entire ERP catalogue.
            // Keep the cursor so an explicit continuation cannot skip any rows.
            if (fetched >= maxSourcePages || (fetched > 0 && term && maxSourcePages !== Infinity && this.matches(term).length > (number - 1) * 20)) break;
            signal?.throwIfAborted();
            await this.next(signal);
            fetched++;
            signal?.throwIfAborted();
            progress(this.matches(term).slice((number - 1) * 20, end), this.sourcePage - 1);
        }
        return {...this.cachedPage(number, term), partial: this.more && this.matches(term).length < end};
    }
}
if (typeof module !== 'undefined') module.exports = KFlowCatalogPager;
else globalThis.KFlowCatalogPager = KFlowCatalogPager;
