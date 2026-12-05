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
    open_reviews: 2, attention_attempts: 4, failed_mails: 1, showtimes_count: 6, seats_capacity: 300,
    seats_sold: 100, ...extra,
});
const trend = (end = '2026-11-30') => Array.from({length: 7}, (_, index) => {
    const day = new Date(end + 'T00:00:00Z');
    day.setUTCDate(day.getUTCDate() - 6 + index);

    return {date: day.toISOString().slice(0, 10), net_vnd: [0, 120000, 0, -50000, 0, 0, 1500000][index], tickets_sold: index};
});
const payload = (extra = {}) => ({
    ok: true,
    cinemas: [{id: 1, name: 'Rạp A', timezone: 'Asia/Ho_Chi_Minh'}, {id: 2, name: evil, timezone: 'UTC'}],
    cinema_id: 1, date: '2026-11-30', summary: summary(), trend: trend(), ...extra,
});
const booking = (extra = {}) => ({
    code: 'BK-1', status: 'confirmed', customer_name: evil, customer_email: 'a@example.test', total_vnd: 150000,
    seat_count: 2, showtime: {id: 3, movie_title: 'Phim A', starts_at: '2026-11-30T12:00:00Z'},
    created_at: '2026-11-30T05:00:00Z', ...extra,
});

const tick = () => new Promise(resolve => setImmediate(resolve));

