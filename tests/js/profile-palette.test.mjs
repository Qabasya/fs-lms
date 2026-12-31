import test from 'node:test';
import assert from 'node:assert/strict';
import { fileURLToPath } from 'node:url';
import { compile, Logger } from 'sass';
import postcss from 'postcss';

test('profile uses only Mantine palette literals, including common components', () => {
    const source = fileURLToPath(new URL('../../src/scss/profile/profile.scss', import.meta.url));
    const { css } = compile(source, { logger: Logger.silent });
    const palette = new Map();
    const raw = [];
    postcss.parse(css).walkDecls(({ prop, value }) => {
        if (prop.startsWith('--mantine-color-')) {
            assert.ok(!palette.has(prop), prop);
            palette.set(prop, value);
            return;
        }
        const stripped = value.replace(/--[\w-]+/g, '');
        if (/#(?:[a-f\d]{3,8})\b|\b(?:rgba?|hsla?|hwb|lab|lch|oklab|oklch|color)\(|\b(?:white|black|red|blue|gray)\b/i.test(stripped)) {
            raw.push(`${prop}: ${value}`);
        }
    });
    assert.deepEqual(raw, []);
    assert.equal(palette.size, 142);
    for (const token of css.match(/--mantine-color-[\w-]+/g)) assert.ok(palette.has(token), token);
    assert.equal(palette.get('--mantine-color-red-8'), '#e03131');
    assert.equal(palette.get('--mantine-color-green-7'), '#37b24d');
    assert.equal(palette.get('--mantine-color-yellow-6'), '#fab005');

    const lectureSource = fileURLToPath(new URL('../../src/scss/profile/lecture-content.scss', import.meta.url));
    const lectureCss = postcss.parse(compile(lectureSource, { logger: Logger.silent }).css);
    lectureCss.walkDecls('color', ({ value }) => {
        assert.ok(value === 'inherit' || value === palette.get('--mantine-color-gray-8'), value);
    });
});
