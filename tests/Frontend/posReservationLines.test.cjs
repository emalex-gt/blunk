const assert = require('node:assert/strict');
const { test } = require('node:test');
const fs = require('node:fs');
const path = require('node:path');
const ts = require('typescript');

const source = fs.readFileSync(path.resolve(__dirname, '../../resources/js/lib/posReservationLines.ts'), 'utf8');
const compiled = ts.transpileModule(source, {
    compilerOptions: { target: ts.ScriptTarget.ES2020, module: ts.ModuleKind.CommonJS },
}).outputText;
const helpers = {};
new Function('exports', compiled)(helpers);
const { reservationLineKey, reservationDraftPrices, lineDiscountFormFor, editReservationLine, matchReservationPreview } = helpers;

function cart() {
    const used = new Set();
    return [10, 20, 30, 15].map((price, index) => ({
        cart_line_id: reservationLineKey(101 + index, used),
        credit_line_id: 101 + index,
        product_id: [7, 8, 9, 7][index],
        quantity: String(index + 1),
        unit_price: String(price),
        original_price: String(price),
    }));
}

test('reservation identity survives draft recovery and rejects missing or repeated details', () => {
    const used = new Set();
    const restored = JSON.parse(JSON.stringify(cart())).reverse().map((item) => ({
        ...item,
        cart_line_id: reservationLineKey(item.credit_line_id, used),
        ...reservationDraftPrices(item),
    }));
    assert.deepEqual(restored.map(line => line.cart_line_id), ['credit-104', 'credit-103', 'credit-102', 'credit-101']);
    assert.deepEqual(restored.map(line => line.unit_price), ['15', '30', '20', '10']);
    assert.ok(restored.every(line => line.price_source === 'credit_reservation'));
    for (const id of [null, undefined, 0, -1, 101, 2.5]) assert.equal(reservationLineKey(id, used), null);
    assert.equal(reservationDraftPrices({}), null);
    assert.deepEqual(reservationDraftPrices({ unit_price: '0.00', price_source: 'credit_reservation' }),
        { unit_price: '0.00', original_price: '0.00', price_source: 'credit_reservation' });
    assert.deepEqual(reservationDraftPrices({ unit_price: '23', original_price: '20', price_source: 'price_list', price_type_id: 2 }),
        { unit_price: '23', original_price: '20', price_source: 'price_list' });
    assert.equal(reservationDraftPrices({ unit_price: '0.00', original_price: '20', manual_price: true }), null);
    assert.equal(reservationDraftPrices({ unit_price: '20', manual_price: true }), null);
    assert.equal(reservationDraftPrices({ unit_price: '23', original_price: '20' }), null);
    assert.equal(reservationDraftPrices({ unit_price: '23', original_price: '20', price_source: 'last_customer_price' }), null);
    assert.deepEqual(reservationDraftPrices({ unit_price: '23', original_price: '20', manual_price: true }),
        { unit_price: '23', original_price: '20', price_source: 'manual' });
});

test('successive forms use the selected line, including inherited, replaced and explicitly zero discounts', () => {
    const original = cart();
    const second = lineDiscountFormFor(original[1], '10.00');
    assert.deepEqual(second, { lineId: 'credit-102', amount: '10.00', reason: '', type: 'fixed' });
    const discount = { type: 'percent', value: '12.50', reason: 'Solo B' };
    const edited = editReservationLine(original, second.lineId, { line_discount: discount });
    assert.equal(edited[0], original[0]);
    assert.equal(edited[2], original[2]);
    assert.equal(edited[3], original[3]);
    assert.deepEqual(lineDiscountFormFor(edited[1], '10.00'),
        { lineId: 'credit-102', amount: '12.50', reason: 'Solo B', type: 'percent' });
    const other = lineDiscountFormFor(edited[3], '4.00');
    assert.deepEqual(other, { lineId: 'credit-104', amount: '4.00', reason: '', type: 'fixed' });
    const reordered = editReservationLine([...edited].reverse(), other.lineId,
        { line_discount: { type: 'fixed', value: '2.00', reason: 'Solo A2' } });
    const changed = editReservationLine(reordered, second.lineId, { unit_price: '21.00' });
    assert.deepEqual(changed[2].reservation_commercial, { unit_price: '21.00', line_discount: discount });
    const zero = editReservationLine(changed, second.lineId, {
        line_discount: { type: 'fixed', value: '0.00', reason: 'Retirar' },
    });
    assert.equal(lineDiscountFormFor(zero[2], '10.00').amount, '0.00');
    const restored = editReservationLine(zero, second.lineId, { line_discount: undefined });
    assert.equal(lineDiscountFormFor(restored[2], '10.00').amount, '10.00');
    assert.deepEqual(restored[2].reservation_commercial, { unit_price: '21.00' });
    assert.equal(restored[0].reservation_commercial.line_discount.value, '2.00');
    assert.deepEqual(restored.map(line => line.unit_price), ['15', '30', '20', '10']);
    assert.deepEqual(restored.map(line => line.quantity), ['4', '3', '2', '1']);
    assert.deepEqual(original, cart());
});

test('preview amounts follow the reservation detail even for repeated products and reordered results', () => {
    const items = cart();
    const lines = items.map((item, index) => ({
        plan: { credit_line_id: item.credit_line_id, product_id: item.product_id, quantity: item.quantity },
        definitive: { net: ['9.00', '32.00', '81.00', '62.00'][index] },
    }));
    const match = rows => matchReservationPreview(items, rows, (left, right) => left === right);
    assert.deepEqual(match([...lines].reverse()), lines);
    assert.equal(match([lines[0], lines[1], lines[2], lines[0]]), null);
    assert.equal(match(lines.slice(1)), null);
    for (const patch of [{ product_id: 9 }, { quantity: '3' }, { credit_line_id: 999 }]) {
        assert.equal(match([{ ...lines[0], plan: { ...lines[0].plan, ...patch } }, ...lines.slice(1)]), null);
    }
    const ordinary = { credit_line_id: null, product_id: 7, quantity: '1' };
    const ordinaryPreview = { plan: null, definitive: { net: '10.00' } };
    assert.deepEqual(matchReservationPreview([ordinary, ...items], [ordinaryPreview, ...lines], (a, b) => a === b),
        [ordinaryPreview, ...lines]);
});
