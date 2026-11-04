/**
 * Trang quản trị phòng: chạy production `public/assets/js/admin-rooms.js` trong jsdom với fetch giả.
 *
 * DOM lấy từ chính view `app/Views/admin/rooms/index.php`: biểu thức escape thay bằng giá trị cố định,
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
    let source = fs.readFileSync(here('../../app/Views/admin/rooms/index.php'), 'utf8');
    source = source.replace(/^<\?php[\s\S]*?\?>\s*/, '');
    source = source.replace(/<\?php foreach \(\$cinemas as \$cinema\) : \?>[\s\S]*?<\?php endforeach; \?>/,
        '<option value="3">Rạp A (RA)</option><option value="5">Rạp B (RB)</option>');
    source = source.replace(/<\?php if \(\$cinemas === \[\]\) : \?>[\s\S]*?<\?php endif; \?>/, '');
    const values = { page: '1', csrf_token: 'token-1', csrf_header: 'X-CSRF-Token', max_rows: '26', max_cols: '30' };
    source = source.replace(/<\?= \$this->escape\(\$(\w+)\) \?>/g, (match, name) => {
        if (!(name in values)) {
            throw new Error(`View có biến chưa biết: ${name}`);
        }
        return values[name];
    });
    if (source.includes('<?')) {
        throw new Error('View còn mã PHP chưa thay.');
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

    console.log(`\n${checks - failures}/${checks} checks passed`);
    process.exit(failures === 0 ? 0 : 1);
}

main().catch((error) => {
    console.error(error);
    process.exit(2);
});
