import { moneyUnits, formatMoney, displayMoney, quantity, previewTotal } from './compras.js';
import { searchableSelect } from './combobox.js';

const CLIENT_CHANNEL = 'canito-clientes';

export function saleTotal(rows) {
    rows.forEach((row) => { if (moneyUnits(row.precio_esperado) === 0n) { throw new Error('Precio positivo requerido'); } });
    return previewTotal(rows.map((row) => ({ cantidad: row.cantidad, costo_unitario: row.precio_esperado })));
}

export const CASH = 'EFECTIVO';
const ZERO = formatMoney(0n);

/** Valida el cobro: un método por el total, o dos métodos distintos que sumen exactamente el total. */
export function paymentCheck(split, total, lines) {
    const expected = moneyUnits(total);
    if (expected === 0n) { throw new Error('Total positivo requerido'); }
    const [first, second] = lines;
    if (!first || !first.medio) { throw new Error('Medio de pago inválido'); }
    if (!split) { return [{ medio: first.medio, monto: total }]; }
    if (!second || !second.medio || second.medio === first.medio) { throw new Error('Elige dos métodos distintos'); }
    const a = moneyUnits(first.monto); const b = moneyUnits(second.monto);
    if (a === 0n || b === 0n || a + b !== expected) { throw new Error('Los pagos deben completar el total exacto'); }
    return [{ medio: first.medio, monto: formatMoney(a) }, { medio: second.medio, monto: formatMoney(b) }];
}

export function paymentRemainder(total, first) {
    const remainder = moneyUnits(total) - moneyUnits(first);
    if (remainder <= 0n) { throw new Error('El pago dividido requiere un saldo positivo'); }
    return formatMoney(remainder);
}

