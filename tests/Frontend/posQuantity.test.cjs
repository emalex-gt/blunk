const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const { test } = require('node:test');
const ts = require('typescript');

function loadUtility(name, dependencies = {}) {
    const source = fs.readFileSync(path.resolve(__dirname, '../../resources/js/utils', name + '.ts'), 'utf8');
    const compiled = ts.transpileModule(source, {
        compilerOptions: { target: ts.ScriptTarget.ES2020, module: ts.ModuleKind.CommonJS },
    }).outputText;
    const loaded = { exports: {} };

    new Function('module', 'exports', 'require', compiled)(loaded, loaded.exports, (dependency) => dependencies[dependency]);
    return loaded.exports;
}

const { confirmPosDecimalQuantity, quantityError } = loadUtility('posQuantity', { './quantity': loadUtility('quantity') });
const { multiplyMoney } = loadUtility('money');

test('decimal prefixes cannot fall back to an earlier commercial quantity', () => {
    for (const prefix of ['', '0', '0.', '0.0', '0.00', '0.000', '0.0000', '1.']) {
        assert.equal(confirmPosDecimalQuantity(prefix), null, prefix);
    }

    assert.equal(confirmPosDecimalQuantity('0.03'), '0.03');
    const quantity = confirmPosDecimalQuantity('0.032');
    assert.equal(quantity, '0.032');
    assert.equal(multiplyMoney('31.50', quantity), 1.01);
    assert.equal(confirmPosDecimalQuantity('0.0001'), '0.0001');
});

test('decimal confirmation canonicalizes both separators with four digits at most', () => {
    for (const [text, expected] of [
        ['0,032', '0.032'], ['0,0001', '0.0001'], ['0.001', '0.001'],
        ['0.005', '0.005'], ['0.0105', '0.0105'], ['0.0200', '0.02'],
        ['0.1000', '0.1'], ['1.0001', '1.0001'], ['1,005', '1.005'],
        ['1.0500', '1.05'], ['10,2500', '10.25'], ['10.0005', '10.0005'],
        ['125.0325', '125.0325'], ['99999999999999.9999', '99999999999999.9999'],
    ]) {
        assert.equal(confirmPosDecimalQuantity(text), expected, text);
    }
});

test('invalid decimal inputs and fractions on integer lines are rejected', () => {
    for (const text of ['-0.032', '1.23456', '0.00001', '1..25', '1,000.25', '1e-3', 'abc', '100000000000000']) {
        assert.equal(confirmPosDecimalQuantity(text), null, text);
    }

    assert.equal(quantityError('5'), null);
    assert.ok(quantityError('0'));
    assert.ok(quantityError('0.032'));
    assert.ok(quantityError('1,005'));
});
