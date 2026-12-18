/** Kiểm hợp đồng trang "Đơn đặt vé" của quản trị bằng view thật và fetch điều khiển được. */
import fs from 'node:fs';
import assert from 'node:assert/strict';
import {createRequire} from 'node:module';

const viewPath = new URL('../../resources/views/admin/bookings/index.blade.php', import.meta.url);
const scriptPath = process.env.ADMIN_BOOKINGS_JS || new URL('../../public/assets/js/admin-bookings.js', import.meta.url);
const evil = '<img src=x onerror=alert(1)><script>alert(2)</script>';
const code = 'a1b2c3';

const {JSDOM} = createRequire(import.meta.url)('jsdom');
const view = fs.existsSync(viewPath) ? fs.readFileSync(viewPath, 'utf8') : '';
const csrf = 'csrf-fixture';
const html = (view.match(/@section\('content'\)([\s\S]*?)@endsection/)?.[1] ?? '')
    .replace('{{ $csrf_token }}', csrf)
    .replace('{{ $csrf_header }}', 'X-CSRF-Token');
assert.ok(html !== '' && !/\{\{|\{!!|@\w+\(/.test(html), 'View phải render được trong jsdom.');
const source = fs.existsSync(scriptPath) ? fs.readFileSync(scriptPath, 'utf8') : '';

const showtime = {id: 12, movie_title: evil, starts_at: '2026-12-01T12:00:00.000000Z'};
const row = (extra = {}) => ({
    code, status: 'confirmed', customer_name: evil, customer_email: 'a@example.com', total_vnd: 175000, seat_count: 2,
    showtime, created_at: '2026-11-30T03:00:00.000000Z', ...extra,
});
const listing = (items = [row()], extra = {}) => ({
    ok: true, items, pagination: {page: 1, per_page: 20, has_more: false}, ...extra,
});
const detail = (extra = {}) => ({
    ok: true,
    booking: {
        code, status: 'confirmed', customer_name: evil, customer_email: 'a@example.com', customer_phone: null,
        subtotal_vnd: 175000, discount_vnd: 0, total_vnd: 175000, expires_at: '2026-11-30T03:15:00.000000Z',
        confirmed_at: '2026-11-30T03:05:00.000000Z', created_at: '2026-11-30T03:00:00.000000Z',
        showtime: {...showtime, room_name: evil, cinema_name: 'Rạp A'},
    },
    items: [{seat_code: 'A1', seat_type: evil, ticket_type: 'standard', unit_price_vnd: 75000, discount_vnd: 0,
        final_price_vnd: 75000}],
    concessions: [{sku: 'SKU1', name: evil, quantity: 2, unit_price_vnd: 50000, line_total_vnd: 100000}],
    payments: [{attempt_id: 7, payment_code: 'PM-1', provider: 'payos', status: 'succeeded',
        reconciliation_state: 'settled', amount_vnd: 175000, captured_amount_vnd: 175000, winning: true,
        provider_paid_at: null, created_at: '2026-11-30T03:01:00.000000Z'}],
    tickets: [{code: 'TK-1', seat_code: 'A1', state: 'issued', issued_at: '2026-11-30T03:05:00.000000Z',
        checked_in_at: null}],
    reviews: [{id: 11, attempt_id: 7, reason: 'late_capture', status: 'open', resolution_code: null,
        resolved_at: null, created_at: '2026-11-30T03:06:00.000000Z'}],
    refunds: [{code: 'RF-1', attempt_id: 7, amount_vnd: 175000, status: 'requested', refunded_at: null,
        created_at: '2026-11-30T03:06:00.000000Z'}],
    audit: [{action: 'refund.approved', entity_type: 'refund', entity_id: 31, actor_kind: 'staff', actor_user_id: 4,
        created_at: '2026-11-30T03:07:00.000000Z'}],
    ...extra,
});

const tick = () => new Promise(resolve => setImmediate(resolve));

async function scenario(run, url = 'http://localhost/admin/bookings') {
    const dom = new JSDOM(html, {url, runScripts: 'outside-only'});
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
    const filter = async values => {
        Object.entries(values).forEach(([name, value]) => {
            $(`#bookings-filter [name="${name}"]`).value = value;
        });
        const event = new w.Event('submit', {bubbles: true, cancelable: true});
        $('#bookings-filter').dispatchEvent(event);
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
    listShowsRowsAsText: () => scenario(async ({w, $, requests, respond}) => {
        assert.equal(requests[0].url, '/api/admin/bookings?page=1');
        await respond(listing());
        const text = $('#bookings-list').textContent;
        assert.ok(text.includes(code) && text.includes(evil) && text.includes('a@example.com'));
        assert.ok(text.includes('175.000') && text.includes('#12'));
        const cells = $('#bookings-list tr').cells;
        assert.equal(cells[1].querySelector('.cb-badge').textContent, 'Đã thanh toán');
        assert.ok(cells[1].querySelector('.cb-badge').classList.contains('cb-badge-success'));
        assert.deepEqual([4, 5, 6].map(index => cells[index].dataset.sortValue),
            ['2', '175000', '2026-11-30T03:00:00.000000Z']);
        assert.deepEqual([...w.document.querySelectorAll('#admin-bookings thead th[data-sort]')]
            .map(head => head.dataset.sort), ['text', 'number', 'number', 'date']);
        // 12:00 UTC là 19:00 giờ Việt Nam.
        assert.match(text, /19:00/);
        assert.equal(w.document.querySelectorAll('img, #bookings-list script').length, 0);
        assert.equal($('#bookings-status').textContent, 'Trang 1');
    }),

    filterSendsOnlyFilledFieldsAndResetsPage: () => scenario(async ({$, requests, respond, click, filter}) => {
        await respond(listing([row()], {pagination: {page: 1, per_page: 20, has_more: true}}));
        await click('#bookings-next');
        assert.equal(requests.at(-1).url, '/api/admin/bookings?page=2');
        await respond(listing([row()], {pagination: {page: 2, per_page: 20, has_more: false}}));
        await filter({q: ' a+b@example.com ', status: 'cancelled', showtime_id: ''});
        assert.equal(requests.at(-1).url, '/api/admin/bookings?q=a%2Bb%40example.com&status=cancelled&page=1');
        await respond(listing([]));
        assert.match($('#bookings-status').textContent, /Không có đơn/);
        assert.equal($('#bookings-next').disabled, true);
        assert.equal($('#bookings-prev').disabled, true);
    }),

    badShowtimeNotSent: () => scenario(async ({$, requests, respond, filter}) => {
        await respond(listing());
        await filter({showtime_id: 'abc'});
        assert.equal(requests.length, 1);
        assert.match($('#bookings-message').textContent, /Mã suất/);
        await filter({showtime_id: '12'});
        assert.equal(requests.at(-1).url, '/api/admin/bookings?showtime_id=12&page=1');
        assert.equal($('#bookings-message').textContent, '');
    }),

    olderListResponseIgnored: () => scenario(async ({$, requests, respond, filter}) => {
        await filter({q: code});
        await respond(listing([row({code: 'new-one'})]), 200, requests[1]);
        await respond(listing([row({code: 'old-one'})]), 200, requests[0]);
        assert.ok($('#bookings-list').textContent.includes('new-one'));
        assert.ok(!$('#bookings-list').textContent.includes('old-one'));
    }),

    detailShowsEverythingAsTextWithPaymentLink: () => scenario(async ({w, $, requests, respond, click}) => {
        await respond(listing());
        await click(`[data-open="${code}"]`);
        assert.equal(requests.at(-1).url, '/api/admin/bookings/detail?code=' + code);
        await respond(detail());
        const text = $('#booking-detail').textContent;
        for (const expected of [code, evil, 'A1', 'SKU1', 'PM-1', 'TK-1', 'RF-1', 'refund.approved', 'Rạp A',
            'Tiền tới sau khi đơn đóng', 'Đã thanh toán']) {
            assert.ok(text.includes(expected), 'Thiếu ' + expected);
        }
        assert.equal($('#booking-detail').hidden, false);
        assert.equal(w.document.querySelectorAll('img, #booking-detail script').length, 0);
        const link = $('#booking-detail a');
        assert.equal(link.getAttribute('href'), '/admin/payments?attempt_id=7');
    }),

    resendMailNeedsConfirmThenPostsWithCsrf: () => scenario(async ({$, requests, respond, click}) => {
        await respond(listing());
        await click(`[data-open="${code}"]`);
        await respond(detail());
        const buttons = () => [...$('#booking-detail-body').querySelectorAll('button')];
        const start = buttons().find(b => b.textContent === 'Gửi lại mail xác nhận');
        assert.ok(start, 'Đơn đã thanh toán phải có nút gửi lại.');
        const before = requests.length;
        await click('#booking-detail-body button');
        assert.equal(requests.length, before, 'Bấm lần đầu chỉ hỏi xác nhận, chưa gửi.');
        buttons().find(b => b.textContent === 'Bỏ qua').dispatchEvent(new (start.ownerDocument.defaultView.MouseEvent)('click'));
        assert.equal(start.hidden, false);
        start.click();
        buttons().find(b => b.textContent === 'Gửi').click();
        await new Promise(resolve => setImmediate(resolve));
        const post = requests.at(-1);
        assert.equal(post.url, '/api/admin/bookings/resend-mail');
        assert.equal(post.init.method, 'POST');
        assert.equal(post.init.headers['X-CSRF-Token'], csrf);
        assert.equal(post.init.body, 'code=' + code);
        await respond({ok: true, outcome: 'queued'}, 200, post);
        assert.match($('#booking-detail-body [role="status"]').textContent, /hàng đợi/);
    }),

    resendMailMissingForUnpaidBooking: () => scenario(async ({$, respond, click}) => {
        await respond(listing([row({status: 'pending_payment'})]));
        await click(`[data-open="${code}"]`);
        await respond(detail({booking: {...detail().booking, status: 'pending_payment'}}));
        const labels = [...$('#booking-detail-body').querySelectorAll('button')].map(b => b.textContent);
        assert.ok(!labels.includes('Gửi lại mail xác nhận'));
    }),

    statusBadgesFollowStatus: () => scenario(async ({$, respond}) => {
        await respond(listing(['pending_payment', 'cancelled', 'expired', 'weird'].map(status => row({status}))));
        assert.deepEqual([...$('#bookings-list').rows].map(tr => [tr.cells[1].textContent,
            tr.cells[1].querySelector('.cb-badge').className]), [
            ['Chờ thanh toán', 'cb-badge cb-badge-warning'], ['Đã hủy', 'cb-badge cb-badge-danger'],
            ['Hết hạn', 'cb-badge cb-badge-neutral'], ['weird', 'cb-badge cb-badge-neutral'],
        ]);
    }),

    queryStringPrefillsAndLoads: () => scenario(async ({$, requests}) => {
        assert.equal(requests[0].url, '/api/admin/bookings?q=a%2Bb%40example.com&status=confirmed&page=1');
        assert.equal($('#bookings-q').value, 'a+b@example.com');
        assert.equal($('#bookings-status-filter').value, 'confirmed');
    }, 'http://localhost/admin/bookings?q=a%2Bb%40example.com&status=confirmed&showtime_id=x&other=1'),

    badQueryStatusIgnored: () => scenario(async ({$, requests}) => {
        assert.equal(requests[0].url, '/api/admin/bookings?showtime_id=12&page=1');
        assert.equal($('#bookings-status-filter').value, '');
    }, 'http://localhost/admin/bookings?status=nope&showtime_id=12'),

    detailIsDrawerWithCloseButton: () => scenario(async ({$, respond, click}) => {
        await respond(listing());
        await click(`[data-open="${code}"]`);
        await respond(detail());
        assert.ok($('#booking-detail').hasAttribute('data-drawer'));
        await click('#booking-detail [data-drawer-close]');
        assert.equal($('#booking-detail').hidden, true);
    }),

    detailErrorHidesOldDetail: () => scenario(async ({$, respond, click}) => {
        await respond(listing([row(), row({code: 'ffff'})]));
        await click(`[data-open="${code}"]`);
        await respond(detail());
        await click('[data-open="ffff"]');
        assert.equal($('#booking-detail').hidden, true, 'Chi tiết đơn trước phải ẩn khi đang tải đơn khác.');
        await respond({ok: false, error: 'booking_not_found'}, 404);
        assert.equal($('#booking-detail').hidden, true);
        assert.match($('#bookings-message').textContent, /Không tìm thấy đơn/);
    }),

    failureOffersRetryAndDeniedExplains: () => scenario(async ({$, requests, respond, click}) => {
        await respond({ok: false, error: 'service_unavailable'}, 503);
        assert.equal($('#bookings-retry').hidden, false);
        await click('#bookings-retry');
        assert.equal(requests.length, 2);
        await respond({ok: false, error: 'forbidden'}, 403);
        assert.match($('#bookings-status').textContent, /không có quyền/);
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
