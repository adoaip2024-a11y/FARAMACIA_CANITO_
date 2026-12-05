import test from 'node:test';
import assert from 'node:assert/strict';
import { saleTotal, paymentCheck, qrRemainder } from '../resources/js/ventas.js';

test('carrito con presentaciones y total exacto', () => {
    assert.deepEqual(saleTotal([{ cantidad: '1', precio_esperado: '5.5' }, { cantidad: '3', precio_esperado: '0.75' }]), { subtotals: ['5.5000','2.2500'], total:'7.7500' });
});
test('efectivo y QR completan automáticamente un pago único', () => {
    for (const mode of ['EFECTIVO','QR']) {assert.deepEqual(paymentCheck(mode,'7.7500','',''),[{medio:mode,monto:'7.7500'}]);}
});
test('pago mixto exacto y saldo QR', () => {
    assert.deepEqual(paymentCheck('MIXTO','7.7500','2.5','5.25'),[{medio:'EFECTIVO',monto:'2.5000'},{medio:'QR',monto:'5.2500'}]);
    assert.equal(qrRemainder('7.7500','2.5'),'5.2500');
});
for (const amounts of [['2','5'],['3','5'],['0','7.75'],['7.75','0']]) {
    test('rechaza pago mixto incompleto o con importe cero '+amounts,()=>assert.throws(()=>paymentCheck('MIXTO','7.7500',...amounts)));
}
test('rechaza fracciones de presentaciones y precio cero',()=>{
    assert.throws(()=>saleTotal([{cantidad:'0.5',precio_esperado:'1'}]));
    assert.throws(()=>saleTotal([{cantidad:'1',precio_esperado:'0'}]));
    assert.throws(()=>paymentCheck('CREDITO','1.0000','',''));
    assert.throws(()=>qrRemainder('1','2'));
});
