/** Kiểm hợp đồng trang "Thanh toán" của quản trị bằng view thật và fetch điều khiển được. */
import fs from 'node:fs';
import assert from 'node:assert/strict';
import {createRequire} from 'node:module';

const viewPath = new URL('../../resources/views/admin/payments/index.blade.php', import.meta.url);
const scriptPath = process.env.ADMIN_PAYMENTS_JS || new URL('../../public/assets/js/admin-payments.js', import.meta.url);
const csrf = 'csrf-fixture';
const evil = '<img src=x onerror=alert(1)><script>alert(2)</script>';
const code = 'BK-ABC123';

const {JSDOM} = createRequire(import.meta.url)('jsdom');
const view = fs.existsSync(viewPath) ? fs.readFileSync(viewPath, 'utf8') : '';
const html = (view.match(/@section\('content'\)([\s\S]*?)@endsection/)?.[1] ?? '')
    .replace('{{ $csrf_token }}', csrf)
    .replace('{{ $csrf_header }}', 'X-CSRF-Token');
assert.ok(!/\{\{|\{!!|@\w/.test(html), 'View phải render được trong jsdom.');
const source = fs.existsSync(scriptPath) ? fs.readFileSync(scriptPath, 'utf8') : '';

const listItem = {
    attempt_id: 7, booking_code: code, provider: 'payos', amount_vnd: 75000, captured_amount_vnd: 75000,
    status: 'succeeded', reconciliation_state: 'manual_review', review_reasons: ['late_capture'],
    created_at: '2026-11-30T03:00:00.000000Z',
};
const listing = (items = [listItem], extra = {}) => ({
    ok: true, items, pagination: {page: 1, per_page: 20, has_more: false},
    counts: {review: 3, manual: 2, skipped: 1}, ...extra,
});
const refund = (extra = {}) => ({
    id: 31, code: 'RF-1', review_id: 11, amount_vnd: 75000, status: 'requested', version: 4, reason: evil,
    provider_refund_id: null, evidence_reference: evil, actions: ['approve', 'cancel'],
    provider_refunded_at: null, created_at: '2026-11-30T03:00:00.000000Z', ...extra,
});
const detail = (extra = {}) => ({
    ok: true,
    attempt: {
        id: 7, payment_code: 'PM-1', provider: 'payos', merchant_ref: '123', gateway_transaction_id: null,
        amount_vnd: 75000, captured_amount_vnd: 75000, status: 'succeeded', reconciliation_state: 'manual_review',
        provider_paid_at: null, captured_observed_at: null, last_queried_at: null, next_reconcile_at: null,
        created_at: '2026-11-30T03:00:00.000000Z',
    },
    booking: {
        code, status: 'cancelled', total_vnd: 75000, customer_name: evil, customer_email: 'a@example.com',
        customer_phone: null, winning: false, expires_at: '2026-11-30T03:15:00.000000Z',
    },
    reviews: [{
        id: 11, reason: 'late_capture', status: 'open', resolution_code: null, action_reference: null, notes: evil,
        actions: ['investigate'], resolution_codes: [], resolved_at: null, created_at: '2026-11-30T03:00:00.000000Z',
    }],
    refunds: [refund()],
    notifications: [{
        id: 51, source: 'ipn', result_code: 'late_capture', observed_amount_vnd: 75000, signature_valid: true,
        received_at: '2026-11-30T03:00:00.000000Z',
    }],
    audit: [{
        action: 'refund.requested', entity_type: 'refund', entity_id: 31, actor_kind: 'system', actor_user_id: null,
        after: {reason: evil}, created_at: '2026-11-30T03:00:00.000000Z',
    }],
    latest_notification_id: 51,
    busy: false,
    actions: ['record_external'],
    refund_remaining_vnd: 60000,
    ...extra,
});

const tick = () => new Promise(resolve => setImmediate(resolve));

async function scenario(run, query = '') {
    const dom = new JSDOM(html, {url: 'http://localhost/admin/payments' + query, runScripts: 'outside-only'});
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
    const fill = (name, value) => {
        const field = $(`#payment-action [name="${name}"]`);
        assert.ok(field, 'Thiếu trường ' + name);
        field.value = value;
        field.dispatchEvent(new w.Event('input', {bubbles: true}));
        field.dispatchEvent(new w.Event('change', {bubbles: true}));
    };
    const submit = async () => {
        $('#payment-action').dispatchEvent(new w.Event('submit', {bubbles: true, cancelable: true}));
        await tick();
    };
    const posts = () => requests.filter(request => request.init.method === 'POST');
    const open = async (payload = detail()) => {
        await respond(listing());
        await click('[data-open="7"]');
        await respond(payload);
    };
    try {
        w.eval(source);
        await tick();
        await run({w, $, requests, posts, respond, click, fill, submit, open});
    } finally {
        w.close();
    }
}

/** Không rõ đã lưu chưa: đóng form, nhắc kiểm, đọc lại chi tiết. */
const unknownOutcome = finish => scenario(async context => {
    const {$, requests, click, submit, open} = context;
    await open();
    await click('[data-action="approve"]');
    await submit();
    const sent = requests.length;
    await finish(context);
    assert.match($('#payments-message').textContent, /Không rõ/);
    assert.equal($('#payment-action').hidden, true);
    assert.ok(requests.slice(sent).some(request => request.url.includes('detail?attempt_id=7')));
});

const actionButtons = w => [...w.document.querySelectorAll('#payment-detail [data-action]')]
    .map(button => button.dataset.action + ':' + button.dataset.target).sort();

const tests = {
    linkFromBookingOpensAttempt: () => scenario(async ({$, requests, respond}) => {
        assert.deepEqual(requests.map(request => request.url), [
            '/api/admin/payments?group=review&page=1', '/api/admin/payments/detail?attempt_id=7',
        ]);
        await respond(detail(), 200, requests[1]);
        assert.equal($('#payment-detail').hidden, false);
    }, '?attempt_id=7'),

    badAttemptQueryIgnored: async () => {
        for (const query of ['?attempt_id=abc', '?attempt_id=0', '?attempt_id=7%26group%3Dx', '?attempt_id=']) {
            await scenario(async ({requests}) => {
                assert.equal(requests.length, 1, query);
            }, query);
        }
    },

    tabsLoadGroupsAndCounts: () => scenario(async ({w, $, requests, respond, click}) => {
        assert.equal(requests[0].url, '/api/admin/payments?group=review&page=1');
        await respond(listing([listItem], {pagination: {page: 1, per_page: 20, has_more: true}}));
        assert.deepEqual([...w.document.querySelectorAll('[data-group] .badge')].map(node => node.textContent),
            ['3', '2', '1']);
        const row = $('#payments-list tr');
        for (const text of [code, 'payos', '75.000']) {
            assert.ok(row.textContent.includes(text), text);
        }
        assert.equal($('#payments-prev').disabled, true);
        assert.equal($('#payments-next').disabled, false);
        await click('#payments-next');
        assert.equal(requests.at(-1).url, '/api/admin/payments?group=review&page=2');
        await respond(listing([], {pagination: {page: 2, per_page: 20, has_more: false}}));
        await click('[data-group="skipped"]');
        assert.equal(requests.at(-1).url, '/api/admin/payments?group=skipped&page=1');
        assert.equal($('[data-group="skipped"]').getAttribute('aria-pressed'), 'true');
        await respond(listing([]));
        assert.match($('#payments-status').textContent, /Không có/);
    }),
    listRowHasBadgeAndSortValues: () => scenario(async ({w, $, respond}) => {
        await respond(listing([listItem, {...listItem, attempt_id: 8, status: 'pending'},
            {...listItem, attempt_id: 9, status: 'failed'}, {...listItem, attempt_id: 10, status: 'odd'}]));
        const rows = [...$('#payments-list').rows];
        assert.deepEqual(rows.map(row => row.cells[4].querySelector('.cb-badge').className),
            ['cb-badge cb-badge-success', 'cb-badge cb-badge-warning', 'cb-badge cb-badge-danger',
                'cb-badge cb-badge-neutral']);
        assert.match(rows[0].cells[4].textContent, /Đã thu.*Chờ người xử lý/);
        assert.deepEqual([2, 3, 6].map(index => rows[0].cells[index].dataset.sortValue),
            ['75000', '75000', '2026-11-30T03:00:00.000000Z']);
        assert.deepEqual([...w.document.querySelectorAll('#admin-payments thead th[data-sort]')]
            .map(head => head.dataset.sort), ['text', 'number', 'number', 'date']);
    }),

    detailIsDrawerHoldingActionForm: () => scenario(async ({$, click, open, respond}) => {
        await open();
        assert.ok($('#payment-detail').hasAttribute('data-drawer'));
        assert.ok($('#payment-detail #payment-action'), 'Form thao tác nằm trong drawer.');
        assert.ok($('#payment-action-cancel').hasAttribute('data-confirm-no'));
        await click('#payment-detail [data-action]');
        assert.equal($('#payment-action').hidden, false);
        await click('#payment-detail [data-drawer-close]');
        assert.equal($('#payment-detail').hidden, true);
        assert.equal($('#payment-action').hidden, true, 'Đóng drawer thì bỏ form đang mở.');
        await click('[data-open="7"]');
        await click('#payment-detail [data-drawer-close]');
        await respond(detail());
        assert.equal($('#payment-detail').hidden, true, 'Chi tiết về sau khi đã đóng không mở lại drawer.');
    }),

    staleListResponseIgnored: () => scenario(async ({$, requests, respond, click}) => {
        await click('[data-group="manual"]');
        await respond(listing([{...listItem, booking_code: 'BK-MOI'}]), 200, requests[1]);
        await respond(listing([{...listItem, booking_code: 'BK-CU'}]), 200, requests[0]);
        assert.ok($('#payments-list').textContent.includes('BK-MOI'));
        assert.ok(!$('#payments-list').textContent.includes('BK-CU'));
    }),
    showsOnlyAllowedActions: () => scenario(async ({w, requests, open}) => {
        await open(detail({
            actions: ['requeue', 'record_capture'],
            reviews: [{...detail().reviews[0], actions: [], resolution_codes: ['no_extra_funds']}],
            refunds: [refund({actions: ['mark_processing']}), refund({id: 32, status: 'succeeded', actions: []})],
        }));
        assert.equal(requests.at(-1).url, '/api/admin/payments/detail?attempt_id=7');
        assert.deepEqual(actionButtons(w),
            ['mark_processing:31', 'record_capture:7', 'requeue:7', 'resolve:11']);
    }),
    htmlFromServerShownAsText: () => scenario(async ({w, $, open}) => {
        await open();
        const panel = $('#payment-detail');
        assert.equal(panel.hidden, false);
        assert.ok(panel.textContent.includes(evil));
        assert.equal(panel.querySelector('img, script'), null);
        assert.equal(w.document.querySelectorAll('script:not([src])').length, 0);
    }),
    moneyActionNeedsConfirmationWithAmountAndCode: () => scenario(async ({$, posts, click, submit, respond, open}) => {
        await open();
        await click('[data-action="approve"][data-target="31"]');
        assert.equal(posts().length, 0, 'Bấm nút chỉ mở bước xác nhận.');
        const form = $('#payment-action');
        assert.equal(form.hidden, false);
        const summary = $('#payment-action-summary').textContent;
        for (const text of [code, '75.000', 'thất bại', 'số đã chuyển']) {
            assert.ok(summary.includes(text), text);
        }
        await submit();
        const [{url, init}] = posts();
        assert.equal(url, '/api/admin/refunds/approve');
        assert.equal(init.headers['X-CSRF-Token'], csrf);
        assert.equal(init.credentials, 'same-origin');
        assert.deepEqual(Object.fromEntries(new URLSearchParams(init.body)), {refund_id: '31', version: '4'});
        await respond({ok: true});
        assert.match($('#payments-message').textContent, /Đã/);
        assert.equal(form.hidden, true);
    }),
    doubleSubmitSendsOnce: () => scenario(async ({w, $, posts, requests, click, submit, respond, open}) => {
        await open();
        await click('[data-action="approve"]');
        await submit();
        await submit();
        assert.equal(posts().length, 1);
        assert.equal($('#payment-action-submit').disabled, true);
        assert.ok([...w.document.querySelectorAll('#payment-detail [data-action]')].every(button => button.disabled));
        await respond({ok: true});
        // Ghi xong tải lại cả danh sách và chi tiết.
        const reloaded = requests.slice(-2).map(request => request.url).sort();
        assert.deepEqual(reloaded,
            ['/api/admin/payments/detail?attempt_id=7', '/api/admin/payments?group=review&page=1']);
    }),
    conflictReloadsDetailAndExplains: () => scenario(async ({$, requests, click, submit, respond, open}) => {
        await open();
        await click('[data-action="approve"]');
        await submit();
        await respond({ok: false, error: 'stale_version'}, 409);
        assert.ok(requests.some((request, index) => index > 2 && request.url.includes('detail?attempt_id=7')));
        assert.match($('#payments-message').textContent, /đã thay đổi/);
        assert.equal($('#payment-action').hidden, true, 'Form giữ version cũ phải đóng.');
    }),
    commitUnknownAsksToCheck: () => unknownOutcome(({respond}) => respond({ok: false, error: 'commit_unknown'}, 503)),
    networkErrorAsksToCheck: () => unknownOutcome(async ({requests}) => {
        requests.at(-1).reject(new Error('offline'));
        await tick();
        await tick();
    }),
    invalidInputKeepsForm: () => scenario(async ({$, requests, click, fill, submit, respond, open}) => {
        await open();
        await click('[data-action="cancel"]');
        fill('reason', 'x');
        await submit();
        const before = requests.length;
        await respond({ok: false, error: 'invalid_input'}, 400);
        assert.equal($('#payment-action').hidden, false);
        assert.equal($('#payment-action [name="reason"]').value, 'x');
        assert.match($('#payment-action-error').textContent, /không hợp lệ/);
        assert.equal(requests.length, before);
        assert.equal($('#payment-action-submit').disabled, false);
    }),
    externalRefundConvertsTimeAndShowsAmount: () => scenario(async ({$, posts, click, fill, submit, open}) => {
        await open();
        await click('[data-action="record_external"]');
        assert.match($('#payment-action').textContent, /số tài khoản/);
        fill('amount_vnd', '25.000');
        fill('provider_refund_id', 'FT1');
        fill('evidence_reference', 'sao kê');
        fill('refunded_at', '2026-11-30T10:00');
        await submit();
        assert.equal(posts().length, 0, 'Số tiền sai dạng không gửi.');
        fill('amount_vnd', '25000');
        assert.ok($('#payment-action-summary').textContent.includes('25.000'));
        fill('refunded_at', '');
        await submit();
        assert.equal(posts().length, 0, 'Thiếu giờ không gửi.');
        fill('refunded_at', '2026-11-30T10:00');
        await submit();
        assert.deepEqual(Object.fromEntries(new URLSearchParams(posts()[0].init.body)), {
            attempt_id: '7', amount_vnd: '25000', provider_refund_id: 'FT1', evidence_reference: 'sao kê',
            refunded_at: '2026-11-30T03:00:00.000Z',
        });
        assert.equal(posts()[0].url, '/api/admin/refunds/record-external');
    }),
    resultOutcomesFollowStatus: () => scenario(async ({$, posts, click, fill, submit, respond, open}) => {
        const processing = detail({refunds: [refund({status: 'processing', actions: ['record_result']})]});
        await open(processing);
        await click('[data-action="record_result"]');
        const options = () => [...$('#payment-action [name="outcome"]').options].map(option => option.value);
        assert.deepEqual(options(), ['', 'succeeded', 'unknown', 'failed']);
        await submit();
        assert.equal(posts().length, 0, 'Phải chọn kết quả.');
        fill('outcome', 'failed');
        fill('evidence_reference', 'ngân hàng trả lại');
        await submit();
        assert.equal(posts().length, 0, 'Thất bại phải nêu số đã chuyển, kể cả 0.');
        assert.match($('#payment-action-error').textContent, /đã chuyển/);
        fill('transferred_vnd', '0');
        await submit();
        assert.deepEqual(Object.fromEntries(new URLSearchParams(posts()[0].init.body)), {
            refund_id: '31', version: '4', outcome: 'failed', transferred_vnd: '0', provider_refund_id: '',
            evidence_reference: 'ngân hàng trả lại', refunded_at: '',
        });
        await respond({ok: false, error: 'invalid_state'}, 409);
    }),
    partialTransferNeedsProofAndShowsAmount: () => scenario(async ({$, posts, click, fill, submit, open}) => {
        await open(detail({refunds: [refund({status: 'processing', actions: ['record_result']})]}));
        await click('[data-action="record_result"]');
        fill('outcome', 'failed');
        fill('transferred_vnd', '40000');
        assert.ok($('#payment-action-summary').textContent.includes('40.000'));
        fill('evidence_reference', 'chuyển thiếu');
        await submit();
        assert.equal(posts().length, 0, 'Đã chuyển tiền thì cần mã giao dịch và giờ.');
        fill('provider_refund_id', 'PART-3');
        fill('refunded_at', '2026-11-30T10:00');
        await submit();
        assert.deepEqual(Object.fromEntries(new URLSearchParams(posts()[0].init.body)), {
            refund_id: '31', version: '4', outcome: 'failed', transferred_vnd: '40000',
            provider_refund_id: 'PART-3', evidence_reference: 'chuyển thiếu', refunded_at: '2026-11-30T03:00:00.000Z',
        });
    }),
    proofWithoutAmountBlocked: () => scenario(async ({$, posts, click, fill, submit, open}) => {
        await open(detail({refunds: [refund({status: 'processing', actions: ['record_result']})]}));
        await click('[data-action="record_result"]');
        for (const [outcome, moved] of [['failed', '0'], ['unknown', '']]) {
            fill('outcome', outcome);
            fill('transferred_vnd', moved);
            fill('provider_refund_id', 'P-5');
            fill('evidence_reference', 'sao kê');
            fill('refunded_at', '');
            await submit();
            assert.equal(posts().length, 0, outcome);
            assert.match($('#payment-action-error').textContent, /đã chuyển/);
            fill('provider_refund_id', '');
            fill('refunded_at', '2026-11-30T10:00');
            await submit();
            assert.equal(posts().length, 0, outcome);
        }
        fill('outcome', 'failed');
        fill('transferred_vnd', '0');
        fill('refunded_at', '');
        await submit();
        assert.equal(posts().length, 1);
    }),
    transferredAmountBlocksOtherOutcome: () => scenario(async ({$, posts, click, fill, submit, open}) => {
        await open(detail({refunds: [refund({status: 'processing', actions: ['record_result']})]}));
        await click('[data-action="record_result"]');
        fill('outcome', 'failed');
        fill('transferred_vnd', '40000');
        fill('provider_refund_id', 'P-4');
        fill('evidence_reference', 'sao kê');
        fill('refunded_at', '2026-11-30T10:00');
        fill('outcome', 'succeeded');
        await submit();
        assert.equal(posts().length, 0);
        assert.match($('#payment-action-error').textContent, /Thất bại/);
        fill('transferred_vnd', '');
        await submit();
        assert.equal(new URLSearchParams(posts()[0].init.body).get('transferred_vnd'), '');
    }),
    onlyExecutorFailureExplained: () => scenario(async ({$, click, fill, submit, respond, open}) => {
        await open(detail({refunds: [refund({status: 'processing', actions: ['record_result']})]}));
        await click('[data-action="record_result"]');
        assert.match($('#payment-action-summary').textContent, /Chỉ người đã bấm "Bắt đầu chuyển tiền"/);
        fill('outcome', 'failed');
        fill('transferred_vnd', '0');
        fill('evidence_reference', 'x');
        await submit();
        await respond({ok: false, error: 'not_executor'}, 409);
        assert.match($('#payments-message').textContent, /Chỉ người đã bấm "Bắt đầu chuyển tiền"/);
    }),
    unknownRefundCannotStayUnknown: () => scenario(async ({$, click, open}) => {
        await open(detail({refunds: [refund({status: 'unknown', actions: ['record_result']})]}));
        await click('[data-action="record_result"]');
        assert.deepEqual([...$('#payment-action [name="outcome"]').options].map(option => option.value),
            ['', 'succeeded', 'failed']);
    }),
    resolveSendsSeenNotification: () => scenario(async ({$, posts, click, fill, submit, open}) => {
        await open(detail({
            reviews: [{...detail().reviews[0], resolution_codes: ['no_extra_funds', 'extra_funds_returned_externally']}],
        }));
        await click('[data-action="resolve"]');
        assert.deepEqual([...$('#payment-action [name="resolution_code"]').options].map(option => option.value),
            ['', 'no_extra_funds', 'extra_funds_returned_externally']);
        fill('resolution_code', 'no_extra_funds');
        fill('reference', 'SK-1');
        await submit();
        assert.deepEqual(Object.fromEntries(new URLSearchParams(posts()[0].init.body)), {
            review_id: '11', latest_notification_id: '51', resolution_code: 'no_extra_funds', reference: 'SK-1',
        });
    }),
    transferOnlyAfterRecorded: () => scenario(async ({$, click, submit, respond, open}) => {
        await open(detail({refunds: [refund({status: 'approved', actions: ['mark_processing']})]}));
        await click('[data-action="mark_processing"]');
        assert.match($('#payment-action-summary').textContent, /Chỉ chuyển tiền sau khi/);
        assert.doesNotMatch($('#payments-message').textContent, /Bây giờ mới chuyển/);
        await submit();
        await respond({ok: true});
        const text = $('#payments-message').textContent;
        for (const part of ['Bây giờ mới chuyển', '75.000', code]) {
            assert.ok(text.includes(part), part);
        }
    }),
    rejectedTransferStartSaysNotToTransfer: () => scenario(async ({$, click, submit, respond, open}) => {
        await open(detail({refunds: [refund({status: 'approved', actions: ['mark_processing']})]}));
        await click('[data-action="mark_processing"]');
        await submit();
        await respond({ok: false, error: 'stale_version'}, 409);
        const text = $('#payments-message').textContent;
        assert.ok(text.includes('không chuyển tiền') && text.includes(code), text);
    }),
    switchingAttemptHidesOldActions: () => scenario(async ({w, $, requests, posts, click, submit, respond}) => {
        await respond(listing([listItem, {...listItem, attempt_id: 8, booking_code: 'BK-B'}]));
        await click('[data-open="7"]');
        await respond(detail());
        await click('[data-action="approve"]');
        await click('[data-open="8"]');
        assert.equal($('#payment-detail').hidden, true);
        assert.deepEqual(actionButtons(w), []);
        assert.equal($('#payment-action').hidden, true);
        await submit();
        assert.equal(posts().length, 0);
        assert.equal(requests.at(-1).url, '/api/admin/payments/detail?attempt_id=8');
    }),
    requestShowsAmountThatWillBeCreated: () => scenario(async ({$, posts, click, fill, submit, open}) => {
        await open(detail({actions: ['request_refund', 'record_external'], refunds: []}));
        await click('[data-action="request_refund"]');
        const summary = $('#payment-action-summary').textContent;
        assert.ok(summary.includes('60.000') && summary.includes(code), summary);
        await click('[data-action="record_external"]');
        assert.ok($('#payment-action-summary').textContent.includes('còn được hoàn 60.000'));
        await click('[data-action="request_refund"]');
        fill('reason', 'x');
        await submit();
        assert.deepEqual(Object.fromEntries(new URLSearchParams(posts()[0].init.body)),
            {attempt_id: '7', expected_amount_vnd: '60000', reason: 'x'});
    }),
    duplicateReferenceExplained: () => scenario(async ({$, click, fill, submit, respond, open}) => {
        await open(detail({actions: ['record_capture']}));
        await click('[data-action="record_capture"]');
        fill('amount_vnd', '75000');
        fill('reference', 'SK');
        fill('paid_at', '2026-11-30T10:00');
        await submit();
        await respond({ok: false, error: 'duplicate_reference'}, 409);
        assert.match($('#payments-message').textContent, /đã dùng để ghi khoản thu/);
    }),
    busyAttemptExplained: () => scenario(async ({w, $, open}) => {
        await open(detail({busy: true, actions: [], refunds: [], reviews: []}));
        assert.match($('#payment-detail').textContent, /đang được hỏi cổng/);
        assert.deepEqual(actionButtons(w), []);
    }),
    deniedAndMissingDetail: () => scenario(async ({$, respond, click}) => {
        await respond({ok: false, error: 'forbidden'}, 403);
        assert.match($('#payments-status').textContent, /tải lại trang/i);
        await click('#payments-retry');
        await respond(listing());
        await click('[data-open="7"]');
        await respond({ok: false, error: 'attempt_not_found'}, 404);
        assert.match($('#payments-message').textContent, /Không tìm thấy/);
        assert.equal($('#payment-detail').hidden, true);
    }),
};

let failed = 0;
for (const [name, test] of Object.entries(tests)) {
    try {
        await test();
        console.log('ok', name);
    } catch (error) {
        failed++;
        console.log('FAIL', name, '-', error.message);
    }
}
console.log(`${Object.keys(tests).length - failed}/${Object.keys(tests).length} đạt`);
process.exit(failed === 0 ? 0 : 1);
