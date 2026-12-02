/**
 * Roving tabindex của sơ đồ ghế (M9 Task 4, D7) — chạy production `public/assets/js/seat-map.js` thật trong jsdom
 * với fetch giả. Cả lưới chỉ có một điểm dừng Tab; mũi tên và focus chuột chuyển điểm dừng; ghế bị khóa không bao giờ
 * là điểm dừng.
 *
 * Chạy: NODE_PATH=<thư mục node_modules có jsdom> node tests/JavaScript/SeatMapRovingTabindexTest.mjs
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

// Hai hàng ba ghế: A1 A2 A3 và B1 B2 B3 (seat_id 11..13 và 21..23).
function html() {
    const seat = (id, code, column) => `<button type="button" class="seat" style="grid-column: ${column};" data-seat-id="${id}"
          data-status="available" aria-pressed="false" aria-label="${code}">${code}</button>`;
    return `<!DOCTYPE html><html><body>
<button type="button" id="seat-reload" data-showtime-id="1">Tải lại</button>
<span id="seat-status"></span>
<div id="seat-message" aria-live="polite"></div>
<ul id="seat-selection"></ul>
<div class="seat-map">
  <div class="seat-row"><div class="seat-row-seats" role="group">${seat(11, 'A1', 1)}${seat(12, 'A2', 2)}${seat(13, 'A3', 3)}</div></div>
  <div class="seat-row"><div class="seat-row-seats" role="group">${seat(21, 'B1', 1)}${seat(22, 'B2', 2)}${seat(23, 'B3', 3)}</div></div>
</div>
</body></html>`;
}

/** @param {Record<number,string>} statuses trạng thái theo seat_id; mặc định available */
function seatsPayload(statuses = {}) {
    const rows = { 11: 'A', 12: 'A', 13: 'A', 21: 'B', 22: 'B', 23: 'B' };
    const codes = { 11: 'A1', 12: 'A2', 13: 'A3', 21: 'B1', 22: 'B2', 23: 'B3' };
    const seats = Object.keys(rows).map((key) => {
        const id = Number(key);
        const status = statuses[id] || 'available';
        return {
            seat_id: id, code: codes[id], row_label: rows[id], seat_type: 'Ghế thường', price_vnd: 90000,
            status, status_label: status === 'available' ? 'Trống' : 'Đã giữ', selectable: status === 'available'
        };
    });
    return { status: 200, payload: { ok: true, showtime_id: 1, seats } };
}

