/**
 * Link "Tiếp tục thanh toán" trong `#hold-panel` (Task 8.3 — D3) — chạy production
 * `public/assets/js/seat-map.js` thật trong jsdom với fetch giả.
 *
 * Khác `CheckoutPageTest.mjs`: view `resources/views/showtimes/seats.blade.php` có `@if`/`@foreach`
 * (format/ngôn ngữ, lặp ghế) nên KHÔNG thể đọc bằng regex thay escape đơn giản như view
 * `booking/checkout.php`. Dùng khung HTML tĩnh tối thiểu (đúng id/data-* mà `seat-map.js`
 * đọc, khuôn `storage/logs/jsdom/harness.mjs` — gitignored, không tracked) — chỉ kiểm hành
 * vi của link mới, không lặp lại các ca countdown/giữ/đổi/bỏ giữ đã có ở harness đó.
 *
 * Chạy: NODE_PATH=<thư mục node_modules có jsdom> node tests/JavaScript/SeatMapCheckoutLinkTest.mjs
 * SEAT_MAP_JS=<file> chạy với bản JS khác thay cho file production.
 * Exit: 0 khi mọi check đạt, 1 khi có check sai, 2 khi lỗi setup.
 */
import fs from 'node:fs';
import { createRequire } from 'node:module';
import { fileURLToPath } from 'node:url';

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

const CODE = 'c'.repeat(48);
const iso = (ms) => new Date(ms).toISOString().replace('Z', '000Z');

function html() {
    return `<!DOCTYPE html><html><body>
<button type="button" id="seat-reload" data-seat-map data-showtime-id="1">Tải lại</button>
<span id="seat-status"></span>
<div id="seat-message" aria-live="polite"></div>
<ul id="seat-selection"></ul>
<section id="hold-panel" data-showtime-id="1" data-hold-api="/api/holds">
  <p id="hold-state">Bạn chưa giữ ghế nào.</p>
  <p id="hold-countdown" hidden></p>
  <div class="d-flex flex-wrap gap-2">
    <button type="button" id="hold-submit">Giữ ghế đã chọn</button>
    <button type="button" id="hold-release" hidden>Bỏ giữ</button>
  </div>
</section>
<div class="seat-map"><div class="seat-row"><div class="seat-row-seats" role="group">
  <button type="button" class="seat" style="grid-column: 1;" data-seat-map data-seat-id="11"
          data-status="available" aria-pressed="false" aria-label="Hàng A, ghế A1, Trống">A1</button>
</div></div></div>
</body></html>`;
}

function holdJson(seatIds, serverNowMs) {
    return { code: CODE, showtime_id: 1, seat_ids: seatIds, status: 'active', expires_at: iso(serverNowMs + 300000), hard_expires_at: iso(serverNowMs + 900000) };
}

async function main() {
    const { JSDOM } = createRequire(import.meta.url)('jsdom');
    const scriptPath = process.env.SEAT_MAP_JS || here('../../public/assets/js/seat-map.js');
    const scriptSource = fs.readFileSync(scriptPath, 'utf8');
    console.log(`script: ${scriptPath}`);

    async function boot(routes) {
        const dom = new JSDOM(html(), { runScripts: 'outside-only', url: 'http://localhost/showtimes/seats?showtime_id=1' });
        const { window } = dom;
        window.fetch = (url, init = {}) => {
            const method = init.method || 'GET';
            const pathOnly = String(url).split('?')[0];
            const handler = routes[`${method} ${pathOnly}`];
            return Promise.resolve(handler ? handler() : { status: 500, payload: { ok: false } })
                .then((spec) => ({ status: spec.status, json: () => Promise.resolve(spec.payload) }));
        };
        window.eval(scriptSource);
        const settle = (ms = 40) => new Promise((resolve) => window.setTimeout(resolve, ms));
        await settle();
        return { window, doc: window.document, settle };
    }

    const emptySeats = { status: 200, payload: { ok: true, showtime_id: 1, seats: [] } };

    // 1. Không giữ ghế: link ẩn.
    {
        const serverNow = Date.now();
        const t = await boot({
            'GET /api/holds/current': () => ({ status: 200, payload: { ok: true, csrf_token: null, csrf_header: 'X-CSRF-Token', hold: null, server_now: iso(serverNow) } }),
            'GET /api/showtime-seats': () => emptySeats
        });
        const link = t.doc.getElementById('hold-continue');
        check('không giữ ghế: link tồn tại nhưng ẩn', [!!link, link && link.hidden], [true, true]);
        t.window.close();
    }

    // 2. Đang giữ ghế (tải trang lại, hold có sẵn): link hiện, href đúng showtime_id.
    {
        const serverNow = Date.now();
        const t = await boot({
            'GET /api/holds/current': () => ({ status: 200, payload: { ok: true, csrf_token: 'tok', csrf_header: 'X-CSRF-Token', hold: holdJson([11], serverNow), server_now: iso(serverNow) } }),
            'GET /api/showtime-seats': () => emptySeats
        });
        const link = t.doc.getElementById('hold-continue');
        check('đang giữ ghế: link hiện', link.hidden, false);
        check('đang giữ ghế: href trỏ /checkout?showtime_id=1', link.getAttribute('href'), '/checkout?showtime_id=1');
        check('đang giữ ghế: text rõ nghĩa', link.textContent, 'Tiếp tục thanh toán');
        t.window.close();
    }

    // 3. Bỏ giữ: link ẩn lại.
    {
        const serverNow = Date.now();
        const t = await boot({
            'GET /api/holds/current': () => ({ status: 200, payload: { ok: true, csrf_token: 'tok', csrf_header: 'X-CSRF-Token', hold: holdJson([11], serverNow), server_now: iso(serverNow) } }),
            'GET /api/showtime-seats': () => emptySeats,
            'POST /api/holds/release': () => ({ status: 200, payload: { ok: true, status: 'released', code: CODE } })
        });
        t.doc.getElementById('hold-release').click();
        await t.settle(80);
        check('bỏ giữ: link ẩn lại', t.doc.getElementById('hold-continue').hidden, true);
        t.window.close();
    }

    console.log(`\n${checks - failures}/${checks} checks passed`);
    process.exit(failures === 0 ? 0 : 1);
}

main().catch((error) => {
    console.error('SETUP ERROR', error);
    process.exit(2);
});
