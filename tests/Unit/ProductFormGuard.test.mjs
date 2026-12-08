import { test, after } from 'node:test';
import assert from 'node:assert/strict';
import { initializePackPrices, productFormSnapshot, protectProductForm } from '../../resources/js/product-form.js';

const originalFormData = globalThis.FormData;
globalThis.FormData = class {
    constructor(form) { this.form = form; }
    entries() { return this.form.values[Symbol.iterator](); }
};
after(() => { globalThis.FormData = originalFormData; });

class Surface {
    listeners = new Map();
    addEventListener(name, handler) {
        this.listeners.set(name, [...(this.listeners.get(name) ?? []), handler]);
    }
    emit(name, values = {}) {
        const event = { target: this, defaultPrevented: false, preventDefault() { this.defaultPrevented = true; }, ...values };
        for (const handler of this.listeners.get(name) ?? []) { handler(event); }
        return event;
    }
}

function fixture({ unsaved = false } = {}) {
    const window = new Surface();
    window.location = new URL('https://canito.test/catalogo/productos/nuevo');
    window.confirmations = 0;
    window.answer = false;
    window.confirm = () => { window.confirmations++; return window.answer; };
    const document = new Surface();
    document.defaultView = window;
    const form = new Surface();
    form.ownerDocument = document;
    form.dataset = { unsaved: String(unsaved) };
    form.values = [['nombre', 'Paracetamol'], ['stock_minimo', '0'], ['_token', 'initial-token']];
    form.valid = true;
    form.validityReports = 0;
    form.checkValidity = () => form.valid;
    form.reportValidity = () => { form.validityReports++; };
    const status = { textContent: '' };
    const button = { textContent: 'Registrar producto y base', disabled: false, attributes: new Map(),
        setAttribute(name, value) { this.attributes.set(name, value); }, removeAttribute(name) { this.attributes.delete(name); } };
    form.querySelector = (selector) => selector === '[data-product-form-status]' ? status : button;
    protectProductForm(form);
    const change = () => { form.values[0][1] = 'Nombre corregido'; form.emit('input'); };
    const click = (extra = {}) => document.emit('click', {
        button: 0, target: { closest: () => ({ href: 'https://canito.test/catalogo/productos', target: '', hasAttribute: () => false }) }, ...extra,
    });
    return { form, window, document, status, button, change, click };
}

test('unchanged forms leave without confirmation and edited values update the visible status', () => {
    const f = fixture();
    assert.equal(f.click().defaultPrevented, false);
    assert.equal(f.window.confirmations, 0);
    f.change();
    assert.equal(f.status.textContent, 'Cambios sin guardar');
    assert.equal(f.form.dataset.dirty, 'true');
});

test('reverting to original values clears dirty state while CSRF rotation does not create a change', () => {
    const f = fixture();
    f.change();
    f.form.values[0][1] = 'Paracetamol';
    f.form.values[2][1] = 'rotated-token';
    f.form.emit('change');
    assert.equal(f.status.textContent, 'Sin cambios pendientes');
    assert.equal(f.window.emit('beforeunload').defaultPrevented, false);
    assert.match(productFormSnapshot(f.form), /"stock_minimo","0"/);
});

test('canceling navigation preserves the draft and still protects browser departure', () => {
    const f = fixture();
    f.change();
    assert.equal(f.click().defaultPrevented, true);
    assert.equal(f.window.confirmations, 1);
    assert.equal(f.window.emit('beforeunload').defaultPrevented, true);
});

test('approved navigation avoids a second prompt and pageshow restores draft protection', () => {
    const f = fixture();
    f.change(); f.window.answer = true;
    assert.equal(f.click().defaultPrevented, false);
    assert.equal(f.window.emit('beforeunload').defaultPrevented, false);
    f.window.emit('pageshow');
    assert.equal(f.window.emit('beforeunload').defaultPrevented, true);
});

test('opening a separate tab does not ask to discard the current form', () => {
    const f = fixture(); f.change();
    assert.equal(f.click({ ctrlKey: true }).defaultPrevented, false);
    assert.equal(f.window.confirmations, 0);
});

test('logout submission is canceled when a dirty draft is not discarded', () => {
    const f = fixture(); f.change();
    assert.equal(f.document.emit('submit', { target: {} }).defaultPrevented, true);
    assert.equal(f.window.confirmations, 1);
});

test('a valid submission becomes busy, suppresses unload warnings and blocks duplicate submission', () => {
    const f = fixture(); f.change();
    assert.equal(f.form.emit('submit').defaultPrevented, false);
    assert.equal(f.button.disabled, true);
    assert.equal(f.button.attributes.get('aria-busy'), 'true');
    assert.equal(f.form.emit('submit').defaultPrevented, true);
    assert.equal(f.window.emit('beforeunload').defaultPrevented, false);
    f.window.emit('pageshow');
    assert.equal(f.button.disabled, false);
    assert.equal(f.button.textContent, 'Registrar producto y base');
    assert.equal(f.window.emit('beforeunload').defaultPrevented, true);
});

test('invalid or canceled submissions do not suppress draft protection', () => {
    const f = fixture(); f.change(); f.form.valid = false;
    assert.equal(f.form.emit('submit').defaultPrevented, true);
    assert.equal(f.form.validityReports, 1);
    assert.equal(f.button.disabled, false);
    assert.equal(f.window.emit('beforeunload').defaultPrevented, true);
});

test('input restored after server validation failure starts as an unsaved draft', () => {
    const f = fixture({ unsaved: true });
    assert.equal(f.form.dataset.dirty, 'true');
    assert.equal(f.window.emit('beforeunload').defaultPrevented, true);
});

test('el precio por unidad muestra el importe de una tira y una caja antes de guardar', () => {
    const price = new Surface();
    price.value = '2';
    const outputs = ['5', '10'].map((factor) => ({ dataset: { priceFactor: factor } }));
    initializePackPrices({
        querySelector: () => ({ querySelectorAll: () => outputs }),
        elements: { namedItem: () => price },
    });
    assert.deepEqual(outputs.map((output) => output.textContent), ['Bs 10.00', 'Bs 20.00']);
    price.value = '0.3333';
    price.emit('input');
    assert.deepEqual(outputs.map((output) => output.textContent), ['Bs 1.6665', 'Bs 3.333']);
    price.value = '';
    price.emit('input');
    assert.equal(outputs[0].textContent, 'Escribe el precio por unidad');
});
