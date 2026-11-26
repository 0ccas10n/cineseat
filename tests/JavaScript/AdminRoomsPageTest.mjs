/**
 * Trang quản trị phòng: chạy production `public/assets/js/admin-rooms.js` trong jsdom với fetch giả.
 *
 * DOM lấy từ chính view `resources/views/admin/rooms/index.blade.php`: biểu thức escape thay bằng giá trị cố định,
 * vòng lặp rạp thay bằng hai option cố định, khối "chưa có rạp" bị bỏ. Kiểm: render bằng textContent
 * (XSS), lỗi/401, payload POST tạo (đúng 5 trường) và sửa (chỉ mã/tên + token), khóa khi đang gửi,
 * stale không tự ghi đè, `commit_outcome_unknown`/mất mạng không tự gửi lại, lỗi theo trường.
 *
 * Repo không có package.json; jsdom nạp qua `require`, nên NODE_PATH trỏ tới node_modules có jsdom:
 *   NODE_PATH=<thư mục node_modules có jsdom> node tests/JavaScript/AdminRoomsPageTest.mjs
 * ADMIN_ROOMS_JS=<file> chạy với bản JS khác (bản đột biến) thay cho file production.
 * Exit: 0 khi mọi check đạt, 1 khi có check sai, 2 khi lỗi setup.
 *
 * Đây KHÔNG phải kiểm tra trình duyệt thật: jsdom không áp CSS.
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

const XSS = '<img src=x onerror="window.__xss=1"><script>window.__xss=2</script>';
const TOKEN = '2031-01-02T03:04:05.654321Z';

function viewHtml() {
    const blade = fs.readFileSync(here('../../resources/views/admin/rooms/index.blade.php'), 'utf8');
    const section = blade.match(/@section\('content'\)\r?\n([\s\S]*)\r?\n@endsection/);
    if (!section) {
        throw new Error('View thiếu section content.');
    }
    let source = section[1].replace(/@foreach \(\$cinemas as \$cinema\)[\s\S]*?@endforeach/,
        '<option value="3">Rạp A (RA)</option><option value="5">Rạp B (RB)</option>');
    source = source.replace(/@if \(\$cinemas === \[\]\)[\s\S]*?@endif/, '');
    const values = { page: '1', csrf_token: 'token-1', csrf_header: 'X-CSRF-Token', max_rows: '26', max_cols: '30' };
    source = source.replace(/\{\{ \$(\w+) \}\}/g, (match, name) => {
        if (!(name in values)) {
            throw new Error(`View có biến chưa biết: ${name}`);
        }
        return values[name];
    });
    if (source.includes('{{') || /^\s*@/m.test(source)) {
        throw new Error('View còn cú pháp Blade chưa thay.');
    }
    return source;
}

function listItem(overrides = {}) {
    return {
        id: 7, cinema_name: 'Rạp A', code: 'P7', name: 'Phòng 7', row_count: 3, col_count: 4,
        seat_count: 12, is_active: true, updated_at: TOKEN, ...overrides
    };
}

function listResponse(items, hasMore = false) {
    return { status: 200, payload: { ok: true, items, pagination: { page: 1, per_page: 20, has_more: hasMore } } };
}

function detailResponse(overrides = {}) {
    return {
        status: 200,
        payload: {
            ok: true,
            room: {
                id: 7, cinema_id: 3, cinema_code: 'RA', cinema_name: 'Rạp A', code: 'P7', name: 'Phòng 7',
                row_count: 3, col_count: 4, layout_version: 1, is_active: true, seat_count: 12,
                active_seat_count: 12, created_at: '2031-01-01T00:00:00.000001Z', updated_at: TOKEN, ...overrides
            }
        }
    };
}

/** Sơ đồ 2×3 của phòng 7: thiếu A3 và B2 (lỗ trống), A2 là VIP, B1 đã khóa. */
function seatMapResponse(overrides = {}) {
    return {
        status: 200,
        payload: {
            ok: true,
            room: { id: 7, code: 'P7', name: 'Phòng 7', row_count: 2, col_count: 3, layout_version: 1, updated_at: TOKEN },
            seat_types: [{ code: 'standard', name: 'Ghế thường' }, { code: 'vip', name: 'Ghế VIP' }],
            seats: [
                { id: 101, code: 'A1', row_label: 'A', row_index: 1, col_index: 1, seat_type_code: 'standard', is_active: true },
                { id: 102, code: 'A2', row_label: 'A', row_index: 1, col_index: 2, seat_type_code: 'vip', is_active: true },
                { id: 104, code: 'B1', row_label: 'B', row_index: 2, col_index: 1, seat_type_code: 'standard', is_active: false },
                { id: 106, code: 'B3', row_label: 'B', row_index: 2, col_index: 3, seat_type_code: 'standard', is_active: true }
            ],
            ...overrides
        }
    };
}

