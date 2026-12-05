import test from 'node:test';
import assert from 'node:assert/strict';
import { evidenceHandler } from '../database/canito_fase9_viewer.mjs';

const handler = evidenceHandler(new Map([['fase9_indice_visual.html', '<h1>Solo evidencia</h1>']]));
function request(method, url) {
    const result = { headers: {} };
    handler({ method, url }, { setHeader(name, value) { result.headers[name] = value; }, writeHead(status) { result.status = status; }, end(body) { result.body = body; } });
    return result;
}
test('solo entrega archivos incluidos expresamente', () => { assert.equal(request('GET', '/').status, 200); });
for (const target of ['/.env', '/../.env', '/%2e%2e%2f.env', '/fase9_paginas_visuales.json', '/database/canito_recovery_operations.ps1']) {
    test('rechaza acceso a ' + target, () => { assert.equal(request('GET', target).status, 404); });
}
for (const method of ['POST', 'PUT', 'PATCH', 'DELETE']) {
    test('rechaza escritura ' + method, () => { assert.equal(request(method, '/').status, 405); });
}
test('bloquea conexiones, formularios y recursos externos en el navegador', () => {
    const result = request('GET', '/');
    assert.match(result.headers['Content-Security-Policy'], /connect-src 'none'/);
    assert.match(result.headers['Content-Security-Policy'], /form-action 'none'/);
    assert.equal(request('HEAD', '/').body, '');
});
