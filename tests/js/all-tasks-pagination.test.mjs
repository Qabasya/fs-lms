import assert from 'node:assert/strict';
import test from 'node:test';
import { AllTasksPage } from '../../src/js/frontend/services/all-tasks-page.js';

function setup(t, subjectKey, page, hasMore = true) {
    const path = `/${subjectKey}/trainer/`;
    const cards = {
        innerHTML: '',
        addEventListener() {},
        querySelectorAll: () => [],
        insertAdjacentHTML(_position, html) { this.innerHTML += html; },
    };
    const sentinel = { hidden: true };
    const pagination = { hidden: false };
    const nodes = {
        '.js-task-cards': cards,
        '.js-infinite-sentinel': sentinel,
        '.js-trainer-pagination': pagination,
    };
    const root = {
        dataset: {
            subjectKey, ajaxUrl: '/wp-admin/admin-ajax.php', nonce: 'nonce',
            perPage: '10', total: '25', nextOffset: String(hasMore ? page * 10 : 25),
            pageParam: 'trainer_page', hasMore: hasMore ? '1' : '0',
        },
        querySelector: selector => nodes[selector],
        querySelectorAll: () => [],
    };
    globalThis.document = {
        querySelector: () => root, querySelectorAll: () => [],
    };

    let url = path + (page > 1 ? `?trainer_page=${page}` : '');
    globalThis.window = {
        addEventListener() {},
        location: { pathname: path, search: new URL(url, 'https://example.test').search },
        history: { replaceState(_state, _title, next) { url = next; } },
    };

    let intersect;
    globalThis.IntersectionObserver = class {
        constructor(callback) { intersect = () => callback([{ isIntersecting: true }]); }
        observe() {}
        unobserve() {}
    };

    t.after(() => {
        delete globalThis.document;
        delete globalThis.window;
        delete globalThis.IntersectionObserver;
    });

    const requests = [];
    t.mock.method(globalThis, 'fetch', (_url, { body }) => new Promise(resolve => {
        requests.push({
            body,
            respond: data => resolve({ ok: true, json: async () => ({ success: true, data }) }),
        });
    }));

    const trainer = new AllTasksPage();
    trainer.init();
    return { trainer, cards, sentinel, pagination, requests, scroll: intersect, getUrl: () => url };
}

const settle = () => new Promise(resolve => setImmediate(resolve));

for (const subject of ['inf_ege', 'inf_oge']) {
    test(`${subject} starts infinite scroll from the next SSR slice and stops on the last page`, async t => {
        for (const page of [1, 2, 3]) {
            await t.test(`direct entry on page ${page}`, async t => {
                const view = setup(t, subject, page, page < 3);
                assert.equal(view.sentinel.hidden, page === 3);
                assert.equal(view.pagination.hidden, true);
                view.scroll();

                if (page === 3) {
                    assert.equal(view.requests.length, 0);
                    return;
                }

                const request = view.requests[0];
                assert.equal(request.body.get('subject_key'), subject);
                assert.equal(request.body.get('offset'), String(page * 10));
                assert.equal(request.body.get('per_page'), '10');
                request.respond({ tasks: [{ id: page * 10 + 1 }], total: 25, has_more: page === 1 });
                await settle();
                assert.match(view.cards.innerHTML, new RegExp(`data-task-id="${page * 10 + 1}"`));

                if (page === 2) {
                    assert.equal(view.sentinel.hidden, true);
                    view.scroll();
                    assert.equal(view.requests.length, 1);
                }
            });
        }
    });
}

test('changing a filter on page 2 resets the URL and discards an in-flight unfiltered slice', async t => {
    const view = setup(t, 'inf_ege', 2);
    view.scroll();
    view.trainer._onFilterOptionToggled('inf_ege_task_number', '13', true);

    assert.equal(view.requests[1].body.get('offset'), '0');
    assert.equal(view.requests[1].body.get('filters[inf_ege_task_number][]'), '13');
    assert.equal(new URL(view.getUrl(), 'https://example.test').searchParams.has('trainer_page'), false);

    view.requests[1].respond({ tasks: [{ id: 13 }], total: 1, has_more: false, filters: [] });
    await settle();
    view.requests[0].respond({ tasks: [{ id: 21 }], total: 25, has_more: false });
    await settle();

    assert.match(view.cards.innerHTML, /data-task-id="13"/);
    assert.doesNotMatch(view.cards.innerHTML, /data-task-id="21"/);
});
