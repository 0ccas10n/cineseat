/** Kiểm hợp đồng trang "Mail lỗi" của quản trị bằng view thật và fetch điều khiển được. */
import fs from 'node:fs';
import assert from 'node:assert/strict';
import {createRequire} from 'node:module';

const viewPath = new URL('../../resources/views/admin/failed-mails/index.blade.php', import.meta.url);
const scriptPath = process.env.ADMIN_FAILED_MAILS_JS
    || new URL('../../public/assets/js/admin-failed-mails.js', import.meta.url);
const csrf = 'csrf-fixture';
const evil = '<img src=x onerror=alert(1)>';

const {JSDOM} = createRequire(import.meta.url)('jsdom');
const view = fs.existsSync(viewPath) ? fs.readFileSync(viewPath, 'utf8') : '';
const html = (view.match(/@section\('content'\)([\s\S]*?)@endsection/)?.[1] ?? '')
    .replace('{{ $csrf_token }}', csrf)
    .replace('{{ $csrf_header }}', 'X-CSRF-Token');
assert.ok(html !== '' && !/\{\{|\{!!|@\w+\(/.test(html), 'View phải render được trong jsdom.');
const source = fs.existsSync(scriptPath) ? fs.readFileSync(scriptPath, 'utf8') : '';

const mail = (extra = {}) => ({
    uuid: 'aaaa-1', booking_code: evil, reason: 'mail_transport', retryable: true,
    failed_at: '2026-11-30T12:00:00.000000Z', ...extra,
});
const listing = (items = [mail()], extra = {}) => ({
    ok: true, items, pagination: {page: 1, per_page: 20, has_more: false}, ...extra,
});

const tick = () => new Promise(resolve => setImmediate(resolve));

async function scenario(run) {
    const dom = new JSDOM(html, {url: 'http://localhost/admin/failed-mails', runScripts: 'outside-only'});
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
    const posts = () => requests.filter(request => request.init.method === 'POST');
    try {
        w.eval(source);
        await tick();
        await run({w, $, requests, posts, respond, click});
    } finally {
        w.close();
    }
}

/** Không rõ đã xếp hàng chưa: nhắc kiểm và đọc lại. */
const unknown = finish => scenario(async context => {
    const {$, requests, respond, click} = context;
    await respond(listing());
    await click('[data-resend="aaaa-1"]');
    await click('#mail-confirm-yes');
    const sent = requests.length;
    await finish(context);
    assert.match($('#mail-message').textContent, /Không rõ/);
    assert.equal(requests.length, sent + 1);
});

const tests = {
    listShowsReasonsAsText: () => scenario(async ({w, $, requests, respond}) => {
        assert.equal(requests[0].url, '/api/admin/failed-mails?page=1');
        await respond(listing([mail(), mail({uuid: 'bbbb-2', booking_code: null, reason: 'unreadable',
            retryable: false})]));
        const [first, second] = w.document.querySelectorAll('#mail-list tr');
        for (const text of [evil, 'Không kết nối được máy chủ mail', '19:00']) {
            assert.ok(first.textContent.includes(text), text);
        }
        assert.ok(second.textContent.includes('Không đọc được'));
        assert.equal(second.querySelectorAll('button').length, 0);
        assert.equal(w.document.querySelectorAll('img').length, 0);
        assert.equal($('#mail-status').textContent, 'Trang 1');
    }),

    resendNeedsConfirmationAndSendsOnce: () => scenario(async ({$, requests, posts, respond, click}) => {
        await respond(listing());
        await click('[data-resend="aaaa-1"]');
        assert.equal(posts().length, 0);
        assert.equal($('#mail-confirm').hidden, false);
        await click('#mail-confirm-no');
        assert.equal($('#mail-confirm').hidden, true);
        await click('[data-resend="aaaa-1"]');
        await click('#mail-confirm-yes');
        await click('#mail-confirm-yes');
        assert.equal(posts().length, 1);
        assert.equal(posts()[0].url, '/api/admin/failed-mails/retry');
        assert.equal(posts()[0].init.headers['X-CSRF-Token'], csrf);
        assert.equal(posts()[0].init.body, 'uuid=aaaa-1');
        await respond({ok: true, outcome: 'retried'});
        assert.match($('#mail-message').textContent, /Đã đưa vào hàng gửi/);
        assert.equal($('#mail-confirm').hidden, true);
        assert.equal(requests.at(-1).url, '/api/admin/failed-mails?page=1');
    }),

    // Mã lỗi là của lượt cuối: lượt trước có thể đã gửi được, nên lần gửi lại nào cũng cảnh báo.
    everyResendWarnsAboutSecondMail: () => scenario(async ({$, respond, click}) => {
        await respond(listing([mail(), mail({uuid: 'cccc-3', reason: 'mail_rejected'})]));
        for (const uuid of ['aaaa-1', 'cccc-3']) {
            await click(`[data-resend="${uuid}"]`);
            assert.match($('#mail-confirm-text').textContent, /thư thứ hai/);
        }
    }),

    oldRowsRemovedWhileLoading: () => scenario(async ({$, respond, click}) => {
        await respond(listing([mail()], {pagination: {page: 1, per_page: 20, has_more: true}}));
        await click('#mail-next');
        assert.equal($('#mail-list').children.length, 0);
        await respond(listing([mail()], {pagination: {page: 2, per_page: 20, has_more: false}}));
        await click('[data-resend="aaaa-1"]');
        await click('#mail-confirm-yes');
        await respond({ok: true, outcome: 'retried'});
        assert.equal($('#mail-list').children.length, 0);
    }),

    goneRowExplainedAndReloaded: () => scenario(async ({$, requests, respond, click}) => {
        await respond(listing());
        await click('[data-resend="aaaa-1"]');
        await click('#mail-confirm-yes');
        const sent = requests.length;
        await respond({ok: false, error: 'failed_mail_not_found'}, 404);
        assert.match($('#mail-message').textContent, /không còn trong danh sách lỗi/);
        assert.equal(requests.length, sent + 1);
    }),

    commitUnknownAsksToCheck: () => unknown(({respond}) => respond({ok: false, error: 'commit_unknown'}, 503)),

    networkErrorAsksToCheck: () => unknown(async ({requests}) => {
        requests.at(-1).reject(new Error('offline'));
        await tick();
        await tick();
    }),

    pagingDropsConfirmationAndFailureRetry: () => scenario(async ({$, requests, respond, click}) => {
        await respond(listing([mail()], {pagination: {page: 1, per_page: 20, has_more: true}}));
        await click('[data-resend="aaaa-1"]');
        await click('#mail-next');
        assert.equal($('#mail-confirm').hidden, true);
        assert.equal(requests.at(-1).url, '/api/admin/failed-mails?page=2');
        await respond({ok: false, error: 'service_unavailable'}, 503);
        assert.equal($('#mail-list').children.length, 0);
        await click('#mail-retry');
        await respond({ok: false, error: 'forbidden'}, 403);
        assert.match($('#mail-status').textContent, /không có quyền/);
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
