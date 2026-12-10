/**
 * Trang thanh toán: chạy production `public/assets/js/checkout.js` trong jsdom với fetch giả.
 *
 * DOM lấy từ chính view `resources/views/booking/checkout.blade.php` (thay các biểu thức in bằng giá
 * trị cố định), nên id/data-* luôn khớp production. Kiểm: không có hold ⇒ link quay lại chọn
 * ghế; có hold ⇒ xem ghế/combo (textContent, không HTML từ server), đếm ngược theo
 * `server_now`, đặt vé KHÔNG gửi trường giá/Idempotency-Key, khoá nút khi đang gửi, lỗi theo
 * mã (hold hết hạn/422 theo field/mạng lỗi/…), tải lại trang phục hồi đơn qua
 * `sessionStorage` + `GET /api/bookings/current`, hủy đơn + lỗi hủy theo mã.
 *
 * Repo không có package.json; jsdom nạp qua `require`, nên NODE_PATH trỏ tới node_modules có jsdom:
 *   NODE_PATH=<thư mục node_modules có jsdom> node tests/JavaScript/CheckoutPageTest.mjs
 * CHECKOUT_JS=<file> chạy với bản JS khác (bản đột biến) thay cho file production.
 * Exit: 0 khi mọi check đạt, 1 khi có check sai, 2 khi lỗi setup.
 *
 * Đây KHÔNG phải kiểm tra trình duyệt thật: jsdom không áp CSS và không render ảnh.
 */
import fs from 'node:fs';
import { createRequire } from 'node:module';
import { fileURLToPath } from 'node:url';
import {inlineTranslations} from './support/blade-translations.mjs';

const here = (relative) => fileURLToPath(new URL(relative, import.meta.url));

let failures = 0;
let checks = 0;
function check(label, actual, expected) {
    checks += 1;
    if (JSON.stringify(actual) === JSON.stringify(expected)) {
        console.log(`ok   ${label}`);
        return;
    }
    failures += 1;
    console.log(`FAIL ${label}\n  expected: ${JSON.stringify(expected)}\n  actual:   ${JSON.stringify(actual)}`);
}

const HOLD_CODE = 'a'.repeat(48);
const BOOKING_CODE = 'b'.repeat(48);
const iso = (ms) => new Date(ms).toISOString().replace('Z', '000Z');

