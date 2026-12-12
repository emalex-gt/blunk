const assert = require('node:assert/strict');
const { test } = require('node:test');
const fs = require('node:fs');
const path = require('node:path');
const ts = require('typescript');

const root = path.resolve(__dirname, '../..');
const source = fs.readFileSync(path.join(root, 'resources/js/lib/posCustomerIdentity.ts'), 'utf8');
const compiled = ts.transpileModule(source, {
    compilerOptions: { target: ts.ScriptTarget.ES2020, module: ts.ModuleKind.CommonJS },
}).outputText;
const loaded = { exports: {} };
new Function('module', 'exports', compiled)(loaded, loaded.exports);
const { recoverPosCustomerIdentity } = loaded.exports;

const endpoint = '/credits/receipts/customer-identity';
const coordinates = { customer_id: 7, doc_type: 'NIT', doc_number: '57289085' };
const identity = { ...coordinates, name: 'Cliente de prueba', tax_lookup_verified_at: '2026-12-09T12:00:00Z' };
const reply = (value) => Response.json({ identity: value });
const recover = (expected, isCurrent = () => true) => recoverPosCustomerIdentity(
    endpoint, expected, new AbortController().signal, isCurrent,
);

test('a POS draft strips local proof and recovers only the exact persisted identity', async (t) => {
    const pos = fs.readFileSync(path.join(root, 'resources/js/Pages/Sales/POS.tsx'), 'utf8');
    assert.match(pos, /const customer = normalizeCustomerValidationState\(draft\.customer, country\);/);
    assert.match(pos, /setData\('customer', prepared\.customer\)/);
    assert.match(pos, /recoverPosCustomerIdentity\(route\('credits\.receipts\.customer-identity'\)/);

    t.mock.method(globalThis, 'fetch', async (url) => {
        const request = new URL(url, 'http://localhost');
        assert.equal(request.pathname, endpoint);
        assert.deepEqual(Object.fromEntries(request.searchParams), { ...coordinates, customer_id: '7' });
        return reply(identity);
    });
    assert.deepEqual(await recover(coordinates), {
        status: 'verified', name: identity.name, tax_lookup_verified_at: identity.tax_lookup_verified_at,
    });
});

test('POS recovery rejects a response for a different customer, document type or document number', async (t) => {
    let response;
    t.mock.method(globalThis, 'fetch', async () => reply(response));
    for (const changes of [{ customer_id: 8 }, { doc_type: 'CUI' }, { doc_number: '57289086' }]) {
        response = { ...identity, ...changes };
        assert.deepEqual(await recover(coordinates), { status: 'unavailable' });
    }
});

test('POS recovery ignores an older response after the cashier changes customer', async (t) => {
    let currentCustomer = 7;
    let finish;
    t.mock.method(globalThis, 'fetch', () => new Promise((resolve) => { finish = resolve; }));

    const pending = recover(coordinates, () => currentCustomer === 7);
    currentCustomer = 8;
    finish(reply(identity));

    assert.equal(await pending, null);
});

test('a failed identity request leaves the POS cart intact and is distinct from an unverified identity', async (t) => {
    const draft = { customer: { ...coordinates, name_locked: false }, cart: [{ quantity: '1.125', unit_price: 10, discount: 1 }] };
    const original = structuredClone(draft);
    const fetch = t.mock.method(globalThis, 'fetch', async () => { throw new Error('offline'); });
    assert.deepEqual(await recover(draft.customer), { status: 'unavailable' });
    fetch.mock.mockImplementation(async () => reply(null));
    assert.deepEqual(await recover(coordinates), { status: 'unverified' });
    assert.deepEqual(draft, original);
});
