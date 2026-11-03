/**
 * Regression: form sửa suất draft phải giữ nguyên DATETIME(6) (microsecond) của mốc giờ không sửa.
 *
 * Chạy production `public/assets/js/admin-showtimes.js` thật trong jsdom với fetch giả và kiểm
 * payload POST mà script gửi. Mốc gốc đọc từ hằng `UI_ROUNDTRIP_*` của
 * `tests/Integration/Admin/AdminShowtimeUpdateTest.php`, nơi test PHP gửi đúng các chuỗi đó qua route thật.
 *
 * Repo không có package.json; jsdom (CommonJS) được nạp qua `require`, nên NODE_PATH trỏ tới
 * thư mục node_modules có jsdom là đủ, ví dụ (từ gốc repo):
 *   NODE_PATH=<thư mục node_modules có jsdom> node tests/JavaScript/AdminShowtimeDatetimeRoundTripTest.mjs
 * ADMIN_SHOWTIMES_JS=<file> chạy với bản JS khác (bản cũ/mutation) thay cho file production.
 *
 * Exit: 0 khi mọi check đạt, 1 khi có check sai, 2 khi lỗi setup (thiếu jsdom/file, script ném lỗi).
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

// DOM tối thiểu của trang chi tiết: đúng các id/data-* mà script đọc.
const FIXTURE = `
<div id="admin-showtimes" data-view="detail" data-showtime-id="42"
     data-detail-api="/api/admin/showtimes/detail" data-update-api="/api/admin/showtimes/update"
     data-publish-api="/api/admin/showtimes/publish" data-cancel-api="/api/admin/showtimes/cancel"
     data-list-path="/admin/showtimes" data-csrf-token="token-1" data-csrf-header="X-CSRF-Token"
     data-display-timezone="Asia/Ho_Chi_Minh">
  <span id="admin-showtimes-status"></span>
  <button type="button" id="admin-showtimes-retry" hidden>Thử lại</button>
  <div id="admin-showtimes-message"></div>
  <div id="admin-showtimes-results" hidden>
    <h2 id="admin-showtimes-caption" tabindex="-1">Thông tin</h2>
    <dl id="admin-showtime-detail"></dl>
    <div id="admin-showtime-actions" hidden>
      <button type="button" id="admin-showtime-edit">Sửa</button>
      <button type="button" id="admin-showtime-publish">Publish</button>
      <button type="button" id="admin-showtime-cancel">Hủy</button>
    </div>
    <form id="admin-showtime-form" hidden>
      <input type="datetime-local" name="starts_at">
      <input type="datetime-local" name="sales_open_at">
      <input type="datetime-local" name="sales_close_at">
      <input type="text" name="format">
      <input type="text" name="language">
      <input type="number" name="cleanup_minutes">
      <button type="submit">Lưu</button>
      <button type="button" id="admin-showtime-form-close">Đóng</button>
    </form>
  </div>
</div>`;

function detail(overrides) {
    return {
        status: 200,
        payload: {
            ok: true,
            showtime: {
                id: 42,
                movie_id: 7,
                movie_title_snapshot: 'Phim',
                room_id: 3,
                cinema_name: 'Rạp A',
                room_code: 'R1',
                starts_at: '2031-03-10T12:30:15.123456Z',
                ends_at: '2031-03-10T14:30:15.123456Z',
                occupied_until: '2031-03-10T14:45:15.123456Z',
                sales_open_at: '2031-03-08T01:00:00.654321Z',
                sales_close_at: '2031-03-10T11:59:59.000001Z',
                format: '2D',
                language: 'vi',
                status: 'draft',
                updated_at: '2029-11-01T03:04:05.123456Z',
                duration_minutes_snapshot: 120,
                cleanup_minutes: 15,
                layout_version: 1,
                created_at: '2029-11-01T03:04:05.123456Z',
                ...overrides
            }
        }
    };
}

const UNCHANGED = () => ({ status: 200, payload: { ok: true, outcome: 'unchanged' } });

async function main() {
    const { JSDOM, VirtualConsole } = createRequire(import.meta.url)('jsdom');
    const scriptPath = process.env.ADMIN_SHOWTIMES_JS || here('../../public/assets/js/admin-showtimes.js');
    const scriptSource = fs.readFileSync(scriptPath, 'utf8');
    console.log(`script: ${scriptPath}`);

    const contractSource = fs.readFileSync(here('../Integration/Admin/AdminShowtimeUpdateTest.php'), 'utf8');
    const C = Object.fromEntries(
        [...contractSource.matchAll(/const UI_ROUNDTRIP_(\w+) = '([^']+)';/g)].map((m) => [m[1], m[2]])
    );
    const names = ['EDITED_STARTS_AT', 'SALES_CLOSE_AT', 'SALES_OPEN_AT', 'STARTS_AT'];
    if (JSON.stringify(Object.keys(C).sort()) !== JSON.stringify(names)) {
        throw new Error(`Thiếu hằng UI_ROUNDTRIP_* trong test PHP: ${JSON.stringify(Object.keys(C))}`);
    }
    const originals = { starts_at: C.STARTS_AT, sales_open_at: C.SALES_OPEN_AT, sales_close_at: C.SALES_CLOSE_AT };
    const ORIGINAL_TIMES = [C.STARTS_AT, C.SALES_OPEN_AT, C.SALES_CLOSE_AT];

    /** GET → `queue` (phần tử cuối lặp lại); POST → `onPost`. Mở form sửa sau khi tải xong. */
    async function boot(queue, onPost = UNCHANGED) {
        const errors = [];
        const virtualConsole = new VirtualConsole();
        virtualConsole.on('jsdomError', (error) => errors.push(String(error && error.message)));
        const dom = new JSDOM(`<!DOCTYPE html><html><body>${FIXTURE}</body></html>`, {
            runScripts: 'outside-only',
            url: 'http://localhost/admin/showtimes/detail?showtime_id=42',
            virtualConsole
        });
        const { window } = dom;
        const calls = [];
        let gets = 0;
        window.fetch = (url, init = {}) => {
            const call = {
                url,
                method: init.method || 'GET',
                body: init.body ? Object.fromEntries(new URLSearchParams(init.body)) : null
            };
            calls.push(call);
            const spec = call.method === 'GET' ? queue[Math.min(gets++, queue.length - 1)] : onPost(call);
            return Promise.resolve({ status: spec.status, json: () => Promise.resolve(spec.payload) });
        };
        window.eval(scriptSource);
        const settle = () => new Promise((resolve) => window.setTimeout(resolve, 30));
        await settle();
        const doc = window.document;
        const editButton = doc.getElementById('admin-showtime-edit');
        if (editButton.hidden || doc.getElementById('admin-showtimes-results').hidden) {
            throw new Error(`Trang chi tiết không hiện nút sửa sau khi tải: ${doc.getElementById('admin-showtimes-message').textContent.trim()}`);
        }
        editButton.click();
        const form = doc.getElementById('admin-showtime-form');
        return {
            window,
            doc,
            form,
            settle,
            errors,
            input: (name) => form.elements.namedItem(name),
            submit: () => form.dispatchEvent(new window.Event('submit', { cancelable: true })),
            posts: () => calls.filter((c) => c.method === 'POST').map((c) => c.body),
            message: () => doc.getElementById('admin-showtimes-message').textContent.trim()
        };
    }
    const times = (body) => [body.starts_at, body.sales_open_at, body.sales_close_at];
    const assertNoScriptErrors = (t, label) => check(`${label}: script không lỗi`, t.errors, []);

    {
        const t = await boot([detail(originals)]);
        check('prefill: giờ VN, giây chỉ ghi khi khác 0',
            ['starts_at', 'sales_open_at', 'sales_close_at'].map((n) => t.input(n).value),
            ['2031-03-10T19:30:15', '2031-03-08T08:00', '2031-03-10T18:59:59']);
        t.submit();
        await t.settle();
        const body = t.posts()[0];
        check('unchanged: gửi nguyên chuỗi UTC gốc đủ microsecond', times(body), ORIGINAL_TIMES);
        check('unchanged: trường khác và token giữ nguyên',
            [body.format, body.language, body.cleanup_minutes, body.expected_updated_at, body.showtime_id],
            ['2D', 'vi', '15', '2029-11-01T03:04:05.123456Z', '42']);
        assertNoScriptErrors(t, 'unchanged');
    }
    {
        const t = await boot([detail(originals)]);
        t.input('format').value = 'IMAX';
        t.input('language').value = 'en';
        t.input('cleanup_minutes').value = '20';
        t.submit();
        await t.settle();
        const body = t.posts()[0];
        check('non-time edit: ba mốc giờ giữ chuỗi gốc', times(body), ORIGINAL_TIMES);
        check('non-time edit: trường đã sửa được gửi', [body.format, body.language, body.cleanup_minutes], ['IMAX', 'en', '20']);
    }
    {
        const t = await boot([detail(originals)]);
        t.input('starts_at').value = '2031-03-10T20:00';
        t.submit();
        await t.settle();
        check('single-field edit: mốc sửa đổi UTC, hai mốc kia gốc', times(t.posts()[0]),
            [C.EDITED_STARTS_AT, C.SALES_OPEN_AT, C.SALES_CLOSE_AT]);
    }
    {
        const t = await boot([detail(originals)]);
        const field = t.input('sales_close_at');
        const prefilled = field.value;
        field.value = '2031-03-10T18:00';
        field.dispatchEvent(new t.window.Event('input', { bubbles: true }));
        field.value = prefilled;
        field.dispatchEvent(new t.window.Event('change', { bubbles: true }));
        t.submit();
        await t.settle();
        check('edit-return-to-prefill: gửi lại chuỗi gốc', times(t.posts()[0]), ORIGINAL_TIMES);
    }
    {
        const t = await boot([detail({ ...originals, sales_open_at: null })]);
        check('null: mốc null điền rỗng', t.input('sales_open_at').value, '');
        t.submit();
        await t.settle();
        check('null: còn rỗng ⇒ chặn, không gửi', [t.posts().length, t.message().includes('"Mở bán"')], [0, true]);
        t.input('sales_open_at').value = '2031-03-08T09:00';
        t.submit();
        await t.settle();
        check('null: nhập giá trị ⇒ mốc đó đổi UTC, hai mốc kia gốc', times(t.posts()[0]),
            [C.STARTS_AT, '2031-03-08T02:00:00.000Z', C.SALES_CLOSE_AT]);
    }
    {
        // Bản tải lại cùng giờ hiển thị nhưng khác microsecond: baseline phải là bản mới.
        const reloaded = {
            starts_at: '2031-03-10T12:30:15.222222Z',
            sales_open_at: '2031-03-08T01:00:00.333333Z',
            sales_close_at: '2031-03-10T11:59:59.444444Z',
            updated_at: '2029-11-01T03:04:06.000000Z'
        };
        let postCount = 0;
        const t = await boot([detail(originals), detail(reloaded)], () => {
            postCount += 1;
            return postCount === 1 ? { status: 409, payload: { ok: false, error: 'stale_showtime' } } : UNCHANGED();
        });
        t.submit();
        await t.settle();
        check('stale: lần gửi đầu dùng mốc bản cũ', times(t.posts()[0]), ORIGINAL_TIMES);
        check('stale: tải lại đóng form', t.form.hidden, true);
        // Form đã đóng sau tải lại: submit khi chưa mở lại không được dùng chuỗi gốc của bản cũ.
        t.submit();
        await t.settle();
        const blind = t.posts()[1];
        check('stale reset: không mở lại ⇒ không gửi chuỗi gốc của bản cũ',
            blind === undefined ? [] : times(blind).filter((v, i) => v === ORIGINAL_TIMES[i]), []);
        t.doc.getElementById('admin-showtime-edit').click();
        t.submit();
        await t.settle();
        const last = t.posts()[t.posts().length - 1];
        check('stale reset: mở lại ⇒ baseline và token của bản mới', [...times(last), last.expected_updated_at],
            [reloaded.starts_at, reloaded.sales_open_at, reloaded.sales_close_at, reloaded.updated_at]);
        assertNoScriptErrors(t, 'stale');
    }
}

try {
    await main();
} catch (error) {
    console.error(`SETUP ERROR: ${error && error.stack ? error.stack : error}`);
    process.exit(2);
}
console.log(`\n${checks - failures}/${checks} checks pass`);
process.exit(failures === 0 && checks > 0 ? 0 : 1);
