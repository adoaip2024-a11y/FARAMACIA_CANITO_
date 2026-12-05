import http from 'node:http';
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

export function evidenceHandler(pages) {
    return (request, response) => {
        response.setHeader('Content-Security-Policy', "default-src 'none'; style-src 'unsafe-inline'; font-src data:; img-src data:; script-src 'unsafe-inline'; connect-src 'none'; form-action 'none'; frame-ancestors 'none'; base-uri 'none'");
        response.setHeader('Cache-Control', 'no-store');
        response.setHeader('X-Content-Type-Options', 'nosniff');
        if (!['GET', 'HEAD'].includes(request.method)) { response.writeHead(405); response.end(); return; }
        let name;
        try { name = decodeURIComponent(new URL(request.url, 'http://127.0.0.1:8019').pathname).slice(1); }
        catch { response.writeHead(400); response.end(); return; }
        if (name === '') { name = 'fase9_indice_visual.html'; }
        if (!pages.has(name)) { response.writeHead(404); response.end(); return; }
        response.writeHead(200, { 'Content-Type': 'text/html; charset=utf-8' });
        response.end(request.method === 'HEAD' ? '' : pages.get(name));
    };
}

if (process.argv[1] && path.resolve(process.argv[1]) === fileURLToPath(import.meta.url)) {
    const output = path.resolve(fileURLToPath(new URL('../output/', import.meta.url)));
    const entries = JSON.parse(fs.readFileSync(path.join(output, 'fase9_paginas_visuales_v2.json'), 'utf8'));
    if (entries.length !== 25) { throw new Error('Lista de evidencias inesperada'); }
    const pages = new Map();
    for (const entry of entries) {
        const canonical = fs.realpathSync(entry.file);
        const name = path.basename(canonical);
        if (path.dirname(canonical).toLowerCase() !== output.toLowerCase()
            || !/^fase9_farmacia_recuperacion_20261203_223608_[a-z0-9_]+_visual_v2\.html$/.test(name)) {
            throw new Error('Archivo fuera del visor autorizado');
        }
        pages.set(name, fs.readFileSync(canonical, 'utf8'));
    }
    const index = fs.readFileSync(path.join(output, 'fase9_indice_visual_v2.html'), 'utf8');
    pages.set('fase9_indice_visual.html', index);
    pages.set('fase9_indice_visual_v2.html', index);
    const server = http.createServer(evidenceHandler(pages));
    server.requestTimeout = 5000; server.headersTimeout = 5000;
    server.listen(8019, '127.0.0.1', () => console.log(JSON.stringify({ status: 'READ_ONLY_VIEWER', pid: process.pid, host: '127.0.0.1', port: 8019, pages: pages.size, database_connections: 0 })));
    process.stdin.setEncoding('utf8');
    process.stdin.on('data', (value) => { if (value.trim() === 'STOP') { server.close(() => process.exit(0)); } });
    process.on('SIGINT', () => server.close(() => process.exit(0)));
}
