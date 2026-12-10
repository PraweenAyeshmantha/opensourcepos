(() => {
    const CACHE_TTL = 60000;
    const COLLAPSED_KEY = 'ospos.posCatalogCollapsed';
    const cache = new Map();
    const state = {category: '', kits: false, term: '', scrollTop: 0, meta: null};
    let root = null;
    let labels = {};
    let requestSeq = 0;
    let filterTimer = null;

    function storedCollapsed() {
        try {
            return window.localStorage.getItem(COLLAPSED_KEY) === '1';
        } catch (error) {
            return false;
        }
    }

    function storeCollapsed(collapsed) {
        try {
            window.localStorage.setItem(COLLAPSED_KEY, collapsed ? '1' : '0');
        } catch (error) {
            // Private browsing can refuse storage; the panel still toggles for this page.
        }
    }

    function cacheKey() {
        return JSON.stringify([state.kits, state.category, state.term]);
    }

    function initials(name) {
        const words = String(name).trim().split(/\s+/).filter(Boolean);
        const letters = words.length > 1 ? words[0][0] + words[1][0] : String(name).trim().slice(0, 2);
        return letters.toUpperCase();
    }

    function element(tag, className, text) {
        const node = document.createElement(tag);
        if (className) node.className = className;
        if (text !== undefined) node.textContent = text;
        return node;
    }

    function chip(label, active, select) {
        const button = element('button', 'btn btn-sm pos-chip ' + (active ? 'btn-primary' : 'btn-default'), label);
        button.type = 'button';
        button.setAttribute('aria-pressed', active ? 'true' : 'false');
        button.addEventListener('click', select);
        return button;
    }

    function renderCategories() {
        const container = root.querySelector('.pos-catalog-categories');
        container.replaceChildren();
        if (!state.meta) return;
        container.append(chip(labels.all, !state.kits && state.category === '', () => choose('', false)));
        state.meta.categories.forEach((category) => {
            container.append(chip(category, !state.kits && state.category === category, () => choose(category, false)));
        });
        if (state.meta.hasKits) {
            container.append(chip(labels.kits, state.kits, () => choose('', true)));
        }
    }

    function tile(item) {
        const button = element('button', 'btn btn-default pos-tile');
        button.type = 'button';
        button.dataset.value = item.value;
        button.append(element('span', 'pos-tile-badge', initials(item.name)));
        button.append(element('span', 'pos-tile-name', item.name));
        const meta = element('span', 'pos-tile-meta');
        meta.append(element('span', 'pos-tile-price', item.price || labels.kit));
        if (item.stock !== null) {
            meta.append(element('span', 'pos-tile-stock' + (item.low ? ' text-danger' : ''), item.stock));
        }
        button.append(meta);
        button.addEventListener('click', () => add(button, item));
        return button;
    }

    function renderItems() {
        const grid = root.querySelector('.pos-catalog-grid');
        const more = root.querySelector('.pos-catalog-more');
        const entry = cache.get(cacheKey());
        grid.replaceChildren();
        grid.setAttribute('aria-busy', entry ? 'false' : 'true');
        more.hidden = !entry || !entry.more;
        if (!entry) return;
        if (entry.items.length === 0) {
            grid.append(element('p', 'pos-catalog-empty', labels.empty));
            return;
        }
        entry.items.forEach((item) => grid.append(tile(item)));
        grid.scrollTop = state.scrollTop;
    }

    function load(append) {
        const key = cacheKey();
        const existing = cache.get(key);
        const offset = append && existing ? existing.items.length : 0;
        const seq = ++requestSeq;
        const params = new URLSearchParams({offset: String(offset)});
        if (state.kits) params.set('kits', '1');
        if (state.category) params.set('category', state.category);
        if (state.term) params.set('term', state.term);
        root.querySelector('.pos-catalog-grid').setAttribute('aria-busy', 'true');
        $.ajax({url: root.dataset.url, data: params.toString(), dataType: 'json', timeout: 20000})
            .done((data) => {
                if (seq !== requestSeq || !root) return;
                if (data.categories) state.meta = {categories: data.categories, hasKits: data.hasKits};
                const items = append && existing ? existing.items.concat(data.items) : data.items;
                cache.set(key, {items: items, more: data.more, fetchedAt: Date.now()});
                renderCategories();
                renderItems();
            })
            .fail(() => {
                if (seq !== requestSeq || !root) return;
                root.querySelector('.pos-catalog-grid').setAttribute('aria-busy', 'false');
                $.notify({message: $('<span>').text(labels.unavailable).html()}, {type: 'danger'});
            });
    }

    function choose(category, kits) {
        state.category = category;
        state.kits = kits;
        state.scrollTop = 0;
        renderCategories();
        refresh();
    }

    function refresh() {
        const entry = cache.get(cacheKey());
        renderItems();
        if (!entry || Date.now() - entry.fetchedAt > CACHE_TTL || !state.meta) load(false);
    }

    // A tile is a suggestion pick: run the register's own autocomplete select handler,
    // so duplicate checks, kits, the item editor and return mode behave as for a typed search.
    function add(button, item) {
        const input = $('#item');
        if (!input.length || input.prop('readonly') || !input.data('ui-autocomplete')) return;
        const select = input.autocomplete('option', 'select');
        if (typeof select !== 'function') return;
        button.classList.add('is-adding');
        setTimeout(() => button.classList.remove('is-adding'), 600);
        input.val(item.name).trigger('input');
        const widget = input.autocomplete('instance');
        if (widget) clearTimeout(widget.searching);
        select.call(input[0], $.Event('autocompleteselect'), {item: {value: item.value, label: item.name}});
    }

    function setCollapsed(collapsed) {
        const toggle = root.querySelector('.pos-catalog-toggle');
        root.classList.toggle('is-collapsed', collapsed);
        root.querySelector('.pos-catalog-body').hidden = collapsed;
        toggle.setAttribute('aria-expanded', collapsed ? 'false' : 'true');
        toggle.textContent = collapsed ? labels.show : labels.hide;
    }

    function mount(register) {
        root = register ? register.querySelector('#pos_catalog') : null;
        if (!root) return;
        try {
            labels = JSON.parse(root.dataset.labels || '{}');
        } catch (error) {
            labels = {};
        }
        const filter = root.querySelector('#pos_catalog_filter');
        filter.value = state.term;
        filter.addEventListener('input', () => {
            clearTimeout(filterTimer);
            filterTimer = setTimeout(() => {
                state.term = filter.value.trim();
                state.scrollTop = 0;
                refresh();
            }, 250);
        });
        root.querySelector('.pos-catalog-grid').addEventListener('scroll', (event) => {
            state.scrollTop = event.target.scrollTop;
        }, {passive: true});
        root.querySelector('.pos-catalog-more').addEventListener('click', () => load(true));
        root.querySelector('.pos-catalog-toggle').addEventListener('click', () => {
            const collapsed = !root.classList.contains('is-collapsed');
            storeCollapsed(collapsed);
            setCollapsed(collapsed);
        });
        setCollapsed(storedCollapsed());
        renderCategories();
        refresh();
    }

    window.posModern = {mount: mount};
})();
