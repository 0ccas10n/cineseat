/** Kiểm hợp đồng trang check-in bằng view thật và fetch điều khiển được. */
import fs from 'node:fs';
import assert from 'node:assert/strict';
import {createRequire} from 'node:module';

const viewPath = new URL('../../resources/views/staff/checkin.blade.php', import.meta.url);
const scriptPath = process.env.STAFF_CHECKIN_JS || new URL('../../public/assets/js/staff-checkin.js', import.meta.url);
const token = 'a'.repeat(43);
const api = '/api/staff/checkins';
const csrf = 'csrf-fixture';
const movieTitle = '<img src=x onerror=alert(1)>';
const ticket = {
    seatCode: 'A1', movieTitle, roomCode: 'P1', startsAtLocal: '20/11/2026 19:00',
    bookingCodeShort: 'abcd1234', checkedInAtLocal: '20/11/2026 18:30',
    windowOpensAtLocal: '20/11/2026 18:00',
};
const outcomes = [
    [200, 'checked_in', 'Check-in thành công', 'success'],
    [409, 'already_checked_in', 'Vé đã check-in lúc 20/11/2026 18:30', 'warning'],
    [409, 'ticket_void', 'Vé đã hủy', 'warning'],
    [404, 'ticket_not_found', 'Không tìm thấy vé', 'danger'],
    [422, 'not_in_window', 'Ngoài giờ check-in', 'warning'],
];

const {JSDOM} = createRequire(import.meta.url)('jsdom');
const html = fs.readFileSync(viewPath, 'utf8').match(/@section\('content'\)([\s\S]*?)@endsection/)[1]
    .replace('{{ $csrf_token }}', csrf)
    .replace('{{ $csrf_header }}', 'X-CSRF-Token');
assert.ok(!/\{\{|\{!!|@\w/.test(html), 'View phải render được trong jsdom.');
const source = fs.existsSync(scriptPath) ? fs.readFileSync(scriptPath, 'utf8') : '';

async function scenario(run) {
    const dom = new JSDOM(html, {url: 'http://localhost/staff/checkin', runScripts: 'outside-only'});
    const w = dom.window;
    const get = id => w.document.getElementById(id);
    const form = get('checkin-form');
    const input = get('checkin-token');
    const result = get('checkin-result');
    const history = get('checkin-history');
    const requests = [];
    const logs = [];
    for (const level of ['log', 'error', 'warn', 'info', 'debug']) {
        w.console[level] = (...args) => logs.push(args.join(' '));
    }
    w.fetch = (url, init) => new Promise((resolve, reject) => requests.push({url, init, resolve, reject}));
    const submit = raw => {
        input.value = raw;
        form.dispatchEvent(new w.Event('submit', {bubbles: true, cancelable: true}));
    };
    const respond = async (status, payload = {}) => {
        requests.at(-1)?.resolve({status, json: async () => payload});
        await new Promise(resolve => setImmediate(resolve));
    };
    try {
        w.eval(source);
        await run({w, input, result, history, requests, logs, submit, respond});
    } finally {
        w.close();
    }
}

const tests = {
    submitPostsTokenInBody: () => scenario(async ({w, input, requests, submit, respond}) => {
        submit(' ' + token + ' ');
        assert.equal(requests.length, 1);
        const [{url, init}] = requests;
        assert.equal(url, api);
        assert.equal(init.method, 'POST');
        assert.equal(init.credentials, 'same-origin');
        assert.equal(init.headers['X-CSRF-Token'], csrf);
        assert.equal(new URLSearchParams(init.body).get('token'), token);
        assert.ok(!url.includes(token));
        assert.equal(input.value, '');
        await respond(200, {result: 'checked_in', ticket});
        assert.equal(w.document.activeElement, input);
    }),
    invalidTokenNoFetch: () => scenario(async ({requests, result, submit}) => {
        for (const bad of ['a'.repeat(42), 'a'.repeat(42) + '+']) {
            submit(bad);
            assert.equal(requests.length, 0);
            assert.match(result.textContent, /Mã vé không hợp lệ/);
        }
    }),
    rendersEachOutcome: () => scenario(async ({result, submit, respond}) => {
        assert.equal(result.getAttribute('aria-live'), 'polite');
        for (const [status, outcome, message, color] of outcomes) {
            submit(token);
            await respond(status, {result: outcome, ticket: status === 404 ? undefined : ticket});
            assert.ok(result.textContent.includes(message), outcome);
            assert.ok(result.classList.contains('alert-' + color), outcome);
            if (outcome === 'checked_in') {
                assert.ok(result.textContent.includes(movieTitle));
                assert.equal(result.querySelector('img'), null);
            }
        }
    }),
    historyKeepsTenWithoutToken: () => scenario(async ({history, submit, respond}) => {
        for (let i = 1; i <= 12; i++) {
            submit(token);
            await respond(200, {result: 'checked_in', ticket: {...ticket, seatCode: 'Ghế #' + i + '!'}});
        }
        assert.equal(history.children.length, 10);
        assert.match(history.firstElementChild.textContent, /Ghế #12!/);
        assert.match(history.lastElementChild.textContent, /Ghế #3!/);
        assert.ok(!history.textContent.includes(token), 'Lịch sử chứa token.');
        assert.equal(history.querySelector('img'), null);
    }),
    noDoubleSubmitAndNoStorage: () => scenario(async ({w, requests, logs, input, submit, respond}) => {
        submit(token);
        assert.equal(input.readOnly, true);
        submit(token);
        assert.equal(requests.length, 1);
        assert.equal(input.value, '');
        await respond(200, {result: 'checked_in', ticket});
        assert.equal(input.readOnly, false);
        assert.equal(w.localStorage.length, 0);
        assert.equal(w.sessionStorage.length, 0);
        assert.ok(!logs.join('\n').includes(token));
    }),
    sessionAndNetworkErrors: () => scenario(async ({w, input, requests, result, submit, respond}) => {
        for (const status of [401, 403]) {
            submit(token);
            await respond(status);
            assert.match(result.textContent, /Vui lòng tải lại trang/);
        }
        submit(token);
        await respond(503);
        assert.match(result.textContent, /Quét lại/);
        submit(token);
        requests.at(-1)?.reject(new Error('Lỗi mạng'));
        await new Promise(resolve => setImmediate(resolve));
        assert.match(result.textContent, /Quét lại/);
        assert.equal(input.value, '');
        assert.equal(w.document.activeElement, input);
    }),
};

let failures = 0;
for (const [name, run] of Object.entries(tests)) {
    try {
        await run();
        console.log('ok ' + name);
    } catch (failure) {
        failures++;
        console.error('FAIL ' + name + ' ' + failure.message);
    }
}
console.log((Object.keys(tests).length - failures) + '/' + Object.keys(tests).length + ' checks passed');
process.exitCode = failures === 0 ? 0 : 1;
