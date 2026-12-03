/** Kiểm hợp đồng trang "Giá vé" của quản trị bằng view thật và fetch điều khiển được. */
import fs from 'node:fs';
import assert from 'node:assert/strict';
import {createRequire} from 'node:module';

const viewPath = new URL('../../resources/views/admin/price-rules/index.blade.php', import.meta.url);
const scriptPath = process.env.ADMIN_PRICE_RULES_JS
    || new URL('../../public/assets/js/admin-price-rules.js', import.meta.url);
const csrf = 'csrf-fixture';
const evil = '<img src=x onerror=alert(1)>';

const {JSDOM} = createRequire(import.meta.url)('jsdom');
const view = fs.existsSync(viewPath) ? fs.readFileSync(viewPath, 'utf8') : '';
const html = (view.match(/@section\('content'\)([\s\S]*?)@endsection/)?.[1] ?? '')
    .replace('{{ $csrf_token }}', csrf)
    .replace('{{ $csrf_header }}', 'X-CSRF-Token');
assert.ok(html !== '' && !/\{\{|\{!!|@\w+\(/.test(html), 'View phải render được trong jsdom.');
const source = fs.existsSync(scriptPath) ? fs.readFileSync(scriptPath, 'utf8') : '';

const rule = (extra = {}) => ({
    id: 5, seat_type: {id: 2, name: evil}, format: '2D', valid_from: '2026-12-31T17:00:00.000000Z', valid_until: null,
    weekday_mask: 65, local_start_time: '18:00', local_end_time: '22:00', price_vnd: 120000, priority: 1,
    is_active: true, ...extra,
});
const listing = (items = [rule()], extra = {}) => ({
    ok: true,
    cinemas: [{id: 1, name: 'Rạp A', timezone: 'Asia/Ho_Chi_Minh'}, {id: 3, name: evil, timezone: 'UTC'}],
    cinema_id: 1,
    seat_types: [{id: 2, name: 'Thường'}, {id: 4, name: 'VIP'}],
    formats: ['2D', '3D'],
    items,
    pagination: {page: 1, per_page: 20, has_more: false},
    ...extra,
});

const tick = () => new Promise(resolve => setImmediate(resolve));

async function scenario(run) {
    const dom = new JSDOM(html, {url: 'http://localhost/admin/price-rules', runScripts: 'outside-only'});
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
    const fill = values => Object.entries(values).forEach(([name, value]) => {
        $(`#price-form [name="${name}"]`).value = value;
    });
    const day = value => {
        $(`#price-weekdays input[value="${value}"]`).checked = true;
    };
    const submit = async () => {
        const event = new w.Event('submit', {bubbles: true, cancelable: true});
        $('#price-form').dispatchEvent(event);
        assert.ok(event.defaultPrevented, 'Form không được tải lại trang.');
        await tick();
    };
    const posts = () => requests.filter(request => request.init.method === 'POST');
    const body = request => Object.fromEntries(new URLSearchParams(request.init.body));
    try {
        w.eval(source);
        await tick();
        await run({w, $, requests, posts, body, respond, click, fill, day, submit});
    } finally {
        w.close();
    }
}

/** Không rõ đã lưu chưa: nhắc kiểm danh sách và đọc lại. */
const unknown = finish => scenario(async context => {
    const {$, requests, respond, fill, submit} = context;
    await respond(listing());
    fill({format: '2D', price_vnd: '90000'});
    await submit();
    const sent = requests.length;
    await finish(context);
    assert.match($('#price-message').textContent, /Không rõ/);
    assert.ok(requests.slice(sent).some(request => request.url.startsWith('/api/admin/price-rules?')));
});

const tests = {
    listShowsRulesInCinemaTime: () => scenario(async ({w, $, requests, respond}) => {
        assert.equal(requests[0].url, '/api/admin/price-rules?page=1');
        assert.equal($('#price-submit').disabled, true);
        await respond(listing([rule(), rule({id: 6, weekday_mask: null, local_start_time: null,
            local_end_time: null, valid_from: null, is_active: false})]));
        const [first, second] = w.document.querySelectorAll('#price-list tr');
        // 31/12 17:00 UTC là 00:00 01/01/2027 giờ Việt Nam.
        for (const text of [evil, '2D', '120.000', '00:00', '1/1/27', 'T2, CN', '18:00–22:00', 'Đang áp dụng']) {
            assert.ok(first.textContent.includes(text), 'Thiếu ' + text + ' trong ' + first.textContent);
        }
        for (const text of ['Không giới hạn', 'Mọi ngày', 'Cả ngày', 'Đã ngừng']) {
            assert.ok(second.textContent.includes(text), text);
        }
        assert.equal(first.querySelectorAll('button[data-stop="5"]').length, 1);
        assert.equal(second.querySelectorAll('button').length, 0);
        assert.equal(w.document.querySelectorAll('img').length, 0);
        assert.equal($('#price-cinema').options[1].textContent, evil);
        assert.deepEqual([...$('#price-seat-type').options].map(option => option.value), ['2', '4']);
        assert.equal(w.document.querySelectorAll('#price-formats option').length, 2);
        assert.equal($('#price-submit').disabled, false);
    }),

    createSendsFieldsAndWeekdayMask: () => scenario(async ({$, posts, body, requests, respond, fill, day, submit}) => {
        await respond(listing());
        $('#price-seat-type').value = '4';
        fill({format: '3D', price_vnd: '150000', priority: '2', valid_from: '2027-01-01T00:00',
            local_start_time: '22:00', local_end_time: '02:00'});
        day(1);
        day(64);
        await submit();
        const [request] = posts();
        assert.equal(request.url, '/api/admin/price-rules');
        assert.equal(request.init.headers['X-CSRF-Token'], csrf);
        assert.deepEqual(body(request), {
            cinema_id: '1', seat_type_id: '4', format: '3D', price_vnd: '150000', priority: '2',
            valid_from: '2027-01-01T00:00', valid_until: '', weekday_mask: '65', local_start_time: '22:00',
            local_end_time: '02:00',
        });
        await respond({ok: true, outcome: 'created', rule_id: 9}, 201);
        assert.match($('#price-message').textContent, /Đã tạo/);
        assert.equal(requests.at(-1).url, '/api/admin/price-rules?cinema_id=1&page=1');
        await respond(listing());
        assert.equal($('#price-seat-type').value, '4', 'Giữ lựa chọn sau khi tải lại.');
    }),

    createFormLivesInDrawer: () => scenario(async ({$, respond, click, fill, submit}) => {
        assert.ok($('#price-drawer').hasAttribute('data-drawer'));
        assert.equal($('#price-drawer').hidden, true);
        await respond(listing());
        await click('#price-new');
        assert.equal($('#price-drawer').hidden, false);
        assert.deepEqual([...$('#price-form').querySelectorAll('fieldset.cb-field-group > legend')]
            .map(node => node.textContent.trim()), ['Áp dụng cho', 'Giá và ưu tiên', 'Thời gian hiệu lực']);
        await click('#price-form-close');
        assert.equal($('#price-drawer').hidden, true);
        await click('#price-new');
        fill({format: '2D', price_vnd: '90000'});
        await submit();
        await respond({ok: false, error: 'price_rule_overlap'}, 409);
        assert.equal($('#price-drawer').hidden, false, 'Lỗi giữ drawer mở.');
        await submit();
        await respond({ok: true, outcome: 'created', rule_id: 9}, 201);
        assert.equal($('#price-drawer').hidden, true, 'Tạo xong đóng drawer để thấy thông báo.');
        assert.ok($('#price-confirm-no').hasAttribute('data-confirm-no'));
        assert.equal($('#price-confirm').getAttribute('role'), 'alertdialog');
    }),

    noWeekdayMeansEveryDayAndBadNumberBlocked: () => scenario(async ({$, posts, body, respond, fill, submit}) => {
        await respond(listing());
        fill({format: '2D', price_vnd: '90.000'});
        await submit();
        assert.equal(posts().length, 0);
        assert.match($('#price-form-error').textContent, /chữ số/);
        fill({price_vnd: '90000', priority: ''});
        await submit();
        assert.equal(posts().length, 0);
        fill({priority: '0'});
        await submit();
        assert.equal(body(posts()[0]).weekday_mask, '');
    }),

    overlapExplainedAndFormKept: () => scenario(async ({$, requests, respond, fill, submit}) => {
        await respond(listing());
        fill({format: '2D', price_vnd: '90000'});
        await submit();
        const sent = requests.length;
        await respond({ok: false, error: 'price_rule_overlap'}, 409);
        assert.match($('#price-form-error').textContent, /chồng/);
        assert.equal($('#price-vnd').value, '90000');
        assert.equal($('#price-submit').disabled, false);
        assert.equal(requests.length, sent);
    }),

    doubleSubmitSendsOnce: () => scenario(async ({posts, respond, fill, submit}) => {
        await respond(listing());
        fill({format: '2D', price_vnd: '90000'});
        await submit();
        await submit();
        assert.equal(posts().length, 1);
    }),

    commitUnknownAsksToCheck: () => unknown(({respond}) => respond({ok: false, error: 'commit_unknown'}, 503)),

    networkErrorAsksToCheck: () => unknown(async ({requests}) => {
        requests.at(-1).reject(new Error('offline'));
        await tick();
        await tick();
    }),

    stopNeedsConfirmation: () => scenario(async ({$, posts, body, respond, click}) => {
        await respond(listing());
        await click('[data-stop="5"]');
        assert.equal(posts().length, 0);
        assert.equal($('#price-confirm').hidden, false);
        assert.match($('#price-confirm-text').textContent, /120\.000/);
        await click('#price-confirm-no');
        assert.equal($('#price-confirm').hidden, true);
        await click('[data-stop="5"]');
        await click('#price-confirm-yes');
        await click('#price-confirm-yes');
        assert.equal(posts().length, 1);
        assert.equal(posts()[0].url, '/api/admin/price-rules/deactivate');
        assert.deepEqual(body(posts()[0]), {rule_id: '5'});
        await respond({ok: true, outcome: 'deactivated'});
        assert.equal($('#price-confirm').hidden, true);
        assert.match($('#price-message').textContent, /Đã ngừng/);
    }),

    changingCinemaReloadsAndDropsConfirmation: () => scenario(async ({w, $, requests, respond, click}) => {
        await respond(listing());
        await click('[data-stop="5"]');
        $('#price-cinema').value = '3';
        $('#price-cinema').dispatchEvent(new w.Event('change', {bubbles: true}));
        await tick();
        assert.equal(requests.at(-1).url, '/api/admin/price-rules?cinema_id=3&page=1');
        assert.equal($('#price-confirm').hidden, true);
        assert.equal(w.document.querySelectorAll('#price-list tr').length, 0, 'Không giữ giá của rạp trước.');
        assert.equal($('#price-submit').disabled, true, 'Chưa tải xong thì chưa tạo được.');
    }),

    failureOffersRetryAndDeniedExplains: () => scenario(async ({$, requests, respond, click}) => {
        await respond({ok: false, error: 'service_unavailable'}, 503);
        assert.equal($('#price-retry').hidden, false);
        await click('#price-retry');
        assert.equal(requests.length, 2);
        await respond({ok: false, error: 'forbidden'}, 403);
        assert.match($('#price-status').textContent, /không có quyền/);
        assert.equal($('#price-submit').disabled, true);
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
