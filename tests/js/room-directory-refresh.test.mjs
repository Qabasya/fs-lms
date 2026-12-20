import assert from 'node:assert/strict';
import test from 'node:test';

globalThis.jQuery = { post: null };
globalThis.window = { jQuery };
const { RoomModalManager } = await import('../../src/js/admin/managers/enrollment/room-modal-manager.js');

test('после записи кабинета чтение можно повторить, а поздний фрагмент игнорируется', () => {
    const calls = [];
    jQuery.post = (url, data) => {
        const request = {
            data,
            done(fn) { this.success = fn; return this; },
            fail(fn) { this.error = fn; return this; },
            always(fn) { this.finish = fn; return this; },
        };
        calls.push(request);
        return request;
    };
    globalThis.fs_lms_vars = { ajaxurl: '/wp-admin/admin-ajax.php', ajax_actions: { getRoomDirectory: 'get_room_directory' }, nonces: { room: 'room-nonce' } };
    const scroll = { scrollLeft: 21 };
    const table = {
        innerHTML: '<table>Прежний список</table>',
        setAttribute(name, val) { this[name] = val; }, removeAttribute(name) { delete this[name]; },
        contains: () => false, querySelector: () => scroll,
    };
    const message = { textContent: '', replaceChildren(...children) { this.children = children; } };
    globalThis.document = {
        getElementById: id => ({ 'fs-room-directory': table, 'fs-room-directory-notice': message })[id],
        createElement: () => ({ addEventListener(type, cb) { this.click = cb; } }),
    };

    RoomModalManager.refresh();
    assert.equal(table['aria-busy'], 'true');
    calls[0].error();
    calls[0].finish();
    assert.match(table.innerHTML, /Прежний список/);
    assert.match(message.children[0], /Изменения сохранены/);
    message.children[1].click();
    RoomModalManager.refresh();
    calls[2].success({ success: true, data: { html: '<table>Актуальный список</table>' } });
    calls[2].finish();
    calls[1].success({ success: true, data: { html: '<table>Устаревший список</table>' } });
    calls[1].finish();
    assert.deepEqual(calls.map(call => call.data), Array(3).fill({ action: 'get_room_directory', security: 'room-nonce' }));
    assert.match(table.innerHTML, /Актуальный список/);
    assert.equal(table['aria-busy'], undefined);
    assert.equal(scroll.scrollLeft, 21);
});
