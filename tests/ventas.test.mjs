import test from 'node:test';
import assert from 'node:assert/strict';
import { saleTotal, paymentCheck, paymentRemainder } from '../resources/js/ventas.js';

test('carrito con presentaciones y total exacto', () => {
    assert.deepEqual(saleTotal([{ cantidad: '1', precio_esperado: '5.5' }, { cantidad: '3', precio_esperado: '0.75' }]), { subtotals: ['5.50','2.25'], total:'7.75' });
});
test('cualquier método activo completa automáticamente un pago único', () => {
    for (const medio of ['EFECTIVO','QR','TARJETA']) {assert.deepEqual(paymentCheck(false,'7.7500',[{medio,monto:''},{medio:'QR',monto:'9'}]),[{medio,monto:'7.7500'}]);}
});
test('pago dividido exacto entre dos métodos y saldo del segundo', () => {
    assert.deepEqual(paymentCheck(true,'7.7500',[{medio:'EFECTIVO',monto:'2.5'},{medio:'QR',monto:'5.25'}]),[{medio:'EFECTIVO',monto:'2.50'},{medio:'QR',monto:'5.25'}]);
    assert.deepEqual(paymentCheck(true,'7.7500',[{medio:'TARJETA',monto:'7'},{medio:'EFECTIVO',monto:'0.75'}]),[{medio:'TARJETA',monto:'7.00'},{medio:'EFECTIVO',monto:'0.75'}]);
    assert.equal(paymentRemainder('7.7500','2.5'),'5.25');
    assert.equal(paymentRemainder('7.75','2.555'),'5.195');
});
for (const amounts of [['2','5'],['3','5'],['0','7.75'],['7.75','0']]) {
    test('rechaza pago dividido incompleto o con importe cero '+amounts,()=>assert.throws(()=>paymentCheck(true,'7.7500',[{medio:'EFECTIVO',monto:amounts[0]},{medio:'TARJETA',monto:amounts[1]}])));
}
test('rechaza dividir con el mismo método o sin elegir método', () => {
    assert.throws(()=>paymentCheck(true,'7.7500',[{medio:'QR',monto:'2.5'},{medio:'QR',monto:'5.25'}]),/Elige dos métodos distintos/);
    assert.throws(()=>paymentCheck(true,'7.7500',[{medio:'QR',monto:'2.5'},{medio:'',monto:'5.25'}]),/Elige dos métodos distintos/);
    assert.throws(()=>paymentCheck(false,'7.7500',[{medio:'',monto:''}]));
    assert.throws(()=>paymentCheck(false,'0',[{medio:'EFECTIVO',monto:''}]));
});
test('rechaza fracciones de presentaciones y precio cero',()=>{
    assert.throws(()=>saleTotal([{cantidad:'0.5',precio_esperado:'1'}]));
    assert.throws(()=>saleTotal([{cantidad:'1',precio_esperado:'0'}]));
    assert.throws(()=>paymentRemainder('1','2'));
    assert.throws(()=>paymentRemainder('1','1'));
});
