import test from 'node:test';
import assert from 'node:assert/strict';
import { moneyUnits, formatMoney, previewTotal, receptionBalance } from '../resources/js/compras.js';

test('subtotales y total decimal exactos', () => {
    assert.deepEqual(previewTotal([{ cantidad: '3', costo_unitario: '10.1234' }, { cantidad: '2', costo_unitario: '5.5' }]), { subtotals: ['30.3702', '11.0000'], total: '41.3702' });
});
test('cero y límites sin pérdida de precisión', () => {
    assert.equal(moneyUnits('0.0001'), 1n);
    assert.equal(formatMoney(moneyUnits('99999999999999.9999')), '99999999999999.9999');
    assert.equal(previewTotal([{ cantidad: '18446744073709551615', costo_unitario: '0' }]).total, '0.0000');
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
