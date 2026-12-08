/** Texto comparable: sin tildes, en minúsculas y con espacios simples. */
export function normalizeText(value) {
    return String(value ?? '').normalize('NFD').replace(/[̀-ͯ]/g, '').toLowerCase().replace(/\s+/g, ' ').trim();
}

/** Opciones cuyo texto contiene todas las palabras buscadas, en cualquier orden. */
export function filterOptions(options, query, limit = 50) {
    const words = normalizeText(query).split(' ').filter(Boolean);
    const matches = options.filter((option) => {
        const text = normalizeText(option.label);
        return words.every((word) => text.includes(word));
    });

    return { visible: matches.slice(0, limit), total: matches.length };
}

let sequence = 0;

/**
 * Convierte un select en un campo con búsqueda. El select original sigue en el formulario y es el que se envía.
 *
 * @param {HTMLSelectElement} select
 * @param {{placeholder?: string, emptyText?: string, limit?: number, remote?: boolean, onOpen?: () => void, onQuery?: (query: string) => void, onChoose?: (value: string) => void}} settings
 */
export function searchableSelect(select, settings = {}) {
    const limit = settings.limit ?? 50;
    sequence += 1;
    const base = (select.id || 'selector') + '-buscador-' + sequence;

    const wrapper = document.createElement('div');
    wrapper.className = 'catalog-combobox';
    const input = document.createElement('input');
    input.type = 'text';
    input.id = base;
    input.autocomplete = 'off';
    input.spellcheck = false;
    if (settings.remote) { input.maxLength = 255; }
    input.placeholder = settings.placeholder ?? 'Escribe para buscar';
    input.setAttribute('role', 'combobox');
    input.setAttribute('aria-autocomplete', 'list');
    input.setAttribute('aria-expanded', 'false');
    const popup = document.createElement('div');
    popup.className = 'catalog-combobox-popup';
    popup.hidden = true;
    const list = document.createElement('ul');
    list.id = base + '-opciones';
    list.className = 'catalog-combobox-list';
    list.setAttribute('role', 'listbox');
    const note = document.createElement('p');
    note.className = 'catalog-combobox-note';
    note.setAttribute('aria-live', 'polite');
    popup.append(list, note);
    wrapper.append(input, popup);
    input.setAttribute('aria-controls', list.id);
    if (select.getAttribute('aria-describedby')) {
        input.setAttribute('aria-describedby', select.getAttribute('aria-describedby'));
    }
    const label = select.id ? document.querySelector('label[for="' + CSS.escape(select.id) + '"]') : null;
    if (label) {
        label.htmlFor = input.id;
        list.setAttribute('aria-label', label.textContent.trim());
    }
    select.hidden = true;
    select.tabIndex = -1;
    select.after(wrapper);

    let query = '';
    let visible = [];
    let active = -1;
    let resultNote = '';
    const entries = () => Array.from(select.options)
        .filter((option) => !settings.remote || option.value !== '')
        .map((option) => ({ value: option.value, label: option.textContent.trim() }));
    const labelOf = (value) => entries().find((entry) => entry.value === value)?.label ?? '';
    const isOpen = () => !popup.hidden;

    const highlight = () => {
        Array.from(list.children).forEach((item, index) => item.classList.toggle('is-active', index === active));
        const current = list.children[active];
        if (current) {
            input.setAttribute('aria-activedescendant', current.id);
            current.scrollIntoView({ block: 'nearest' });
        } else {
            input.removeAttribute('aria-activedescendant');
        }
    };
    const render = () => {
        const result = filterOptions(entries(), settings.remote ? '' : query, limit);
        visible = result.visible;
        list.replaceChildren(...visible.map((entry, index) => {
            const item = document.createElement('li');
            item.id = list.id + '-' + index;
            item.className = 'catalog-combobox-option';
            item.textContent = entry.label;
            item.setAttribute('role', 'option');
            item.setAttribute('aria-selected', String(entry.value === select.value));
            item.addEventListener('mousedown', (event) => event.preventDefault());
            item.addEventListener('click', () => choose(entry.value));
            return item;
        }));
        if (active >= visible.length) {
            active = visible.length - 1;
        }
        if (resultNote) {
            note.textContent = resultNote;
        } else if (result.total === 0) {
            note.textContent = settings.emptyText ?? 'Sin coincidencias.';
        } else if (result.total > visible.length) {
            note.textContent = 'Mostrando ' + visible.length + ' de ' + result.total + '. Escribe más letras para afinar.';
        } else {
            note.textContent = result.total + (result.total === 1 ? ' opción.' : ' opciones.');
        }
        highlight();
    };
    const open = () => {
        if (isOpen()) {
            return;
        }
        popup.hidden = false;
        input.setAttribute('aria-expanded', 'true');
        render();
        settings.onOpen?.();
    };
    const close = () => {
        popup.hidden = true;
        input.setAttribute('aria-expanded', 'false');
        active = -1;
        query = '';
        input.removeAttribute('aria-activedescendant');
        input.value = labelOf(select.value);
    };
    const choose = (value) => {
        if (settings.onChoose) {
            close();
            settings.onChoose(value);
            return;
        }
        const changed = select.value !== value;
        select.value = value;
        close();
        if (changed) {
            select.dispatchEvent(new Event('change', { bubbles: true }));
        }
    };
    const addOption = (value, text) => {
        const key = String(value);
        let option = Array.from(select.options).find((current) => current.value === key);
        if (!option) {
            option = document.createElement('option');
            option.value = key;
            const next = Array.from(select.options).find((current) => current.value !== '' && current.textContent.localeCompare(text, 'es', { sensitivity: 'base' }) > 0);
            select.insertBefore(option, next ?? null);
        }
        option.textContent = text;
        if (isOpen()) {
            render();
        } else if (select.value === key) {
            input.value = text;
        }
    };

    input.addEventListener('focus', () => {
        query = '';
        input.select();
        open();
    });
    input.addEventListener('click', open);
    input.addEventListener('input', () => {
        query = input.value;
        active = query.trim() === '' ? -1 : 0;
        if (isOpen()) {
            render();
        } else {
            open();
        }
        settings.onQuery?.(query);
    });
    input.addEventListener('keydown', (event) => {
        if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
            event.preventDefault();
            open();
            if (visible.length > 0) {
                active = event.key === 'ArrowDown' ? Math.min(active + 1, visible.length - 1) : Math.max(active - 1, 0);
                highlight();
            }
        } else if (event.key === 'Enter') {
            event.preventDefault();
            if (isOpen() && visible[active]) {
                choose(visible[active].value);
            } else if (isOpen() && visible.length === 1) {
                choose(visible[0].value);
            }
        } else if (event.key === 'Escape' && isOpen()) {
            event.preventDefault();
            close();
        }
    });
    input.addEventListener('blur', close);
    select.addEventListener('change', () => {
        if (document.activeElement !== input) {
            input.value = labelOf(select.value);
        }
    });
    input.value = labelOf(select.value);

    const replaceOptions = (options, message) => {
        resultNote = message;
        const placeholder = document.createElement('option');
        placeholder.value = '';
        select.replaceChildren(placeholder, ...options.map(({ value, label }) => {
            const option = document.createElement('option');
            option.value = value;
            option.textContent = label;
            return option;
        }));
        active = query.trim() !== '' && options.length > 0 ? 0 : -1;
        if (isOpen()) { render(); }
    };

    return { input, addOption, choose, replaceOptions };
}

