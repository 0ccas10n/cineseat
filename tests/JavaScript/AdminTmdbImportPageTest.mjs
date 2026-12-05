/** Kiểm hợp đồng trang "Nhập từ TMDB" bằng view thật và fetch điều khiển được. */
import fs from 'node:fs';
import assert from 'node:assert/strict';
import {createRequire} from 'node:module';

const viewPath = new URL('../../resources/views/admin/movies/import.blade.php', import.meta.url);
const scriptPath = process.env.ADMIN_TMDB_JS
    || new URL('../../public/assets/js/admin-tmdb-import.js', import.meta.url);
const csrf = 'csrf-fixture';
const evil = '<img src=x onerror=alert(1)>';

const {JSDOM} = createRequire(import.meta.url)('jsdom');
const view = fs.existsSync(viewPath) ? fs.readFileSync(viewPath, 'utf8') : '';
const html = (view.match(/@section\('content'\)([\s\S]*?)@endsection/)?.[1] ?? '')
    .replace('{{ $csrf_token }}', csrf)
    .replace('{{ $csrf_header }}', 'X-CSRF-Token');
assert.ok(html !== '' && !/\{\{|\{!!|@\w+\(/.test(html), 'View phải render được trong jsdom.');
const source = fs.existsSync(scriptPath) ? fs.readFileSync(scriptPath, 'utf8') : '';

const tmdb = (extra = {}) => ({
    tmdb_id: 603, title: evil, original_title: 'The Matrix', overview: 'Mô tả', duration_minutes: 136,
    release_date: '1999-03-31', age_rating: 'T16', poster_path: 'https://img.example.test/p/w500/a.jpg',
    backdrop_path: null, trailer_key: 'abc', metadata_locale: 'vi-VN', genres: [{tmdb_id: 28, name: 'Hành động'}],
    fingerprint: 'f'.repeat(64), ...extra,
});
const existing = (extra = {}) => ({
    movie_id: 12, status: 'published', updated_at: '2026-12-01T03:00:00.123456Z',
    metadata_synced_at: '2026-06-01T03:00:00.000000Z', title: 'Tên cũ', original_title: null, overview: 'Mô tả',
    duration_minutes: 130, release_date: '1999-03-31', age_rating: null, poster_path: '/assets/img/cu.jpg',
    backdrop_path: null, trailer_key: null, genres: [], ...extra,
});
const preview = (extra = {}) => ({ok: true, tmdb: tmdb(), existing: null, same_title_movie_id: null, ...extra});
const found = (items = [result()], page = 1, total = 1) => ({ok: true, items, pagination: {page, total_pages: total}});
const result = (extra = {}) => ({
    tmdb_id: 603, title: 'Ma Trận', original_title: 'The Matrix', release_date: '1999-03-31', overview: 'Tóm tắt',
    poster_url: 'https://img.example.test/p/w500/a.jpg', movie_id: null, ...extra,
});
const imported = (items = [], extra = {}) => ({
    ok: true, items, pagination: {page: 1, per_page: 20, has_more: false}, ...extra,
});
const importedItem = (extra = {}) => ({
    movie_id: 12, tmdb_id: 603, title: evil, status: 'draft', metadata_synced_at: '2026-06-01T03:00:00.000000Z',
    stale: true, ...extra,
});

const tick = () => new Promise(resolve => setImmediate(resolve));

async function scenario(run) {
    const dom = new JSDOM(html, {url: 'http://localhost/admin/movies/import', runScripts: 'outside-only'});
    const w = dom.window;
    const $ = selector => w.document.querySelector(selector);
    const requests = [];
    w.confirm = () => assert.fail('Không dùng window.confirm.');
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
    const search = async text => {
        $('#tmdb-query').value = text;
        const event = new w.Event('submit', {bubbles: true, cancelable: true});
        $('#tmdb-search').dispatchEvent(event);
        assert.ok(event.defaultPrevented, 'Form không được tải lại trang.');
        await tick();
    };
    const posts = () => requests.filter(request => request.init.method === 'POST');
    const body = request => Object.fromEntries(new URLSearchParams(request.init.body));
    /** Tìm rồi mở bản xem trước của kết quả đầu tiên. */
    const open = async (payload = preview()) => {
        await respond(imported());
        await search('ma trận');
        await respond(found());
        await click('[data-preview="603"]');
        await respond(payload);
    };
    try {
        w.eval(source);
        await tick();
        await run({w, $, requests, posts, body, respond, click, search, open});
    } finally {
        w.close();
    }
}

const tests = {
    importedListShowsTextAndStaleMark: () => scenario(async ({w, $, requests, respond, click}) => {
        assert.equal(requests[0].url, '/api/admin/tmdb/imported?page=1');
        await respond(imported([importedItem(), importedItem({movie_id: 13, tmdb_id: 7, status: 'archived', stale: false})]));
        const [first, second] = w.document.querySelectorAll('#tmdb-imported-rows tr');
        for (const text of [evil, '603', 'Nháp', 'Cần đồng bộ']) {
            assert.ok(first.textContent.includes(text), text);
        }
        assert.ok(!second.textContent.includes('Cần đồng bộ'));
        assert.equal(second.querySelector('button'), null, 'Phim lưu trữ không có nút đồng bộ.');
        assert.equal(w.document.querySelectorAll('img').length, 0);
        await click('[data-sync="603"]');
        assert.equal(requests.at(-1).url, '/api/admin/tmdb/preview?tmdb_id=603');
    }),

    emptySearchIsNotSent: () => scenario(async ({$, requests, respond, search}) => {
        await respond(imported());
        await search('   ');
        assert.equal(requests.length, 1);
        assert.match($('#tmdb-search-status').textContent, /Nhập tên phim/);
    }),

    searchPagesAndIgnoresLateResult: () => scenario(async ({w, $, requests, respond, search, click}) => {
        await respond(imported());
        await search(' cũ ');
        const old = requests.at(-1);
        assert.equal(old.url, '/api/admin/tmdb/search?q=c%C5%A9&page=1');
        await search('mới');
        await respond(found([result({title: 'Kết quả mới', movie_id: 12})], 1, 3));
        await respond(found([result({title: 'Kết quả cũ'})]), 200, old);
        const text = $('#tmdb-results-list').textContent;
        assert.ok(text.includes('Kết quả mới') && !text.includes('Kết quả cũ'));
        assert.ok(text.includes('Đã nhập (phim #12)'));
        assert.equal(w.document.querySelectorAll('#tmdb-results-list img').length, 1);
        assert.equal($('#tmdb-results-prev').disabled, true);
        await click('#tmdb-results-next');
        assert.equal(requests.at(-1).url, '/api/admin/tmdb/search?q=m%E1%BB%9Bi&page=2');
    }),

    noResults: () => scenario(async ({$, respond, search}) => {
        await respond(imported());
        await search('zzz');
        await respond(found([], 1, 0));
        assert.equal($('#tmdb-results-empty').hidden, false);
        assert.equal($('#tmdb-results-next').disabled, true);
    }),

    confirmNewSendsOnlyIdentifiersOnce: () => scenario(async ({w, $, requests, posts, body, open, click, respond}) => {
        await open();
        assert.equal($('#tmdb-preview').hidden, false);
        assert.equal($('#tmdb-current-head').hidden, true);
        assert.ok($('#tmdb-preview-rows').textContent.includes(evil));
        assert.equal(w.document.querySelectorAll('#tmdb-preview-rows img').length, 1);
        assert.equal($('#tmdb-duration-block').hidden, true);
        assert.equal($('#tmdb-confirm').textContent, 'Xác nhận nhập');
        await click('#tmdb-confirm');
        await click('#tmdb-confirm');
        assert.equal(posts().length, 1);
        assert.equal($('#tmdb-confirm').disabled, true);
        assert.equal(posts()[0].url, '/api/admin/tmdb/import');
        assert.equal(posts()[0].init.headers['X-CSRF-Token'], csrf);
        assert.deepEqual(body(posts()[0]), {
            tmdb_id: '603', fingerprint: 'f'.repeat(64), movie_id: '', expected_updated_at: '', duration_minutes: '',
        });
        await respond({ok: true, outcome: 'created', movie_id: 40}, 201);
        assert.match($('#tmdb-message').textContent, /Đã nhập phim #40/);
        assert.equal($('#tmdb-preview').hidden, true);
        assert.ok($('#tmdb-results-list').textContent.includes('Đã nhập (phim #40)'));
        assert.equal(requests.at(-1).url, '/api/admin/tmdb/imported?page=1');
    }),

    missingRuntimeNeedsMinutes: () => scenario(async ({$, posts, body, open, click}) => {
        await open(preview({tmdb: tmdb({duration_minutes: null})}));
        assert.equal($('#tmdb-duration-block').hidden, false);
        for (const bad of ['', '0', '1.5', '70000']) {
            $('#tmdb-duration').value = bad;
            await click('#tmdb-confirm');
        }
        assert.equal(posts().length, 0);
        assert.match($('#tmdb-message').textContent, /1 đến 65535/);
        $('#tmdb-duration').value = '95';
        await click('#tmdb-confirm');
        assert.equal(body(posts()[0]).duration_minutes, '95');
    }),

    existingShowsBothValuesAndSendsToken: () => scenario(async ({w, $, posts, body, open, click, respond}) => {
        await open(preview({existing: existing(), tmdb: tmdb({duration_minutes: null, age_rating: null})}));
        assert.equal($('#tmdb-current-head').hidden, false);
        const rows = [...w.document.querySelectorAll('#tmdb-preview-rows tr')];
        const row = label => rows.find(node => node.querySelector('th').textContent.startsWith(label));
        assert.ok(row('Tên phim').textContent.includes('Tên cũ') && row('Tên phim').textContent.includes('Sẽ đổi'));
        assert.ok(row('Thời lượng').textContent.includes('130'));
        assert.ok(row('Thời lượng').textContent.includes('giữ giá trị đang có'));
        assert.ok(!row('Thời lượng').textContent.includes('Sẽ đổi'));
        assert.ok(!row('Mô tả').textContent.includes('Sẽ đổi'));
        assert.equal($('#tmdb-duration-block').hidden, true);
        assert.equal($('#tmdb-confirm').textContent, 'Đồng bộ lại');
        await click('#tmdb-confirm');
        assert.deepEqual(body(posts()[0]), {
            tmdb_id: '603', fingerprint: 'f'.repeat(64), movie_id: '12',
            expected_updated_at: '2026-12-01T03:00:00.123456Z', duration_minutes: '',
        });
        await respond({ok: true, outcome: 'unchanged', movie_id: 12});
        assert.match($('#tmdb-message').textContent, /không có thay đổi/);
    }),

    existingShowsEnglishRows: () => scenario(async ({w, open}) => {
        await open(preview({
            existing: existing({title_en: null, overview_en: 'Mô tả EN cũ'}),
            tmdb: tmdb({title_en: '<b>The Matrix</b>', overview_en: null}),
        }));
        const rows = [...w.document.querySelectorAll('#tmdb-preview-rows tr')];
        const row = label => rows.find(node => node.querySelector('th').textContent.startsWith(label));
        assert.ok(row('Tên tiếng Anh').textContent.includes('<b>The Matrix</b>'));
        assert.equal(row('Tên tiếng Anh').querySelector('b'), null);
        assert.ok(row('Tên tiếng Anh').textContent.includes('Sẽ đổi'));
        assert.ok(row('Mô tả tiếng Anh').textContent.includes('Mô tả EN cũ'));
        assert.ok(row('Mô tả tiếng Anh').textContent.includes('giữ giá trị đang có'));
    }),

    archivedCannotSync: () => scenario(async ({$, posts, open, click}) => {
        await open(preview({existing: existing({status: 'archived'})}));
        assert.equal($('#tmdb-confirm').disabled, true);
        assert.match($('#tmdb-preview-warning').textContent, /lưu trữ/);
        await click('#tmdb-confirm');
        assert.equal(posts().length, 0);
    }),

    sameTitleWarns: () => scenario(async ({$, open}) => {
        await open(preview({same_title_movie_id: 5}));
        assert.equal($('#tmdb-preview-warning').hidden, false);
        assert.match($('#tmdb-preview-warning').textContent, /phim #5/);
        assert.equal($('#tmdb-confirm').disabled, false);
    }),

    unsafeImageIsNotRendered: () => scenario(async ({w, open}) => {
        await open(preview({tmdb: tmdb({poster_path: 'javascript:alert(1)', backdrop_path: '//evil.example/x.jpg'})}));
        assert.equal(w.document.querySelectorAll('#tmdb-preview-rows img').length, 0);
    }),

    cancelClosesPreview: () => scenario(async ({$, posts, open, click}) => {
        await open();
        await click('#tmdb-cancel');
        assert.equal($('#tmdb-preview').hidden, true);
        assert.equal(posts().length, 0);
    }),

    changedDataReloadsPreview: () => scenario(async ({$, requests, open, click, respond}) => {
        for (const [error, text] of [['preview_changed', /đã đổi/], ['stale', /đã được sửa/],
            ['already_imported', /vừa được nhập/]]) {
            if (error === 'preview_changed') {
                await open();
            }
            await click('#tmdb-confirm');
            await respond({ok: false, error}, 409);
            assert.equal(requests.at(-1).url, '/api/admin/tmdb/preview?tmdb_id=603', error);
            assert.equal($('#tmdb-confirm').disabled, true, 'Chờ bản xem trước mới.');
            await respond(preview());
            assert.match($('#tmdb-message').textContent, text);
            assert.equal($('#tmdb-confirm').disabled, false);
        }
    }),

    errorCodesHaveTheirOwnMessage: () => scenario(async ({$, respond, search}) => {
        await respond(imported());
        for (const [error, status, text] of [
            ['tmdb_not_configured', 503, /CINEMA_TMDB_READ_TOKEN/], ['tmdb_unauthorized', 502, /API Read Access Token/],
            ['tmdb_rate_limited', 429, /tần suất/], ['tmdb_unavailable', 502, /Không lấy được dữ liệu/],
            ['unauthenticated', 401, /đăng nhập/], ['mã lạ', 500, /thất bại/],
        ]) {
            await search('a');
            await respond({ok: false, error}, status);
            assert.match($('#tmdb-search-status').textContent, text, error);
            assert.equal($('#tmdb-search-submit').disabled, false);
        }
    }),

    lateSearchKeepsImportResult: () => scenario(async ({$, requests, respond, search, click}) => {
        await respond(imported());
        await search('ma');
        await respond(found([result()], 1, 2));
        await click('[data-preview="603"]');
        await respond(preview());
        await click('#tmdb-results-next');
        const slow = requests.at(-1);
        await click('#tmdb-confirm');
        await respond({ok: true, outcome: 'created', movie_id: 40}, 201);
        await respond(found([result()], 2, 2), 200, slow);
        assert.match($('#tmdb-message').textContent, /Đã nhập phim #40/);
        assert.ok($('#tmdb-results-list').textContent.includes('Đã nhập (phim #40)'));
    }),

    lateSearchFailureKeepsUnknownWarning: () => scenario(async ({$, requests, respond, search, click}) => {
        await respond(imported());
        await search('ma');
        await respond(found([result()], 1, 2));
        await click('[data-preview="603"]');
        await respond(preview());
        await click('#tmdb-results-next');
        const slow = requests.at(-1);
        await click('#tmdb-confirm');
        await respond({ok: false, error: 'commit_unknown'}, 503);
        await respond({ok: false, error: 'tmdb_unavailable'}, 502, slow);
        assert.match($('#tmdb-message').textContent, /Chưa rõ/);
        assert.match($('#tmdb-search-status').textContent, /Không lấy được dữ liệu/);
        assert.equal($('#tmdb-results-next').disabled, false);
    }),

    openedPreviewDoesNotHideSearchFailure: () => scenario(async ({$, requests, respond, search, click}) => {
        await respond(imported());
        await search('ma');
        await respond(found([result()], 1, 2));
        await click('#tmdb-results-next');
        const slow = requests.at(-1);
        await click('[data-preview="603"]');
        await respond(preview());
        await respond({ok: false, error: 'tmdb_unavailable'}, 502, slow);
        assert.match($('#tmdb-search-status').textContent, /Không lấy được dữ liệu/);
        assert.equal($('#tmdb-preview').hidden, false);
    }),

    failedSearchKeepsShownQueryAndPages: () => scenario(async ({$, requests, respond, search, click}) => {
        await respond(imported());
        await search('cũ');
        await respond(found([result()], 1, 3));
        await search('mới');
        await respond({ok: false, error: 'tmdb_unavailable'}, 502);
        assert.equal($('#tmdb-results-next').disabled, false);
        assert.equal($('#tmdb-results-page').textContent, 'Trang 1/3');
        await click('#tmdb-results-next');
        assert.equal(requests.at(-1).url, '/api/admin/tmdb/search?q=c%C5%A9&page=2');
    }),

    renamedGenreIsMarked: () => scenario(async ({w, open}) => {
        await open(preview({existing: existing({genres: [{tmdb_id: 28, name: 'Tên cũ'}]})}));
        const row = [...w.document.querySelectorAll('#tmdb-preview-rows tr')]
            .find(node => node.querySelector('th').textContent.startsWith('Thể loại'));
        assert.ok(row.textContent.includes('Sẽ đổi'));
    }),

    fallbackFilledFieldKeepsExistingValue: () => scenario(async ({w, open}) => {
        await open(preview({
            existing: existing({title: 'Tên Việt cũ'}),
            tmdb: tmdb({title: 'English fallback', fallback_fields: ['title']}),
        }));
        const row = [...w.document.querySelectorAll('#tmdb-preview-rows tr')]
            .find(node => node.querySelector('th').textContent.startsWith('Tên phim'));
        assert.ok(!row.textContent.includes('Sẽ đổi'));
    }),

    fallbackFilledFieldOverwritesBlankExistingValue: () => scenario(async ({w, open}) => {
        const titleRow = () => [...w.document.querySelectorAll('#tmdb-preview-rows tr')]
            .find(node => node.querySelector('th').textContent.startsWith('Tên phim'));
        for (const blank of ['   ', '']) {
            await open(preview({
                existing: existing({title: blank}),
                tmdb: tmdb({title: 'English fallback', fallback_fields: ['title']}),
            }));
            assert.ok(titleRow().textContent.includes('Sẽ đổi'), JSON.stringify(blank));
        }
    }),

    englishGenreNameChangeIsMarked: () => scenario(async ({w, open}) => {
        const genreRow = () => [...w.document.querySelectorAll('#tmdb-preview-rows tr')]
            .find(node => node.querySelector('th').textContent.startsWith('Thể loại'));
        await open(preview({
            existing: existing({genres: [{tmdb_id: 28, name: 'Hành động', name_en: 'Action'}]}),
            tmdb: tmdb({genres: [{tmdb_id: 28, name: 'Hành động', name_en: 'Action & Adventure'}]}),
        }));
        assert.ok(genreRow().textContent.includes('Action & Adventure'));
        assert.ok(genreRow().textContent.includes('Sẽ đổi'));

        // TMDB thiếu tên tiếng Anh thì máy chủ giữ tên đang có: không tính là đổi.
        await open(preview({
            existing: existing({genres: [{tmdb_id: 28, name: 'Hành động', name_en: 'Action'}]}),
            tmdb: tmdb({genres: [{tmdb_id: 28, name: 'Hành động', name_en: null}]}),
        }));
        assert.ok(!genreRow().textContent.includes('Sẽ đổi'));
    }),

    unknownOutcomeIsNotResent: () => scenario(async ({$, requests, posts, open, click, respond}) => {
        await open();
        await click('#tmdb-confirm');
        await respond({ok: false, error: 'commit_unknown'}, 503);
        assert.match($('#tmdb-message').textContent, /Chưa rõ/);
        assert.equal($('#tmdb-preview').hidden, true);
        assert.equal(posts().length, 1);
        assert.equal(requests.at(-1).url, '/api/admin/tmdb/imported?page=1');
    }),

    networkFailureOnImportIsUnknown: () => scenario(async ({$, requests, posts, open, click}) => {
        await open();
        await click('#tmdb-confirm');
        requests.at(-1).reject(new Error('offline'));
        await tick();
        await tick();
        assert.match($('#tmdb-message').textContent, /Chưa rõ/);
        assert.equal(posts().length, 1);
    }),

    importedFailureOffersRetry: () => scenario(async ({$, requests, respond, click}) => {
        await respond({ok: false, error: 'service_unavailable'}, 503);
        assert.equal($('#tmdb-imported-retry').hidden, false);
        await click('#tmdb-imported-retry');
        assert.equal(requests.length, 2);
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
