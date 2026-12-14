import assert from 'node:assert/strict';
import test from 'node:test';
import { confirmExamFinish } from '../../src/js/assessment/exam-finish-dialog.js';

function fakeDocument() {
    const doc = {};
    const createElement = tag => {
        const handlers = {};
        return {
            tag, children: [], textContent: '',
            setAttribute() {},
            append(...nodes) { this.children.push(...nodes); },
            appendChild(node) { this.append(node); node.parent = this; },
            remove() { this.parent.children = this.parent.children.filter(node => node !== this); },
            addEventListener(name, fn) { handlers[name] = fn; },
            fire(name, event = {}) { handlers[name]?.(event); },
            focus() { doc.activeElement = this; },
        };
    };
    doc.createElement = createElement;
    doc.body = createElement('body');
    createElement('button').focus();
    return doc;
}

test('единая модалка показывает сохранённые онлайн-ответы и отменяет завершение', async () => {
    const previous = globalThis.document;
    const doc = fakeDocument();
    globalThis.document = doc;
    try {
        const trigger = doc.activeElement;
        const result = confirmExamFinish(5, 12, { onlineOnly: true });
        const overlay = doc.body.children[0];
        const [title, message, row] = overlay.children[0].children;
        assert.equal(title.textContent, 'Завершить экзамен досрочно?');
        assert.match(message.textContent, /Сохранено ответов на сайте: 5 из 12/);
        assert.equal(doc.activeElement, row.children[0]);
        row.children[0].fire('click');
        assert.equal(await result, false);
        assert.equal(doc.body.children.length, 0);
        assert.equal(doc.activeElement, trigger);
    } finally { globalThis.document = previous; }
});

test('КЕГЭ сохраняет свою разметку и завершает только после подтверждения', async () => {
    const previous = globalThis.document;
    const doc = fakeDocument();
    globalThis.document = doc;
    try {
        const result = confirmExamFinish(4, 27, { kege: true });
        const overlay = doc.body.children[0];
        const [, message, row] = overlay.children[0].children;
        assert.equal(overlay.className, 'kege-ovl');
        assert.match(message.textContent, /Дано ответов: 4 из 27/);
        row.children[1].fire('click');
        assert.equal(await result, true);
    } finally { globalThis.document = previous; }
});
