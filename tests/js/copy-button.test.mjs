import test from 'node:test';
import assert from 'node:assert/strict';

test('copy buttons work inside replaceable panels without exposing masked fields', async () => {
    const root = {};
    const button = {};
    let handler;
    let privateField = false;
    let revealed = false;
    let value = 'Пример текста';
    const copied = [];
    const rootWrapper = {
        find: () => ({ each() {}, html() {} }),
        off(name) { assert.equal(name, 'click.fsCopyButton'); handler = undefined; return this; },
        on(name, selector, callback) {
            assert.equal(name, 'click.fsCopyButton');
            assert.equal(selector, '.fs-copy-field__btn');
            handler = callback;
            return this;
        },
    };
    const buttonWrapper = {
        prev: () => ({ length: 1, val: () => value }),
        closest: selector => ({ length: Number(selector === '.fs-pfield--pii' ? privateField : revealed) }),
    };
    globalThis.jQuery = element => element === root ? rootWrapper : buttonWrapper;
    globalThis.window = { isSecureContext: true };
    Object.defineProperty(globalThis, 'navigator', {
        configurable: true, value: { clipboard: { writeText: async text => copied.push(text) } },
    });
    const { CopyButton } = await import('../../src/js/common/components/copy-button.js');
    let successes = 0;
    CopyButton._succeed = () => successes++;
    const destroy = CopyButton.init(root, { svgIcons: true });
    await handler({ currentTarget: button });
    privateField = true;
    value = '••••';
    await handler({ currentTarget: button });
    revealed = true;
    value = 'Раскрытое значение';
    await handler({ currentTarget: button });
    assert.deepEqual(copied, ['Пример текста', 'Раскрытое значение']);
    assert.equal(successes, 2);
    destroy();
    assert.equal(handler, undefined);
});