async function main() {
    const { JSDOM, VirtualConsole } = createRequire(import.meta.url)('jsdom');
    const scriptPath = process.env.ADMIN_ROOMS_JS || here('../../public/assets/js/admin-rooms.js');
    const scriptSource = fs.readFileSync(scriptPath, 'utf8');
    console.log(`script: ${scriptPath}`);
    const html = viewHtml();

    /** `routes(call)` trả {status,payload}, một Promise (để giữ request treo) hoặc ném để giả mất mạng. */
    async function boot(routes) {
        const errors = [];
        const virtualConsole = new VirtualConsole();
        virtualConsole.on('jsdomError', (error) => errors.push(String(error && error.message)));
        const dom = new JSDOM(`<!DOCTYPE html><html><body>${html}</body></html>`, {
            runScripts: 'outside-only',
            url: 'http://localhost/admin/rooms',
            virtualConsole
        });
        const { window } = dom;
        const calls = [];
        window.fetch = (url, init = {}) => {
            const call = {
                url: String(url),
                method: init.method || 'GET',
                headers: init.headers || {},
                body: init.body ? Object.fromEntries(new URLSearchParams(init.body)) : null,
                // Body thô: `Object.fromEntries` gộp key lặp (`seat_ids[]`), nên S23 đọc từ đây.
                rawBody: init.body ? String(init.body) : null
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
        window.eval(scriptSource);
        const settle = () => new Promise((resolve) => window.setTimeout(resolve, 30));
        await settle();
        const doc = window.document;
        const $ = (id) => doc.getElementById(id);
        const message = () => $('admin-rooms-message').textContent.trim();
        const posts = () => calls.filter((c) => c.method === 'POST');
        const submit = () => $('admin-room-form').dispatchEvent(new window.Event('submit', { cancelable: true }));
        const click = (id) => $(id).click();
        const setValue = (id, value) => {
            $(id).value = value;
            $(id).dispatchEvent(new window.Event('input'));
        };
        const viewButton = (id) => doc.querySelector(`button[data-room-id="${id}"]`);
        return { window, doc, $, calls, posts, settle, message, submit, click, setValue, viewButton, errors };
    }

    const defaultRoutes = (overrides = {}) => (call) => {
        if (call.method === 'GET' && call.url.startsWith('/api/admin/rooms?')) {
            return overrides.list ? overrides.list(call) : listResponse([listItem()]);
        }
        if (call.method === 'GET' && call.url.startsWith('/api/admin/rooms/detail?')) {
            return overrides.detail ? overrides.detail(call) : detailResponse();
        }
        if (call.method === 'GET' && call.url.startsWith('/api/admin/rooms/seats?')) {
            return overrides.seats ? overrides.seats(call) : seatMapResponse();
        }
        if (call.method === 'POST' && overrides.post) {
            return overrides.post(call);
        }
        return { status: 500, payload: null };
    };

    async function openCreate(page) {
        page.click('admin-room-new');
        page.setValue('rm-cinema', '3');
        page.setValue('rm-code', 'P-NEW');
        page.setValue('rm-name', 'Phòng mới');
        page.setValue('rm-rows', '3');
        page.setValue('rm-cols', '4');
    }

    async function openEdit(page) {
        page.viewButton(7).click();
        await page.settle();
        page.click('admin-room-edit');
    }

    // 1. Danh sách: textContent, badge, gọi đúng API.
    {
        const page = await boot(defaultRoutes({
            list: () => listResponse([listItem({ name: XSS, cinema_name: XSS }), listItem({ id: 8, is_active: false, seat_count: 0 })], true)
        }));
        const cells = [...page.doc.querySelectorAll('#admin-rooms-rows tr:first-child td')].map((td) => td.textContent);
        check('1 list cells', cells.slice(0, 7), ['7', XSS, 'P7', XSS, '3 × 4', '12', 'Hoạt động']);
        check('1 no xss executed', [page.window.__xss, page.doc.querySelectorAll('#admin-rooms-rows img, #admin-rooms-rows script').length], [undefined, 0]);
        check('1 inactive badge', page.doc.querySelector('#admin-rooms-rows tr:nth-child(2) td:nth-child(7)').textContent, 'Ngừng');
        check('1 list url', page.calls[0].url, '/api/admin/rooms?page=1&per_page=20');
        check('1 next page link', [page.$('admin-rooms-next').hidden, page.$('admin-rooms-next').getAttribute('href')], [false, '?page=2']);
        check('1 new button enabled', page.$('admin-room-new').disabled, false);
        check('1 no jsdom errors', page.errors, []);
    }

    // 2. Dữ liệu sai kiểu ⇒ từ chối cả phản hồi.
    {
        const page = await boot(defaultRoutes({ list: () => listResponse([listItem({ id: '7' })]) }));
        check('2 bad data hidden', [page.$('admin-rooms-results').hidden, page.$('admin-rooms-rows').children.length], [true, 0]);
        check('2 retry shown', page.$('admin-rooms-retry').hidden, false);
    }

    // 2b. Contract MVP: ID JSON vượt Number.MAX_SAFE_INTEGER bị từ chối, không làm tròn để thao tác nhầm phòng.
    {
        const page = await boot(defaultRoutes({ list: () => listResponse([listItem({ id: 9007199254740992 })]) }));
        check('2b unsafe id hidden', [page.$('admin-rooms-results').hidden, page.$('admin-rooms-rows').children.length], [true, 0]);
        check('2b retry shown', page.$('admin-rooms-retry').hidden, false);
    }

    // 3. List 401 ⇒ khóa ghi, không còn dữ liệu.
    {
        const page = await boot(defaultRoutes({ list: () => ({ status: 401, payload: { ok: false, error: 'unauthenticated' } }) }));
        check('3 401 locks writes', [page.$('admin-room-new').disabled, page.$('admin-rooms-results').hidden], [true, true]);
        check('3 401 login link', page.doc.querySelector('#admin-rooms-message a').getAttribute('href'), '/login');
    }

    // 4. Chi tiết + form sửa: chỉ mã/tên, khối tạo bị ẩn và khóa.
    {
        const page = await boot(defaultRoutes({ detail: () => detailResponse({ name: XSS }) }));
        await openEdit(page);
        check('4 detail title textContent', page.$('admin-room-detail-title').textContent, 'P7 — ' + XSS);
        check('4 detail has seat counts', page.$('admin-room-detail').textContent.includes('12 (đang hoạt động: 12)'), true);
        check('4 edit prefill', [page.$('rm-code').value, page.$('rm-name').value], ['P7', XSS]);
        check('4 create-only hidden+disabled', [page.$('admin-room-create-only').hidden, page.$('rm-cinema').disabled,
            page.$('rm-rows').disabled, page.$('rm-cols').disabled], [true, true, true, true]);
        check('4 edit note shown', page.$('admin-room-edit-note').hidden, false);
        check('4 no xss', page.window.__xss, undefined);
    }

    // 5. Tạo: đúng 5 trường + CSRF header; thành công tải lại danh sách và mở chi tiết phòng mới.
    {
        let posted = null;
        const page = await boot(defaultRoutes({
            post: (call) => {
                posted = call;
                return { status: 201, payload: { ok: true, outcome: 'created', room_id: 9, seat_count: 12, updated_at: TOKEN } };
            },
            detail: (call) => detailResponse({ id: Number(new URL(call.url, 'http://x').searchParams.get('room_id')) })
        }));
        await openCreate(page);
        check('5 preview', page.$('admin-room-seat-preview').textContent, 'Sẽ tạo 12 ghế thường: hàng A–C, cột 1–4 (mã ghế A1 … C4).');
        check('5 create-only visible', [page.$('admin-room-create-only').hidden, page.$('rm-cinema').disabled], [false, false]);
        page.submit();
        await page.settle();
        check('5 post url+body', [posted.url, posted.body], ['/api/admin/rooms',
            { cinema_id: '3', code: 'P-NEW', name: 'Phòng mới', row_count: '3', col_count: '4' }]);
        check('5 csrf header', posted.headers['X-CSRF-Token'], 'token-1');
        check('5 form closed + detail of new room', [page.$('admin-room-form').hidden,
            page.calls.some((c) => c.url === '/api/admin/rooms/detail?room_id=9')], [true, true]);
        check('5 success message', page.message(), 'Đã thêm phòng với 12 ghế.');
    }

    // 6. Sửa: chỉ room_id, token, code, name.
    {
        let posted = null;
        const page = await boot(defaultRoutes({
            post: (call) => {
                posted = call;
                return { status: 200, payload: { ok: true, outcome: 'updated', room_id: 7, updated_at: '2031-01-02T03:04:05.654322Z' } };
            }
        }));
        await openEdit(page);
        page.setValue('rm-name', 'Tên mới');
        page.submit();
        await page.settle();
        check('6 update body', posted && [posted.url, posted.body], ['/api/admin/rooms/update',
            { code: 'P7', name: 'Tên mới', room_id: '7', expected_updated_at: TOKEN }]);
        check('6 saved message', page.message(), 'Đã lưu thay đổi.');
    }

    // 7. Đang gửi: khóa control, submit lần hai không gửi thêm.
    {
        let release;
        const page = await boot(defaultRoutes({ post: () => new Promise((resolve) => { release = resolve; }) }));
        await openCreate(page);
        page.submit();
        await page.settle();
        page.submit();
        page.click('admin-room-form-submit');
        await page.settle();
        check('7 one post while busy', page.posts().length, 1);
        check('7 controls locked', [page.$('admin-room-form-submit').disabled, page.$('rm-code').disabled, page.$('admin-room-new').disabled,
            page.$('admin-rooms').getAttribute('aria-busy')], [true, true, true, 'true']);
        release({ status: 422, payload: { ok: false, error: 'invalid_room', field: 'col_count' } });
        await page.settle();
        check('7 field error marked', [page.$('rm-cols').classList.contains('is-invalid'), page.$('rm-cols').getAttribute('aria-invalid')], [true, 'true']);
        check('7 unlocked after reply', [page.$('admin-room-form-submit').disabled, page.$('admin-rooms').hasAttribute('aria-busy')], [false, false]);
        check('7 field message', page.message(), 'Số cột phải là số nguyên trong giới hạn cho phép.');
    }

    // 8. Stale: khóa nút lưu, không tự gửi lại; "Tải lại dữ liệu mới" đọc lại chi tiết.
    {
        const page = await boot(defaultRoutes({ post: () => ({ status: 409, payload: { ok: false, error: 'stale_room' } }) }));
        await openEdit(page);
        page.setValue('rm-name', 'Ghi đè');
        page.submit();
        await page.settle();
        check('8 stale locks save', page.$('admin-room-form-submit').disabled, true);
        page.submit();
        await page.settle();
        check('8 no resend', page.posts().length, 1);
        const detailCalls = page.calls.filter((c) => c.url.startsWith('/api/admin/rooms/detail')).length;
        const reloadButton = page.doc.querySelector('#admin-rooms-message button');
        check('8 reload button shown', reloadButton !== null, true);
        if (reloadButton) {
            reloadButton.click();
        }
        await page.settle();
        check('8 reload fetches detail', page.calls.filter((c) => c.url.startsWith('/api/admin/rooms/detail')).length, detailCalls + 1);
        check('8 form closed after reload', page.$('admin-room-form').hidden, true);
    }

    // 9. commit_outcome_unknown và mất mạng: khóa ghi tới khi tải lại trang, không retry.
    for (const [label, post] of [
        ['unknown', () => ({ status: 503, payload: { ok: false, error: 'commit_outcome_unknown', room_id: 9 } })],
        ['network', () => { throw new Error('offline'); }]
    ]) {
        const page = await boot(defaultRoutes({ post }));
        await openCreate(page);
        page.submit();
        await page.settle();
        page.submit();
        page.click('admin-room-new');
        await page.settle();
        check(`9 ${label} single post`, page.posts().length, 1);
        check(`9 ${label} writes locked`, [page.$('admin-room-form-submit').disabled, page.$('admin-room-new').disabled], [true, true]);
        check(`9 ${label} reload link`, page.doc.querySelector('#admin-rooms-message a').textContent, 'Tải lại trang');
    }

    // 10. Trùng mã ⇒ đánh dấu trường mã.
    {
        const page = await boot(defaultRoutes({ post: () => ({ status: 409, payload: { ok: false, error: 'room_code_conflict' } }) }));
        await openCreate(page);
        page.submit();
        await page.settle();
        check('10 code marked', page.$('rm-code').classList.contains('is-invalid'), true);
        check('10 message', page.message(), 'Mã phòng đã được dùng trong rạp này. Chọn mã khác.');
        check('10 can retry', page.$('admin-room-form-submit').disabled, false);
    }

    // 11. Kiểm sớm: mã sai dạng / chưa chọn rạp không gửi POST.
    {
        const page = await boot(defaultRoutes({ post: () => ({ status: 500, payload: null }) }));
        await openCreate(page);
        page.setValue('rm-code', 'Phòng 1');
        page.submit();
        await page.settle();
        check('11 bad code blocked', [page.posts().length, page.$('rm-code').classList.contains('is-invalid')], [0, true]);
        page.setValue('rm-code', 'P1');
        page.setValue('rm-cinema', '');
        page.submit();
        await page.settle();
        check('11 missing cinema blocked', [page.posts().length, page.$('rm-cinema').classList.contains('is-invalid')], [0, true]);
    }

    // 12. Sửa giữ mã legacy khác dạng thì vẫn gửi được.
    {
        let posted = null;
        const page = await boot(defaultRoutes({
            detail: () => detailResponse({ code: 'Phòng 1' }),
            post: (call) => {
                posted = call;
                return { status: 200, payload: { ok: true, outcome: 'updated', room_id: 7, updated_at: TOKEN } };
            }
        }));
        await openEdit(page);
        page.setValue('rm-name', 'Đổi tên');
        page.submit();
        await page.settle();
        check('12 legacy code kept', posted && posted.body.code, 'Phòng 1');
    }

    // 13. Mất quyền khi ghi: xoá chi tiết/form, phản hồi detail đến muộn không vẽ lại.
    {
        let releaseDetail;
        let detailCount = 0;
        const page = await boot(defaultRoutes({
            detail: () => {
                detailCount += 1;
                return detailCount === 1 ? detailResponse() : new Promise((resolve) => { releaseDetail = resolve; });
            },
            post: () => ({ status: 403, payload: { ok: false, error: 'forbidden' } })
        }));
        await openEdit(page);
        page.viewButton(7).click();
        page.setValue('rm-name', 'X');
        page.submit();
        await page.settle();
        releaseDetail(detailResponse({ name: 'Muộn' }));
        await page.settle();
        check('13 state discarded', [page.$('admin-room-detail-panel').hidden, page.$('admin-room-form').hidden,
            page.$('rm-name').value, page.$('admin-rooms-rows').children.length], [true, true, '', 0]);
        check('13 late detail ignored', page.$('admin-room-detail').textContent, '');
        check('13 writes locked', page.$('admin-room-new').disabled, true);
    }

    // ==============================================================
    // Sơ đồ ghế (Task 5.3 batch 2)
    // ==============================================================

    // S21. Mở chi tiết KHÔNG tự tải sơ đồ ghế; số lần gọi detail như batch 1.
    {
        const page = await boot(defaultRoutes());
        page.viewButton(7).click();
        await page.settle();
        check('S21 detail shown', page.$('admin-room-detail-panel').hidden, false);
        check('S21 no seat-map fetch', page.calls.filter((c) => c.url.startsWith('/api/admin/rooms/seats')).length, 0);
        check('S21 one detail fetch', page.calls.filter((c) => c.url.startsWith('/api/admin/rooms/detail')).length, 1);
        check('S21 seat map hidden', page.$('admin-room-seatmap').hidden, true);
        check('S21 open button visible', page.$('admin-room-actions').hidden, false);
    }

    // S22. Bấm "Xem sơ đồ ghế" ⇒ đúng một GET seat-map; render an toàn; đổi phòng xoá sơ đồ, phản hồi muộn bị bỏ.
    {
        let releaseSeats = null;
        let seatCalls = 0;
        const page = await boot(defaultRoutes({
            list: () => listResponse([listItem(), listItem({ id: 8 })]),
            detail: (call) => detailResponse({ id: Number(new URL(call.url, 'http://x').searchParams.get('room_id')) }),
            seats: () => {
                seatCalls += 1;
                if (seatCalls === 1) {
                    const response = seatMapResponse();
                    response.payload.seats[0] = { ...response.payload.seats[0], code: XSS };
                    return response;
                }
                return new Promise((resolve) => { releaseSeats = resolve; });
            }
        }));
        page.viewButton(7).click();
        await page.settle();
        page.click('admin-room-seatmap-open');
        await page.settle();
        const seatUrls = page.calls.filter((c) => c.url.startsWith('/api/admin/rooms/seats')).map((c) => c.url);
        check('S22 one seat-map GET', seatUrls, ['/api/admin/rooms/seats?room_id=7']);
        check('S22 seat map shown', page.$('admin-room-seatmap').hidden, false);
        const buttons = [...page.doc.querySelectorAll('#admin-room-seat-grid button[data-seat-id]')];
        check('S22 seat buttons (holes skipped)', buttons.map((b) => b.getAttribute('data-seat-id')), ['101', '102', '104', '106']);
        check('S22 xss code as text', [buttons[0]?.textContent.includes(XSS) ?? false, page.doc.querySelectorAll('#admin-room-seat-grid img, #admin-room-seat-grid script').length, page.window.__xss], [true, 0, undefined]);
        check('S22 vip and locked labelled in text', [buttons[1]?.textContent.includes('VIP') ?? false, buttons[2]?.textContent.includes('khóa') ?? false], [true, true]);
        check('S22 not pressed initially', buttons.map((b) => b.getAttribute('aria-pressed')), ['false', 'false', 'false', 'false']);
        check('S22 seat type options', [...page.$('rm-seat-type').options].map((o) => [o.value, o.textContent]), [['standard', 'Ghế thường'], ['vip', 'Ghế VIP']]);

        // Mở lại sơ đồ (request treo) rồi chuyển phòng: sơ đồ cũ bị xoá, phản hồi muộn không vẽ lại.
        page.click('admin-room-seatmap-open');
        await page.settle();
        page.viewButton(8).click();
        await page.settle();
        check('S22 switch room hides map', [page.$('admin-room-seatmap').hidden, page.$('admin-room-seat-grid').children.length], [true, 0]);
        if (releaseSeats) {
            releaseSeats(seatMapResponse());
        }
        await page.settle();
        check('S22 late seat map ignored', [page.$('admin-room-seatmap').hidden, page.$('admin-room-seat-grid').children.length], [true, 0]);
        check('S22 no jsdom errors', page.errors, []);
    }

    // S23. Chọn ghế + một action ⇒ POST seat update với `seat_ids[]` lặp lại, token đã đọc, CSRF; một action mỗi request.
    {
        const posted = [];
        const page = await boot(defaultRoutes({
            post: (call) => {
                posted.push(call);
                return { status: 200, payload: { ok: true, outcome: 'unchanged', room_id: 7, changed_count: 0, updated_at: TOKEN } };
            }
        }));
        page.viewButton(7).click();
        await page.settle();
        page.click('admin-room-seatmap-open');
        await page.settle();
        const seat = (id) => page.doc.querySelector(`#admin-room-seat-grid button[data-seat-id="${id}"]`);
        seat(101)?.click();
        seat(104)?.click();
        check('S23 selected pressed', [seat(101)?.getAttribute('aria-pressed'), seat(104)?.getAttribute('aria-pressed'), seat(102)?.getAttribute('aria-pressed')], ['true', 'true', 'false']);
        check('S23 selected count', page.$('admin-room-seat-selected').textContent, 'Đã chọn 2 ghế.');
        check('S23 actions enabled', ['admin-room-seat-set-type', 'admin-room-seat-deactivate', 'admin-room-seat-activate', 'admin-room-seat-clear']
            .map((id) => page.$(id).disabled), [false, false, false, false]);
        page.click('admin-room-seat-deactivate');
        await page.settle();
        const first = posted[0];
        const firstParams = new URLSearchParams(first?.rawBody ?? '');
        check('S23 deactivate url', first?.url ?? null, '/api/admin/rooms/seats/update');
        check('S23 repeated seat_ids[] in raw body', (first?.rawBody ?? '').includes('seat_ids%5B%5D=101&seat_ids%5B%5D=104'), true);
        check('S23 deactivate fields', [firstParams.getAll('seat_ids[]'), firstParams.get('action'), firstParams.get('room_id'),
            firstParams.get('expected_updated_at'), firstParams.has('seat_type_code'), firstParams.has('seat_ids')],
        [['101', '104'], 'deactivate', '7', TOKEN, false, false]);
        check('S23 csrf header', first?.headers['X-CSRF-Token'] ?? null, 'token-1');

        page.setValue('rm-seat-type', 'vip');
        page.click('admin-room-seat-set-type');
        await page.settle();
        const secondParams = new URLSearchParams(posted[1]?.rawBody ?? '');
        check('S23 set_type fields', [secondParams.get('action'), secondParams.get('seat_type_code'), secondParams.getAll('seat_ids[]')],
            ['set_type', 'vip', ['101', '104']]);

        page.click('admin-room-seat-clear');
        check('S23 clear selection', [seat(101)?.getAttribute('aria-pressed'), page.$('admin-room-seat-deactivate').disabled], ['false', true]);
        check('S23 one post per action', posted.length, 2);
    }

    // S24. Kết quả ghi: updated / unchanged / stale / chưa rõ / mất mạng / mất quyền — không báo thành công giả.
    {
        const TOKEN2 = '2031-01-02T03:04:05.654322Z';
        const seatPage = async (post, seats) => {
            const page = await boot(defaultRoutes({ post, seats }));
            page.viewButton(7).click();
            await page.settle();
            page.click('admin-room-seatmap-open');
            await page.settle();
            const seat = (id) => page.doc.querySelector(`#admin-room-seat-grid button[data-seat-id="${id}"]`);
            seat(101)?.click();
            seat(106)?.click();
            return { page, seat };
        };
        const seatGets = (page) => page.calls.filter((c) => c.url.startsWith('/api/admin/rooms/seats?')).length;

        // updated: báo đúng số ghế, tải lại chi tiết + sơ đồ, lần ghi sau dùng token mới.
        {
            let seatLoads = 0;
            const posted = [];
            const { page, seat } = await seatPage(
                (call) => {
                    posted.push(call);
                    return { status: 200, payload: { ok: true, outcome: 'updated', room_id: 7, changed_count: 2, updated_at: TOKEN2 } };
                },
                () => {
                    seatLoads += 1;
                    const response = seatMapResponse();
                    response.payload.room = { ...response.payload.room, updated_at: seatLoads === 1 ? TOKEN : TOKEN2 };
                    return response;
                }
            );
            page.click('admin-room-seat-deactivate');
            await page.settle();
            check('S24 updated message', page.message(), 'Đã cập nhật 2 ghế.');
            check('S24 updated reloads detail+map', [page.calls.filter((c) => c.url.startsWith('/api/admin/rooms/detail')).length, seatGets(page),
                page.$('admin-room-seatmap').hidden], [2, 2, false]);
            seat(101)?.click();
            page.click('admin-room-seat-activate');
            await page.settle();
            check('S24 next write uses new token', new URLSearchParams(posted[1]?.rawBody ?? '').get('expected_updated_at'), TOKEN2);
        }

        // unchanged: không có chữ "Đã cập nhật", không tải lại, sơ đồ giữ nguyên.
        {
            const { page } = await seatPage(() => ({ status: 200, payload: { ok: true, outcome: 'unchanged', room_id: 7, changed_count: 0, updated_at: TOKEN } }));
            page.click('admin-room-seat-deactivate');
            await page.settle();
            check('S24 unchanged message', page.message(), 'Không có ghế nào thay đổi.');
            check('S24 unchanged no reload', [seatGets(page), page.$('admin-room-seatmap').hidden], [1, false]);
        }

        // stale / chưa rõ / mất mạng: không báo thành công, khóa nút ghi ghế, không gửi lại.
        for (const [label, post, lockText] of [
            ['stale', () => ({ status: 409, payload: { ok: false, error: 'stale_room' } }), 'CHƯA được lưu'],
            ['unknown', () => ({ status: 503, payload: { ok: false, error: 'commit_outcome_unknown', room_id: 7 } }), 'Chưa rõ'],
            ['network', () => { throw new Error('offline'); }, 'Chưa rõ']
        ]) {
            const { page } = await seatPage(post);
            page.click('admin-room-seat-deactivate');
            await page.settle();
            page.click('admin-room-seat-deactivate');
            await page.settle();
            check(`S24 ${label} no false success`, [page.message().includes('Đã cập nhật'), page.message().includes(lockText)], [false, true]);
            check(`S24 ${label} seat writes locked + single post`, [page.$('admin-room-seat-deactivate').disabled, page.posts().length], [true, 1]);
        }

        // Mất quyền: xoá sơ đồ và lựa chọn, khóa ghi.
        {
            const { page } = await seatPage(() => ({ status: 403, payload: { ok: false, error: 'forbidden' } }));
            page.click('admin-room-seat-deactivate');
            await page.settle();
            check('S24 forbidden clears map', [page.$('admin-room-seatmap').hidden, page.$('admin-room-seat-grid').children.length,
                page.$('admin-room-new').disabled, page.message().includes('Đã cập nhật')], [true, 0, true, false]);
        }
    }

    // S24.5. Thông báo lỗi đúng ngữ cảnh sơ đồ ghế; luồng tạo phòng giữ câu batch 1.
    {
        const seatError = async (response, action) => {
            const page = await boot(defaultRoutes({ post: () => response }));
            page.viewButton(7).click();
            await page.settle();
            page.click('admin-room-seatmap-open');
            await page.settle();
            page.doc.querySelector('#admin-room-seat-grid button[data-seat-id="101"]')?.click();
            page.click(action);
            await page.settle();
            return page.message();
        };
        check('S24.5 seat_type_unavailable wording', await seatError(
            { status: 409, payload: { ok: false, error: 'seat_type_unavailable' } }, 'admin-room-seat-set-type'),
        'Loại ghế đã chọn hiện không khả dụng.');
        check('S24.5 seat_ids field label', await seatError(
            { status: 422, payload: { ok: false, error: 'invalid_room', field: 'seat_ids' } }, 'admin-room-seat-deactivate'),
        'Danh sách ghế không hợp lệ.');
        check('S24.5 seat_type_code field label', await seatError(
            { status: 422, payload: { ok: false, error: 'invalid_room', field: 'seat_type_code' } }, 'admin-room-seat-set-type'),
        'Loại ghế không hợp lệ.');

        const page = await boot(defaultRoutes({ post: () => ({ status: 409, payload: { ok: false, error: 'seat_type_unavailable' } }) }));
        await openCreate(page);
        page.submit();
        await page.settle();
        check('S24.5 create keeps batch-1 wording', page.message(), 'Chưa có loại ghế thường đang hoạt động nên chưa tạo được phòng.');
    }

    console.log(`\n${checks - failures}/${checks} checks passed`);
    process.exit(failures === 0 ? 0 : 1);
}

main().catch((error) => {
    console.error(error);
    process.exit(2);
});
