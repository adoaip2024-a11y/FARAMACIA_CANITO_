import test from 'node:test';
import assert from 'node:assert/strict';
import { normalizeText, filterOptions } from '../resources/js/combobox.js';
import { clientLabel } from '../resources/js/ventas.js';

const clientes = [
    { value: '', label: 'Cliente no registrado' },
    { value: '9', label: 'Ana María Quispe · CI 4567890 LP' },
    { value: '12', label: 'Jorge Flores' },
    { value: '15', label: 'Lucía Condori · CI 1234567' },
];

test('normaliza tildes, mayúsculas y espacios', () => {
    assert.equal(normalizeText('  LUCÍA   Condori '), 'lucia condori');
    assert.equal(normalizeText(null), '');
});

test('busca por nombre, apellido o CI sin importar tildes ni orden de palabras', () => {
    assert.deepEqual(filterOptions(clientes, 'lucia').visible.map((c) => c.value), ['15']);
    assert.deepEqual(filterOptions(clientes, 'quispe ana').visible.map((c) => c.value), ['9']);
    assert.deepEqual(filterOptions(clientes, '4567').visible.map((c) => c.value), ['9', '15']);
    assert.deepEqual(filterOptions(clientes, 'lp').visible.map((c) => c.value), ['9']);
    assert.equal(filterOptions(clientes, 'pedro').total, 0);
});

test('sin texto muestra todas las opciones, incluido Cliente no registrado', () => {
    const resultado = filterOptions(clientes, '   ');
    assert.equal(resultado.total, 4);
    assert.equal(resultado.visible[0].label, 'Cliente no registrado');
});

test('limita las opciones visibles y conserva el total', () => {
    const muchos = Array.from({ length: 120 }, (_, i) => ({ value: String(i), label: 'Cliente ' + i }));
    const resultado = filterOptions(muchos, 'cliente', 50);
    assert.equal(resultado.visible.length, 50);
    assert.equal(resultado.total, 120);
});

test('la etiqueta del cliente incluye el CI solo cuando existe', () => {
    assert.equal(clientLabel({ nombre: 'Ana Quispe', ci: '123' }), 'Ana Quispe · CI 123');
    assert.equal(clientLabel({ nombre: 'Jorge Flores', ci: null }), 'Jorge Flores');
});
