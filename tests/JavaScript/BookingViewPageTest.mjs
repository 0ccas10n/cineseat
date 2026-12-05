/** Kiểm hợp đồng trang xem đơn khách bằng view thật và fetch điều khiển được. */
import fs from 'node:fs';
import {createRequire} from 'node:module';
import {inlineTranslations} from './support/blade-translations.mjs';

const viewPath = new URL('../../resources/views/booking/view.blade.php', import.meta.url);
const scriptPath = process.env.BOOKING_VIEW_JS || new URL('../../public/assets/js/booking-view.js', import.meta.url);
const token = 'a'.repeat(43);
const fragment = '#token=' + token;
const invalidLink = 'Liên kết không hợp lệ hoặc đã hết hạn.';
const expiredSession = 'Phiên làm việc đã hết. Vui lòng mở lại liên kết trong email.';
const movieTitle = '<img src=x onerror=alert(1)>';
const qr = 'data:image/svg+xml;base64,PHN2Zy8+';

const booking = {
    code: 'booking-code',
    statusLabel: 'Đã xác nhận',
    createdAtLocal: '19/11/2026 12:00',
    customerName: 'Khách',
    movieTitle,
    cinemaName: 'Rạp thử',
    roomCode: 'R1',
    startsAtLocal: '20/11/2026 19:00',
    seats: [{seatCode: 'A1', seatType: 'Thường', priceText: '50.000 đ'}],
    concessions: [{name: 'Bắp', quantity: 2, lineTotalText: '40.000 đ'}],
    totalText: '90.000 đ',
    tickets: ['A1', 'A2'].map(seatCode => ({seatCode, stateLabel: 'Chưa sử dụng', qrDataUri: qr})),
};

let checks = 0;
let failures = 0;
function check(name, condition) {
    checks++;
    if (!condition) {
        failures++;
    }
    console.log((condition ? 'ok ' : 'FAIL ') + name);
}

async function flush() {
    for (let i = 0; i < 10; i++) {
        await Promise.resolve();
    }
}