export function initializeSaleForm(form) {
    const rows = []; let sequence = 0; let total = ZERO;
    const container = form.querySelector('[data-sale-lines]');
    const totalOutput = form.querySelector('[data-sale-total]');
    const split = form.querySelector('[data-sale-payment-split]');
    const lines = [...form.querySelectorAll('[data-sale-payment-line]')].map((group) => ({ group, method: group.querySelector('[data-sale-payment-method]'),
        amount: group.querySelector('[data-sale-payment-amount]'), reference: group.querySelector('[data-sale-payment-reference]') }));
    const completeRemainder = form.querySelector('[data-sale-complete-remainder]');
    const paymentStatus = form.querySelector('[data-sale-payment-status]');
    const submit = form.querySelector('[data-product-submit]');
    const status = form.querySelector('[data-sale-search-status]');
    const change = () => form.dispatchEvent(new Event('input', { bubbles: true }));
    const updatePayments = () => {
        const divided = split.value === 'DIVIDIDO';
        lines.forEach((line, index) => {
            const enabled = index === 0 || divided;
            line.group.disabled = !enabled; line.group.hidden = !enabled;
            line.amount.readOnly = !divided;
            const cash = line.method.value === CASH;
            line.reference.hidden = cash; line.reference.querySelector('input').disabled = cash;
        });
        if (!divided) { lines[0].amount.value = total; }
        completeRemainder.hidden = !divided;
        try {
            paymentCheck(divided, total, lines.map((line) => ({ medio: line.method.value, monto: line.amount.value })));
            paymentStatus.textContent = 'Pago completo: Bs ' + total + '. Confirma solo los importes efectivamente recibidos.';
        } catch (error) {
            paymentStatus.textContent = error.message === 'Elige dos métodos distintos'
                ? 'Elige dos métodos distintos para dividir el cobro.'
                : 'Los pagos deben completar exactamente Bs ' + total + '. No se admite crédito ni pagos parciales.';
        }
    };
    const update = () => {
        try {
            const result = saleTotal(rows.map((row) => ({ cantidad: row.amount.value, precio_esperado: row.price })));
            result.subtotals.forEach((subtotal, index) => { rows[index].subtotal.textContent = subtotal; });
            total = result.total; totalOutput.textContent = total;
        } catch {
            total = ZERO; totalOutput.textContent = 'Revisa el carrito';
            rows.forEach((row) => { row.subtotal.textContent = 'Revisa cantidad y precio'; });
        }
        submit.disabled = rows.length === 0 || total === ZERO || form.dataset.catalogReady !== 'true';
        updatePayments();
    };
    const add = (unit, initial = {}, dirty = true) => {
        const existing = rows.find((row) => row.id === String(unit.id));
        if (existing) {
            try { existing.amount.value = (quantity(existing.amount.value) + 1n).toString(); }
            catch { existing.amount.value = '1'; }
            update(); change(); return;
        }
        if (rows.length >= 50) { status.textContent = 'La venta admite como máximo 50 presentaciones diferentes.'; return; }
        const panel = document.createElement('fieldset'); panel.className = 'catalog-panel';
        const legend = document.createElement('legend'); legend.textContent = unit.nombre + ' · ' + unit.presentacion; panel.append(legend);
        for (const [field, value] of [['id_unidad_comercial', unit.id], ['precio_esperado', unit.precio_unitario]]) {
            const hidden = document.createElement('input'); hidden.type = 'hidden'; hidden.name = 'detalles[' + sequence + '][' + field + ']'; hidden.value = value; panel.append(hidden);
        }
        const fields = document.createElement('div'); fields.className = 'catalog-form-grid';
        const amountLabel = document.createElement('label'); amountLabel.className = 'catalog-field'; amountLabel.textContent = 'Cantidad de presentaciones *';
        const amount = document.createElement('input'); amount.type = 'text'; amount.inputMode = 'numeric'; amount.required = true; amount.pattern = '[1-9][0-9]*'; amount.maxLength = 19;
        amount.value = initial.cantidad ?? '1'; amount.name = 'detalles[' + sequence + '][cantidad]'; amount.addEventListener('input', update); amountLabel.append(amount); fields.append(amountLabel);
        const priceLabel = document.createElement('p'); priceLabel.textContent = 'Precio por presentación Bs: ' + displayMoney(unit.precio_unitario); fields.append(priceLabel);
        const label = document.createElement('p'); label.textContent = 'Subtotal Bs: '; const subtotal = document.createElement('output'); label.append(subtotal); fields.append(label); panel.append(fields);
        const row = { id: String(unit.id), price: unit.precio_unitario, amount, subtotal }; rows.push(row); sequence += 1;
        const remove = document.createElement('button'); remove.type = 'button'; remove.className = 'catalog-back'; remove.textContent = 'Quitar presentación';
        remove.addEventListener('click', () => { rows.splice(rows.indexOf(row), 1); panel.remove(); update(); change(); }); panel.append(remove); container.append(panel);
        update(); if (dirty) { change(); amount.focus(); }
    };
    const search = async (urlBase, searchValue, results, statusElement, render) => {
        results.replaceChildren(); statusElement.textContent = 'Buscando...';
        try {
            const url = new URL(urlBase, window.location.origin); url.searchParams.set('buscar', searchValue);
            const response = await fetch(url, { credentials: 'same-origin', headers: { Accept: 'application/json' } });
            if (!response.ok) { throw new Error('Consulta no disponible'); }
            const payload = await response.json(); payload.data.forEach(render);
            statusElement.textContent = payload.data.length ? payload.data.length + ' resultados (máximo 30).' : 'Sin resultados disponibles con estos criterios.';
        } catch { statusElement.textContent = 'No se pudo consultar. Revisa la sesión e inténtalo nuevamente.'; }
    };
    const buttonResult = (results, label, action) => {
        const item = document.createElement('li'); const button = document.createElement('button'); button.type = 'button'; button.className = 'catalog-link'; button.textContent = label;
        button.addEventListener('click', action); item.append(button); results.append(item);
    };
    const results = form.querySelector('[data-sale-results]');
    form.querySelector('[data-sale-search-button]').addEventListener('click', () => search(form.dataset.searchUrl, form.querySelector('[data-sale-search]').value, results, status, (unit) => {
        buttonResult(results, unit.nombre + ' · ' + unit.presentacion + ' · Bs ' + displayMoney(unit.precio_unitario) + ' · stock directo ' + unit.stock_directo + (unit.requiere_apertura ? ' · puede requerir apertura' : ''), () => add(unit));
    }));
    initializeClientPicker(form, change);
    form.querySelector('[data-sale-search]').addEventListener('keydown', (event) => { if (event.key === 'Enter') { event.preventDefault(); form.querySelector('[data-sale-search-button]').click(); } });
    split.addEventListener('change', updatePayments);
    lines.forEach((line) => { line.method.addEventListener('change', updatePayments); line.amount.addEventListener('input', updatePayments); });
    completeRemainder.addEventListener('click', () => {
        try { lines[1].amount.value = paymentRemainder(total, lines[0].amount.value); updatePayments(); change(); }
        catch { paymentStatus.textContent = 'El primer pago debe ser positivo y menor al total para completar el saldo en el segundo.'; }
    });
    try { JSON.parse(form.querySelector('[data-sale-initial]').textContent).forEach((row) => add(row.unidad, row, false)); }
    catch { status.textContent = 'Revisa las presentaciones del carrito.'; }
    update();
    window.addEventListener('pageshow', update);
}

