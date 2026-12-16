/**
 * Lỗi mạng và lỗi API của sơ đồ ghế (M9 Task 7, ca U02) — chạy production `public/assets/js/seat-map.js` thật trong
 * jsdom với fetch giả. Lỗi tải không được thành "hết ghế" hay success rỗng, có đường thử lại; mất mạng khi giữ ghế
 * không được báo "đang giữ" và không tự gửi lại.
 *
 * Chạy: NODE_PATH=<thư mục node_modules có jsdom> node tests/JavaScript/SeatMapLoadErrorTest.mjs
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

function html() {
    const seat = (id, code, column) => `<button type="button" class="seat" style="grid-column: ${column};" data-seat-id="${id}"
          data-status="available" aria-pressed="false" aria-label="${code}">${code}</button>`;
    return `<!DOCTYPE html><html><body>
<button type="button" id="seat-reload" data-showtime-id="1">Tải lại</button>
<span id="seat-status"></span>
<div id="seat-message" aria-live="polite"></div>
<ul id="seat-selection"></ul>
<section id="hold-panel" data-showtime-id="1" data-hold-api="/api/holds">
  <p id="hold-state">Bạn chưa giữ ghế nào.</p>
  <p id="hold-countdown" hidden></p>
  <button type="button" id="hold-submit">Giữ ghế đã chọn</button>
  <button type="button" id="hold-release" hidden>Bỏ giữ</button>
</section>
<div class="seat-map"><div class="seat-row"><div class="seat-row-seats" role="group">${seat(11, 'A1', 1)}${seat(12, 'A2', 2)}${seat(13, 'A3', 3)}</div></div></div>
</body></html>`;
}

const okSeats = {
    status: 200,
    payload: {
        ok: true, showtime_id: 1,
        seats: [[11, 'A1'], [12, 'A2'], [13, 'A3']].map(([id, code]) => ({
            seat_id: id, code, row_label: 'A', seat_type: 'Ghế thường', price_vnd: 90000,
            status: 'available', status_label: 'Trống', selectable: true
        }))
    }
};

async function main() {
    const { JSDOM } = createRequire(import.meta.url)('jsdom');
    const scriptSource = fs.readFileSync(process.env.SEAT_MAP_JS || here('../../public/assets/js/seat-map.js'), 'utf8');

    /** @param {(method:string, path:string) => (object|Error)} respond spec {status,payload} hoặc Error để giả mất mạng */
    async function boot(respond) {
        const dom = new JSDOM(html(), { runScripts: 'outside-only', url: 'http://localhost/showtimes/seats?showtime_id=1' });
        const { window } = dom;
        const calls = [];
        window.fetch = (url, init = {}) => {
            const method = init.method || 'GET';
            const path = String(url).split('?')[0];
            calls.push(`${method} ${path}`);
            const spec = respond(method, path);
            if (spec instanceof Error) {
                return Promise.reject(spec);
            }
            return Promise.resolve({
                status: spec.status,
                json: () => (spec.badBody ? Promise.reject(new Error('bad json')) : Promise.resolve(spec.payload))
            });
        };
        window.eval(scriptSource);
        const settle = (ms = 40) => new Promise((resolve) => window.setTimeout(resolve, ms));
        await settle();
        const doc = window.document;
        return {
            window, doc, calls, settle,
            status: () => doc.getElementById('seat-status').textContent,
            message: () => doc.getElementById('seat-message').textContent,
            alertKind: () => (doc.querySelector('#seat-message .alert') || { className: '' }).className,
            seatCount: () => doc.querySelectorAll('button[data-seat-id]').length,
            pressed: () => [...doc.querySelectorAll('button[data-seat-id]')].filter((b) => b.getAttribute('aria-pressed') === 'true').length
        };
    }

    const holdsCurrent = { status: 200, payload: { ok: true, csrf_token: 'tok', csrf_header: 'X-CSRF-Token', hold: null, server_now: new Date().toISOString().replace('Z', '000Z') } };
    const route = (seatSpec, extra = {}) => (method, path) => {
        if (`${method} ${path}` in extra) {
            return extra[`${method} ${path}`];
        }
        if (path === '/api/holds/current') {
            return holdsCurrent;
        }
        if (path === '/api/showtime-seats') {
            return typeof seatSpec === 'function' ? seatSpec() : seatSpec;
        }
        return { status: 500, payload: { ok: false } };
    };

    // 1. Mỗi kiểu lỗi tải: báo lỗi, giữ nguyên lưới ghế, không chọn được ghế, không báo "đã cập nhật".
    const failureCases = {
        'mất mạng': () => new Error('network down'),
        'HTTP 500': () => ({ status: 500, payload: { ok: false, error: 'server_error' } }),
        'ok:false': () => ({ status: 200, payload: { ok: false, error: 'oops' } }),
        'thân phản hồi hỏng': () => ({ status: 200, badBody: true }),
        'ok:true thiếu seats': () => ({ status: 200, payload: { ok: true, showtime_id: 1 } }),
        'seats sai kiểu': () => ({ status: 200, payload: { ok: true, showtime_id: 1, seats: 'none' } }),
        'suất ngừng bán': () => ({ status: 409, payload: { ok: false, error: 'showtime_unavailable' } })
    };
    for (const [name, spec] of Object.entries(failureCases)) {
        const t = await boot(route(spec));
        check(`${name}: trạng thái báo chưa cập nhật`, t.status(), 'Dữ liệu chưa được cập nhật.');
        check(`${name}: có thông báo lỗi dạng alert-danger`, t.alertKind().includes('alert-danger'), true);
        check(`${name}: lưới ghế vẫn còn, không thành "hết ghế"`, t.seatCount(), 3);
        t.doc.querySelector('button[data-seat-id="11"]').click();
        check(`${name}: bấm ghế không chọn được`, t.pressed(), 0);
        t.window.close();
    }

    // 1b. Đang focus một ghế mà lần tải lại thất bại: focus sang nút tải lại, không rơi mất.
    {
        let healthy = true;
        const t = await boot(route(() => (healthy ? okSeats : new Error('network down'))));
        t.doc.querySelector('button[data-seat-id="12"]').focus();
        healthy = false;
        t.doc.getElementById('seat-reload').click();
        t.doc.querySelector('button[data-seat-id="12"]').focus();
        await t.settle();
        check('tải lại thất bại khi đang focus ghế: focus ở nút tải lại', t.doc.activeElement.id, 'seat-reload');
        t.window.close();
    }

    // 2. Thử lại: lần tải thành công kế tiếp mở khóa và xóa thông báo lỗi.
    {
        let healthy = false;
        const t = await boot(route(() => (healthy ? okSeats : new Error('network down'))));
        check('trước thử lại: báo lỗi', t.alertKind().includes('alert-danger'), true);
        healthy = true;
        t.doc.getElementById('seat-reload').click();
        await t.settle();
        check('sau thử lại: hết thông báo lỗi', t.message(), '');
        check('sau thử lại: trạng thái "Đã cập nhật"', t.status().startsWith('Đã cập nhật'), true);
        t.doc.querySelector('button[data-seat-id="11"]').click();
        check('sau thử lại: chọn ghế được', t.pressed(), 1);
        t.window.close();
    }

    // 3. Mất mạng khi giữ ghế: không báo "đang giữ", khóa nút, không tự gửi lại.
    {
        const t = await boot(route(okSeats, { 'POST /api/holds': new Error('network down') }));
        t.doc.querySelector('button[data-seat-id="11"]').click();
        t.doc.getElementById('hold-submit').click();
        await t.settle(80);
        const posts = () => t.calls.filter((c) => c === 'POST /api/holds').length;
        check('mất mạng khi giữ: đã gửi đúng một request ghi', posts(), 1);
        check('mất mạng khi giữ: không báo đang giữ ghế', t.doc.getElementById('hold-state').textContent, 'Bạn chưa giữ ghế nào.');
        check('mất mạng khi giữ: thông báo chưa rõ kết quả, dặn đừng bấm lại', t.message().includes('Chưa rõ thao tác đã được ghi hay chưa'), true);
        check('mất mạng khi giữ: nút giữ bị khóa', t.doc.getElementById('hold-submit').disabled, true);
        t.doc.getElementById('hold-submit').click();
        await t.settle(40);
        check('bấm lại không gửi thêm request ghi', posts(), 1);
        t.window.close();
    }

    console.log(`\n${checks - failures}/${checks} checks passed`);
    process.exit(failures === 0 ? 0 : 1);
}

main().catch((error) => {
    console.error('SETUP ERROR', error);
    process.exit(2);
});
