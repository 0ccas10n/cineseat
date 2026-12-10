/** Kiểm lịch suất chiếu phòng × giờ (`admin-showtime-calendar.js`) bằng markup thật của view và fetch điều khiển được. */
import fs from 'node:fs';
import assert from 'node:assert/strict';
import {createRequire} from 'node:module';

const viewPath = new URL('../../resources/views/admin/showtimes/index.blade.php', import.meta.url);
const scriptPath = process.env.ADMIN_CALENDAR_JS || new URL('../../public/assets/js/admin-showtime-calendar.js', import.meta.url);
const evil = '<img src=x onerror=alert(1)>';

const {JSDOM} = createRequire(import.meta.url)('jsdom');
const view = fs.readFileSync(viewPath, 'utf8');
// Chỉ lấy phần lịch và nút chuyển; phần danh sách còn biến Blade.
const toggle = view.match(/<div class="cb-segmented"[\s\S]*?<\/div>/)?.[0] ?? '';
const calendar = view.match(/<section id="showtime-calendar"[\s\S]*?<\/section>/)?.[0] ?? '';
const html = toggle + calendar + '<div id="showtime-list-view" hidden><div id="admin-showtimes"></div></div>';
assert.ok(toggle !== '' && calendar !== '' && !/\{\{|\{!!|@\w+\(/.test(toggle + calendar), 'Markup lịch phải render được.');
const source = fs.existsSync(scriptPath) ? fs.readFileSync(scriptPath, 'utf8') : '';

// Rạp ở UTC+7: 01:00Z = 08:00, 19:00Z = 02:00 hôm sau (mép phải lưới).
const show = (id, room, start, occupied, extra = {}) => ({
    id, movie_id: 1, movie_title_snapshot: 'Phim ' + id, room_id: room, cinema_name: 'Rạp A', room_code: 'P' + room,
    starts_at: start, ends_at: occupied, occupied_until: occupied, sales_open_at: null, sales_close_at: null,
    format: '2D', language: 'vi', status: 'open', updated_at: null, ...extra,
});
const payload = (items, extra = {}) => ({
    ok: true, cinemas: [{id: 1, name: 'Rạp A', timezone: 'Asia/Ho_Chi_Minh'}, {id: 2, name: evil, timezone: 'UTC'}],
    cinema_id: 1, date: '2026-12-03',
    rooms: [{id: 10, code: 'P1', name: 'Phòng 1'}, {id: 11, code: 'P2', name: evil}], items, ...extra,
});

const tick = () => new Promise(resolve => setImmediate(resolve));

async function scenario(run, query = '') {
    const dom = new JSDOM(html, {url: 'http://localhost/admin/showtimes' + query, runScripts: 'outside-only'});
    const w = dom.window;
    const $ = selector => w.document.querySelector(selector);
    const requests = [];
    w.fetch = url => new Promise(resolve => requests.push({url, resolve}));
    const respond = async (body, status = 200) => {
        requests.at(-1).resolve({status, ok: status < 300, json: async () => body});
        await tick();
        await tick();
    };
    try {
        w.eval(source);
        await tick();
        await run({w, $, requests, respond});
    } finally {
        w.close();
    }
}

const blocks = w => [...w.document.querySelectorAll('.cb-cal-block')];
const left = block => Number.parseFloat(block.style.left);
const width = block => Number.parseFloat(block.style.width);
const near = (actual, expected, label) => assert.ok(Math.abs(actual - expected) < 0.01, `${label}: ${actual} ≠ ${expected}`);

const tests = {
    blocksSitInTheirRoomRow: () => scenario(async ({w, $, requests, respond}) => {
        assert.equal(requests[0].url, '/api/admin/showtimes/day');
        // 10:00–12:30 giờ rạp ở phòng 2.
        await respond(payload([show(5, 11, '2026-12-03T03:00:00.000000Z', '2026-12-03T05:30:00.000000Z')]));
        assert.equal($('#showtime-calendar-grid').hidden, false);
        const rows = [...w.document.querySelectorAll('.cb-cal-row[data-room-id]')];
        assert.deepEqual(rows.map(row => row.dataset.roomId), ['10', '11']);
        assert.equal(rows[1].querySelector('.cb-cal-room').textContent.includes(evil), true);
        const [block] = blocks(w);
        assert.equal(block.closest('.cb-cal-row').dataset.roomId, '11');
        assert.equal(block.getAttribute('href'), '/admin/showtimes/detail?showtime_id=5');
        near(left(block), 120 / 1080 * 100, 'left');
        near(width(block), 150 / 1080 * 100, 'width');
        assert.match(block.textContent, /10:00/);
        assert.match(block.textContent, /Phim 5/);
        assert.equal(block.querySelector('.cb-badge').textContent, 'Đang mở bán');
        assert.equal(w.document.querySelectorAll('img').length, 0);
        assert.equal($('#showtime-calendar-cinema').value, '1');
        assert.equal($('#showtime-calendar-date').value, '2026-12-03');
    }),

    overlapMarksBothBlocksButNotCancelled: () => scenario(async ({w, respond}) => {
        await respond(payload([
            show(1, 10, '2026-12-03T03:00:00.000000Z', '2026-12-03T05:30:00.000000Z'),
            show(2, 10, '2026-12-03T05:00:00.000000Z', '2026-12-03T07:30:00.000000Z', {status: 'draft'}),
            show(3, 10, '2026-12-03T07:30:00.000000Z', '2026-12-03T09:00:00.000000Z'),
            show(4, 10, '2026-12-03T07:00:00.000000Z', '2026-12-03T08:00:00.000000Z', {status: 'cancelled'}),
            show(6, 11, '2026-12-03T05:00:00.000000Z', '2026-12-03T07:30:00.000000Z'),
        ]));
        const flagged = blocks(w).filter(block => block.classList.contains('is-overlap'))
            .map(block => block.dataset.showtimeId);
        assert.deepEqual(flagged, ['1', '2'], 'Kề nhau không trùng; suất hủy và phòng khác không tính.');
        assert.match(blocks(w)[0].textContent, /Trùng/);
        assert.ok(blocks(w).find(block => block.dataset.showtimeId === '4').classList.contains('is-cancelled'));
        const lanes = blocks(w).filter(block => ['1', '2'].includes(block.dataset.showtimeId))
            .map(block => block.style.top);
        assert.notEqual(lanes[0], lanes[1], 'Hai khối trùng không đè lên nhau.');
    }),

    secondsKeptForClipAndOverlap: () => scenario(async ({w, respond}) => {
        await respond(payload([
            // Trả phòng 08:00:30 giờ rạp: vẫn còn trong khung.
            show(1, 10, '2026-12-02T23:00:00.000000Z', '2026-12-03T01:00:30.000000Z'),
            // Trả phòng 12:00:50, suất sau bắt đầu 12:00:10 cùng phòng: trùng.
            show(2, 11, '2026-12-03T03:00:00.000000Z', '2026-12-03T05:00:50.000000Z'),
            show(3, 11, '2026-12-03T05:00:10.000000Z', '2026-12-03T07:00:00.000000Z'),
        ]));
        assert.deepEqual(blocks(w).map(block => block.dataset.showtimeId), ['1', '2', '3']);
        assert.deepEqual(blocks(w).filter(block => block.classList.contains('is-overlap'))
            .map(block => block.dataset.showtimeId), ['2', '3']);
    }),

    afterMidnightClippedAtGridEnd: () => scenario(async ({w, $, respond}) => {
        await respond(payload([
            // 23:30 → 02:30 hôm sau giờ rạp.
            show(7, 10, '2026-12-03T16:30:00.000000Z', '2026-12-03T19:30:00.000000Z'),
            // Từ hôm trước, trả phòng 01:30: nằm ngoài khung 08:00–02:00.
            show(8, 10, '2026-12-02T16:00:00.000000Z', '2026-12-02T18:30:00.000000Z'),
        ]));
        const [block] = blocks(w);
        assert.equal(blocks(w).length, 1);
        near(left(block) + width(block), 100, 'right edge');
        assert.ok(block.classList.contains('is-clipped-end'));
        assert.match($('#showtime-calendar-status').textContent, /1 suất ngoài khung/);
    }),

    emptyDayShowsEmptyState: () => scenario(async ({$, respond}) => {
        await respond(payload([]));
        assert.equal($('#showtime-calendar-grid').hidden, false);
        assert.match($('#showtime-calendar-status').textContent, /Chưa có suất/);
        await scenario(async ({$: other, respond: answer}) => {
            await answer(payload([], {rooms: []}));
            assert.match(other('#showtime-calendar-status').textContent, /chưa có phòng/);
        });
    }),

    filterAndDayStepsRequestChosenDay: () => scenario(async ({w, $, requests, respond}) => {
        await respond(payload([]));
        $('#showtime-calendar-cinema').value = '2';
        $('[data-day-step="1"]').dispatchEvent(new w.MouseEvent('click', {bubbles: true}));
        await tick();
        assert.equal(requests.at(-1).url, '/api/admin/showtimes/day?cinema_id=2&date=2026-12-04');
        await respond(payload([], {cinema_id: 2, date: '2026-12-04'}));
        $('#showtime-calendar-date').value = '2026-03-01';
        $('[data-day-step="-1"]').dispatchEvent(new w.MouseEvent('click', {bubbles: true}));
        await tick();
        assert.equal(requests.at(-1).url, '/api/admin/showtimes/day?cinema_id=2&date=2026-02-28');
        const submit = new w.Event('submit', {bubbles: true, cancelable: true});
        $('#showtime-calendar-filter').dispatchEvent(submit);
        assert.ok(submit.defaultPrevented);
    }),

    failureOffersRetry: () => scenario(async ({w, $, requests, respond}) => {
        await respond({ok: false, error: 'service_unavailable'}, 503);
        assert.equal($('#showtime-calendar-retry').hidden, false);
        assert.equal($('#showtime-calendar-grid').hidden, true);
        $('#showtime-calendar-retry').dispatchEvent(new w.MouseEvent('click', {bubbles: true}));
        await tick();
        assert.equal(requests.length, 2);
    }),

    toggleSwitchesViews: () => scenario(async ({w, $, respond}) => {
        await respond(payload([]));
        $('[data-showtimes-view="list"]').dispatchEvent(new w.MouseEvent('click', {bubbles: true}));
        assert.equal($('#showtime-calendar').hidden, true);
        assert.equal($('#showtime-list-view').hidden, false);
        assert.equal($('[data-showtimes-view="list"]').getAttribute('aria-pressed'), 'true');
        $('[data-showtimes-view="calendar"]').dispatchEvent(new w.MouseEvent('click', {bubbles: true}));
        assert.equal($('#showtime-calendar').hidden, false);
        assert.equal($('#showtime-list-view').hidden, true);
    }),

    // Link phân trang và nút "Quay lại danh sách" mang `?page=`; không có thì mặc định là lịch.
    pageQueryOpensTheList: async () => {
        await scenario(async ({$}) => {
            assert.equal($('#showtime-calendar').hidden, true);
            assert.equal($('#showtime-list-view').hidden, false);
            assert.equal($('[data-showtimes-view="list"]').getAttribute('aria-pressed'), 'true');
            assert.equal($('[data-showtimes-view="calendar"]').getAttribute('aria-pressed'), 'false');
        }, '?page=2');
        await scenario(async ({$}) => {
            assert.equal($('#showtime-calendar').hidden, false);
            assert.equal($('#showtime-list-view').hidden, true);
        });
        const detail = fs.readFileSync(new URL('../../resources/views/admin/showtimes/detail.blade.php', import.meta.url), 'utf8');
        assert.match(detail, /href="\/admin\/showtimes\?page=1"[^>]*>Quay lại danh sách</);
    },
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
