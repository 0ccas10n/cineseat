/**
 * Trang quản trị phim: chạy production `public/assets/js/admin-movies.js` trong jsdom với fetch giả.
 *
 * DOM lấy từ chính view `resources/views/admin/movies/index.blade.php` (thay ba biểu thức `{{ }}` bằng giá trị
 * cố định), nên id/data-* luôn khớp production. Kiểm: render bằng textContent (XSS), trạng thái
 * rỗng/lỗi/401, poster chỉ nhận `/…` hoặc http(s), payload POST tạo/sửa/lưu trữ, khóa khi đang gửi,
 * stale không tự ghi đè, `commit_outcome_unknown`/mất mạng không tự gửi lại, lỗi theo trường,
 * archive bị chặn vì còn suất.
 *
 * Repo không có package.json; jsdom nạp qua `require`, nên NODE_PATH trỏ tới node_modules có jsdom:
 *   NODE_PATH=<thư mục node_modules có jsdom> node tests/JavaScript/AdminMoviesPageTest.mjs
 * ADMIN_MOVIES_JS=<file> chạy với bản JS khác (bản đột biến) thay cho file production.
 * Exit: 0 khi mọi check đạt, 1 khi có check sai, 2 khi lỗi setup.
 *
 * Đây KHÔNG phải kiểm tra trình duyệt thật: jsdom không áp CSS và không render ảnh.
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
const FORM_FIELDS = ['title', 'title_en', 'original_title', 'overview', 'overview_en', 'duration_minutes', 'release_date', 'age_rating', 'poster_path', 'poster_path_en', 'status'];

function viewHtml() {
    const blade = fs.readFileSync(here('../../resources/views/admin/movies/index.blade.php'), 'utf8');
    const section = blade.match(/@section\('content'\)\r?\n([\s\S]*)\r?\n@endsection/);
    if (!section) {
        throw new Error('View thiếu section content.');
    }
    const values = { page: '1', csrf_token: 'token-1', csrf_header: 'X-CSRF-Token' };
    const source = section[1].replace(/\{\{ \$(\w+) \}\}/g, (match, name) => {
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
        id: 7, slug: 'phim-7', title: 'Phim 7', original_title: null, duration_minutes: 120,
        release_date: '2031-05-01', age_rating: 'T13', status: 'published', updated_at: TOKEN, ...overrides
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
            movie: {
                id: 7, slug: 'phim-7', title: 'Phim 7', title_en: 'Movie 7', overview_en: null, poster_path_en: null, original_title: null, overview: 'Tóm tắt\n' + XSS,
                duration_minutes: 120, release_date: null, age_rating: 'T13', poster_path: '/assets/img/p7.jpg',
                status: 'published', created_at: '2031-01-01T00:00:00.000001Z', updated_at: TOKEN, ...overrides
            }
        }
    };
}

async function main() {
    const { JSDOM, VirtualConsole } = createRequire(import.meta.url)('jsdom');
    const scriptPath = process.env.ADMIN_MOVIES_JS || here('../../public/assets/js/admin-movies.js');
    const scriptSource = fs.readFileSync(scriptPath, 'utf8');
    console.log(`script: ${scriptPath}`);
    const html = viewHtml();

    /**
     * `routes(call)` trả {status,payload}, một Promise (để giữ request treo) hoặc ném để giả mất mạng.
     */
    async function boot(routes) {
        const errors = [];
        const virtualConsole = new VirtualConsole();
        virtualConsole.on('jsdomError', (error) => errors.push(String(error && error.message)));
        const dom = new JSDOM(`<!DOCTYPE html><html><body>${html}</body></html>`, {
            runScripts: 'outside-only',
            url: 'http://localhost/admin/movies',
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
        const message = () => $('admin-movies-message').textContent.trim();
        const posts = () => calls.filter((c) => c.method === 'POST');
        const submit = () => $('admin-movie-form').dispatchEvent(new window.Event('submit', { cancelable: true }));
        const click = (id) => $(id).click();
        const viewButton = (id) => doc.querySelector(`button[data-movie-id="${id}"]`);
        return { window, doc, $, calls, posts, settle, message, submit, click, viewButton, errors };
    }

    const defaultRoutes = (overrides = {}) => (call) => {
        if (call.method === 'GET' && call.url.startsWith('/api/admin/movies?')) {
            return overrides.list ? overrides.list(call) : listResponse([listItem()]);
        }
        if (call.method === 'GET' && call.url.startsWith('/api/admin/movies/detail?')) {
            return overrides.detail ? overrides.detail(call) : detailResponse();
        }
        if (call.method === 'POST' && overrides.post) {
            return overrides.post(call);
        }
        return { status: 500, payload: null };
    };

    // 1. Danh sách: textContent, phân trang, không thực thi markup.
    {
        const t = await boot(defaultRoutes({ list: () => listResponse([listItem({ id: 9, title: XSS, age_rating: null })], true) }));
        const cells = [...t.$('admin-movies-rows').querySelectorAll('td')].map((td) => td.textContent);
        check('list renders title as text', cells.slice(0, 5), ['9', XSS, '120 phút', '2031-05-01', '—']);
        check('list has no injected elements', t.$('admin-movies-rows').querySelectorAll('img, script').length, 0);
        check('list xss not executed', t.window.__xss, undefined);
        check('list request uses page and per_page', t.calls[0].url, '/api/admin/movies?page=1&per_page=20');
        check('next link visible with has_more', [t.$('admin-movies-next').hidden, t.$('admin-movies-next').getAttribute('href')], [false, '?page=2']);
        check('prev hidden on page 1', t.$('admin-movies-prev').hidden, true);
        check('new button enabled after load', t.$('admin-movie-new').disabled, false);
        check('no jsdom errors (list)', t.errors, []);
    }

    // 2. Rỗng, dữ liệu sai, 401.
    {
        const empty = await boot(defaultRoutes({ list: () => listResponse([]) }));
        check('empty state shown', [empty.$('admin-movies-empty').hidden, empty.$('admin-movies-empty').textContent], [false, 'Chưa có phim nào.']);

        const bad = await boot(defaultRoutes({ list: () => listResponse([listItem({ id: '7' })]) }));
        check('bad data hides results', bad.$('admin-movies-results').hidden, true);
        check('bad data offers retry', bad.$('admin-movies-retry').hidden, false);
        check('bad data message', bad.message().includes('không đúng định dạng'), true);

        const unauth = await boot(defaultRoutes({ list: () => ({ status: 401, payload: { ok: false, error: 'unauthenticated' } }) }));
        check('401 shows login link', unauth.$('admin-movies-message').querySelector('a')?.getAttribute('href'), '/login');
        check('401 locks writes', unauth.$('admin-movie-new').disabled, true);
    }

    // 3. Chi tiết: textContent, poster an toàn.
    for (const [label, poster, expectImg] of [
        ['relative', '/assets/img/p7.jpg', '/assets/img/p7.jpg'],
        ['https', 'https://cdn.example.com/p.jpg', 'https://cdn.example.com/p.jpg'],
        ['http bị CSP chặn', 'http://cdn.example.com/p.jpg', null],
        ['http cùng origin', 'http://localhost/assets/img/p8.jpg', 'http://localhost/assets/img/p8.jpg'],
        ['javascript', 'javascript:alert(1)', null],
        ['data uri', 'data:image/svg+xml,<svg onload=alert(1)>', null],
        ['protocol relative', '//evil.example/p.jpg', null],
        ['userinfo', 'https://user@evil.example/p.jpg', null]
    ]) {
        const t = await boot(defaultRoutes({ detail: () => detailResponse({ title: XSS, poster_path: poster }) }));
        t.viewButton(7).click();
        await t.settle();
        const img = t.$('admin-movie-poster').querySelector('img');
        check(`poster ${label}`, img ? img.getAttribute('src') : null, expectImg);
        if (label === 'relative') {
            check('detail title as text', t.$('admin-movie-detail-title').textContent, XSS);
            check('detail overview as text', t.$('admin-movie-detail').textContent.includes(XSS), true);
            check('detail no injected script', t.$('admin-movie-detail-panel').querySelectorAll('script').length, 0);
            check('detail xss not executed', t.window.__xss, undefined);
            check('detail actions visible for published', t.$('admin-movie-actions').hidden, false);
        }
    }
    {
        const t = await boot(defaultRoutes({ detail: () => detailResponse({ status: 'archived' }) }));
        t.viewButton(7).click();
        await t.settle();
        check('archived detail hides actions', t.$('admin-movie-actions').hidden, true);
        check('archived detail shows restore', t.$('admin-movie-restore-actions').hidden, false);
    }

    // 4. Tạo: payload đúng 8 trường + CSRF header, khóa khi đang gửi, không gửi trùng.
    {
        let release;
        const pending = new Promise((resolve) => { release = resolve; });
        const t = await boot(defaultRoutes({ post: () => pending }));
        t.click('admin-movie-new');
        check('create form opens', t.$('admin-movie-form').hidden, false);
        const values = {
            title: 'Phim mới <b>x</b>', title_en: 'New <b>x</b>', original_title: '', overview: 'Dòng 1\nDòng 2',
            overview_en: 'Line 1\nLine 2', duration_minutes: '95',
            release_date: '2031-07-08', age_rating: 'P', poster_path: 'https://cdn.example.com/n.jpg', poster_path_en: '/assets/img/en.jpg', status: 'published'
        };
        for (const [name, value] of Object.entries(values)) {
            t.$('admin-movie-form').elements.namedItem(name).value = value;
        }
        t.submit();
        await t.settle();
        const controls = [...t.$('admin-movie-form').querySelectorAll('input, select, textarea, button')];
        check('controls disabled while sending', controls.every((c) => c.disabled), true);
        check('root aria-busy while sending', t.$('admin-movies').getAttribute('aria-busy'), 'true');
        t.submit();
        t.click('admin-movie-new');
        await t.settle();
        check('only one POST while busy', t.posts().length, 1);
        const post = t.posts()[0];
        check('create url', post.url, '/api/admin/movies');
        check('create body has exactly form fields', Object.keys(post.body).sort(), [...FORM_FIELDS].sort());
        check('create body values', post.body, values);
        check('create csrf header', post.headers['X-CSRF-Token'], 'token-1');
        release({ status: 201, payload: { ok: true, outcome: 'created', movie_id: 11, slug: 'phim-moi-b-x', updated_at: TOKEN } });
        await t.settle();
        check('after create loads new detail', t.calls.some((c) => c.url === '/api/admin/movies/detail?movie_id=11'), true);
        check('create success message', t.message(), 'Đã thêm phim.');
        check('form closed after create', t.$('admin-movie-form').hidden, true);
    }

    // 5. Sửa: prefill từ detail, gửi movie_id + token, không gửi slug.
    {
        const t = await boot(defaultRoutes({ post: () => ({ status: 200, payload: { ok: true, outcome: 'updated', movie_id: 7, updated_at: '2031-01-02T03:04:05.654322Z' } }) }));
        t.viewButton(7).click();
        await t.settle();
        t.click('admin-movie-edit');
        const form = t.$('admin-movie-form');
        check('edit prefill', FORM_FIELDS.map((n) => form.elements.namedItem(n).value),
            ['Phim 7', 'Movie 7', '', 'Tóm tắt\n' + XSS, '', '120', '', 'T13', '/assets/img/p7.jpg', '', 'published']);
        form.elements.namedItem('duration_minutes').value = '130';
        t.submit();
        await t.settle();
        const post = t.posts()[0];
        check('update url', post.url, '/api/admin/movies/update');
        check('update body', post.body, {
            title: 'Phim 7', title_en: 'Movie 7', original_title: '', overview: 'Tóm tắt\n' + XSS, overview_en: '', duration_minutes: '130', release_date: '',
            age_rating: 'T13', poster_path: '/assets/img/p7.jpg', poster_path_en: '', status: 'published', movie_id: '7', expected_updated_at: TOKEN
        });
        check('update success message', t.message(), 'Đã lưu thay đổi.');
    }

    // 6. Stale: không tự gửi lại, khóa lưu, nút tải lại lấy bản mới.
    {
        const t = await boot(defaultRoutes({ post: () => ({ status: 409, payload: { ok: false, error: 'stale_movie' } }) }));
        t.viewButton(7).click();
        await t.settle();
        t.click('admin-movie-edit');
        t.submit();
        await t.settle();
        check('stale message', t.message().includes('CHƯA được lưu'), true);
        check('stale disables submit', t.$('admin-movie-form-submit').disabled, true);
        t.submit();
        await t.settle();
        check('stale does not resubmit', t.posts().length, 1);
        const detailGets = t.calls.filter((c) => c.url.startsWith('/api/admin/movies/detail')).length;
        t.$('admin-movies-message').querySelector('button').click();
        await t.settle();
        check('stale reload fetches detail again', t.calls.filter((c) => c.url.startsWith('/api/admin/movies/detail')).length, detailGets + 1);
        check('stale reload closes form', t.$('admin-movie-form').hidden, true);
    }

    // 7. commit_outcome_unknown và mất mạng: khóa ghi, không tự gửi lại.
    for (const [label, post] of [
        ['commit unknown', () => ({ status: 503, payload: { ok: false, error: 'commit_outcome_unknown', movie_id: 7 } })],
        ['network failure', () => { throw new TypeError('Failed to fetch'); }]
    ]) {
        const t = await boot(defaultRoutes({ post }));
        t.viewButton(7).click();
        await t.settle();
        t.click('admin-movie-edit');
        t.submit();
        await t.settle();
        await t.settle();
        check(`${label}: tells not to resend`, /Chưa rõ thao tác đã được ghi/.test(t.message()), true);
        check(`${label}: writes locked`, [t.$('admin-movie-new').disabled, t.$('admin-movie-form-submit').disabled, t.$('admin-movie-archive').disabled], [true, true, true]);
        t.submit();
        t.click('admin-movie-archive');
        await t.settle();
        check(`${label}: no automatic resend`, t.posts().length, 1);
    }

    // 8. 503 thường: báo lỗi, không khóa vĩnh viễn, không tự gửi lại.
    {
        const t = await boot(defaultRoutes({ post: () => ({ status: 503, payload: { ok: false, error: 'service_unavailable' } }) }));
        t.click('admin-movie-new');
        t.$('admin-movie-form').elements.namedItem('title').value = 'Phim';
        t.$('admin-movie-form').elements.namedItem('duration_minutes').value = '90';
        t.submit();
        await t.settle();
        check('503 message', t.message().includes('chưa được thực hiện'), true);
        check('503 single post', t.posts().length, 1);
        check('503 submit usable again', t.$('admin-movie-form-submit').disabled, false);
    }

    // 9. Lỗi theo trường từ server và kiểm poster phía client.
    {
        const t = await boot(defaultRoutes({ post: () => ({ status: 422, payload: { ok: false, error: 'invalid_movie', field: 'duration_minutes' } }) }));
        t.click('admin-movie-new');
        const form = t.$('admin-movie-form');
        form.elements.namedItem('title').value = 'Phim';
        form.elements.namedItem('duration_minutes').value = '0';
        t.submit();
        await t.settle();
        const duration = form.elements.namedItem('duration_minutes');
        check('422 marks field', [duration.classList.contains('is-invalid'), duration.getAttribute('aria-invalid')], [true, 'true']);
        check('422 message names field', t.message().startsWith('Thời lượng'), true);

        form.elements.namedItem('poster_path').value = 'javascript:alert(1)';
        t.submit();
        await t.settle();
        check('client rejects javascript poster without POST', t.posts().length, 1);
        check('client marks poster field', form.elements.namedItem('poster_path').classList.contains('is-invalid'), true);
    }

    // 10. Lưu trữ: xác nhận, payload, bị chặn vì còn suất, thành công.
    {
        const t = await boot(defaultRoutes({
            detail: () => detailResponse({ title: XSS }),
            post: () => ({ status: 409, payload: { ok: false, error: 'movie_has_active_showtimes', draft_showtimes: 2, open_showtimes: 1 } })
        }));
        t.viewButton(7).click();
        await t.settle();
        t.click('admin-movie-archive');
        check('archive asks for confirmation first', [t.$('admin-movie-archive-confirm').hidden, t.posts().length], [false, 0]);
        check('confirmation shows title as text', t.$('admin-movie-archive-question').textContent.includes(XSS), true);
        check('confirmation has no injected element', t.$('admin-movie-archive-confirm').querySelectorAll('img, script').length, 0);
        t.click('admin-movie-archive-no');
        check('cancel hides confirmation', [t.$('admin-movie-archive-confirm').hidden, t.posts().length], [true, 0]);
        t.click('admin-movie-archive');
        t.click('admin-movie-archive-yes');
        await t.settle();
        check('archive body', [t.posts()[0].url, t.posts()[0].body], ['/api/admin/movies/archive', { movie_id: '7', expected_updated_at: TOKEN }]);
        check('archive blocked message', t.message().includes('còn 2 suất nháp và 1 suất đang mở bán'), true);
    }
    {
        let detailCalls = 0;
        const t = await boot(defaultRoutes({
            detail: () => (detailCalls++ === 0 ? detailResponse() : detailResponse({ status: 'archived', updated_at: '2031-01-02T03:04:05.654322Z' })),
            post: () => ({ status: 200, payload: { ok: true, outcome: 'archived', movie_id: 7, status: 'archived', updated_at: '2031-01-02T03:04:05.654322Z' } })
        }));
        t.viewButton(7).click();
        await t.settle();
        t.click('admin-movie-archive');
        t.click('admin-movie-archive-yes');
        await t.settle();
        check('archive success message', t.message(), 'Đã lưu trữ phim.');
        check('archived movie has no actions after reload', t.$('admin-movie-actions').hidden, true);
    }
    {
        // Khôi phục: một lần bấm gửi đúng id + token, sau đó chi tiết về nháp và có lại thao tác.
        let detailCalls = 0;
        const t = await boot(defaultRoutes({
            detail: () => (detailCalls++ === 0 ? detailResponse({ status: 'archived' }) : detailResponse({ status: 'draft', updated_at: '2031-01-02T03:04:05.654322Z' })),
            post: () => ({ status: 200, payload: { ok: true, outcome: 'restored', movie_id: 7, status: 'draft', updated_at: '2031-01-02T03:04:05.654322Z' } })
        }));
        t.viewButton(7).click();
        await t.settle();
        check('archived detail offers restore', t.$('admin-movie-restore-actions').hidden, false);
        t.click('admin-movie-restore');
        await t.settle();
        check('restore body', [t.posts().length, t.posts()[0].url, t.posts()[0].body], [1, '/api/admin/movies/restore', { movie_id: '7', expected_updated_at: TOKEN }]);
        check('restore success message', t.message().startsWith('Đã khôi phục phim về nháp.'), true);
        check('restored movie has actions again', [t.$('admin-movie-actions').hidden, t.$('admin-movie-restore-actions').hidden], [false, true]);
    }

    // 11. Hợp đồng poster chung với backend (đọc khối JSON trong AdminMovieCreateTest.php).
    {
        const php = fs.readFileSync(here('../Integration/Admin/AdminMovieCreateTest.php'), 'utf8');
        const match = /POSTER_CONTRACT_JSON = <<<'JSON'\r?\n([\s\S]*?)\r?\nJSON;/.exec(php);
        if (!match) {
            throw new Error('Không tìm thấy POSTER_CONTRACT_JSON trong AdminMovieCreateTest.php');
        }
        const contract = JSON.parse(match[1]);
        check('poster contract has cases', [contract.valid.length > 5, contract.invalid.length > 10], [true, true]);
        for (const [group, expectImg] of [['valid', true], ['invalid', false]]) {
            for (const poster of contract[group]) {
                const t = await boot(defaultRoutes({ detail: () => detailResponse({ poster_path: poster }) }));
                t.viewButton(7).click();
                await t.settle();
                const img = t.$('admin-movie-poster').querySelector('img');
                // URL http hợp lệ khi lưu nhưng không hiện preview (CSP chỉ cho ảnh https, M8a D3).
                const shown = expectImg && !/^http:/i.test(poster);
                check(`poster contract ${group} ${poster}`, img ? img.getAttribute('src') : null, shown ? poster : null);
                if (expectImg && !shown) {
                    check(`poster contract http note ${poster}`, t.$('admin-movie-poster').textContent.includes('https'), true);
                }

                // Phía form: giá trị sai bị chặn trước khi POST, giá trị đúng được gửi nguyên văn.
                const f = await boot(defaultRoutes({ post: () => ({ status: 503, payload: { ok: false, error: 'service_unavailable' } }) }));
                f.click('admin-movie-new');
                f.$('admin-movie-form').elements.namedItem('title').value = 'Phim';
                f.$('admin-movie-form').elements.namedItem('duration_minutes').value = '90';
                f.$('admin-movie-form').elements.namedItem('poster_path').value = poster;
                f.submit();
                await f.settle();
                check(`poster form ${group} ${poster}`, f.posts().map((p) => p.body.poster_path), expectImg ? [poster] : []);
            }
        }
    }

    // 12. Mất quyền khi tải lại danh sách: xóa list/detail/record/token, khóa ghi, phản hồi muộn không vẽ lại.
    for (const status of [401, 403]) {
        const error = status === 401 ? 'unauthenticated' : 'forbidden';
        let listCalls = 0;
        let detailCalls = 0;
        let releaseDetail;
        const t = await boot(defaultRoutes({
            list: () => (listCalls++ === 0 ? listResponse([listItem()]) : { status, payload: { ok: false, error } }),
            detail: () => (detailCalls++ === 0
                ? detailResponse()
                : new Promise((resolve) => { releaseDetail = resolve; })),
            post: () => ({ status: 200, payload: { ok: true, outcome: 'updated', movie_id: 7, updated_at: TOKEN } })
        }));
        t.viewButton(7).click();
        await t.settle();
        t.click('admin-movie-edit');
        check(`${status}: form loaded with record`, t.$('admin-movie-form').elements.namedItem('title').value, 'Phim 7');
        // Lưu thành công ⇒ tải lại list (bị 401/403) và detail (treo, trả về muộn).
        t.submit();
        await t.settle();
        const form = t.$('admin-movie-form');
        check(`${status}: list cleared`, [t.$('admin-movies-results').hidden, t.$('admin-movies-rows').children.length], [true, 0]);
        check(`${status}: detail cleared`, [t.$('admin-movie-detail-panel').hidden, t.$('admin-movie-detail').children.length,
            t.$('admin-movie-detail-title').textContent], [true, 0, 'Chi tiết phim']);
        check(`${status}: form closed and emptied`, [form.hidden, FORM_FIELDS.map((n) => form.elements.namedItem(n).value).join('')], [true, '']);
        check(`${status}: writes locked`, ['admin-movie-new', 'admin-movie-edit', 'admin-movie-archive', 'admin-movie-archive-yes', 'admin-movie-form-submit']
            .map((id) => t.$(id).disabled), [true, true, true, true, true]);
        releaseDetail(detailResponse({ title: 'Dữ liệu cũ đến muộn' }));
        await t.settle();
        check(`${status}: late detail not rendered`, [t.$('admin-movie-detail-panel').hidden, t.$('admin-movie-detail-title').textContent], [true, 'Chi tiết phim']);
        t.click('admin-movie-edit');
        t.submit();
        t.click('admin-movie-archive-yes');
        t.$('admin-movies-retry').click();
        await t.settle();
        check(`${status}: no request after auth loss`, [form.hidden, t.posts().length, t.calls.filter((c) => c.method === 'GET').length], [true, 1, 4]);
    }

    // 13. Form đang mở với record + token khi list (đang chờ) trả 401/403.
    for (const status of [401, 403]) {
        let listCalls = 0;
        let releaseList;
        const t = await boot(defaultRoutes({
            list: () => (listCalls++ === 0 ? listResponse([]) : new Promise((resolve) => { releaseList = resolve; })),
            detail: () => detailResponse({ id: 11, title: 'Phim vừa tạo' }),
            post: () => ({ status: 201, payload: { ok: true, outcome: 'created', movie_id: 11, slug: 'phim-vua-tao', updated_at: TOKEN } })
        }));
        t.click('admin-movie-new');
        const form = t.$('admin-movie-form');
        form.elements.namedItem('title').value = 'Phim vừa tạo';
        form.elements.namedItem('duration_minutes').value = '90';
        t.submit();
        await t.settle();
        t.click('admin-movie-edit');
        check(`${status} pending list: edit form open with token record`, [form.hidden, form.elements.namedItem('title').value], [false, 'Phim vừa tạo']);
        releaseList({ status, payload: { ok: false, error: status === 401 ? 'unauthenticated' : 'forbidden' } });
        await t.settle();
        check(`${status} pending list: form and detail cleared`, [form.hidden, FORM_FIELDS.map((n) => form.elements.namedItem(n).value).join(''),
            t.$('admin-movie-detail-panel').hidden, t.$('admin-movie-detail').children.length], [true, '', true, 0]);
        t.submit();
        await t.settle();
        check(`${status} pending list: no update sent with old token`, t.posts().length, 1);
    }

    console.log(`\n${checks - failures}/${checks} checks passed`);
    process.exit(failures === 0 ? 0 : 1);
}

main().catch((error) => {
    console.error('SETUP ERROR', error);
    process.exit(2);
});
