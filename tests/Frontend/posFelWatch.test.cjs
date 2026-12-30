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
        editable: exports.editableClassicFelDraft,
        parked: exports,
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

function storage() {
    const records = new Map();
    return {
        get length() { return records.size; },
        key: index => [...records.keys()][index] ?? null,
        getItem: key => records.get(key) ?? null,
        setItem: (key, value) => records.set(key, value),
        removeItem: key => records.delete(key),
    };
}

test('dos pendientes sobreviven a la recarga y una venta nueva no reemplaza sus carritos', () => {
    const db = storage();
    const { parkFelSnapshot, parkedFelKeys, conflictsWithParkedFel } = clock().parked;
    const scope = 'pos:9:15:3';
    const first = { idempotency_key: 'fel-1', cart: [{ credit_line_id: 8, quantity: '0.5000' }], discount_value: '2.00' };
    const second = { idempotency_key: 'fel-2', cart: [{ credit_line_id: 9, quantity: '3' }], payments: [{ amount: '70.00' }] };
    const original = JSON.stringify({ draft: first, source: null });
    const key = parkFelSnapshot(db, scope, first.idempotency_key, original);
    parkFelSnapshot(db, scope, second.idempotency_key, JSON.stringify({ draft: second, source: 'credit:9:3' }));
    db.setItem(scope, JSON.stringify({ idempotency_key: 'new-sale', cart: [{ product_id: 11 }] }));
    const restored = clock().parked;
    const keys = restored.parkedFelKeys(db, scope);
    assert.deepEqual(keys.map(item => JSON.parse(db.getItem(item)).draft), [first, second]);
    for (const other of ['pos:9:15:4', 'pos:9:16:3', 'pos:10:15:3']) assert.deepEqual(parkedFelKeys(db, other), []);
    assert.equal(conflictsWithParkedFel(first, JSON.parse(db.getItem(scope))), false);
    assert.equal(conflictsWithParkedFel(first, { idempotency_key: 'fel-1', cart: [] }), true);
    assert.equal(conflictsWithParkedFel(second, { idempotency_key: 'new-sale', cart: [{ credit_line_id: 9 }] }), true);
    assert.equal(parkFelSnapshot(db, scope, first.idempotency_key, original), key);
    assert.throws(() => parkFelSnapshot(db, scope, first.idempotency_key, '{}'));
    assert.equal(db.getItem(key), original);
    db.removeItem(key);
    assert.deepEqual(parkedFelKeys(db, scope), [keys[1]]);
    assert.equal(JSON.parse(db.getItem(scope)).idempotency_key, 'new-sale');
});

test('si falla la escritura del pendiente se conserva el registro original', () => {
    const db = storage();
    const { parkFelSnapshot } = clock().parked;
    db.setItem('pos:1:2:3:pending-fel', 'original');
    db.setItem = () => { throw new Error('Cuota agotada'); };
    assert.throws(() => parkFelSnapshot(db, 'pos:1:2:3', 'key', 'original'));
    assert.equal(db.getItem('pos:1:2:3:pending-fel'), 'original');
});

test('solo una validación confirmada permite recuperar el carrito y conserva las condiciones originales', () => {
    const { editable } = clock();
    const draft = {
        idempotency_key: 'original',
        cart: [{ credit_line_id: 8, quantity: '0.5000', original_price: '40.00', reservation_commercial: { line_discount: { value: '2.00' } } }],
        discount_value: '1.00', payments: [{ method: 'cash', amount: '17.00' }],
        pending_v2_submission: true, failed_submission: true,
    };
    const snapshot = JSON.parse(JSON.stringify(draft));
    const newKey = () => 'corrección';
    for (const status of ['unresolved', 'not_found', 'fiscal_unknown', 'fiscal_certified', 'finalized']) {
        assert.equal(editable(draft, { status, safe_to_edit: true }, true, newKey), null);
    }
    assert.equal(editable(draft, { status: 'failed' }, true, newKey), null);
    assert.equal(editable(draft, { status: 'fiscal_rejected', safe_to_edit: false }, false, newKey), null);
    const failed = { status: 'failed', safe_to_edit: true };
    const live = editable(draft, failed, false, newKey);
    assert.equal(live.idempotency_key, 'original');
    assert.equal(live.failed_submission, true);
    const restored = editable(snapshot, failed, true, newKey);
    assert.equal(restored.idempotency_key, 'corrección');
    assert.equal(restored.failed_submission, false);
    assert.equal(restored.pending_v2_submission, false);
    assert.equal(restored.pending_json_checkout, false);
    assert.deepEqual(restored.cart, draft.cart);
    assert.deepEqual(restored.payments, draft.payments);
    assert.equal(restored.discount_value, '1.00');
    assert.deepEqual(draft, snapshot);
});