async function main() {
    const { JSDOM } = createRequire(import.meta.url)('jsdom');
    const scriptSource = fs.readFileSync(process.env.SEAT_MAP_JS || here('../../public/assets/js/seat-map.js'), 'utf8');

    async function boot(initial) {
        let current = initial;
        const dom = new JSDOM(html(), { runScripts: 'outside-only', url: 'http://localhost/showtimes/seats?showtime_id=1' });
        const { window } = dom;
        window.fetch = (url) => {
            const spec = String(url).startsWith('/api/showtime-seats') ? current : { status: 500, payload: { ok: false } };
            return Promise.resolve({ status: spec.status, json: () => Promise.resolve(spec.payload) });
        };
        window.eval(scriptSource);
        const settle = (ms = 40) => new Promise((resolve) => window.setTimeout(resolve, ms));
        await settle();
        const doc = window.document;
        const button = (id) => doc.querySelector(`button[data-seat-id="${id}"]`);
        /** seat_id các nút đang là điểm dừng Tab (tabindex 0) */
        const stops = () => [...doc.querySelectorAll('button[data-seat-id]')].filter((b) => b.getAttribute('tabindex') === '0').map((b) => Number(b.getAttribute('data-seat-id')));
        const press = (id, key) => button(id).dispatchEvent(new window.KeyboardEvent('keydown', { key, bubbles: true, cancelable: true }));
        return { window, doc, settle, button, stops, press, reload: async (next) => { current = next; doc.getElementById('seat-reload').click(); await settle(); } };
    }

    // 1. Sau khi tải: đúng một điểm dừng Tab là ghế bật đầu tiên; ghế khóa không là điểm dừng.
    {
        const t = await boot(seatsPayload({ 11: 'held' }));
        check('tải xong: một điểm dừng Tab, bỏ qua ghế khóa A1', t.stops(), [12]);
        check('các ghế còn lại tabindex -1', [11, 13, 21, 22, 23].map((id) => t.button(id).getAttribute('tabindex')), ['-1', '-1', '-1', '-1', '-1']);
        t.window.close();
    }

    // 2. Focus chuột và mũi tên chuyển điểm dừng, luôn đúng một điểm.
    {
        const t = await boot(seatsPayload());
        check('ghế bật đầu tiên là điểm dừng', t.stops(), [11]);
        t.button(13).focus();
        check('focus A3: A3 thành điểm dừng', t.stops(), [13]);
        t.press(13, 'ArrowDown');
        check('mũi tên xuống: focus sang B3', t.doc.activeElement.getAttribute('data-seat-id'), '23');
        check('mũi tên xuống: B3 là điểm dừng duy nhất', t.stops(), [23]);
        t.press(23, 'ArrowLeft');
        t.press(22, 'ArrowLeft');
        check('hai lần mũi tên trái: tới B1', [t.doc.activeElement.getAttribute('data-seat-id'), t.stops()], ['21', [21]]);
        t.press(21, 'ArrowLeft');
        check('mép lưới: giữ nguyên ghế và điểm dừng', [t.doc.activeElement.getAttribute('data-seat-id'), t.stops()], ['21', [21]]);
        t.window.close();
    }

    // 3. Mũi tên bỏ qua ghế khóa để mọi ghế trống đều tới được (A2 khóa, cả hàng B đã giữ).
    {
        const t = await boot(seatsPayload({ 12: 'held', 21: 'held', 22: 'held', 23: 'held' }));
        t.button(11).focus();
        t.press(11, 'ArrowRight');
        check('A2 khóa: mũi tên phải nhảy qua tới A3', [t.doc.activeElement.getAttribute('data-seat-id'), t.stops()], ['13', [13]]);
        t.press(13, 'ArrowDown');
        check('hàng dưới hết ghế bật: ở lại A3', t.doc.activeElement.getAttribute('data-seat-id'), '13');
        t.press(13, 'ArrowLeft');
        check('mũi tên trái nhảy qua A2 về A1', t.doc.activeElement.getAttribute('data-seat-id'), '11');
        t.window.close();
    }
    {
        const t = await boot(seatsPayload({ 22: 'held' }));
        t.button(12).focus();
        t.press(12, 'ArrowDown');
        check('ghế ngay dưới bị khóa: xuống ghế bật gần cột nhất ở hàng dưới', ['21', '23'].includes(t.doc.activeElement.getAttribute('data-seat-id')), true);
        t.window.close();
    }

    // 4. Điểm dừng bị khóa sau khi tải lại: chuyển sang ghế bật đầu tiên, vẫn một điểm.
    {
        const t = await boot(seatsPayload());
        t.button(22).focus();
        check('trước tải lại: B2 là điểm dừng', t.stops(), [22]);
        await t.reload(seatsPayload({ 22: 'held', 11: 'held' }));
        check('B2 bị khóa: điểm dừng chuyển sang ghế bật đầu tiên (A2)', t.stops(), [12]);
        await t.reload(seatsPayload());
        check('tải lại không đổi điểm dừng khi nó còn bật', t.stops(), [12]);
        t.window.close();
    }

    // 4b. Tải lại khóa lưới trong lúc đang focus một ghế: xong thì focus trở về lưới.
    {
        const t = await boot(seatsPayload());
        t.button(22).focus();
        await t.reload(seatsPayload());
        check('sau tải lại: focus vẫn ở ghế B2', t.doc.activeElement.getAttribute('data-seat-id'), '22');
        t.button(22).focus();
        await t.reload(seatsPayload({ 22: 'held' }));
        check('ghế đang focus bị khóa sau tải lại: focus về điểm dừng mới', t.doc.activeElement.getAttribute('data-seat-id'), String(t.stops()[0]));
        t.window.close();
    }

    // 5. Chọn ghế bằng click không làm mất hay nhân đôi điểm dừng.
    {
        const t = await boot(seatsPayload());
        t.button(13).click();
        check('click chọn A3: aria-pressed true', t.button(13).getAttribute('aria-pressed'), 'true');
        check('click chọn A3: vẫn đúng một điểm dừng', t.stops().length, 1);
        t.window.close();
    }

    console.log(`\n${checks - failures}/${checks} checks passed`);
    process.exit(failures === 0 ? 0 : 1);
}

main().catch((error) => {
    console.error('SETUP ERROR', error);
    process.exit(2);
});
