/** Kiểm hợp đồng trang tổng quan quản trị bằng view thật và fetch điều khiển được. */
import fs from 'node:fs';
import assert from 'node:assert/strict';
import {createRequire} from 'node:module';

const viewPath = new URL('../../resources/views/admin/dashboard.blade.php', import.meta.url);
const scriptPath = process.env.ADMIN_DASHBOARD_JS || new URL('../../public/assets/js/admin-dashboard.js', import.meta.url);
const evil = '<img src=x onerror=alert(1)>';

const {JSDOM} = createRequire(import.meta.url)('jsdom');
const view = fs.existsSync(viewPath) ? fs.readFileSync(viewPath, 'utf8') : '';
const html = view.match(/@section\('content'\)([\s\S]*?)@endsection/)?.[1] ?? '';
assert.ok(html !== '' && !/\{\{|\{!!|@\w+\(/.test(html), 'View phải render được trong jsdom.');
const source = fs.existsSync(scriptPath) ? fs.readFileSync(scriptPath, 'utf8') : '';

const summary = (extra = {}) => ({
    bookings_confirmed: 3, tickets_sold: 5, gross_captured_vnd: 450000, refunded_vnd: 600000, net_vnd: -150000,
    open_reviews: 2, attention_attempts: 4, failed_mails: 1, ...extra,
});
const payload = (extra = {}) => ({
    ok: true,
    cinemas: [{id: 1, name: 'Rạp A', timezone: 'Asia/Ho_Chi_Minh'}, {id: 2, name: evil, timezone: 'UTC'}],
    cinema_id: 1, date: '2026-11-30', summary: summary(), ...extra,
});

const tick = () => new Promise(resolve => setImmediate(resolve));

async function scenario(run) {
    const dom = new JSDOM(html, {url: 'http://localhost/admin', runScripts: 'outside-only'});
    const w = dom.window;
    const $ = selector => w.document.querySelector(selector);
    const requests = [];
    w.fetch = (url, init = {}) => new Promise((resolve, reject) => requests.push({url, init, resolve, reject}));
    const respond = async (body, status = 200, request = requests.at(-1)) => {
        request.resolve({status, ok: status < 300, json: async () => body});
        await tick();
        await tick();
    };
    const submit = async (cinema, date) => {
        $('#dashboard-cinema').value = cinema;
        $('#dashboard-date').value = date;
        const event = new w.Event('submit', {bubbles: true, cancelable: true});
        $('#dashboard-filter').dispatchEvent(event);
        assert.ok(event.defaultPrevented, 'Form không được tải lại trang.');
        await tick();
    };
    try {
        w.eval(source);
        await tick();
        await run({w, $, requests, respond, submit});
    } finally {
        w.close();
    }
}

const cards = (w, selector) => [...w.document.querySelectorAll(selector + ' [data-metric]')]
    .map(card => [card.dataset.metric, card.querySelector('[data-value]').textContent]);

const tests = {
    showsDefaultDayAndCounts: () => scenario(async ({w, $, requests, respond}) => {
        assert.equal(requests[0].url, '/api/admin/dashboard');
        assert.equal($('#dashboard-numbers').hidden, true);
        await respond(payload());
        assert.equal($('#dashboard-numbers').hidden, false);
        assert.deepEqual(cards(w, '#dashboard-day'), [
            ['bookings_confirmed', '3'], ['tickets_sold', '5'], ['gross_captured_vnd', '450.000 đ'],
            ['refunded_vnd', '600.000 đ'], ['net_vnd', '-150.000 đ'],
        ]);
        assert.deepEqual(cards(w, '#dashboard-now'),
            [['open_reviews', '2'], ['attention_attempts', '4'], ['failed_mails', '1']]);
        assert.equal($('#dashboard-cinema').value, '1');
        assert.equal($('#dashboard-date').value, '2026-11-30');
        assert.equal($('#dashboard-cinema').options[1].textContent, evil);
        assert.equal(w.document.querySelectorAll('img').length, 0);
        assert.equal($('#dashboard-now [data-metric="open_reviews"] a').getAttribute('href'), '/admin/payments');
        assert.equal($('#dashboard-now [data-metric="failed_mails"] a').getAttribute('href'),
            '/admin/failed-mails');
    }),

    filterRequestsChosenCinemaAndDay: () => scenario(async ({w, $, requests, respond, submit}) => {
        await respond(payload());
        await submit('2', '2026-11-29');
        assert.equal(requests.at(-1).url, '/api/admin/dashboard?cinema_id=2&date=2026-11-29');
        // Số của lựa chọn cũ không được đứng cạnh bộ lọc mới trong lúc tải.
        assert.equal($('#dashboard-numbers').hidden, true);
        await respond(payload({cinema_id: 2, date: '2026-11-29', summary: summary({tickets_sold: 9})}));
        assert.equal(cards(w, '#dashboard-day')[1][1], '9');
        assert.equal($('#dashboard-cinema').options.length, 2);
    }),

    emptyDateAsksForToday: () => scenario(async ({requests, respond, submit}) => {
        await respond(payload());
        await submit('2', '');
        assert.equal(requests.at(-1).url, '/api/admin/dashboard?cinema_id=2');
    }),

    olderResponseIgnored: () => scenario(async ({w, requests, respond, submit}) => {
        await respond(payload());
        await submit('1', '2026-11-28');
        await submit('1', '2026-11-27');
        await respond(payload({summary: summary({tickets_sold: 27})}), 200, requests[2]);
        await respond(payload({summary: summary({tickets_sold: 28})}), 200, requests[1]);
        assert.equal(cards(w, '#dashboard-day')[1][1], '27');
    }),

    noCinemaExplained: () => scenario(async ({$, respond}) => {
        await respond(payload({cinemas: [], cinema_id: null, date: null, summary: null}));
        assert.equal($('#dashboard-numbers').hidden, true);
        assert.match($('#dashboard-status').textContent, /Chưa có rạp/);
    }),

    failureOffersRetryOfSameRequest: () => scenario(async ({w, $, requests, respond, submit}) => {
        await respond(payload());
        await submit('2', '2026-11-29');
        await respond({ok: false, error: 'service_unavailable'}, 503);
        assert.equal($('#dashboard-retry').hidden, false);
        assert.equal($('#dashboard-numbers').hidden, true);
        $('#dashboard-retry').dispatchEvent(new w.MouseEvent('click', {bubbles: true}));
        await tick();
        assert.equal(requests.at(-1).url, '/api/admin/dashboard?cinema_id=2&date=2026-11-29');
        await respond({ok: false, error: 'forbidden'}, 403);
        assert.match($('#dashboard-status').textContent, /không có quyền/);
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
