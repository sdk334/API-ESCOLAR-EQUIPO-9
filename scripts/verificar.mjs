import assert from 'node:assert/strict';
import { spawn, execFile, execFileSync } from 'node:child_process';
import { promisify } from 'node:util';
import fs from 'node:fs';
import path from 'node:path';
import { setTimeout as wait } from 'node:timers/promises';

const state = process.env.SCHOOLHUB_STATE || path.join(process.env.LOCALAPPDATA || '.', 'SchoolHub', 'Demo');
const base = process.env.SCHOOLHUB_URL || 'https://localhost:8443';
const loadSeconds = Number(process.env.SCHOOLHUB_LOAD_SECONDS || 70);
const concurrency = Number(process.env.SCHOOLHUB_CONCURRENCY || 24);
const kubectlArgs = ['--kubeconfig', path.join(state, 'kubeconfig'), '-n', 'schoolhub'];
const kubectl = (...args) => execFileSync('kubectl', [...kubectlArgs, ...args], { encoding: 'utf8' }).trim();
const kubectlAsync = promisify(execFile);
const pass = fs.readFileSync(path.join(state, 'demo-login'), 'utf8');

async function request(route, { cookie, method = 'GET', body } = {}) {
    const start = performance.now();
    try {
        const res = await fetch(base + route, {
            method, signal: AbortSignal.timeout(6000),
            headers: { ...(cookie ? { Cookie: cookie } : {}), ...(body !== undefined ? { 'Content-Type': 'application/json' } : {}) },
            body: body === undefined ? undefined : JSON.stringify(body),
        });
        const text = await res.text();
        return {
            ms: performance.now() - start, status: res.status, instance: res.headers.get('x-schoolhub-instance'),
            text, cookie: res.headers.get('set-cookie'), service: res.headers.get('x-schoolhub-service'),
        };
    } catch {
        return { ms: performance.now() - start, status: 0 };
    }
}

const results = [];
function passed(check) { results.push(check); console.log('OK', check); }
async function login(username) {
    const res = await request('/api/iniciar_sesion.php', { method: 'POST', body: { username, password: pass } });
    assert.equal(res.status, 200, 'login ' + username + ': ' + res.text);
    assert.match(res.cookie, /HttpOnly/i);
    assert.match(res.cookie, /SameSite=Strict/i);
    assert.match(res.cookie, /Secure/i);
    assert.equal(res.service, 'identidad');
    return res.cookie.split(';')[0];
}

assert.equal((await request('/')).status, 200);
const openapi = await request('/openapi.json');
assert.ok(JSON.parse(openapi.text).paths['/api/v1/calificaciones'].put);
assert.equal((await request('/data/database.json')).status, 404);
assert.equal((await request('/api/debug_log.txt')).status, 404);
assert.equal((await request('/readyz')).status, 200);
assert.equal((await request('/api/v1/alumnos')).status, 401);
passed('Panel y OpenAPI disponibles. Los datos, logs y expedientes quedan protegidos.');

const admin = await login('admin');
const alumno = await login('alumno');
const tutor = await login('tutor');
const docente = await login('docente');
const healthRoute = '/api/mantenimiento.php?action=health';
assert.equal((await request(healthRoute)).status, 401);
assert.equal((await request(healthRoute, { cookie: alumno })).status, 403);
const health = await request(healthRoute, { cookie: admin });
assert.equal(health.status, 200, health.text);
assert.equal(health.service, 'operaciones');
assert.deepEqual(JSON.parse(health.text), {
    success: true,
    healthy: true,
    databaseEngine: 'PostgreSQL',
    checks: { database: true, backupDir: true, php: true, json: true },
});
passed('Health Check administrativo de PostgreSQL comprobado.');
const alumnos = await request('/api/v1/alumnos', { cookie: admin });
const alumnosJson = JSON.parse(alumnos.text);
assert.ok(alumnosJson.some(x => x.id === 'ALU9001'));
assert.ok(alumnosJson.every(x => x.role === 'alumno' && !('password' in x)));
for (const cookie of [alumno, tutor, docente]) {
    const datos = JSON.parse((await request('/api/v1/calificaciones', { cookie })).text);
    assert.ok(datos.length && datos.every(x => x.studentId === 'ALU9001'));
}
assert.equal((await request('/api/mantenimiento.php', { cookie: alumno })).status, 403);
assert.equal((await request('/api/recuperar_contrasena.php', {
    method: 'POST', body: { action: 'request', email: 'admin@example.invalid' },
})).status, 401);
assert.equal((await request('/api/v1/alumnos', {
    cookie: alumno, method: 'POST', body: { username: 'prohibido' },
})).status, 403);
passed('Sesión segura, permisos por rol y visibilidad de expedientes comprobados.');

