const MAX_MONEY = 999999999999999999n;

export function moneyUnits(value) {
    if (typeof value !== 'string' || !/^(0|[1-9][0-9]{0,13})(\.[0-9]{1,4})?$/.test(value)) {
        throw new Error('Importe inválido');
    }
    const [integer, fraction = ''] = value.split('.');
    return BigInt(integer) * 10000n + BigInt(fraction.padEnd(4, '0'));
}

export function quantity(value) {
    if (typeof value !== 'string' || !/^[1-9][0-9]{0,19}$/.test(value) || BigInt(value) > 18446744073709551615n) {
        throw new Error('Cantidad inválida');
    }
    return BigInt(value);
}

/** Muestra el importe con dos decimales (12.50); solo agrega el tercero o cuarto si son distintos de cero (0.125). */
export function formatMoney(value) {
    if (value < 0n || value > MAX_MONEY) {
        throw new Error('Importe fuera de rango');
    }
    return (value / 10000n).toString() + '.' + (value % 10000n).toString().padStart(4, '0').replace(/0{1,2}$/, '');
}

/** Presenta un importe recibido del servidor (12.5000 → 12.50). Si no es un importe válido, lo deja como está. */
export function displayMoney(value) {
    try { return formatMoney(moneyUnits(value)); }
    catch { return value; }
}

export function previewTotal(rows) {
    let total = 0n;
    const subtotals = rows.map((row) => {
        const subtotal = quantity(row.cantidad) * moneyUnits(row.costo_unitario);
        total += subtotal;
        return formatMoney(subtotal);
    });
    return { subtotals, total: formatMoney(total) };
}

export function receptionBalance(values, expected, factor) {
    const assigned = values.reduce((sum, value) => sum + quantity(value), 0n);
    const required = quantity(expected);
    const base = assigned * quantity(factor);
    if (base > 18446744073709551615n) {
        throw new Error('Conversión fuera de rango');
    }
    return { assigned: assigned.toString(), expected: required.toString(), base: base.toString(), complete: assigned === required };
}

