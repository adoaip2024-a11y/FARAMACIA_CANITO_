import test from 'node:test';
import assert from 'node:assert/strict';
import { moneyUnits, formatMoney, displayMoney, previewTotal, receptionBalance } from '../resources/js/compras.js';

test('subtotales y total decimal exactos', () => {
    assert.deepEqual(previewTotal([{ cantidad: '3', costo_unitario: '10.1234' }, { cantidad: '2', costo_unitario: '5.5' }]), { subtotals: ['30.3702', '11.00'], total: '41.3702' });
});
test('cero y límites sin pérdida de precisión', () => {
    assert.equal(moneyUnits('0.0001'), 1n);
    assert.equal(formatMoney(moneyUnits('99999999999999.9999')), '99999999999999.9999');
    assert.equal(previewTotal([{ cantidad: '18446744073709551615', costo_unitario: '0' }]).total, '0.00');
});
test('muestra dos decimales y conserva los demás solo si no son cero', () => {
    for (const [valor, texto] of [['15', '15.00'], ['15.5', '15.50'], ['15.5000', '15.50'], ['0.125', '0.125'], ['0.1250', '0.125'], ['0.3333', '0.3333'], ['1000.0100', '1000.01'], ['0', '0.00']]) {
        assert.equal(formatMoney(moneyUnits(valor)), texto);
        assert.equal(displayMoney(valor), texto);
        assert.equal(moneyUnits(texto), moneyUnits(valor));
    }
    for (const valor of ['', 'abc', '1,50', '1.12345']) { assert.equal(displayMoney(valor), valor); }
});
for (const value of ['-1', '1e2', '1,2', '1.12345', '100000000000000', '01', '', 1.5]) {
    test('rechaza importe inválido ' + String(value), () => assert.throws(() => moneyUnits(value)));
}
test('rechaza desbordamientos de importe', () => {
    assert.throws(() => previewTotal([{ cantidad: '2', costo_unitario: '99999999999999.9999' }]));
});
test('recepción completa y parcial visibles sin float', () => {
    assert.deepEqual(receptionBalance(['2', '1'], '3', '100'), { assigned: '3', expected: '3', base: '300', complete: true });
    assert.equal(receptionBalance(['2'], '3', '100').complete, false);
});
test('la recepción rechaza cantidades inválidas y conversión fuera de rango', () => {
    for (const value of ['0', '-1', '1.5', '18446744073709551616']) {
        assert.throws(() => receptionBalance([value], '1', '1'));
    }
    assert.throws(() => receptionBalance(['18446744073709551615'], '1', '2'));
});
