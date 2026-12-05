import http from 'node:http';
import fs from 'node:fs';
import path from 'node:path';
import crypto from 'node:crypto';
import { fileURLToPath } from 'node:url';
import { evidenceHandler } from './canito_fase9_viewer.mjs';

const project = path.resolve(fileURLToPath(new URL('../', import.meta.url)));
const output = path.join(project, 'output');
const reportPath = fs.realpathSync(process.argv[2]);
if (path.dirname(reportPath).toLowerCase() !== output.toLowerCase()
    || !/^categorias_mariadb_farmacia_recuperacion_\d{8}_\d{6}\.json$/.test(path.basename(reportPath))) {
    throw new Error('Informe fuera de la validación autorizada');
}
const report = JSON.parse(fs.readFileSync(reportPath, 'utf8'));
if (report.status !== 'PASSED' || report.pages.length !== 8) { throw new Error('Faltan páginas verificadas'); }
const manifest = JSON.parse(fs.readFileSync(path.join(project, 'public/build/manifest.json'), 'utf8'));
let css = fs.readFileSync(path.join(project, 'public/build', manifest['resources/css/app.css'].file), 'utf8');
const fontStyle = Object.values(manifest).find((item) => /assets\/fonts-[^/]+\.css$/.test(item.file));
if (!fontStyle) { throw new Error('Falta la hoja de fuentes compilada'); }
const fonts = fs.readFileSync(path.join(project, 'public/build', fontStyle.file), 'utf8');
css = css.replace(/@import[^;]+;/g, '');
let embeddedFonts = fonts.replace(/url\(['"]?([^)'"\s]+)['"]?\)/g, (match, source) => {
    const name = path.basename(source);
    const entry = Object.values(manifest).find((item) => path.basename(item.file) === name);
    if (!entry) { return match; }
    const file = path.join(project, 'public/build', entry.file);
    const type = file.endsWith('.woff2') ? 'font/woff2' : 'font/woff';
    return `url(data:${type};base64,${fs.readFileSync(file).toString('base64')})`;
});
const pages = new Map();
const names = new Map(report.pages.map((page) => [page.name, path.basename(page.file)]));
for (const entry of report.pages) {
    const file = fs.realpathSync(entry.file);
    const raw = fs.readFileSync(file, 'utf8');
    if (path.dirname(file).toLowerCase() !== output.toLowerCase()
        || crypto.createHash('sha256').update(raw).digest('hex') !== entry.sha256) { throw new Error('Página no verificada'); }
    let html = raw.replace(/<script\b[^>]*>[\s\S]*?<\/script>/gi, '')
        .replace(/<link\b[^>]*>/gi, '')
        .replace('</head>', `<style>${embeddedFonts}\n${css}</style></head>`)
        .replace(/href="http:\/\/canito-fase4\.invalid([^"\s]*)"/g, (_, url) => {
            let target = names.get('catalogo');
            if (/\/categorias\/administrar\/nueva$/.test(url)) { target = names.get('nueva'); }
            else if (/\/categorias\/administrar\/\d+\/editar$/.test(url)) { target = names.get('edicion'); }
            else if (/\/categorias\/administrar(?:\?|$)/.test(url)) { target = names.get('listado'); }
            else if (/\/productos\/nuevo$/.test(url)) { target = names.get('producto_nuevo'); }
            return `href="/${target}"`;
        });
    pages.set(path.basename(file), html);
}
pages.set('fase9_indice_visual.html', pages.get(names.get('listado')));
const server = http.createServer(evidenceHandler(pages));
server.requestTimeout = 5000;
server.headersTimeout = 5000;
server.listen(8019, '127.0.0.1', () => console.log(JSON.stringify({ status: 'READ_ONLY_CATEGORY_EVIDENCE', port: 8019, pages: pages.size, database_connections: 0 })));
process.stdin.setEncoding('utf8');
process.stdin.on('data', (text) => { if (text.trim() === 'STOP') { server.close(() => process.exit(0)); } });
process.on('SIGINT', () => server.close(() => process.exit(0)));