test('un resultado incierto temprano se vuelve a consultar sin parpadeos ni reenvíos', () => {
    const time = clock();
    const watch = time.start();
    time.advance(300);
    watch.verify();
    watch.observe({ status: 'unresolved' });
    time.advance(1299);
    assert.deepEqual(time.checks, [300]);
    time.advance(1300);
    watch.observe({ status: 'failed', safe_to_edit: true });
    time.advance(15000);
    watch.verify();
    assert.deepEqual(time.checks, [300, 1300]);
});

test('la confirmación inmediata cancela el temporizador y su respuesta tardía', () => {
    const time = clock();
    const watch = time.start();
    time.advance(1200);
    watch.stop();
    time.advance(15000);
    watch.verify();
    assert.deepEqual(time.checks, []);
});

test('una respuesta válida antes de los quince segundos evita cualquier consulta preventiva', () => {
    const time = clock();
    time.advance(600);
    const watch = time.start();
    time.advance(12000);
    watch.stop();
    time.advance(16000);
    assert.deepEqual(time.checks, []);
});

test('la recuperación empieza a los quince segundos desde el clic y admite la respuesta tardía', () => {
    const time = clock();
    time.advance(600);
    const watch = time.start();
    time.advance(14999);
    assert.deepEqual(time.checks, []);
    time.advance(15000);
    watch.observe({ status: 'fiscal_unknown', can_accept_provisional: false });
    time.advance(16200);
    watch.stop();
    watch.verify();
    time.advance(20000);
    assert.deepEqual(time.checks, [15000]);
});

test('el fallo temprano consulta inmediatamente y el rechazo detiene el seguimiento', () => {
    const time = clock();
    const watch = time.start();
    time.advance(450);
    watch.verify();
    watch.observe({ status: 'fiscal_rejected' });
    time.advance(15000);
    assert.deepEqual(time.checks, [450]);
});

test('el límite de 15 segundos no convierte una respuesta pendiente en aceptación', () => {
    const time = clock();
    const watch = time.start();
    time.advance(14800);
    assert.equal(watch.remaining(), 200);
    watch.observe({ status: 'fiscal_pending' });
    time.advance(15000);
    assert.equal(watch.remaining(), 0);
    assert.deepEqual(time.checks, []);
});

test('la pérdida de conexión conserva la operación y permite una consulta posterior', () => {
    const time = clock();
    const watch = time.start();
    time.advance(15000);
    watch.stop();
    time.advance(16000);
    assert.deepEqual(time.checks, [15000]);
    const pos = fs.readFileSync(path.resolve(__dirname, '../../resources/js/Pages/Sales/POS.tsx'), 'utf8');
    const failure = pos.slice(pos.indexOf('async function consultFelStatus('), pos.indexOf('function finishProvisionalReceipt('));
    assert.match(failure, /Verificación pendiente/);
    assert.doesNotMatch(failure, /clearDraft\(|makeOperationKey\(|releaseClassicFel\(/);
    assert.match(pos, /onClick=\{\(\) => void consultFelStatus\(classicFel.key, classicFel.branchId\)\}/);
});