const marca = 'VER' + Date.now();
const alta = await request('/api/v1/alumnos', {
    cookie: admin, method: 'POST', body: { username: marca, id: marca, name: 'Verificación temporal', password: pass },
});
assert.equal(alta.status, 201, alta.text);
const altaJson = JSON.parse(alta.text);
assert.ok(altaJson.success && !altaJson.user.password);
try {
    for (let attempt = 0; attempt < 4; attempt++) {
        const lista = JSON.parse((await request('/api/v1/alumnos', { cookie: admin })).text);
        assert.ok(lista.some(x => x.id === marca));
    }
} finally {
    const res = await request('/api/actualizar_usuario.php', {
        cookie: admin, method: 'POST', body: { action: 'delete', userId: marca },
    });
    assert.equal(JSON.parse(res.text).success, true);
}
const calif = [{ studentId: 'ALU9001', subject: 'Sistemas Distribuidos', p1: 8, p2: 9, p3: 10, average: 9 }];
const califRes = await request('/api/v1/calificaciones', { method: 'PUT', cookie: docente, body: calif });
assert.equal(JSON.parse(califRes.text).success, true, califRes.text);
const califAjena = await request('/api/v1/calificaciones', {
    method: 'PUT', cookie: docente, body: [{ ...calif[0], studentId: 'ALU9002' }],
});
assert.equal(califAjena.status, 403);
await request('/api/sesion_actual.php?action=logout', { method: 'POST', cookie: alumno, body: {} });
assert.equal((await request('/api/sesion_actual.php', { cookie: alumno })).status, 401);
passed('Alta y baja de alumno, actualización de calificación y revocación de sesión.');

const before = kubectl('get', 'pods', '-l', 'app=catalogo', '-o', 'json');
const victim = JSON.parse(before).items.find(x => x.status.conditions?.some(c => c.type === 'Ready' && c.status === 'True'));
assert.ok(victim);
const startedAt = new Date().toISOString();
const start = performance.now();
const samples = [];
const hpa = [];
const watched = async () => {
    try {
        const { stdout } = await kubectlAsync('kubectl', [...kubectlArgs, 'get', 'hpa', 'catalogo', '-o', 'json'], {
            encoding: 'utf8', timeout: 4000,
        });
        const { status } = JSON.parse(stdout);
        hpa.push({
            seconds: Number(((performance.now() - start) / 1000).toFixed(1)),
            replicas: status.currentReplicas, desired: status.desiredReplicas,
            cpuPercent: status.currentMetrics?.[0]?.resource?.current?.averageUtilization,
        });
    } catch (e) { console.error(e.message); }
};
await watched();
const timer = setInterval(watched, 5000);
const route = '/api/v1/grupos';
const workers = Array.from({ length: concurrency }, async () => {
    while (performance.now() - start < loadSeconds * 1000) {
        samples.push(await request(route, { cookie: admin }));
    }
});
await wait(8000);
const killedAtSeconds = Number(((performance.now() - start) / 1000).toFixed(1));
await new Promise((resolve, reject) => {
    const remove = spawn('kubectl', [...kubectlArgs, 'delete', 'pod', victim.metadata.name, '--wait=false'], { stdio: 'inherit' });
    remove.once('error', reject);
    remove.once('exit', status => status === 0 ? resolve() : reject(Error('No se eliminó el pod de prueba')));
});
await Promise.all(workers);
clearInterval(timer);
await watched();
let recovered = false;
try {
    kubectl('rollout', 'status', 'deploy/catalogo', '--timeout=70s');
    recovered = true;
} catch {
    console.error('El catálogo no recuperó sus réplicas dentro de la ventana de espera.');
}
const after = JSON.parse(kubectl('get', 'pods', '-l', 'app=catalogo', '-o', 'json')).items;
const replacement = after.some(p => !JSON.parse(before).items.some(previous => previous.metadata.uid === p.metadata.uid) &&
    p.status.conditions?.some(c => c.type === 'Ready' && c.status === 'True'));
const success = samples.filter(r => r.status === 200);
const latency = success.map(r => r.ms).sort((a, b) => a - b);
assert.ok(success.length > 0);
const report = {
    startedAt, location: 'Kubernetes local (k3d)', route, loadSeconds, concurrency,
    requests: samples.length, ok: success.length,
    errors5xx: samples.filter(r => r.status >= 500).length,
    transportErrors: samples.filter(r => r.status === 0).length,
    statusCounts: Object.fromEntries([...new Set(samples.map(s => s.status))].sort().map(code =>
        [code, samples.filter(s => s.status === code).length])),
    availabilityPercent: Number((success.length * 100 / samples.length).toFixed(4)),
    p95Ms: Number(latency[Math.ceil(latency.length * 0.95) - 1].toFixed(2)),
    requestsPerSecond: Number((samples.length / loadSeconds).toFixed(2)),
    killedAtSeconds, removedPod: victim.metadata.name,
    instancesResponding: [...new Set(success.map(s => s.instance))].sort(),
    replicasAfter: after.length, recovered: recovered && replacement, hpa, functionalChecks: results,
};
console.log(JSON.stringify(report, null, 2));
if (process.env.SCHOOLHUB_EVIDENCE) {
    fs.writeFileSync(process.env.SCHOOLHUB_EVIDENCE, JSON.stringify(report, null, 2) + '\n');
}
if (!report.recovered) process.exitCode = 1;

