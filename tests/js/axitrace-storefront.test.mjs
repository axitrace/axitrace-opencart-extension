// Storefront bootstrap tests: node --test tests/js/*.test.mjs (no npm dependency).
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { fileURLToPath } from 'node:url';
import vm from 'node:vm';

const source = readFileSync(fileURLToPath(new URL('../../assets/axitrace-storefront.js', import.meta.url)), 'utf8');

function run(window) {
    vm.runInNewContext(source, { window, document: window.document });
}

function fakeWindow(configNode) {
    const lookups = [];
    return {
        lookups,
        document: {
            getElementById(id) {
                lookups.push(id);
                return id === 'axitrace-opencart-config' ? configNode : null;
            },
        },
    };
}

test('reads only the axitrace-opencart-config block, never axitrace-config', () => {
    const window = fakeWindow(null);
    run(window);
    assert.deepEqual(window.lookups, ['axitrace-opencart-config']);
    assert.equal(window.__axitraceOpenCartInit, true);
});

test('a second copy of the script does nothing', () => {
    const window = fakeWindow(null);
    run(window);
    run(window);
    assert.equal(window.lookups.length, 1);
});
