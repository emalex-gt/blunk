const assert = require('node:assert/strict');
const { test } = require('node:test');
const fs = require('node:fs');
const path = require('node:path');
const ts = require('typescript');

const source = fs.readFileSync(path.resolve(__dirname, '../../resources/js/lib/profitMoney.ts'), 'utf8');
const compiled = ts.transpileModule(source, {
    compilerOptions: { target: ts.ScriptTarget.ES2020, module: ts.ModuleKind.CommonJS },
}).outputText;
const helpers = {};
new Function('exports', compiled)(helpers);
const { profitMoney } = helpers;

test('profit amounts use the configured symbol and distinguish zero from missing data', () => {
    const format = { code: 'ARS', symbol: '$', position: 'before' };
    assert.equal(profitMoney(3407974.61, 'ARS', format), '$\u00a03,407,974.61');
    assert.equal(profitMoney(-1234.5, 'ARS', format), '−$\u00a01,234.50');
    assert.equal(profitMoney(0, 'ARS', format), '$\u00a00.00');
    assert.equal(profitMoney(null, 'ARS', format), 'No determinado');
    assert.equal(profitMoney(12, 'ARS', { ...format, position: 'after' }), '12.00\u00a0$');
    assert.equal(profitMoney(12, 'USD', format), '12.00\u00a0USD');
    assert.equal(profitMoney(null, null, format), 'No determinado');
});