export function initializePurchaseForm(form) {
    const container = form.querySelector('[data-purchase-lines]');
    const output = form.querySelector('[data-purchase-total]');
    const search = form.querySelector('[data-purchase-search]');
    const results = form.querySelector('[data-purchase-results]');
    const status = form.querySelector('[data-purchase-search-status]');
    const submit = form.querySelector('[data-product-submit]');
    const rows = [];
    let sequence = 0;
    let pendingSearch;
    const change = () => form.dispatchEvent(new Event('input', { bubbles: true }));
    const update = () => {
        submit.disabled = rows.length === 0;
        let total = 0n;
        let valid = true;
        rows.forEach((row) => {
            try {
                const units = quantity(row.amount.value) * moneyUnits(row.cost.value);
                row.subtotal.textContent = formatMoney(units);
                total += units;
            } catch {
                row.subtotal.textContent = 'Revisa cantidad y costo';
                valid = false;
            }
        });
        try { output.textContent = valid ? formatMoney(total) : 'Revisa los detalles'; }
        catch { output.textContent = 'Total fuera de rango'; }
    };
    const add = (unit, initial = {}, dirty = true) => {
        if (rows.length >= 50) { status.textContent = 'Una compra admite como máximo 50 detalles.'; return; }
        const panel = document.createElement('fieldset');
        panel.className = 'catalog-panel';
        const legend = document.createElement('legend');
        legend.textContent = unit.nombre + ' · ' + unit.presentacion;
        panel.append(legend);
        const hidden = document.createElement('input');
        hidden.type = 'hidden'; hidden.name = 'detalles[' + sequence + '][id_unidad_comercial]'; hidden.value = unit.id;
        panel.append(hidden);
        const fields = document.createElement('div'); fields.className = 'catalog-form-grid';
        const input = (field, label, value, pattern, mode, max) => {
            const wrapper = document.createElement('label'); wrapper.className = 'catalog-field'; wrapper.textContent = label;
            const element = document.createElement('input'); element.name = 'detalles[' + sequence + '][' + field + ']';
            element.type = 'text'; element.required = true; element.value = value; element.pattern = pattern;
            element.inputMode = mode; element.maxLength = max; element.addEventListener('input', update);
            wrapper.append(element); fields.append(wrapper); return element;
        };
        const amount = input('cantidad', 'Cantidad de presentaciones *', initial.cantidad ?? '1', '[1-9][0-9]*', 'numeric', 20);
        const cost = input('costo_unitario', 'Costo por presentación Bs *', displayMoney(initial.costo_unitario ?? ''), '(0|[1-9][0-9]*)(\\.[0-9]{1,4})?', 'decimal', 19);
        const subtotal = document.createElement('output');
        const label = document.createElement('p'); label.textContent = 'Subtotal Bs: '; label.append(subtotal); fields.append(label);
        panel.append(fields);
        const remove = document.createElement('button'); remove.type = 'button'; remove.className = 'catalog-back'; remove.textContent = 'Quitar detalle';
        const row = { panel, amount, cost, subtotal }; rows.push(row);
        remove.addEventListener('click', () => { rows.splice(rows.indexOf(row), 1); panel.remove(); update(); change(); });
        panel.append(remove); container.append(panel); sequence += 1; update(); if (dirty) { change(); amount.focus(); }
    };
    form.querySelector('[data-purchase-search-button]').addEventListener('click', async () => {
        pendingSearch?.abort(); pendingSearch = new AbortController();
        const current = pendingSearch;
        status.textContent = 'Buscando presentaciones...'; results.replaceChildren();
        try {
            const url = new URL(form.dataset.searchUrl, window.location.origin); url.searchParams.set('buscar', search.value);
            const response = await fetch(url, { signal: current.signal, credentials: 'same-origin', headers: { Accept: 'application/json' } });
            if (!response.ok) { throw new Error('Consulta no disponible'); }
            const data = await response.json();
            data.data.forEach((unit) => {
                const item = document.createElement('li'); const button = document.createElement('button');
                button.type = 'button'; button.className = 'catalog-link'; button.textContent = unit.nombre + ' · ' + unit.presentacion + ' · factor ' + unit.factor;
                button.addEventListener('click', () => add(unit)); item.append(button); results.append(item);
            });
            status.textContent = data.data.length ? data.data.length + ' presentaciones disponibles (máximo 30). Agrega la que deseas comprar.' : 'Sin presentaciones activas con compra habilitada y clasificación aprobada. Revisa su autorización comercial en Catálogo.';
        } catch (error) {
            if (error.name !== 'AbortError') { status.textContent = 'No se pudo consultar el catálogo. Revisa la sesión e inténtalo nuevamente.'; }
        }
    });
    search.addEventListener('keydown', (event) => {
        if (event.key === 'Enter') { event.preventDefault(); form.querySelector('[data-purchase-search-button]').click(); }
    });
    try { JSON.parse(form.querySelector('[data-purchase-initial]').textContent).forEach((row) => add(row.unidad, row, false)); }
    catch { status.textContent = 'Revisa los detalles del formulario antes de guardar.'; }
    update();
}

export function initializeReceptionForm(form) {
    form.querySelectorAll('[data-reception-detail]').forEach((detail) => {
        const container = detail.querySelector('[data-reception-lots]');
        const status = detail.querySelector('[data-reception-balance]');
        let sequence = Math.max(0, ...Array.from(container.querySelectorAll('[data-reception-quantity]'), (input) => Number(input.name.match(/\[lotes\]\[([0-9]+)\]/)?.[1] ?? 0))) + 1;
        const update = () => {
            try {
                const balance = receptionBalance(Array.from(container.querySelectorAll('[data-reception-quantity]'), (input) => input.value), detail.dataset.expected, detail.dataset.factor);
                status.textContent = balance.assigned + ' de ' + balance.expected + ' presentaciones · ' + balance.base + ' unidades base' + (balance.complete ? ' · Completo' : ' · Revisa la asignación');
            } catch { status.textContent = 'Completa las cantidades enteras positivas de todos los lotes.'; }
        };
        detail.addEventListener('input', update);
        detail.addEventListener('click', (event) => {
            if (event.target.closest('[data-reception-remove]')) {
                if (container.querySelectorAll('[data-reception-lot]').length === 1) { status.textContent = 'Cada detalle requiere al menos un lote.'; return; }
                event.target.closest('[data-reception-lot]').remove(); update(); form.dispatchEvent(new Event('input', { bubbles: true }));
            }
        });
        detail.querySelector('[data-reception-add]').addEventListener('click', () => {
            if (container.querySelectorAll('[data-reception-lot]').length >= 100) { status.textContent = 'Un detalle admite como máximo 100 lotes.'; return; }
            const fragment = detail.querySelector('template').content.cloneNode(true);
            fragment.querySelectorAll('[name]').forEach((field) => { field.name = field.name.replace('__LOTE__', String(sequence)); });
            sequence += 1; container.append(fragment); update(); form.dispatchEvent(new Event('input', { bubbles: true }));
        });
        update();
    });
}
