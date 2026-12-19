import assert from 'node:assert/strict';
import { readFileSync, readdirSync } from 'node:fs';
import test from 'node:test';

const ROOT = new URL('../../src/js/profile/', import.meta.url);

function nativeSelects() {
    const found = {};
    for (const entry of readdirSync(ROOT, { recursive: true })) {
        const file = String(entry).replaceAll('\\', '/');
        if (!file.endsWith('.js')) { continue; }
        const count = (readFileSync(new URL(file, ROOT), 'utf8').match(/<select\b/g) || []).length;
        if (count) { found[file] = count; }
    }

    return found;
}

test('в кабинете нет родных select: выбор из списка — пикер из picker.js', () => {
    assert.deepEqual(nativeSelects(), {}, 'Используйте общий компонент picker.js вместо браузерного списка');
});