async function main() {
    const {JSDOM} = createRequire(import.meta.url)('jsdom');
    const values = {$view_api: '/api/bookings/view', $csrf_token: 'csrf-fixture', $csrf_header: 'X-CSRF-Token'};
    const section = inlineTranslations(fs.readFileSync(viewPath, 'utf8').match(/@section\('content'\)([\s\S]*?)@endsection/)[1]);
    const html = section.replace(/\{\{ (.+?) \}\}/g, (_, key) => {
        if (!(key in values)) {
            throw Error('Biến view chưa có fixture: ' + key);
        }
        return values[key];
    });
    if (/\{\{|\{!!|@\w/.test(html)) {
        throw Error('View còn cú pháp Blade ngoài biểu thức in.');
    }
    const source = fs.existsSync(scriptPath) ? fs.readFileSync(scriptPath, 'utf8') : '';

    async function scenario(hash, assertions, {replaceStateThrows = false} = {}) {
        const dom = new JSDOM(html, {url: 'http://localhost/bookings/view' + hash, runScripts: 'outside-only'});
        const w = dom.window;
        const order = [];
        const requests = [];
        const logs = [];
        const replace = w.history.replaceState.bind(w.history);
        w.history.replaceState = (...args) => {
            order.push('replaceState');
            if (replaceStateThrows) {
                throw new w.DOMException('Không thể đổi URL trong fixture.', 'SecurityError');
            }
            return replace(...args);
        };
        w.fetch = (url, init) => {
            order.push('fetch');
            return new Promise((resolve, reject) => requests.push({url, init, hash: w.location.hash, resolve, reject}));
        };
        for (const level of ['log', 'error', 'warn', 'info', 'debug']) {
            w.console[level] = (...args) => logs.push(args.join(' '));
        }

        try {
            w.eval(source);
            await flush();
            const $ = id => w.document.getElementById('guest-booking-' + id);
            const respond = async (status, payload = {ok: true, booking}) => {
                requests.at(-1)?.resolve({status, ok: status >= 200 && status < 300, json: async () => payload});
                await flush();
            };
            await assertions({w, order, requests, logs, $, respond});
        } finally {
            w.close();
        }
    }

    await scenario(fragment, async ({w, order, requests, logs, $, respond}) => {
        check('replaceStateBeforeFetch', order.join(',') === 'replaceState,fetch'
            && w.location.pathname === '/bookings/view' && requests[0]?.hash === '' && w.location.hash === '');
        const request = requests[0];
        check('tokenOnlyInPostBody', request?.url === '/api/bookings/view'
            && request.init.method === 'POST' && request.init.credentials === 'same-origin'
            && request.init.headers['X-CSRF-Token'] === 'csrf-fixture'
            && request.init.headers['Content-Type'] === 'application/x-www-form-urlencoded;charset=UTF-8'
            && request.init.body === 'token=' + token);
        await respond(200);
        const images = [...$('detail').querySelectorAll('img')];
        check('rendersBookingSafely', !$('detail').hidden && $('state').hidden
            && $('detail').querySelector('[data-booking-field="movieTitle"]').textContent === movieTitle
            && images.length === 2 && images.every((img, i) => img.getAttribute('src') === qr
                && img.alt.includes(booking.tickets[i].seatCode)));
        check('rendersBookingSummary', $('seats').textContent.includes('A1')
            && $('concessions').textContent.includes('Bắp')
            && $('detail').querySelector('[data-booking-field="totalText"]').textContent === booking.totalText);
        check('noTokenPersistence', w.localStorage.length === 0 && w.sessionStorage.length === 0
            && logs.every(line => !line.includes(token)) && !w.document.body.innerHTML.includes(token));
    });

    await scenario(fragment, ({order, requests, $}) => {
        check('replaceStateFailureStopsRequest', order.join(',') === 'replaceState' && requests.length === 0
            && $('retry').hidden && !$('error').hidden
            && $('error').textContent === 'Vui lòng mở lại liên kết trong email.');
    }, {replaceStateThrows: true});

    for (const hash of ['', '#token=', '#token=abc', '#foo=bar', '#token=' + token + '%0A']) {
        await scenario(hash, ({w, order, requests, $}) => {
            check('missingOrMalformedTokenNoFetch ' + (hash ? 'fragment' : 'empty'), requests.length === 0
                && $('error').textContent === invalidLink && $('retry').hidden && w.location.hash === ''
                && order.join(',') === (hash ? 'replaceState' : ''));
        });
    }

    for (const qrDataUri of ['javascript:alert(1)', 'https://x/q.svg', null]) {
        await scenario(fragment, async ({$, respond}) => {
            const tickets = [{...booking.tickets[0], qrDataUri}];
            await respond(200, {ok: true, booking: {...booking, tickets}});
            check('unsafeOrMissingQr ' + qrDataUri, !$('detail').hidden && $('tickets').querySelector('img') === null
                && $('tickets').textContent.includes('Mã QR tạm thời không hiển thị được'));
        });
    }

    await scenario(fragment, async ({$, respond}) => {
        await respond(404, {ok: false});
        check('notFoundMessage', $('error').textContent === invalidLink && $('retry').hidden && $('detail').hidden);
    });

    for (const status of [401, 403]) {
        await scenario(fragment, async ({$, requests, respond}) => {
            await respond(status, {ok: false});
            $('retry').click();
            check('sessionErrorNoRetry ' + status, $('error').textContent === expiredSession
                && $('retry').hidden && requests.length === 1);
        });
    }

    for (const failure of ['network', '503', 'malformed JSON payload']) {
        await scenario(fragment, async ({$, requests, respond}) => {
            if (failure === 'network') {
                requests[0]?.reject(new TypeError('offline'));
                await flush();
            } else {
                await respond(failure === '503' ? 503 : 200, {ok: true, booking: {}});
            }
            const showRetry = !$('retry').hidden && $('error').textContent !== ''
                && $('error').getAttribute('role') === 'alert';
            $('retry').click();
            $('retry').click();
            check('networkErrorRetryUsesMemoryToken ' + failure, showRetry && requests.length === 2
                && requests[1].hash === '' && requests[1].init.body === 'token=' + token);
            await respond(200);
            check('retryRendersOnce ' + failure, !$('detail').hidden && $('retry').hidden
                && $('tickets').querySelectorAll('img').length === 2);
        });
    }

    console.log((checks - failures) + '/' + checks + ' checks passed');
    process.exitCode = failures ? 1 : 0;
}

main().catch(error => {
    console.error('SETUP ERROR', error);
    process.exitCode = 2;
});
