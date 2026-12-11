import fs from 'node:fs';
import path from 'node:path';

const output = process.argv[2];
const annexes = process.argv[3] === '--anexos';
const sourceFile = (annexes ? undefined : process.argv[3]) || 'docs/reporte.md';
const report = sourceFile === 'docs/reporte.md';
if (!output) throw Error('Uso: node scripts/reporte.mjs archivo.html');
const evidenceFile = 'docs/evidencia-local.json';
const evidence = fs.existsSync(evidenceFile) ? JSON.parse(fs.readFileSync(evidenceFile, 'utf8')) : null;
const format = value => new Intl.NumberFormat('es-MX', { maximumFractionDigits: 4 }).format(value);
let evidenceText = 'La ejecución automatizada todavía no tiene resultados registrados.';
if (evidence) {
    const cpu = evidence.hpa.filter(x => x.cpuPercent !== undefined).map(x => x.cpuPercent);
    const replicas = evidence.hpa.map(x => x.desired);
    evidenceText = [
        '| Indicador observado | Resultado |',
        '| --- | --- |',
        '| Ventana y concurrencia | ' + format(evidence.loadSeconds) + ' s · ' + evidence.concurrency + ' clientes |',
        '| Solicitudes totales y exitosas | ' + format(evidence.requests) + ' · ' + format(evidence.ok) + ' HTTP 200 |',
        '| Disponibilidad de la muestra | ' + format(evidence.availabilityPercent) + ' % |',
        '| Latencia p95 sobre respuestas 200 | ' + format(evidence.p95Ms) + ' ms |',
        '| Errores 5xx y de transporte | ' + evidence.errors5xx + ' · ' + evidence.transportErrors + ' |',
        '| Tasa de 5xx | ' + format(evidence.errors5xx * 100 / evidence.requests) + ' % |',
        '| Instancias que respondieron | ' + evidence.instancesResponding.length + ' pods |',
        '| Reemplazo del pod | ' + (evidence.recovered ? 'Comprobado' : 'Pendiente de confirmar') + ' |',
        '| Réplicas deseadas por HPA | ' + Math.min(...replicas) + '–' + Math.max(...replicas) + ' |',
        '| CPU más alta observada por HPA | ' + (cpu.length ? Math.max(...cpu) + ' % de lo solicitado' : 'Sin muestra') + ' |',
    ].join('\n');
}
const escape = s => s.replaceAll('&','&amp;').replaceAll('<','&lt;').replaceAll('>','&gt;').replaceAll('"','&quot;');
const inline = s => escape(s)
    .replace(/\[([^\]\n]+)\]\((https:\/\/[^\s)]+)\)/g, '<a href="$2">$1</a>')
    .replace(/\*\*([^*]+)\*\*/g, '<strong>$1</strong>');