export function initializePresentationPicker(select, settings) {
    let timer;
    let pending;
    let units = new Map();

    const search = (term, delay) => {
        clearTimeout(timer);
        pending?.abort();
        const current = new AbortController();
        pending = current;
        units = new Map();
        picker.replaceOptions([], 'Buscando presentaciones…');
        timer = setTimeout(async () => {
            try {
                const url = new URL(settings.url, window.location.origin);
                url.searchParams.set('buscar', term);
                const response = await fetch(url, {
                    signal: current.signal,
                    credentials: 'same-origin',
                    headers: { Accept: 'application/json' },
                });
                if (!response.ok) { throw new Error('Consulta no disponible'); }
                const { data } = await response.json();
                if (pending !== current) { return; }
                units = new Map(data.map((unit) => [String(unit.id), unit]));
                const options = [...units].map(([value, unit]) => ({ value, label: settings.label(unit) }));
                const note = options.length === 30 ? 'Se muestran hasta 30. Escribe para afinar la búsqueda.' : '';
                picker.replaceOptions(options, options.length ? note : (term ? 'Sin coincidencias para esta búsqueda.' : settings.emptyText));
            } catch (error) {
                if (pending === current && error.name !== 'AbortError') {
                    picker.replaceOptions([], 'No se pudieron cargar las presentaciones. Cierra y abre el selector para reintentar.');
                }
            }
        }, delay);
    };

    const picker = searchableSelect(select, {
        placeholder: 'Nombre, presentación o código de barras',
        limit: 30,
        remote: true,
        onOpen: () => search('', 0),
        onQuery: (term) => search(term.trim(), 250),
        onChoose: (value) => {
            const unit = units.get(value);
            if (unit) { settings.onSelect(unit); }
        },
    });
}