function viewHtml(providers = [{code: 'fake', label: 'Thanh toán giả lập (dev/test)'}]) {
    let source = fs.readFileSync(here('../../resources/views/booking/checkout.blade.php'), 'utf8');
    const section = source.match(/@section\('content'\)\r?\n([\s\S]*?)@endsection/);
    if (!section) {
        throw new Error('View không còn section content.');
    }
    source = inlineTranslations(section[1]);
    source = source.replace(/\{\{ \$payment_providers_json \}\}/g, JSON.stringify(providers).replaceAll('&', '&amp;').replaceAll('"', '&quot;').replaceAll('<', '&lt;'));
    const values = { title: 'Phim Test', info_line: '20:00 10/11/2030 · Rạp · Phòng R1', id: '1' };
    source = source.replace(/\{\{ \$showtime\['(\w+)'\] \}\}/g, (match, name) => {
        if (!(name in values)) {
            throw new Error(`View có biến chưa biết: showtime['${name}']`);
        }
        return values[name];
    });
    if (/\{\{|\{!!|<\?|(^|\s)@[a-z]/.test(source)) {
        throw new Error('View còn mã Blade/PHP chưa thay.');
    }
    return source;
}

function holdJson(seatIds, serverNowMs, ttlMs = 300000) {
    return {
        code: HOLD_CODE,
        showtime_id: 1,
        seat_ids: seatIds,
        status: 'active',
        expires_at: iso(serverNowMs + ttlMs),
        hard_expires_at: iso(serverNowMs + 900000)
    };
}

function holdCurrent(hold, serverNowMs) {
    return { status: 200, payload: { ok: true, csrf_token: 'tok', csrf_header: 'X-CSRF-Token', hold, server_now: iso(serverNowMs) } };
}

function noSession(serverNowMs = Date.now()) {
    return { status: 200, payload: { ok: true, csrf_token: null, csrf_header: 'X-CSRF-Token', hold: null, server_now: iso(serverNowMs) } };
}

function seatsPayload(seats) {
    return { status: 200, payload: { ok: true, showtime_id: 1, seats } };
}

function concessionsPayload(items) {
    return { status: 200, payload: { ok: true, concessions: items } };
}

function bookingJson(overrides = {}) {
    return {
        code: BOOKING_CODE,
        status: 'pending_payment',
        expires_at: iso(Date.now() + 600000),
        subtotal_vnd: 75000,
        discount_vnd: 0,
        total_vnd: 75000,
        items: [{ seat_code: 'A1', seat_type: 'Standard', price_vnd: 75000 }],
        concessions: [],
        ...overrides
    };
}

async function main() {
    const { JSDOM, VirtualConsole } = createRequire(import.meta.url)('jsdom');
    const scriptPath = process.env.CHECKOUT_JS || here('../../public/assets/js/checkout.js');
    const scriptSource = fs.readFileSync(scriptPath, 'utf8');
    console.log(`script: ${scriptPath}`);
    const html = viewHtml();

    /**
     * `routes(call)` trả {status,payload}, một Promise (giữ request treo) hoặc ném (mất mạng).
     * `before(window)` chạy SAU khi gắn fetch giả nhưng TRƯỚC khi nạp script (để set sessionStorage).
     */
    async function boot(routes, { before, providers, url = 'http://localhost/checkout?showtime_id=1' } = {}) {
        const errors = [];
        const virtualConsole = new VirtualConsole();
        virtualConsole.on('jsdomError', (error) => errors.push(String(error && error.message)));
        const dom = new JSDOM(`<!DOCTYPE html><html><body>${providers ? viewHtml(providers) : html}</body></html>`, {
            runScripts: 'outside-only',
            url,
            virtualConsole
        });
        const { window } = dom;
        const calls = [];
        const navigations = [];
        window.__navigate = (url) => navigations.push(url);
        window.fetch = (url, init = {}) => {
            const call = {
                url: String(url),
                method: init.method || 'GET',
                headers: init.headers || {},
                body: init.body ? Object.fromEntries(new URLSearchParams(init.body)) : null
            };
            calls.push(call);
            let spec;
            try {
                spec = routes(call);
            } catch (error) {
                return Promise.reject(error);
            }
            return Promise.resolve(spec).then((s) => ({ status: s.status, json: () => Promise.resolve(s.payload) }));
        };
        if (before) {
            before(window);
        }
        // jsdom không thực hiện navigation; thay đúng lời gọi biên trong bộ nhớ.
        window.eval(scriptSource.replaceAll('window.location.assign(', 'window.__navigate('));
        const settle = (ms = 40) => new Promise((resolve) => window.setTimeout(resolve, ms));
        await settle();
        const doc = window.document;
        const $ = (id) => doc.getElementById(id);
        const posts = () => calls.filter((c) => c.method === 'POST');
        const gets = (pathPrefix) => calls.filter((c) => c.method === 'GET' && c.url.startsWith(pathPrefix));
        const message = () => $('checkout-message').textContent.trim();
        return { window, doc, $, calls, posts, gets, settle, message, errors, navigations };
    }

    const defaultRoutes = (overrides = {}) => (call) => {
        const pathOnly = call.url.split('?')[0];
        if (call.method === 'GET' && pathOnly === '/api/holds/current') {
            return overrides.holdCurrent ? overrides.holdCurrent(call) : noSession();
        }
        if (call.method === 'GET' && pathOnly === '/api/showtime-seats') {
            return overrides.seats ? overrides.seats(call) : seatsPayload([]);
        }
        if (call.method === 'GET' && pathOnly === '/api/concessions') {
            return overrides.concessions ? overrides.concessions(call) : concessionsPayload([]);
        }
        if (call.method === 'POST' && pathOnly === '/api/bookings') {
            return overrides.create ? overrides.create(call) : { status: 500, payload: null };
        }
        if (call.method === 'GET' && pathOnly === '/api/bookings/current') {
            return overrides.bookingCurrent ? overrides.bookingCurrent(call) : { status: 404, payload: { ok: false, error: 'booking_not_found' } };
        }
        if (call.method === 'POST' && pathOnly === '/api/bookings/cancel') {
            return overrides.cancel ? overrides.cancel(call) : { status: 500, payload: null };
        }
        if (call.method === 'POST' && pathOnly === '/api/bookings/pay') {
            return overrides.pay ? overrides.pay(call) : {status: 503, payload: {ok: false, error: 'service_unavailable'}};
        }
        return { status: 500, payload: null };
    };

    const seats = [
        { seat_id: 11, code: 'A1', row_label: 'A', col_index: 1, row_index: null, seat_type: 'Standard', price_vnd: 75000, status: 'held', status_label: 'Tạm bận', selectable: false },
        { seat_id: 12, code: 'A2', row_label: 'A', col_index: 2, row_index: null, seat_type: 'Standard', price_vnd: 90000, status: 'held', status_label: 'Tạm bận', selectable: false }
    ];
    const combos = [
        { id: 1, sku: 'bap', name: 'Bắp rang', price_vnd: 30000, image_path: null },
        { id: 2, sku: 'nuoc', name: 'Nước ngọt', price_vnd: 20000, image_path: null }
    ];

    /** Boot thẳng vào Phase A (review) với 2 ghế + 2 combo, sẵn sàng đặt vé. */
    async function bootReview({ before, ...extraOverrides } = {}) {
        const serverNow = Date.now();
        return boot(defaultRoutes({
            holdCurrent: () => holdCurrent(holdJson([11, 12], serverNow), serverNow),
            seats: () => seatsPayload(seats),
            concessions: () => concessionsPayload(combos),
            ...extraOverrides
        }), { before });
    }

    // ---------------------------------------------------------------
    // 1. Không có hold: link quay lại chọn ghế, không tải ghế/combo
    // ---------------------------------------------------------------
    {
        const t = await boot(defaultRoutes());
        check('không hold: báo chưa giữ ghế', t.$('checkout-status').textContent.includes('chưa giữ ghế'), true);
        check('không hold: có link quay lại chọn ghế', t.message().includes('Chọn ghế'), true);
        check('không hold: nút đặt vé ẩn', t.$('checkout-submit').hidden, true);
        check('không hold: không tải seats/concessions', [t.gets('/api/showtime-seats').length, t.gets('/api/concessions').length], [0, 0]);
        check('không hold: không có lỗi JS không bắt', t.errors, []);
        t.window.close();
    }

    // ---------------------------------------------------------------
    // 2. Review: hiện ghế + combo, nút đặt vé sẵn sàng
    // ---------------------------------------------------------------
    {
        const t = await bootReview();
        const seatsText = t.$('checkout-seats').textContent;
        check('review: hiện mã ghế', [seatsText.includes('A1'), seatsText.includes('A2')], [true, true]);
        check('review: giá ghế đúng', seatsText.includes('75.000'), true);
        const comboText = t.$('checkout-concessions').textContent;
        check('review: hiện tên combo', [comboText.includes('Bắp rang'), comboText.includes('Nước ngọt')], [true, true]);
        check('review: nút đặt vé hiện', t.$('checkout-submit').hidden, false);
        check('review: nút hủy ẩn (chưa có đơn)', t.$('checkout-cancel').hidden, true);
        check('review: thanh bước ở Bắp nước', [...t.doc.querySelectorAll('#checkout-steps li')].map(li => (li.getAttribute('aria-current') === 'step' ? 'current' : li.hasAttribute('data-step-done') ? 'done' : 'todo')), ['done', 'current', 'todo']);
        t.window.close();
    }

    // ---------------------------------------------------------------
    // 3. Stepper combo cập nhật tổng xem trước
    // ---------------------------------------------------------------
    {
        const t = await bootReview();
        const plus = () => t.doc.querySelector('[data-combo-plus="1"]').click();
        const minus = () => t.doc.querySelector('[data-combo-minus="1"]').click();
        plus();
        plus();
        const afterPlus = t.$('checkout-summary').textContent;
        check('stepper: tổng cộng đúng sau 2 lần +', afterPlus.includes(String(75000 + 90000 + 2 * 30000).replace(/\B(?=(\d{3})+(?!\d))/g, '.')), true);
        minus();
        minus();
        const afterMinus = t.$('checkout-summary').textContent;
        check('stepper: về 0 thì tổng về lại ghế', afterMinus.includes(String(75000 + 90000).replace(/\B(?=(\d{3})+(?!\d))/g, '.')), true);
        t.window.close();
    }

    // ---------------------------------------------------------------
    // 4. Submit không gửi trường giá/Idempotency-Key, có contact + combo đúng
    // ---------------------------------------------------------------
    {
        const t = await bootReview({ create: () => ({ status: 201, payload: { ok: true, outcome: 'created', booking: bookingJson(), server_now: iso(Date.now()) } }) });
        t.doc.querySelector('[data-combo-plus="2"]').click();
        t.$('contact-name').value = 'Khách';
        t.$('contact-email').value = 'khach@example.com';
        t.$('checkout-submit').click();
        await t.settle(80);
        const post = t.posts().find((c) => c.url === '/api/bookings');
        check('submit: có hold_code', post.body.hold_code, HOLD_CODE);
        check('submit: có contact', [post.body['contact[name]'], post.body['contact[email]']], ['Khách', 'khach@example.com']);
        check('submit: combo đúng dòng', [post.body['concessions[0][concession_id]'], post.body['concessions[0][quantity]']], ['2', '1']);
        check('submit: KHÔNG có trường giá nào', Object.keys(post.body).some((k) => /price|total|quantity$|^seat_ids/.test(k) && !k.startsWith('concessions[')), false);
        check('submit: KHÔNG gửi Idempotency-Key', 'Idempotency-Key' in post.headers, false);
        check('submit: có header CSRF', post.headers['X-CSRF-Token'], 'tok');
        t.window.close();
    }

    // ---------------------------------------------------------------
    // 5. Để trống họ tên: không gửi contact[name]
    // ---------------------------------------------------------------
    {
        const t = await bootReview({ create: () => new Promise(() => {}) });
        t.$('checkout-submit').click();
        await t.settle(80);
        const post = t.posts()[0];
        check('contact[name] vắng khi để trống', 'contact[name]' in post.body, false);
        t.window.close();
    }

    // ---------------------------------------------------------------
    // 6. Double-click chỉ gửi một request, nút bị khoá trong lúc gửi
    // ---------------------------------------------------------------
    {
        const t = await bootReview({ create: () => new Promise(() => {}) });
        t.$('checkout-submit').click();
        t.$('checkout-submit').click();
        await t.settle(80);
        check('double-click: chỉ 1 request', t.posts().length, 1);
        check('double-click: nút bị khoá', t.$('checkout-submit').disabled, true);
        t.window.close();
    }

    // ---------------------------------------------------------------
    // 7. Lỗi 422 invalid_booking: focus đúng input theo field
    // ---------------------------------------------------------------
    {
        const t = await bootReview({ create: () => ({ status: 422, payload: { ok: false, error: 'invalid_booking', field: 'email' } }) });
        t.$('checkout-submit').click();
        await t.settle(80);
        check('422 email: focus vào input email', t.doc.activeElement === t.$('contact-email'), true);
        check('422 email: thông báo nhắc email', t.message().toLowerCase().includes('email'), true);
        check('422: không khoá vĩnh viễn, mở lại nút', t.$('checkout-submit').disabled, false);
        check('422 email: ô email đánh dấu lỗi', [t.$('contact-email').classList.contains('is-invalid'), t.$('contact-email').getAttribute('aria-invalid')], [true, 'true']);
        check('422 email: lỗi ngay dưới ô, nối bằng aria-describedby',
            [t.$('contact-email').getAttribute('aria-describedby'), t.$('contact-email').nextElementSibling?.id, (t.$('contact-email-error')?.textContent || '').includes('email')],
            ['contact-email-error', 'contact-email-error', true]);
        t.$('contact-email').value = 'a@b.vn';
        t.$('contact-email').dispatchEvent(new t.window.Event('input', { bubbles: true }));
        check('422 email: gõ lại thì bỏ đánh dấu lỗi', [t.$('contact-email').classList.contains('is-invalid'), t.$('contact-email-error'), t.$('contact-email').hasAttribute('aria-describedby')], [false, null, false]);
        check('422 email: gõ lại thì xóa luôn cảnh báo đầu trang', t.message(), '');
        t.window.close();
    }

    // ---------------------------------------------------------------
    // 7b. Gửi lại thành công sau lỗi 422: không còn thông báo lỗi cũ
    // ---------------------------------------------------------------
    {
        let attempt = 0;
        const t = await bootReview({
            create: () => {
                attempt += 1;
                return attempt === 1
                    ? { status: 422, payload: { ok: false, error: 'invalid_booking', field: 'name' } }
                    : { status: 201, payload: { ok: true, outcome: 'created', booking: bookingJson(), server_now: iso(Date.now()) } };
            }
        });
        t.$('checkout-submit').click();
        await t.settle(80);
        check('422 họ tên: có thông báo và ô bị đánh dấu', [t.message().includes('họ tên'), t.$('contact-name').classList.contains('is-invalid')], [true, true]);
        t.$('checkout-submit').click();
        await t.settle(80);
        check('gửi lại thành công: hết thông báo lỗi cũ', t.message(), '');
        check('gửi lại thành công: bỏ đánh dấu ô họ tên', [t.$('contact-name').classList.contains('is-invalid'), t.$('contact-name-error')], [false, null]);
        t.window.close();
    }

    // ---------------------------------------------------------------
    // 8. hold_expired khi submit: quay về no-hold
    // ---------------------------------------------------------------
    {
        const t = await bootReview({ create: () => ({ status: 410, payload: { ok: false, error: 'hold_expired' } }) });
        t.$('checkout-submit').click();
        await t.settle(80);
        check('hold_expired: quay về no-hold', t.$('checkout-submit').hidden, true);
        check('hold_expired: báo hết giờ', t.message().toLowerCase().includes('hiệu lực'), true);
        t.window.close();
    }

    // ---------------------------------------------------------------
    // 9. Mất mạng khi submit: khoá vĩnh viễn, gợi ý tải lại
    // ---------------------------------------------------------------
    {
        const t = await bootReview({
            create: () => { throw new TypeError('Failed to fetch'); }
        });
        t.$('checkout-submit').click();
        await t.settle(80);
        check('mất mạng: khoá nút vĩnh viễn', t.$('checkout-submit').disabled, true);
        check('mất mạng: gợi ý tải lại, không bấm lại', t.message().includes('đừng bấm lại') || t.message().toLowerCase().includes('tải lại'), true);
        check('mất mạng: không có lỗi JS không bắt (reject được catch)', t.errors, []);
        t.window.close();
    }

    // ---------------------------------------------------------------
    // 10. Đếm ngược hold về 0: khoá nút, chuyển no-hold, không tự gửi
    // ---------------------------------------------------------------
    {
        const serverNow = Date.now();
        const t = await boot(defaultRoutes({
            holdCurrent: () => holdCurrent(holdJson([11], serverNow, 1200), serverNow),
            seats: () => seatsPayload([seats[0]]),
            concessions: () => concessionsPayload(combos)
        }));
        await t.settle(2600);
        check('hết giờ hold: nút đặt vé ẩn', t.$('checkout-submit').hidden, true);
        check('hết giờ hold: báo hết giờ giữ ghế', t.message().includes('Hết giờ giữ ghế'), true);
        check('hết giờ hold: không tự gửi POST nào', t.posts().length, 0);
        t.window.close();
    }

    // ---------------------------------------------------------------
    // 11. Tải lại trang sau khi đã đặt vé: phục hồi đúng Phase B
    // ---------------------------------------------------------------
    {
        const t = await boot(defaultRoutes({
            holdCurrent: () => holdCurrent(null, Date.now()),
            bookingCurrent: () => ({ status: 200, payload: { ok: true, booking: bookingJson(), server_now: iso(Date.now()) } })
        }), { before: (window) => window.sessionStorage.setItem('checkout:booking:1', BOOKING_CODE) });
        check('phục hồi: hiện mã đơn', t.$('checkout-status').textContent.includes(BOOKING_CODE), true);
        check('phục hồi: nút hủy hiện, đặt vé ẩn', [t.$('checkout-cancel').hidden, t.$('checkout-submit').hidden], [false, true]);
        check('phục hồi: hiện đúng tổng tiền từ server', t.$('checkout-summary').textContent.includes('75.000'), true);
        check('phục hồi: KHÔNG tải seats/concessions', [t.gets('/api/showtime-seats').length, t.gets('/api/concessions').length], [0, 0]);
        t.window.close();
    }

    // ---------------------------------------------------------------
    // 11b. Mở từ nút "Tiếp tục thanh toán" (`#booking=<mã>`) ở tab mới chưa có sessionStorage
    // ---------------------------------------------------------------
    {
        const t = await boot(defaultRoutes({
            holdCurrent: () => holdCurrent(null, Date.now()),
            bookingCurrent: () => ({ status: 200, payload: { ok: true, booking: bookingJson(), server_now: iso(Date.now()) } })
        }), { url: 'http://localhost/checkout?showtime_id=1#booking=' + BOOKING_CODE });
        check('tiếp tục: xin tạo phiên khi tải hold', t.gets('/api/holds/current')[0]?.url.endsWith('&start=1'), true);
        check('tiếp tục: đọc đúng đơn', t.gets('/api/bookings/current')[0]?.url.includes(BOOKING_CODE), true);
        check('tiếp tục: hiện nút thanh toán của đơn', [t.$('checkout-cancel').hidden, t.$('checkout-submit').hidden], [false, true]);
        check('tiếp tục: mã lưu vào sessionStorage', t.window.sessionStorage.getItem('checkout:booking:1'), BOOKING_CODE);
        check('tiếp tục: fragment bị xóa khỏi URL', t.window.location.href, 'http://localhost/checkout?showtime_id=1');
        t.window.close();
    }
    {
        const t = await boot(defaultRoutes(), { url: 'http://localhost/checkout?showtime_id=1#booking=xyz' });
        check('fragment sai dạng: không xin tạo phiên, không đọc đơn',
            [t.gets('/api/holds/current')[0]?.url.includes('start=1'), t.gets('/api/bookings/current').length], [false, 0]);
        t.window.close();
    }

    // ---------------------------------------------------------------
    // 12. Mã lưu đã cũ (404): xoá sessionStorage, rơi về Phase A
    // ---------------------------------------------------------------
    {
        const serverNow = Date.now();
        const t = await boot(defaultRoutes({
            holdCurrent: () => holdCurrent(holdJson([11], serverNow), serverNow),
            seats: () => seatsPayload([seats[0]]),
            concessions: () => concessionsPayload(combos),
            bookingCurrent: () => ({ status: 404, payload: { ok: false, error: 'booking_not_found' } })
        }), { before: (window) => window.sessionStorage.setItem('checkout:booking:1', BOOKING_CODE) });
        check('mã cũ: rơi về review', t.$('checkout-submit').hidden, false);
        check('mã cũ: sessionStorage đã xoá', t.window.sessionStorage.getItem('checkout:booking:1'), null);
        t.window.close();
    }

    // ---------------------------------------------------------------
    // 13. Hủy thành công: xoá sessionStorage, ẩn nút hủy
    // ---------------------------------------------------------------
    {
        const t = await bootReview({
            create: () => ({ status: 201, payload: { ok: true, outcome: 'created', booking: bookingJson(), server_now: iso(Date.now()) } }),
            cancel: () => ({ status: 200, payload: { ok: true, outcome: 'cancelled', booking: { code: BOOKING_CODE, status: 'cancelled' } } })
        });
        t.$('checkout-submit').click();
        await t.settle(80);
        check('hủy: đang đếm ngược hạn thanh toán', t.$('checkout-countdown').hidden, false);
        t.$('checkout-cancel').click();
        await t.settle(80);
        check('hủy: bấm Hủy chỉ mở hỏi lại, chưa gửi', [t.$('checkout-cancel-confirm').hidden, t.posts().filter((c) => c.url === '/api/bookings/cancel').length], [false, 0]);
        check('hủy: nút Hủy báo đang mở hỏi lại', t.$('checkout-cancel').getAttribute('aria-expanded'), 'true');
        t.$('checkout-cancel-yes').focus();
        t.$('checkout-cancel-yes').click();
        await t.settle(80);
        check('hủy: focus về khung thông báo (nút Hủy đã ẩn)', t.doc.activeElement === t.$('checkout-message'), true);
        check('hủy: đồng hồ hạn thanh toán ẩn sau khi hủy', t.$('checkout-countdown').hidden, true);
        check('hủy: khung hỏi lại đóng', t.$('checkout-cancel-confirm').hidden, true);
        check('hủy: đúng 1 POST /cancel', t.posts().filter((c) => c.url === '/api/bookings/cancel').length, 1);
        check('hủy: báo đã hủy', t.$('checkout-status').textContent.includes('hủy'), true);
        check('hủy: nút hủy ẩn', t.$('checkout-cancel').hidden, true);
        check('hủy: sessionStorage đã xoá', t.window.sessionStorage.getItem('checkout:booking:1'), null);
        check('hủy: không có lỗi JS không bắt', t.errors, []);
        t.window.close();
    }

    // ---------------------------------------------------------------
    // 13b. Bấm Hủy rồi chọn Giữ đơn: không gửi hủy, nút Hủy lấy lại focus
    // ---------------------------------------------------------------
    {
        const t = await bootReview({
            create: () => ({ status: 201, payload: { ok: true, outcome: 'created', booking: bookingJson(), server_now: iso(Date.now()) } }),
            cancel: () => ({ status: 200, payload: { ok: true, outcome: 'cancelled', booking: { code: BOOKING_CODE, status: 'cancelled' } } })
        });
        t.$('checkout-submit').click();
        await t.settle(80);
        t.$('checkout-cancel').click();
        check('giữ đơn: focus vào nút Giữ đơn', t.doc.activeElement === t.$('checkout-cancel-no'), true);
        t.$('checkout-cancel-no').click();
        await t.settle(80);
        check('giữ đơn: không gửi hủy', t.posts().filter((c) => c.url === '/api/bookings/cancel').length, 0);
        check('giữ đơn: khung hỏi lại đóng, nút Hủy còn và có focus',
            [t.$('checkout-cancel-confirm').hidden, t.$('checkout-cancel').hidden, t.doc.activeElement === t.$('checkout-cancel'), t.$('checkout-cancel').getAttribute('aria-expanded')],
            [true, false, true, 'false']);
        check('giữ đơn: đơn vẫn chờ thanh toán', t.$('checkout-countdown').hidden, false);
        t.window.close();
    }

    // ---------------------------------------------------------------
    // 13c. Hủy lỗi tạm thời (503): nút Hủy bật lại và lấy lại focus để thử lại
    // ---------------------------------------------------------------
    {
        const t = await bootReview({
            create: () => ({ status: 201, payload: { ok: true, outcome: 'created', booking: bookingJson(), server_now: iso(Date.now()) } }),
            cancel: () => ({ status: 503, payload: { ok: false, error: 'service_unavailable' } })
        });
        t.$('checkout-submit').click();
        await t.settle(80);
        t.$('checkout-cancel').click();
        t.$('checkout-cancel-yes').focus();
        t.$('checkout-cancel-yes').click();
        await t.settle(80);
        check('hủy 503: báo chưa hủy được', t.message().includes('chưa hủy được'), true);
        check('hủy 503: nút Hủy bật lại và có focus', [t.$('checkout-cancel').disabled, t.doc.activeElement === t.$('checkout-cancel')], [false, true]);
        t.window.close();
    }

    // ---------------------------------------------------------------
    // 13d. Trang thiếu khung xác nhận (HTML cũ): bấm Hủy không gửi gì, gợi ý tải lại
    // ---------------------------------------------------------------
    {
        const t = await bootReview({
            create: () => ({ status: 201, payload: { ok: true, outcome: 'created', booking: bookingJson(), server_now: iso(Date.now()) } }),
            cancel: () => ({ status: 200, payload: { ok: true, outcome: 'cancelled', booking: { code: BOOKING_CODE, status: 'cancelled' } } }),
            before: (window) => window.document.getElementById('checkout-cancel-confirm').remove()
        });
        t.$('checkout-submit').click();
        await t.settle(80);
        t.$('checkout-cancel').click();
        await t.settle(80);
        check('thiếu khung hỏi lại: không gửi hủy', t.posts().filter((c) => c.url === '/api/bookings/cancel').length, 0);
        check('thiếu khung hỏi lại: gợi ý tải lại', t.message().toLowerCase().includes('tải lại'), true);
        t.window.close();
    }

    // ---------------------------------------------------------------
    // 14. Hủy thất bại (đã hủy từ trước): hỏi lại current, hiện đúng trạng thái
    // ---------------------------------------------------------------
    {
        const t = await bootReview({
            create: () => ({ status: 201, payload: { ok: true, outcome: 'created', booking: bookingJson(), server_now: iso(Date.now()) } }),
            cancel: () => ({ status: 409, payload: { ok: false, error: 'booking_not_cancellable' } }),
            bookingCurrent: () => ({ status: 200, payload: { ok: true, booking: bookingJson({ status: 'cancelled' }), server_now: iso(Date.now()) } })
        });
        t.$('checkout-submit').click();
        await t.settle(80);
        t.$('checkout-cancel').click();
        t.$('checkout-cancel-yes').click();
        await t.settle(80);
        check('hủy thất bại: gọi lại current đúng 1 lần', t.gets('/api/bookings/current').length, 1);
        check('hủy thất bại: hiện trạng thái thật (đã hủy)', t.$('checkout-status').textContent.includes('hủy'), true);
        check('hủy thất bại: nút hủy ẩn theo trạng thái mới', t.$('checkout-cancel').hidden, true);
        t.window.close();
    }

    // ---------------------------------------------------------------
    // 15. Đếm ngược booking về 0: hỏi lại current đúng 1 lần, cập nhật trạng thái
    // ---------------------------------------------------------------
    {
        const t = await bootReview({
            create: () => ({ status: 201, payload: { ok: true, outcome: 'created', booking: bookingJson({ expires_at: iso(Date.now() + 1200) }), server_now: iso(Date.now()) } }),
            bookingCurrent: () => ({ status: 200, payload: { ok: true, booking: bookingJson({ status: 'expired' }), server_now: iso(Date.now()) } })
        });
        t.$('checkout-submit').click();
        await t.settle(80);
        await t.settle(2600);
        check('hết hạn booking: gọi current đúng 1 lần', t.gets('/api/bookings/current').length, 1);
        check('hết hạn booking: hiện đã hết hạn', t.$('checkout-status').textContent.includes('hết hạn'), true);
        check('hết hạn booking: nút hủy ẩn', t.$('checkout-cancel').hidden, true);
        t.window.close();
    }

    // ---------------------------------------------------------------
    // 15b. Đồng hồ về 0 khi khung hỏi lại đang mở: đóng khung, khóa hủy trong lúc đọc lại đơn
    // ---------------------------------------------------------------
    {
        const t = await bootReview({
            create: () => ({ status: 201, payload: { ok: true, outcome: 'created', booking: bookingJson({ expires_at: iso(Date.now() + 1200) }), server_now: iso(Date.now()) } }),
            cancel: () => ({ status: 200, payload: { ok: true, outcome: 'cancelled', booking: { code: BOOKING_CODE, status: 'cancelled' } } }),
            bookingCurrent: () => new Promise(() => {})
        });
        t.$('checkout-submit').click();
        await t.settle(80);
        t.$('checkout-cancel').click();
        t.$('checkout-cancel-no').focus();
        await t.settle(2600);
        check('hết giờ khi đang hỏi lại: khung đóng, nút Hủy bị khóa',
            [t.$('checkout-cancel-confirm').hidden, t.$('checkout-cancel').disabled, t.$('checkout-cancel').getAttribute('aria-expanded')],
            [true, true, 'false']);
        check('hết giờ khi đang hỏi lại: focus không rơi về body', t.doc.activeElement === t.$('checkout-message'), true);
        t.$('checkout-cancel-yes').click();
        await t.settle(80);
        check('hết giờ khi đang hỏi lại: bấm xác nhận cũng không gửi hủy', t.posts().filter((c) => c.url === '/api/bookings/cancel').length, 0);
        t.window.close();
    }

    // ---------------------------------------------------------------
    // 16. Double-click hủy chỉ gửi một request
    // ---------------------------------------------------------------
    {
        const t = await bootReview({
            create: () => ({ status: 201, payload: { ok: true, outcome: 'created', booking: bookingJson(), server_now: iso(Date.now()) } }),
            cancel: () => new Promise(() => {})
        });
        t.$('checkout-submit').click();
        await t.settle(80);
        t.$('checkout-cancel').click();
        t.$('checkout-cancel-yes').click();
        t.$('checkout-cancel').click();
        t.$('checkout-cancel-yes').click();
        await t.settle(80);
        check('double-click hủy: chỉ 1 request', t.posts().filter((c) => c.url === '/api/bookings/cancel').length, 1);
        check('double-click hủy: nút bị khoá', t.$('checkout-cancel').disabled, true);
        t.window.close();
    }

    // ---------------------------------------------------------------
    // 17. (review H1) Tải lại với mã lưu nhưng đơn đã hủy/hết hạn: hiện ĐÚNG trạng thái,
    // không mặc định "chờ thanh toán"; sessionStorage được dọn.
    // ---------------------------------------------------------------
    {
        const t = await boot(defaultRoutes({
            holdCurrent: () => holdCurrent(null, Date.now()),
            bookingCurrent: () => ({ status: 200, payload: { ok: true, booking: bookingJson({ status: 'cancelled' }), server_now: iso(Date.now()) } })
        }), { before: (window) => window.sessionStorage.setItem('checkout:booking:1', BOOKING_CODE) });
        check('H1: KHÔNG hiện "chờ thanh toán" cho đơn đã hủy', t.$('checkout-status').textContent.includes('chờ thanh toán'), false);
        check('H1: hiện đúng trạng thái đã hủy', t.$('checkout-status').textContent.includes('hủy'), true);
        check('H1: nút hủy ẩn', t.$('checkout-cancel').hidden, true);
        check('H1: sessionStorage đã xoá', t.window.sessionStorage.getItem('checkout:booking:1'), null);
        check('H1: không có lỗi JS không bắt', t.errors, []);
        t.window.close();
    }

    // ---------------------------------------------------------------
    // 18. (review M1) Submit mất mạng (chưa rõ kết quả) rồi tải lại: hold đã bị tiêu thụ
    // (consumed) ⇒ phục hồi đúng đơn đã tạo qua resubmit cùng hold_code, không tạo đơn mới.
    // ---------------------------------------------------------------
    {
        const serverNow = Date.now();
        let createCalls = 0;
        const t1 = await bootReview({
            create: () => { createCalls += 1; throw new TypeError('Failed to fetch'); }
        });
        t1.$('checkout-submit').click();
        await t1.settle(80);
        check('M1: lần gửi đầu mất mạng, khoá nút', t1.$('checkout-submit').disabled, true);
        check('M1: đã lưu pending-hold để phục hồi', t1.window.sessionStorage.getItem('checkout:pending-hold:1'), HOLD_CODE);
        t1.window.close();

        // "Tải lại trang": boot MỚI, không còn hold (đã consumed), nhưng pending-hold vẫn còn
        // từ phiên trước (sessionStorage của test 1 đã đóng cửa sổ — mô phỏng lại thủ công vì
        // mỗi `boot()` tạo JSDOM/window riêng, không dùng chung sessionStorage thật).
        const t2 = await boot(defaultRoutes({
            holdCurrent: () => holdCurrent(null, serverNow),
            create: () => { createCalls += 1; return { status: 200, payload: { ok: true, outcome: 'existing', booking: bookingJson(), server_now: iso(serverNow) } }; }
        }), { before: (window) => window.sessionStorage.setItem('checkout:pending-hold:1', HOLD_CODE) });
        check('M1: phục hồi đúng đơn qua resubmit cùng hold_code', t2.$('checkout-status').textContent.includes(BOOKING_CODE), true);
        check('M1: resubmit chỉ gọi create đúng 1 lần ở bước phục hồi', t2.posts().filter((c) => c.url === '/api/bookings').length, 1);
        check('M1: resubmit dùng lại đúng hold_code đã lưu', t2.posts()[0].body.hold_code, HOLD_CODE);
        check('M1: pending-hold đã xoá sau khi phục hồi', t2.window.sessionStorage.getItem('checkout:pending-hold:1'), null);
        t2.window.close();
    }

    // ---------------------------------------------------------------
    // 19. (review M2) Tải lại gặp lỗi tạm thời khi đọc đơn đã lưu: KHÔNG xoá mã lưu,
    // chỉ báo chưa đọc được + gợi ý tải lại.
    // ---------------------------------------------------------------
    {
        const t = await boot(defaultRoutes({
            holdCurrent: () => holdCurrent(null, Date.now()),
            bookingCurrent: () => ({ status: 503, payload: { ok: false, error: 'service_unavailable' } })
        }), { before: (window) => window.sessionStorage.setItem('checkout:booking:1', BOOKING_CODE) });
        check('M2: KHÔNG xoá mã lưu khi lỗi tạm thời', t.window.sessionStorage.getItem('checkout:booking:1'), BOOKING_CODE);
        check('M2: báo chưa đọc được + gợi ý tải lại', t.message().toLowerCase().includes('tải lại'), true);
        t.window.close();
    }

    // ---------------------------------------------------------------
    // 20. (review L3) holds/current lỗi mạng: báo "chưa tải được", KHÔNG báo nhầm "chưa giữ ghế".
    // ---------------------------------------------------------------
    {
        const t = await boot((call) => {
            if (call.method === 'GET' && call.url.startsWith('/api/holds/current')) {
                throw new TypeError('Failed to fetch');
            }
            return { status: 500, payload: null };
        });
        check('L3: KHÔNG báo nhầm chưa giữ ghế', t.$('checkout-status').textContent.includes('chưa giữ ghế'), false);
        check('L3: báo chưa tải được trạng thái giữ ghế', t.$('checkout-status').textContent.includes('Không tải được'), true);
        t.window.close();
    }

    // ---------------------------------------------------------------
    // 21. (review L5) Khoá vĩnh viễn khi submit mất mạng: đếm ngược hold bị dừng hẳn,
    // không tự đổi thông báo khoá thành "Hết giờ giữ ghế" sau đó.
    // ---------------------------------------------------------------
    {
        const serverNow = Date.now();
        const t = await boot(defaultRoutes({
            holdCurrent: () => holdCurrent(holdJson([11], serverNow, 1200), serverNow),
            seats: () => seatsPayload([seats[0]]),
            concessions: () => concessionsPayload(combos),
            create: () => { throw new TypeError('Failed to fetch'); }
        }));
        t.$('checkout-submit').click();
        await t.settle(2600);
        check('L5: vẫn giữ thông báo khoá, không bị đè bởi hết giờ hold', t.message().toLowerCase().includes('đừng bấm lại'), true);
        check('L5: không tự gửi thêm request nào', t.posts().length, 1);
        t.window.close();
    }

    // M2d3: thanh toán là thao tác riêng, chỉ nhận provider từ view server.
    async function bootPay(overrides = {}, options = {}) {
        return boot(defaultRoutes({
            holdCurrent: () => holdCurrent(null, Date.now()),
            bookingCurrent: () => ({status: 200, payload: {ok: true, server_now: iso(Date.now()), booking: bookingJson()}}),
            ...overrides
        }), { ...options, before: (w) => {
            w.sessionStorage.setItem('checkout:booking:1', BOOKING_CODE);
            if (options.before) options.before(w);
        }});
    }
    {
        const t = await bootPay({}, {providers: [{code: 'test-adapter', label: '<img src=x> Server label'}]});
        check('payUsesServerEnabledProvidersOnly', [...t.doc.querySelectorAll('[name="payment-provider"]')].map(r => r.value), ['test-adapter']);
        check('provider label escaped as text', t.$('checkout-providers').querySelector('img'), null);
        check('no notice without server text', t.$('checkout-providers').querySelector('.alert'), null);
        const warned = await bootPay({}, {providers: [{code: 'payos', label: 'payOS', notice: '<img src=x> tiền thật'}]});
        const notice = warned.$('checkout-providers').querySelector('.alert');
        check('notice shown as text', [notice?.textContent, warned.$('checkout-providers').querySelector('img')], ['<img src=x> tiền thật', null]);
        check('notice linked to its radio', warned.doc.querySelector('[value="payos"]').getAttribute('aria-describedby'), notice?.id);
        warned.window.close();
        check('payment button after recovery', t.$('checkout-pay').hidden, false);
        check('created: thanh bước ở Thanh toán', [...t.doc.querySelectorAll('#checkout-steps li')].map(li => (li.getAttribute('aria-current') === 'step' ? 'current' : li.hasAttribute('data-step-done') ? 'done' : 'todo')), ['done', 'done', 'current']);
        t.window.close();
    }
    {
        let requests = 0;
        const t = await bootPay({pay: () => {requests++; throw new TypeError('offline');}});
        t.$('checkout-pay').click(); t.$('checkout-pay').click(); await t.settle();
        check('pay double submit blocked', requests, 1);
        const first = t.posts()[0];
        check('paySendsCsrfAndStableIdempotencyKey body', first && first.body, {booking_code: BOOKING_CODE, provider: 'fake'});
        check('pay CSRF header', first && first.headers['X-CSRF-Token'], 'tok');
        const key = first && first.headers['Idempotency-Key'];
        check('pay key present', typeof key === 'string' && key.length >= 8, true);
        t.$('checkout-pay').click(); await t.settle();
        check('payNetworkErrorDoesNotCreateNewKeyOrClaimSuccess', t.posts()[1]?.headers['Idempotency-Key'] === key && t.navigations.length === 0 && t.message().includes('kết nối'), true);
        t.window.close();
        const reload = await bootPay({pay: () => ({status: 503, payload: {ok: false}})}, {before: w => w.sessionStorage.setItem('checkout:pay:' + BOOKING_CODE + ':fake', key || 'missing-key')});
        reload.$('checkout-pay').click(); await reload.settle();
        check('reloadReusesKeyForSameBookingAndProvider', reload.posts()[0]?.headers['Idempotency-Key'], key);
        reload.window.close();
    }
    {
        const t = await bootPay({pay: () => ({status: 409, payload: {ok: false, error: 'attempt_in_progress'}})});
        t.$('checkout-pay').click(); await t.settle();
        check('pay409DoesNotOfferProviderSwitch', [...t.doc.querySelectorAll('[name="payment-provider"]')].every(r => r.disabled) && t.navigations.length === 0, true);
        t.window.close();
        const limited = await bootPay({pay: () => ({status: 429, payload: {error: 'too_many_requests', retry_after: 30}})});
        limited.$('checkout-pay').click(); await limited.settle();
        check('pay429ShowsRateLimitMessage', limited.message().includes('quá nhiều lần') && limited.navigations.length === 0, true);
        check('pay429LeavesPayButtonUsable', limited.$('checkout-pay').disabled, false);
        const limitedKey = limited.posts()[0]?.headers['Idempotency-Key'];
        limited.$('checkout-pay').click(); await limited.settle();
        check('pay429RetryKeepsKey', typeof limitedKey === 'string' && limited.posts()[1]?.headers['Idempotency-Key'] === limitedKey, true);
        limited.window.close();
        const empty = await bootPay({}, {providers: []});
        check('noProvidersShowsUnavailableWithoutFakeOption', empty.$('checkout-pay').hidden && empty.$('checkout-providers').children.length === 0 && empty.$('checkout-payment-message').textContent.includes('Chưa có cổng'), true);
        empty.window.close();
        const short = await bootPay({bookingCurrent: () => ({status: 200, payload: {ok: true, server_now: iso(Date.now()), booking: bookingJson({expires_at: iso(Date.now() + 119999)})}})});
        short.$('checkout-pay').click(); await short.settle();
        check('paymentControlsRespectBookingDeadline', short.$('checkout-pay').disabled && short.posts().length === 0, true);
        short.window.close();
    }
    for (const [url, expected] of [['/payments/fake/pay?code=x', '/payments/fake/pay?code=x'], ['https://evil.example/', null], ['//evil.example/', null], ['/\\evil.example/', null]]) {
        const t = await bootPay({pay: () => ({status: 201, payload: {ok: true, payment: {status: 'pending', redirect_url: url}}})});
        t.$('checkout-pay').click(); await t.settle();
        const fallback = '/payments/return?provider=fake&code=' + BOOKING_CODE;
        check('payRedirectsOnlyToRelativeServerUrl ' + url, t.navigations, [expected || fallback]);
        t.window.close();
    }
    // M3a: cổng ngoài chỉ được chuyển tới đúng tiền tố server khai báo cho cổng đó.
    {
        const prefix = 'https://sandbox.vnpayment.vn/paymentv2/vpcpay.html';
        const gateways = [
            {code: 'fake', label: 'Fake'},
            {code: 'vnpay', label: 'VNPay (sandbox)', redirect_prefix: prefix}
        ];
        const signed = prefix + '?vnp_Amount=100&vnp_SecureHash=abc';
        const cases = [
            ['vnpay', signed, true],
            ['vnpay', prefix, false],
            ['vnpay', prefix + 'x?vnp_Amount=100', false],
            ['vnpay', prefix + '/../evil?x=1', false],
            ['vnpay', 'https://sandbox.vnpayment.vn.evil.test/paymentv2/vpcpay.html?x=1', false],
            ['vnpay', 'https://sandbox.vnpayment.vn@evil.test/paymentv2/vpcpay.html?x=1', false],
            ['vnpay', 'http://sandbox.vnpayment.vn/paymentv2/vpcpay.html?x=1', false],
            ['vnpay', 'https://sandbox.vnpayment.vn/paymentv2/other.html?x=1', false],
            ['vnpay', '//sandbox.vnpayment.vn/paymentv2/vpcpay.html?x=1', false],
            ['vnpay', signed + '\n', false],
            ['vnpay', signed + ' x', false],
            ['vnpay', '/payments/fake/pay?code=x', false],
            ['fake', signed, false]
        ];
        for (const [provider, url, allowed] of cases) {
            const t = await bootPay({pay: () => ({status: 201, payload: {ok: true, payment: {status: 'pending', redirect_url: url}}})}, {providers: gateways});
            t.doc.querySelector('[name="payment-provider"][value="' + provider + '"]').checked = true;
            t.$('checkout-pay').click(); await t.settle();
            const fallback = '/payments/return?provider=' + provider + '&code=' + BOOKING_CODE;
            check('gatewayRedirectPrefix ' + provider + ' ' + JSON.stringify(url), t.navigations, [allowed ? url : fallback]);
            t.window.close();
        }
        // Tiền tố không phải https hoặc rỗng không mở được gì.
        for (const badPrefix of ['', 'http://sandbox.vnpayment.vn/pay', '/payments', 'javascript:alert(1)']) {
            const url = badPrefix + '?x=1';
            const t = await bootPay({pay: () => ({status: 201, payload: {ok: true, payment: {status: 'pending', redirect_url: url}}})},
                {providers: [{code: 'vnpay', label: 'VNPay', redirect_prefix: badPrefix}]});
            t.$('checkout-pay').click(); await t.settle();
            check('invalidRedirectPrefix ' + JSON.stringify(badPrefix), t.navigations, ['/payments/return?provider=vnpay&code=' + BOOKING_CODE]);
            t.window.close();
        }
    }
    // M4: link payOS không có query; tiền tố kết thúc bằng `/` chỉ nhận đúng một đoạn chữ-số phía sau.
    {
        const prefix = 'https://pay.payos.vn/web/';
        const gateways = [{code: 'payos', label: 'payOS', redirect_prefix: prefix}];
        const cases = [
            [prefix + 'feb1ca4d8dbf48c9a9cd77d2549f7043', true],
            [prefix, false],
            [prefix + 'abc/..', false],
            [prefix + '../evil', false],
            [prefix + 'abc?next=https://evil.test', false],
            [prefix + 'abc#x', false],
            [prefix + 'abc%2f', false],
            [prefix + 'abc\n', false],
            ['https://pay.payos.vn.evil.test/web/abc', false],
            ['https://pay.payos.vn@evil.test/web/abc', false],
            ['http://pay.payos.vn/web/abc', false],
            ['https://pay.payos.vn/other/abc', false],
            ['/payments/fake/pay?code=x', false]
        ];
        for (const [url, allowed] of cases) {
            const t = await bootPay({pay: () => ({status: 201, payload: {ok: true, payment: {status: 'pending', redirect_url: url}}})}, {providers: gateways});
            t.doc.querySelector('[name="payment-provider"][value="payos"]').checked = true;
            t.$('checkout-pay').click(); await t.settle();
            check('payosRedirect ' + JSON.stringify(url), t.navigations, [allowed ? url : '/payments/return?provider=payos&code=' + BOOKING_CODE]);
            t.window.close();
        }
    }
    {
        const t = await bootPay({
            holdCurrent: () => ({...holdCurrent(null, Date.now()), payload: {...holdCurrent(null, Date.now()).payload, csrf_header: 'X-Custom-Csrf'}}),
            pay: () => {throw new TypeError('offline');}
        });
        Object.defineProperty(t.window, 'sessionStorage', {get() {throw new Error('storage blocked');}});
        t.$('checkout-pay').click(); t.$('checkout-pay').click(); await t.settle();
        const key = t.posts()[0]?.headers['Idempotency-Key'];
        t.$('checkout-pay').click(); await t.settle();
        check('blocked storage keeps in-memory key and double-submit lock', t.posts().length === 2 && typeof key === 'string' && t.posts()[1]?.headers['Idempotency-Key'] === key, true);
        check('pay uses server csrf_header', t.posts()[0]?.headers['X-Custom-Csrf'], 'tok');
        t.window.close();
    }
    for (const status of ['failed', 'expired']) {
        const t = await bootPay({pay: () => ({status: 200, payload: {ok: true, payment: {status}}})});
        t.$('checkout-pay').click(); await t.settle();
        const first = t.posts()[0]?.headers['Idempotency-Key'];
        check('terminal replay waits for another click ' + status, t.posts().length, 1);
        check('terminal replay lets the customer pick a gateway again ' + status,
            [...t.doc.querySelectorAll('[name="payment-provider"]')].some((input) => input.disabled), false);
        check('failedReplayClearsKeyAndNextClickUsesNewKey ' + status,
            t.navigations.length === 0 && t.window.sessionStorage.getItem('checkout:pay:' + BOOKING_CODE + ':fake') !== first && t.message().includes('Bấm Thanh toán'), true);
        t.$('checkout-pay').click(); await t.settle();
        check('terminal replay adds one POST on the next click ' + status, t.posts().length, 2);
        check('next explicit click uses new key ' + status, typeof first === 'string' && typeof t.posts()[1]?.headers['Idempotency-Key'] === 'string' && t.posts()[1].headers['Idempotency-Key'] !== first, true);
        t.window.close();
    }
    for (const [mode, blockSetItem, blockRemoveItem] of [
        ['removeItem throws', false, true],
        ['setItem and removeItem throw', true, true],
        ['setItem throws', true, false]
    ]) {
        const keyName = 'checkout:pay:' + BOOKING_CODE + ':fake';
        const first = 'previous-payment-key';
        const t = await bootPay({pay: () => ({status: 200, payload: {ok: true, payment: {status: 'failed'}}})}, {
            before: w => w.sessionStorage.setItem(keyName, first)
        });
        const storage = t.window.Storage.prototype;
        const setItem = storage.setItem;
        const removeItem = storage.removeItem;
        storage.setItem = function (name, value) {
            if (name === keyName && blockSetItem) { throw new Error('setItem blocked'); }
            return setItem.call(this, name, value);
        };
        storage.removeItem = function (name) {
            if (name === keyName && blockRemoveItem) { throw new Error('removeItem blocked'); }
            return removeItem.call(this, name);
        };

        t.$('checkout-pay').click(); await t.settle();
        check('storage failure replay waits for another click ' + mode, t.posts().length, 1);
        check('storage failure starts with the persisted key ' + mode, t.posts()[0]?.headers['Idempotency-Key'], first);
        if (blockSetItem && blockRemoveItem) {
            check('storage can still read the stale key ' + mode, t.window.sessionStorage.getItem(keyName), first);
        }
        if (!blockRemoveItem) {
            check('failedReplayWithOnlySetItemBrokenRemovesOldKey', t.window.sessionStorage.getItem(keyName), null);
        }
        t.$('checkout-pay').click(); await t.settle();
        check('storage failure adds one POST on the next click ' + mode, t.posts().length, 2);
        const next = t.posts()[1]?.headers['Idempotency-Key'];
        const retryCheck = blockRemoveItem
            ? 'failedReplayWithBrokenRemoveItemStillUsesNewKey'
            : 'only setItem blocked: next POST uses a new key';
        check(retryCheck + ' ' + mode, typeof next === 'string' && next !== first, true);
        t.window.close();
    }
    {
        const keyName = 'checkout:pay:' + BOOKING_CODE + ':fake';
        const first = 'previous-payment-key';
        let blockSetItem = false;
        let retryAtFetch;
        const t = await bootPay({
            pay: (call) => {
                const key = call.headers['Idempotency-Key'];
                if (t.posts().length === 1) {
                    blockSetItem = true;
                    return {status: 200, payload: {ok: true, payment: {status: 'failed'}}};
                }
                retryAtFetch = {key, storedKey: t.window.sessionStorage.getItem(keyName)};
                throw new TypeError('offline');
            }
        }, {
            before: (w) => {
                w.sessionStorage.setItem(keyName, first);
                const setItem = w.Storage.prototype.setItem;
                w.Storage.prototype.setItem = function (name, value) {
                    if (name === keyName && blockSetItem) { throw new Error('setItem blocked'); }
                    return setItem.call(this, name, value);
                };
            }
        });
        t.$('checkout-pay').click(); await t.settle();
        check('storage recovery starts after terminal fallback removed K1', t.window.sessionStorage.getItem(keyName), null);
        blockSetItem = false;
        t.$('checkout-pay').click(); await t.settle();
        check('storageRecoveryPersistsCurrentKeyBeforeRetryPost',
            t.posts().length === 2 && typeof retryAtFetch?.key === 'string' && retryAtFetch.key !== first
            && retryAtFetch.storedKey === retryAtFetch.key && t.message().includes('Mất kết nối'), true);

        const storedEntries = Object.entries(t.window.sessionStorage);
        t.window.close();
        const reload = await bootPay({}, {
            before: (w) => {
                for (const [name, value] of storedEntries) {
                    w.sessionStorage.setItem(name, value);
                }
            }
        });
        reload.$('checkout-pay').click(); await reload.settle();
        check('storage recovery replays K2 after a lost response and reload',
            reload.posts().length === 1 && typeof retryAtFetch?.key === 'string'
            && reload.posts()[0].headers['Idempotency-Key'] === retryAtFetch.key, true);
        reload.window.close();
    }
    for (const status of ['unknown', 'pending', 'creating', 'succeeded']) {
        const t = await bootPay({pay: () => ({status: 200, payload: {ok: true, payment: {status}}})});
        t.$('checkout-pay').click(); await t.settle();
        check('unknownOrPendingReplayKeepsKey ' + status, t.window.sessionStorage.getItem('checkout:pay:' + BOOKING_CODE + ':fake') === t.posts()[0]?.headers['Idempotency-Key'] && t.navigations.length === 1, true);
        t.window.close();
    }
    console.log(`\n${checks - failures}/${checks} checks passed`);
    process.exit(failures === 0 ? 0 : 1);
}

main().catch((error) => {
    console.error('SETUP ERROR', error);
    process.exit(2);
});