export function clientLabel(client) {
    return client.nombre + (client.ci ? ' · CI ' + client.ci : '');
}

function initializeClientPicker(form, change) {
    const select = form.querySelector('[data-sale-client]');
    const status = form.querySelector('[data-sale-client-status]');
    let timer = null;
    let latest = '';
    const picker = searchableSelect(select, {
        placeholder: 'Escribe nombre, apellido o CI',
        emptyText: 'Sin coincidencias. Si es nuevo, regístralo con el enlace de abajo.',
        onQuery: (query) => {
            clearTimeout(timer);
            latest = query.trim();
            if (latest.length < 2) { return; }
            timer = setTimeout(async () => {
                const buscado = latest;
                try {
                    const url = new URL(form.dataset.clientsUrl, window.location.origin); url.searchParams.set('buscar', buscado);
                    const response = await fetch(url, { credentials: 'same-origin', headers: { Accept: 'application/json' } });
                    if (!response.ok || buscado !== latest) { return; }
                    (await response.json()).data.forEach((client) => picker.addOption(client.id, clientLabel(client)));
                } catch { /* La lista cargada con la página sigue disponible. */ }
            }, 300);
        },
    });
    select.addEventListener('change', change);
    if (!('BroadcastChannel' in window)) { return; }
    let waiting = false;
    form.querySelector('[data-sale-client-register]')?.addEventListener('click', () => { waiting = true; });
    const channel = new BroadcastChannel(CLIENT_CHANNEL);
    channel.addEventListener('message', (event) => {
        const client = event.data;
        if (client?.tipo !== 'guardado' || typeof client.id !== 'string' || typeof client.nombre !== 'string') { return; }
        picker.addOption(client.id, clientLabel(client));
        if (client.nuevo && waiting) {
            waiting = false; picker.choose(client.id);
            status.textContent = 'Cliente ' + client.nombre + ' registrado y seleccionado para esta venta.';
            channel.postMessage({ tipo: 'seleccionado', id: client.id });
        } else if (client.nuevo) {
            status.textContent = 'Se agregó ' + client.nombre + ' a la lista de clientes.';
        }
    });
}

/** Avisa a las ventas abiertas en otras pestañas que se guardó un cliente. */
export function announceSavedClient(element) {
    if (!('BroadcastChannel' in window)) { return; }
    let client;
    try { client = JSON.parse(element.textContent); } catch { return; }
    const channel = new BroadcastChannel(CLIENT_CHANNEL);
    const notice = document.querySelector('[data-client-saved-notice]');
    channel.addEventListener('message', (event) => {
        if (event.data?.tipo === 'seleccionado' && event.data.id === String(client.id) && notice) { notice.hidden = false; }
    });
    channel.postMessage({ tipo: 'guardado', id: String(client.id), nombre: String(client.nombre), ci: client.ci ?? null, nuevo: client.nuevo === true });
}