async function scenario(run) {
    const dom = new JSDOM(html, {url: 'http://localhost/admin', runScripts: 'outside-only'});
    const w = dom.window;
    const $ = selector => w.document.querySelector(selector);
    // Số liệu và đơn gần đây tải song song: tách hai hàng đợi.
    const requests = [];
    const recent = [];
    w.fetch = (url, init = {}) => new Promise((resolve, reject) =>
        (url.startsWith('/api/admin/bookings') ? recent : requests).push({url, init, resolve, reject}));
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
        await run({w, $, requests, recent, respond, submit});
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
        assert.deepEqual(cards(w, '#dashboard-kpis'), [
            ['revenue', '-150.000 đ'], ['tickets', '5'], ['fill', '33,3%'], ['showtimes', '6'],
        ]);
        assert.match($('#dashboard-kpis [data-metric="revenue"]').textContent, /Thu 450\.000 đ · hoàn 600\.000 đ/);
        assert.match($('#dashboard-kpis [data-metric="tickets"]').textContent, /3 đơn/);
        assert.match($('#dashboard-kpis [data-metric="fill"]').textContent, /100 \/ 300 ghế/);
        assert.deepEqual(cards(w, '#dashboard-now'),
            [['open_reviews', '2'], ['attention_attempts', '4'], ['failed_mails', '1']]);
        assert.equal($('#dashboard-cinema').value, '1');
        assert.equal($('#dashboard-date').value, '2026-11-30');
        assert.equal($('#dashboard-cinema').options[1].textContent, evil);
        assert.equal(w.document.querySelectorAll('img').length, 0);
        assert.equal($('#dashboard-now [data-metric="open_reviews"]').getAttribute('href'), '/admin/payments');
        assert.equal($('#dashboard-now [data-metric="failed_mails"]').getAttribute('href'),
            '/admin/failed-mails');
    }),

    fillWithoutSeatsIsDash: () => scenario(async ({w, $, respond}) => {
        await respond(payload({summary: summary({seats_capacity: 0, seats_sold: 0, showtimes_count: 0})}));
        assert.equal(cards(w, '#dashboard-kpis')[2][1], '—');
        assert.match($('#dashboard-kpis [data-metric="fill"]').textContent, /Không có suất/);
    }),

    trendDrawsSevenBarsLastHighlighted: () => scenario(async ({w, $, respond}) => {
        await respond(payload());
        const bars = [...w.document.querySelectorAll('#dashboard-trend rect')];
        assert.deepEqual(bars.map(bar => bar.dataset.date), trend().map(day => day.date));
        // Màu cột lấy từ CSS theo theme; ở đây chỉ kiểm cột cuối (hôm nay) được đánh dấu.
        assert.deepEqual(bars.map(bar => bar.classList.contains('is-last')),
            [false, false, false, false, false, false, true]);
        const axis = Number($('#dashboard-trend line').getAttribute('y1'));
        const top = bar => Number(bar.getAttribute('y'));
        const height = bar => Number(bar.getAttribute('height'));
        assert.ok(top(bars[6]) < top(bars[1]) && height(bars[6]) > height(bars[1]), 'Cột cao hơn khi tiền nhiều hơn.');
        assert.equal(top(bars[3]), axis, 'Giá trị âm vẽ xuống từ trục 0.');
        assert.equal(height(bars[0]), 0);
        // Nhãn trên cột luôn tính theo triệu ("tr"); từ 1 tỷ thì ghi "T".
        assert.deepEqual([...w.document.querySelectorAll('#dashboard-trend .cb-trend-value')].map(node => node.textContent),
            ['0', '0,12 tr', '0', '-0,05 tr', '0', '0', '1,5 tr']);
        assert.match(bars[6].querySelector('title').textContent, /30\/11: 1\.500\.000 đ, 6 vé/);
        assert.equal($('#dashboard-trend-total').textContent, 'Tổng 1.570.000 đ');
        assert.match($('#dashboard-trend-label').textContent, /^Doanh thu thuần 7 ngày đến 30\/11/);
    }),

    trendLabelRoundsUpToNextUnit: () => scenario(async ({w, respond}) => {
        const days = trend().map((day, index) => ({...day,
            net_vnd: [75000, 999999, 2500000000, 999999999, 5000, 0, 0][index]}));
        await respond({...payload(), trend: days});
        assert.deepEqual([...w.document.querySelectorAll('#dashboard-trend .cb-trend-value')].slice(0, 5)
            .map(node => node.textContent), ['0,075 tr', '1 tr', '2,5 T', '1 T', '0,005 tr']);
    }),

    recentBookingsListedSafely: () => scenario(async ({w, $, recent}) => {
        assert.deepEqual(recent.map(request => request.url), ['/api/admin/bookings?per_page=8']);
        recent[0].resolve({status: 200, ok: true, json: async () => ({ok: true, items: [
            booking(), booking({code: 'BK 2&x', status: 'pending_payment'}), booking({code: 'BK-3', status: 'cancelled'}),
        ]})});
        await tick();
        await tick();
        const rows = [...w.document.querySelectorAll('#dashboard-recent tr')];
        assert.deepEqual(rows.map(row => row.querySelector('.cb-badge').textContent), ['Đã thanh toán', 'Chờ thanh toán', 'Đã hủy']);
        assert.deepEqual(rows.map(row => row.querySelector('.cb-badge').className.split(' ').at(-1)),
            ['cb-badge-success', 'cb-badge-warning', 'cb-badge-danger']);
        assert.equal(rows[1].querySelector('a').getAttribute('href'), '/admin/bookings?q=BK%202%26x');
        assert.match(rows[0].textContent, /150\.000 đ/);
        assert.equal(w.document.querySelectorAll('img').length, 0);
        assert.equal($('#dashboard-recent-status').hidden, true);
    }),

    recentBookingsFailureExplained: () => scenario(async ({w, $, recent}) => {
        recent[0].resolve({status: 503, ok: false, json: async () => ({ok: false})});
        await tick();
        await tick();
        assert.match($('#dashboard-recent-status').textContent, /Không tải được/);
        assert.equal(w.document.querySelectorAll('#dashboard-recent tr').length, 0);
    }),

    filterRequestsChosenCinemaAndDay: () => scenario(async ({w, $, requests, respond, submit}) => {
        await respond(payload());
        await submit('2', '2026-11-29');
        assert.equal(requests.at(-1).url, '/api/admin/dashboard?cinema_id=2&date=2026-11-29');
        // Số của lựa chọn cũ không được đứng cạnh bộ lọc mới trong lúc tải.
        assert.equal($('#dashboard-numbers').hidden, true);
        await respond(payload({cinema_id: 2, date: '2026-11-29', summary: summary({tickets_sold: 9})}));
        assert.equal(cards(w, '#dashboard-kpis')[1][1], '9');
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
        assert.equal(cards(w, '#dashboard-kpis')[1][1], '27');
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
