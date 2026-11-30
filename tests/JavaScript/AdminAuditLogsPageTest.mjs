/** Kiểm hợp đồng trang "Nhật ký" của quản trị bằng view thật và fetch điều khiển được. */
import fs from 'node:fs';
import assert from 'node:assert/strict';
import {createRequire} from 'node:module';

const viewPath = new URL('../../resources/views/admin/audit-logs/index.blade.php', import.meta.url);
const scriptPath = process.env.ADMIN_AUDIT_LOGS_JS || new URL('../../public/assets/js/admin-audit-logs.js', import.meta.url);
const evil = '<img src=x onerror=alert(1)><script>alert(2)</script>';

const {JSDOM} = createRequire(import.meta.url)('jsdom');
const view = fs.existsSync(viewPath) ? fs.readFileSync(viewPath, 'utf8') : '';
const html = view.match(/@section\('content'\)([\s\S]*?)@endsection/)?.[1] ?? '';
assert.ok(html !== '' && !/\{\{|\{!!|@\w+\(/.test(html), 'View phải render được trong jsdom.');
const source = fs.existsSync(scriptPath) ? fs.readFileSync(scriptPath, 'utf8') : '';

const entry = (extra = {}) => ({
    id: 9, action: 'refund.approved', entity_type: 'refund', entity_id: 31, actor_kind: 'staff', actor_user_id: 4,
    before: {status: 'requested'}, after: {status: 'approved', reason: evil}, created_at: '2026-11-30T12:00:00.000000Z',
    ...extra,
});
const listing = (items = [entry()], extra = {}) => ({
    ok: true, items, pagination: {page: 1, per_page: 20, has_more: false}, ...extra,
});

const tick = () => new Promise(resolve => setImmediate(resolve));

async function scenario(run) {
    const dom = new JSDOM(html, {url: 'http://localhost/admin/audit-logs', runScripts: 'outside-only'});
    const w = dom.window;
    const $ = selector => w.document.querySelector(selector);
    const requests = [];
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
    const filter = async (type, id) => {
        $('#audit-type').value = type;
        $('#audit-id').value = id;
        const event = new w.Event('submit', {bubbles: true, cancelable: true});
        $('#audit-filter').dispatchEvent(event);
        assert.ok(event.defaultPrevented, 'Form lọc không được tải lại trang.');
        await tick();
    };
    try {
        w.eval(source);
        await tick();
        await run({w, $, requests, respond, click, filter});
    } finally {
        w.close();
    }
}

const tests = {
    showsEntriesAndContentAsText: () => scenario(async ({w, $, requests, respond}) => {
        assert.equal(requests[0].url, '/api/admin/audit-logs?page=1');
        await respond(listing([entry(), entry({id: 8, actor_kind: 'system', actor_user_id: null, before: null,
            after: null})]));
        const [first, second] = w.document.querySelectorAll('#audit-list li');
        for (const text of ['refund.approved', 'refund #31', 'staff #4', 'requested', evil, '19:00']) {
            assert.ok(first.textContent.includes(text), 'Thiếu ' + text);
        }
        assert.ok(second.textContent.includes('system'));
        assert.equal(second.querySelectorAll('pre').length, 0);
        assert.equal(w.document.querySelectorAll('img, #audit-list script').length, 0);
        assert.equal($('#audit-status').textContent, 'Trang 1');
    }),

    filterAndPaging: () => scenario(async ({$, requests, respond, click, filter}) => {
        await respond(listing([entry()], {pagination: {page: 1, per_page: 20, has_more: true}}));
        await click('#audit-next');
        assert.equal(requests.at(-1).url, '/api/admin/audit-logs?page=2');
        await respond(listing([entry()], {pagination: {page: 2, per_page: 20, has_more: false}}));
        await filter('refund', ' 31 ');
        assert.equal(requests.at(-1).url, '/api/admin/audit-logs?entity_type=refund&entity_id=31&page=1');
        await respond(listing([]));
        assert.match($('#audit-status').textContent, /Không có/);
    }),

    idNeedsTypeAndDigits: () => scenario(async ({$, requests, respond, filter}) => {
        await respond(listing());
        await filter('', '31');
        assert.match($('#audit-message').textContent, /chọn loại/);
        await filter('refund', 'abc');
        assert.match($('#audit-message').textContent, /chữ số/);
        assert.equal(requests.length, 1);
        await filter('refund', '');
        assert.equal(requests.at(-1).url, '/api/admin/audit-logs?entity_type=refund&page=1');
        assert.equal($('#audit-message').textContent, '');
    }),

    olderResponseIgnoredAndFailureRetry: () => scenario(async ({$, requests, respond, click, filter}) => {
        await filter('refund', '');
        await respond(listing([entry({action: 'new.one'})]), 200, requests[1]);
        await respond(listing([entry({action: 'old.one'})]), 200, requests[0]);
        assert.ok(!$('#audit-list').textContent.includes('old.one'));
        await filter('ticket', '');
        await respond({ok: false, error: 'service_unavailable'}, 503);
        assert.equal($('#audit-list').children.length, 0);
        assert.equal($('#audit-retry').hidden, false);
        await click('#audit-retry');
        await respond({ok: false, error: 'forbidden'}, 403);
        assert.match($('#audit-status').textContent, /không có quyền/);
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
