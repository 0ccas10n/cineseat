/** Kiểm hợp đồng trang "Bắp nước" của quản trị bằng view thật và fetch điều khiển được. */
import fs from 'node:fs';
import assert from 'node:assert/strict';
import {createRequire} from 'node:module';

const viewPath = new URL('../../resources/views/admin/concessions/index.blade.php', import.meta.url);
const scriptPath = process.env.ADMIN_CONCESSIONS_JS
    || new URL('../../public/assets/js/admin-concessions.js', import.meta.url);
const csrf = 'csrf-fixture';
const evil = '<img src=x onerror=alert(1)>';

const {JSDOM} = createRequire(import.meta.url)('jsdom');
const view = fs.existsSync(viewPath) ? fs.readFileSync(viewPath, 'utf8') : '';
const html = (view.match(/@section\('content'\)([\s\S]*?)@endsection/)?.[1] ?? '')
    .replace('{{ $csrf_token }}', csrf)
    .replace('{{ $csrf_header }}', 'X-CSRF-Token');
assert.ok(html !== '' && !/\{\{|\{!!|@\w+\(/.test(html), 'View phải render được trong jsdom.');
const source = fs.existsSync(scriptPath) ? fs.readFileSync(scriptPath, 'utf8') : '';

const item = (extra = {}) => ({
    id: 5, sku: 'COMBO-1', name: evil, price_vnd: 45000, is_active: true,
    updated_at: '2026-11-30T03:00:00.123456Z', ...extra,
});
const listing = (items = [item()], extra = {}) => ({
    ok: true, items, pagination: {page: 1, per_page: 20, has_more: false}, ...extra,
});

const tick = () => new Promise(resolve => setImmediate(resolve));

async function scenario(run) {
    const dom = new JSDOM(html, {url: 'http://localhost/admin/concessions', runScripts: 'outside-only'});
    const w = dom.window;
    const $ = selector => w.document.querySelector(selector);
    const requests = [];
    w.confirm = () => assert.fail('Không dùng window.confirm.');
    w.fetch = (url, init = {}) => new Promise((resolve, reject) => requests.push({url, init, resolve, reject}));
    const respond = async (payload, status = 200, request = requests.at(-1)) => {
        request.resolve({status, ok: status < 300, json: async () => payload});
        await tick();
        await tick();
    };
    const click = async selector => {
        const element = $(selector);
        assert.ok(element, 'Thiếu phần tử ' + selector);
        element.dispatchEvent(new w.MouseEvent('click', {bubbles: true, cancelable: true}));
        await tick();
    };
    const fill = values => Object.entries(values).forEach(([name, value]) => {
        $(`#concession-form [name="${name}"]`).value = value;
    });
    const submit = async () => {
        const event = new w.Event('submit', {bubbles: true, cancelable: true});
        $('#concession-form').dispatchEvent(event);
        assert.ok(event.defaultPrevented, 'Form không được tải lại trang.');
        await tick();
    };
    const posts = () => requests.filter(request => request.init.method === 'POST');
    const body = request => Object.fromEntries(new URLSearchParams(request.init.body));
    try {
        w.eval(source);
        await tick();
        await run({w, $, requests, posts, body, respond, click, fill, submit});
    } finally {
        w.close();
    }
}

const tests = {
    listShowsItemsAsText: () => scenario(async ({w, $, requests, respond}) => {
        assert.equal(requests[0].url, '/api/admin/concessions?page=1');
        assert.equal($('#concession-submit').disabled, true);
        await respond(listing([item(), item({id: 6, sku: 'OLD', is_active: false})]));
        const [first, second] = w.document.querySelectorAll('#concession-list tr');
        for (const text of [evil, 'COMBO-1', '45.000', 'Đang bán']) {
            assert.ok(first.textContent.includes(text), text);
        }
        assert.ok(second.textContent.includes('Đã ngừng'));
        assert.equal(w.document.querySelectorAll('img').length, 0);
        assert.equal($('#concession-submit').disabled, false);
    }),

    createSendsSkuNameAndPrice: () => scenario(async ({$, requests, posts, body, respond, fill, submit}) => {
        await respond(listing());
        fill({sku: 'NEW-1', name: 'Nước', price_vnd: '20000'});
        await submit();
        await submit();
        assert.equal(posts().length, 1);
        assert.equal(posts()[0].url, '/api/admin/concessions');
        assert.equal(posts()[0].init.headers['X-CSRF-Token'], csrf);
        assert.deepEqual(body(posts()[0]), {sku: 'NEW-1', name: 'Nước', price_vnd: '20000'});
        await respond({ok: true, outcome: 'created', concession_id: 9}, 201);
        assert.match($('#concession-message').textContent, /Đã thêm/);
        assert.equal($('#concession-sku').value, '');
        assert.equal(requests.at(-1).url, '/api/admin/concessions?page=1');
    }),

    editSendsTokenAndNeverSku: () => scenario(async ({$, posts, body, respond, click, fill, submit}) => {
        await respond(listing([item({name: 'Cũ'})]));
        await click('[data-edit="5"]');
        assert.equal($('#concession-sku').value, 'COMBO-1');
        assert.equal($('#concession-sku').disabled, true);
        assert.equal($('#concession-active-row').hidden, false);
        assert.equal($('#concession-active').checked, true);
        fill({name: 'Mới', price_vnd: '50000'});
        $('#concession-active').checked = false;
        await submit();
        assert.equal(posts()[0].url, '/api/admin/concessions/update');
        assert.deepEqual(body(posts()[0]), {
            concession_id: '5', name: 'Mới', price_vnd: '50000', is_active: '0',
            expected_updated_at: '2026-11-30T03:00:00.123456Z',
        });
        await respond({ok: true, outcome: 'updated'});
        assert.match($('#concession-message').textContent, /Đã lưu/);
        assert.equal($('#concession-sku').disabled, false, 'Về lại form thêm.');
        assert.equal($('#concession-active-row').hidden, true);
    }),

    rowWithoutTokenSendsEmptyToken: () => scenario(async ({posts, body, respond, click, submit}) => {
        await respond(listing([item({name: 'Cũ', updated_at: null})]));
        await click('[data-edit="5"]');
        await submit();
        assert.equal(body(posts()[0]).expected_updated_at, '');
    }),

    staleReloadsAndClosesEdit: () => scenario(async ({$, requests, respond, click, submit}) => {
        await respond(listing([item({name: 'Cũ'})]));
        await click('[data-edit="5"]');
        await submit();
        const sent = requests.length;
        await respond({ok: false, error: 'stale'}, 409);
        assert.match($('#concession-message').textContent, /đã được sửa/);
        assert.equal($('#concession-sku').disabled, false);
        assert.equal($('#concession-name').value, '');
        assert.equal(requests.length, sent + 1);
    }),

    duplicateSkuKeepsForm: () => scenario(async ({$, respond, fill, submit}) => {
        await respond(listing());
        fill({sku: 'COMBO-1', name: 'Trùng', price_vnd: '1000'});
        await submit();
        await respond({ok: false, error: 'duplicate_sku'}, 409);
        assert.match($('#concession-form-error').textContent, /SKU này đã có/);
        assert.equal($('#concession-name').value, 'Trùng');
    }),

    // QA-06: món 0 đ vẫn được phép (nước lọc miễn phí) nhưng phải bấm lần hai để xác nhận.
    zeroPriceNeedsSecondSubmit: () => scenario(async ({$, posts, body, respond, fill, submit}) => {
        await respond(listing());
        fill({sku: 'FREE-1', name: 'Nước lọc', price_vnd: '0'});
        await submit();
        assert.equal(posts().length, 0);
        assert.match($('#concession-form-error').textContent, /miễn phí/);
        await submit();
        assert.equal(posts().length, 1);
        assert.deepEqual(body(posts()[0]), {sku: 'FREE-1', name: 'Nước lọc', price_vnd: '0'});
    }),

    zeroWarningResetsWhenPriceChanges: () => scenario(async ({$, w, posts, respond, fill, submit}) => {
        await respond(listing());
        fill({sku: 'FREE-2', name: 'Nước', price_vnd: '0'});
        await submit();
        fill({price_vnd: '1000'});
        $('#concession-price').dispatchEvent(new w.Event('input', {bubbles: true}));
        fill({price_vnd: '0'});
        $('#concession-price').dispatchEvent(new w.Event('input', {bubbles: true}));
        await submit();
        assert.equal(posts().length, 0, 'Đổi giá rồi về 0 phải hỏi lại.');
    }),

    badPriceNotSent: () => scenario(async ({$, posts, respond, fill, submit}) => {
        await respond(listing());
        fill({sku: 'A', name: 'B', price_vnd: '20.000'});
        await submit();
        assert.equal(posts().length, 0);
        assert.match($('#concession-form-error').textContent, /chữ số/);
    }),

    unknownOutcomeAsksToCheck: () => scenario(async ({$, requests, respond, fill, submit}) => {
        await respond(listing());
        fill({sku: 'A', name: 'B', price_vnd: '1000'});
        await submit();
        const sent = requests.length;
        requests.at(-1).reject(new Error('offline'));
        await tick();
        await tick();
        assert.match($('#concession-message').textContent, /Không rõ/);
        assert.equal(requests.length, sent + 1);
    }),

    cancelEditRestoresCreate: () => scenario(async ({$, respond, click}) => {
        await respond(listing());
        await click('[data-edit="5"]');
        await click('#concession-cancel');
        assert.equal($('#concession-sku').disabled, false);
        assert.equal($('#concession-name').value, '');
        assert.equal($('#concession-submit').textContent, 'Thêm');
    }),

    formLivesInDrawerOpenedByButtons: () => scenario(async ({$, respond, click, fill, submit}) => {
        assert.ok($('#concession-drawer').hasAttribute('data-drawer'));
        assert.equal($('#concession-drawer').hidden, true);
        await respond(listing([item({name: 'Cũ'})]));
        await click('#concession-new');
        assert.equal($('#concession-drawer').hidden, false);
        assert.equal($('#concession-form-title').textContent, 'Thêm món mới');
        await click('#concession-cancel');
        assert.equal($('#concession-drawer').hidden, true);
        await click('[data-edit="5"]');
        assert.equal($('#concession-drawer').hidden, false);
        assert.equal($('#concession-cancel').hidden, false);
        fill({price_vnd: 'x'});
        await submit();
        assert.equal($('#concession-drawer').hidden, false, 'Lỗi nhập giữ drawer mở.');
        fill({price_vnd: '1000'});
        await submit();
        await respond({ok: true, outcome: 'updated'});
        assert.equal($('#concession-drawer').hidden, true, 'Lưu xong thì đóng drawer để thấy thông báo.');
    }),

    failureOffersRetryAndDeniedExplains: () => scenario(async ({$, requests, respond, click}) => {
        await respond({ok: false, error: 'service_unavailable'}, 503);
        assert.equal($('#concession-retry').hidden, false);
        await click('#concession-retry');
        assert.equal(requests.length, 2);
        await respond({ok: false, error: 'forbidden'}, 403);
        assert.match($('#concession-status').textContent, /không có quyền/);
    }),
};

let failed = 0;
for (const [name, test] of Object.entries(tests)) {
    try {
        await test();
        console.log('ok - ' + name);
    } catch (error) {
        failed += 1;
        console.log('not ok - ' + name + ': ' + error.message);
    }
}
console.log(failed === 0 ? `ok ${Object.keys(tests).length} kiểm tra` : `${failed} kiểm tra lỗi`);
process.exit(failed === 0 ? 0 : 1);