function renderCover(deliverable) {
    const dir = path.join(path.dirname(sourceFile), 'portada');
    const team = JSON.parse(fs.readFileSync(path.join(dir, 'equipo.json'), 'utf8'));
    const logo = (file, alt) => '<img alt="' + alt + '" src="data:image/png;base64,' +
        fs.readFileSync(path.join(dir, file)).toString('base64') + '">';
    return '<div class="institutional-cover"><div class="institutions">' +
        logo('ipn.png', 'Escudo del IPN') + '<div><p class="ipn">' + escape(team.institucion) +
        '</p><p class="escom">' + escape(team.escuela) + '</p><p>' + escape(team.carrera) + '</p></div>' +
        logo('escom.png', 'Escudo de ESCOM') + '</div><h1>SchoolHub</h1><p class="deliverable">' +
        escape(deliverable) + ' · API escolar en Kubernetes</p><p>' +
        escape(team.materia + ' · Grupo ' + team.grupo + ' · Equipo ' + team.equipo + ' · Semestre ' + team.semestre) +
        '</p><p><strong>Profesor</strong> ' + escape(team.profesor) + '</p><p class="members"><strong>Integrantes</strong><br>' +
        team.integrantes.map(escape).join('<br>') + '</p></div>';
}
function render(block) {
    const lines = block.trim().split(/\r?\n/);
    const cover = block.match(/^\{\{PORTADA ([^}\n]+)\}\}$/);
    if (cover) return renderCover(cover[1]);
    if (lines[0].startsWith('# ')) return '<h1>' + inline(lines[0].slice(2)) + '</h1>';
    if (lines[0].startsWith('## ')) return '<h2>' + inline(lines[0].slice(3)) + '</h2>';
    const figure = lines.length === 1 && lines[0].match(/^!\[([^\]]+)\]\((capturas-(?:gcp|schoolhub)\/[a-z0-9-]+\.jpg)\)$/);
    if (figure) {
        const [, caption, relativePath] = figure;
        const bytes = fs.readFileSync(path.join(path.dirname(sourceFile), relativePath));
        return '<figure><img src="data:image/jpeg;base64,' + bytes.toString('base64') +
            '" alt="' + escape(caption) + '"><figcaption>' + inline(caption) + '</figcaption></figure>';
    }
    if (lines[0].startsWith('|')) {
        const row = (text, tag) => '<tr>' + text.split('|').slice(1, -1).map(x =>
            '<' + tag + '>' + inline(x.trim()) + '</' + tag + '>').join('') + '</tr>';
        return '<table><thead>' + row(lines[0], 'th') + '</thead><tbody>' +
            lines.slice(2).map(x => row(x, 'td')).join('') + '</tbody></table>';
    }
    if (lines[0].startsWith('- ')) {
        return '<ul>' + lines.map(x => '<li>' + inline(x.slice(2)) + '</li>').join('') + '</ul>';
    }
    if (/^\d+\. /.test(lines[0])) {
        return '<ol>' + lines.map(x => '<li>' + inline(x.replace(/^\d+\. /, '')) + '</li>').join('') + '</ol>';
    }
    return '<p>' + lines.map(inline).join('<br>') + '</p>';
}
const source = fs.readFileSync(sourceFile, 'utf8').replace('{{EVIDENCIA}}', evidenceText);
const allSections = source.split('<!-- page -->');
const firstAnnex = report ? allSections.findIndex(section => section.trimStart().startsWith('# Anexo A ·')) : -1;
let sections = allSections;
if (firstAnnex >= 0) {
    sections = annexes ? ['{{PORTADA Anexos de evidencia}}', ...allSections.slice(firstAnnex)] : allSections.slice(0, firstAnnex);
}
const pages = sections.map((s, i) => {
    const content = s.trim();
    let pageClass = '';
    if (i === 0 && content.startsWith('{{PORTADA ')) {
        pageClass = annexes ? 'annex-cover' : 'proposal';
    } else if (i === 0 && report && !annexes) {
        pageClass = 'report-intro';
    } else if (content.startsWith('# Anexo E ·')) {
        pageClass = 'app-evidence';
    }
    return '<section class="' + pageClass + '"' +
    '><header>ESCOM-IPN · 7CV1</header><main>' + content.split(/\r?\n\s*\r?\n/).map(render).join('') +
    '</main><footer><span>SchoolHub · Equipo 9</span><span>' + (i + 1) + ' / ' + sections.length + '</span></footer></section>';
});
const css = `@page{size:letter;margin:0}*{box-sizing:border-box}
body{margin:0;background:#eaf2f1;color:#173333;font:10.65pt/1.45 "Segoe UI",sans-serif}
section{background:white;width:215.9mm;height:279.4mm;margin:auto;position:relative;padding:24mm 20mm 20mm;break-after:page}
section:last-child{break-after:auto} header,footer{position:absolute;left:20mm;right:20mm;display:flex;font-size:9pt;color:#355956;font-weight:600}
header{top:13mm;letter-spacing:.1em}footer{bottom:12mm;border-top:1px solid #b8cfca;padding-top:6px;justify-content:space-between}
h1,h2,p,table,ol,ul{margin:0 0 12px}h1{color:#086057;font-size:25pt;line-height:1.14;letter-spacing:-.5px;margin-bottom:16px}
h2{font-size:19pt;line-height:1.12;color:#225c56;margin-bottom:16px}
p{widows:2;orphans:2}strong{color:#123e38}
a{color:#086057;text-decoration:underline;text-underline-offset:2px}
ol,ul{padding-left:22px}li{padding:1px 0}
table{border-collapse:collapse;width:100%;font-size:9.4pt;line-height:1.3}
th,td{text-align:left;padding:6px 8px;vertical-align:top;border-bottom:1px solid #d3e3df}
th{background:#0a6259;color:white}tr:nth-child(even) td{background:#f0f7f5}
figure{margin:0 0 14px;break-inside:avoid}figure img{display:block;max-width:100%;max-height:130mm;object-fit:contain;object-position:left top;border:1px solid #b8cfca}figcaption{font-size:9.3pt;color:#355956;margin-top:5px}
.app-evidence figure img{max-height:88mm}.app-evidence h1{font-size:23pt}
.institutional-cover{text-align:center;border-bottom:1px solid #b8cfca;padding-bottom:12px;margin-bottom:16px}
.institutional-cover .institutions{display:grid;grid-template-columns:64px 1fr 64px;gap:12px;align-items:center;margin-bottom:12px}
.institutions img{width:100%;height:59px;object-fit:contain}.institutions p{margin:0}
.institutions .ipn{font-weight:700;color:#741d42;font-size:15pt}.institutions .escom{font-weight:600;color:#075e88;font-size:13pt}
.institutional-cover h1{font-size:33pt;margin:0 0 5px}
.institutional-cover>p{margin:0 0 4px}.institutional-cover .deliverable{font-size:15pt;font-weight:600;margin-bottom:7px}
.institutional-cover .members{margin-top:8px}
.report-intro ol{columns:2}
.annex-cover header,.proposal header{display:none}
.proposal{padding-top:16mm}
.annex-cover main{margin-top:28mm}
.annex-cover .institutions{grid-template-columns:95px 1fr 95px;margin-bottom:42px}
.annex-cover .institutions img{height:95px}
.annex-cover .institutional-cover{border-bottom:0}.annex-cover .institutional-cover h1{font-size:47pt}
.annex-cover .institutional-cover .members{margin-top:40px}
.proposal{font-size:10pt;line-height:1.35}.proposal h2{font-size:15pt;margin-bottom:7px}
.proposal .institutional-cover{padding-bottom:9px;margin-bottom:12px}
.proposal .institutional-cover h1{font-size:28pt}
.proposal .institutions{margin-bottom:6px}
@media print{body{background:white}section{margin:0;print-color-adjust:exact;-webkit-print-color-adjust:exact}}`;
fs.mkdirSync(path.dirname(output), { recursive: true });
const title = annexes ? 'SchoolHub · Anexos de evidencia' : report ? 'SchoolHub · Reporte final' : 'SchoolHub · Propuesta de proyecto';
fs.writeFileSync(output, '<!doctype html><html lang="es"><meta charset="utf-8"><title>' + title + '</title>' +
    '<style>' + css + '</style><body>' + pages.join('') + '</body></html>');

