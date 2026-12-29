const assert = require('node:assert/strict');
const { test } = require('node:test');
const fs = require('node:fs');
const path = require('node:path');
const ts = require('typescript');

const source = fs.readFileSync(path.resolve(__dirname, '../../resources/js/lib/posFelWatch.ts'), 'utf8');
const compiled = ts.transpileModule(source, {
    compilerOptions: { target: ts.ScriptTarget.ES2020, module: ts.ModuleKind.CommonJS },
}).outputText;

function clock() {
    let now = 0;
    let next = 0;
    const timers = new Map();
    const window = {
        setTimeout(callback, delay) {
            const id = ++next;
            timers.set(id, { at: now + delay, callback });
            return id;
        },
        clearTimeout(id) { timers.delete(id); },
    };
    const exports = {};
    new Function('exports', 'window', 'performance', compiled)(exports, window, { now: () => now });
    const checks = [];
    return {
        checks,
        start: () => exports.watchClassicFel(0, () => checks.push(now)),
        advance(target) {
            while (true) {
                const due = [...timers.entries()].sort((a, b) => a[1].at - b[1].at)[0];
                if (!due || due[1].at > target) break;
                timers.delete(due[0]);
                now = due[1].at;
                due[1].callback();
            }
            now = target;
        },
    };
}

test('la confirmación inmediata cancela el temporizador y su respuesta tardía', () => {
    const time = clock();
    const watch = time.start();
    time.advance(1200);
    watch.stop();
    time.advance(10000);
    watch.verify();
    assert.deepEqual(time.checks, []);
});

test('la recuperación se mide desde el clic y solo consulta mientras falta evidencia', () => {
    const time = clock();
    time.advance(600);
    const watch = time.start();
    time.advance(7499);
    assert.deepEqual(time.checks, []);
    time.advance(7500);
    watch.observe({ status: 'not_found' });
    time.advance(7750);
    watch.observe({ status: 'fiscal_unknown', can_accept_provisional: false });
    time.advance(8000);
    watch.observe({ status: 'fiscal_unknown', can_accept_provisional: true });
    time.advance(11000);
    assert.deepEqual(time.checks, [7500, 7750, 8000]);
});

test('el fallo temprano consulta inmediatamente y el rechazo detiene el seguimiento', () => {
    const time = clock();
    const watch = time.start();
    time.advance(450);
    watch.verify();
    watch.observe({ status: 'fiscal_rejected' });
    time.advance(10000);
    assert.deepEqual(time.checks, [450]);
});

test('el límite de 10 segundos no convierte una respuesta pendiente en aceptación', () => {
    const time = clock();
    const watch = time.start();
    time.advance(7500);
    time.advance(9800);
    assert.equal(watch.remaining(), 200);
    watch.observe({ status: 'fiscal_pending' });
    time.advance(15000);
    assert.equal(watch.remaining(), 0);
    assert.deepEqual(time.checks, [7500]);
});

test('la pérdida de conexión conserva la operación y permite una consulta posterior', () => {
    const time = clock();
    const watch = time.start();
    time.advance(7500);
    watch.stop();
    time.advance(11000);
    assert.deepEqual(time.checks, [7500]);
    const pos = fs.readFileSync(path.resolve(__dirname, '../../resources/js/Pages/Sales/POS.tsx'), 'utf8');
    const failure = pos.slice(pos.indexOf('async function consultFelStatus('), pos.indexOf('function finishProvisionalReceipt('));
    assert.match(failure, /Verificación pendiente/);
    assert.doesNotMatch(failure, /clearDraft\(|makeOperationKey\(|releaseClassicFel\(/);
    assert.match(pos, /onClick=\{\(\) => void consultFelStatus\(classicFel.key, classicFel.branchId\)\}/);
});
