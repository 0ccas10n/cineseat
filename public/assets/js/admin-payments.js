// Trang "Thanh toán" của quản trị. Nút chỉ hiện theo `actions`, `resolution_codes` của server; server kiểm lại
// dưới khóa. Dữ liệu động chỉ ghi bằng textContent. Mọi thao tác phải xác nhận trong form trước khi gửi.
(() => {
    'use strict';

    const root = document.getElementById('admin-payments');
    if (!root) {
        return;
    }
    const $ = id => document.getElementById(id);
    const status = $('payments-status');
    const retry = $('payments-retry');
    const list = $('payments-list');
    const prev = $('payments-prev');
    const next = $('payments-next');
    const message = $('payments-message');
    const form = $('payment-action');
    const formTitle = $('payment-action-title');
    const summary = $('payment-action-summary');
    const fields = $('payment-action-fields');
    const formError = $('payment-action-error');
    const submitButton = $('payment-action-submit');
    const cancelButton = $('payment-action-cancel');
    const panel = $('payment-detail');
    const panelBody = $('payment-detail-body');
    const groups = [...root.querySelectorAll('[data-group]')];

    const money = new Intl.NumberFormat('vi-VN');
    const clock = new Intl.DateTimeFormat('vi-VN', {
        timeZone: 'Asia/Ho_Chi_Minh', dateStyle: 'short', timeStyle: 'medium',
    });
    const vnd = value => value === null || value === undefined ? '—' : money.format(value) + ' đ';
    const time = value => value ? clock.format(new Date(value)) : '—';

    const LABELS = {
        booking: {pending_payment: 'Chờ thanh toán', confirmed: 'Đã phát vé', cancelled: 'Đã hủy', expired: 'Hết hạn'},
        attempt: {
            creating: 'Đang tạo', pending: 'Chờ cổng', unknown: 'Chưa rõ', succeeded: 'Đã thu',
            failed: 'Thất bại', expired: 'Hết hạn',
        },
        state: {pending: 'Chờ đối soát', manual_review: 'Chờ người xử lý', settled: 'Đã chốt'},
        reason: {
            late_capture: 'Tiền tới sau khi đơn đóng', duplicate_capture: 'Thu trùng',
            amount_mismatch: 'Lệch số tiền', unknown_outcome: 'Chưa rõ kết quả',
        },
        review: {open: 'Mở', investigating: 'Đang kiểm tra', refund_required: 'Cần hoàn tiền', resolved: 'Đã đóng'},
        refund: {
            requested: 'Chờ duyệt', approved: 'Đã duyệt', processing: 'Đang chuyển', unknown: 'Chưa rõ kết quả',
            succeeded: 'Đã hoàn', failed: 'Thất bại', cancelled: 'Đã hủy',
        },
        resolution: {
            confirmed_not_captured: 'Cổng xác nhận không thu tiền', no_extra_funds: 'Không có tiền thừa',
            extra_funds_returned_externally: 'Tiền thừa đã trả ngoài hệ thống', refunded: 'Đã hoàn đủ',
            capture_recorded: 'Đã ghi nhận khoản thu',
        },
        outcome: {succeeded: 'Đã hoàn thành công', unknown: 'Chưa rõ kết quả', failed: 'Thất bại'},
    };
    const label = (kind, code) => LABELS[kind][code] ?? code ?? '—';
    const TONE = {
        succeeded: 'success', creating: 'warning', pending: 'warning', unknown: 'warning', failed: 'danger',
        expired: 'danger',
    };

    const ACTIONS = {
        requeue: {title: 'Hỏi lại cổng', path: 'payments/requeue', target: 'attempt'},
        dismiss: {title: 'Kết luận không thu', path: 'payments/dismiss', target: 'attempt', fields: ['reference']},
        record_capture: {
            title: 'Ghi nhận khoản thu đã đối chiếu', path: 'payments/record-capture', target: 'attempt',
            fields: ['amount_vnd', 'reference', 'paid_at'],
        },
        request_refund: {title: 'Tạo yêu cầu hoàn', path: 'refunds/request', target: 'attempt', fields: ['reason']},
        record_external: {
            title: 'Ghi khoản đã hoàn ngoài', path: 'refunds/record-external', target: 'attempt',
            fields: ['amount_vnd', 'provider_refund_id', 'evidence_reference', 'refunded_at'],
        },
        investigate: {title: 'Đánh dấu đang kiểm tra', path: 'payment-reviews/investigate', target: 'review'},
        resolve: {
            title: 'Đóng review', path: 'payment-reviews/resolve', target: 'review',
            fields: ['resolution_code', 'reference'],
        },
        approve: {title: 'Duyệt hoàn tiền', path: 'refunds/approve', target: 'refund'},
        cancel: {title: 'Hủy yêu cầu hoàn', path: 'refunds/cancel', target: 'refund', fields: ['reason']},
        mark_processing: {title: 'Bắt đầu chuyển tiền', path: 'refunds/mark-processing', target: 'refund'},
        record_result: {
            title: 'Ghi kết quả hoàn', path: 'refunds/record-result', target: 'refund',
            fields: ['outcome', 'transferred_vnd', 'provider_refund_id', 'evidence_reference', 'refunded_at'],
        },
    };
    // Kết quả hoàn tùy loại mới cần mã, chứng từ, giờ: server kiểm.
    const OPTIONAL = {record_result: ['transferred_vnd', 'provider_refund_id', 'evidence_reference', 'refunded_at']};
    const FIELDS = {
        amount_vnd: {label: 'Số tiền (đồng, chỉ gõ chữ số)', inputmode: 'numeric', maxlength: 12},
        reference: {label: 'Mã tham chiếu đối chiếu', maxlength: 128},
        reason: {label: 'Lý do', maxlength: 255},
        provider_refund_id: {label: 'Mã giao dịch hoàn', maxlength: 64},
        evidence_reference: {label: 'Chứng từ (mã sao kê, số biên nhận)', maxlength: 255},
        paid_at: {label: 'Giờ khách trả (giờ Việt Nam)', type: 'datetime-local'},
        refunded_at: {label: 'Giờ đã hoàn (giờ Việt Nam)', type: 'datetime-local'},
        outcome: {label: 'Kết quả', select: 'outcome'},
        transferred_vnd: {
            label: 'Khi thất bại: số đã chuyển được (0 nếu chưa chuyển đồng nào)', inputmode: 'numeric', maxlength: 12,
        },
        resolution_code: {label: 'Kết luận', select: 'resolution'},
    };
    const SHORT_TRANSFER = 'Nếu số tiền thực chuyển khác số này: ghi kết quả "thất bại" và nhập đúng số đã chuyển '
        + 'kèm mã giao dịch, chứng từ, giờ (ghi trong một bước), rồi tạo yêu cầu cho phần còn lại.';
    const ERRORS = {
        invalid_request: 'Dữ liệu gửi không hợp lệ.',
        invalid_input: 'Dữ liệu nhập không hợp lệ: không để trống, không quá dài; giờ không ở tương lai.',
        evidence_required: 'Thiếu hoặc sai mã giao dịch hoàn, chứng từ hay giờ hoàn (không ở tương lai).',
        invalid_state: 'Trạng thái đã thay đổi, thao tác không còn hợp lệ.',
        stale_version: 'Yêu cầu hoàn đã thay đổi bởi lần thao tác khác.',
        stale_view: 'Có thông báo mới của cổng, dữ liệu đã thay đổi; xem lại rồi mới đóng.',
        action_not_allowed: 'Trạng thái đã thay đổi, thao tác không còn được phép.',
        review_not_resolvable: 'Review không đóng được bằng kết luận này; dữ liệu có thể đã thay đổi.',
        busy: 'Lượt đang được hỏi cổng; thử lại sau một phút.',
        duplicate_reference: 'Mã tham chiếu này đã dùng để ghi khoản thu cho lượt khác; kiểm lại chứng từ.',
        not_captured: 'Lượt chưa ghi nhận thu tiền.',
        winning_payment: 'Không hoàn khoản đã dùng để phát vé.',
        over_limit: 'Số tiền vượt phần còn được hoàn.',
        active_refund_exists: 'Đã có yêu cầu hoàn đang mở cho lượt này.',
        duplicate_refund_id: 'Mã giao dịch hoàn đã dùng cho dòng khác.',
        not_executor: 'Chỉ người đã bấm "Bắt đầu chuyển tiền" được ghi thất bại; chưa rõ thì ghi "Chưa rõ kết quả".',
        not_found: 'Không tìm thấy dữ liệu.',
        attempt_not_found: 'Không tìm thấy lượt thanh toán.',
        review_not_found: 'Không tìm thấy review.',
    };
    const DENIED = 'Phiên làm việc hết hạn hoặc không có quyền. Vui lòng tải lại trang.';
    const UNKNOWN = 'Không rõ thao tác đã được lưu chưa. Xem lại chi tiết trước khi làm tiếp, không chuyển tiền lại.';

    let group = 'review';
    let page = 1;
    let listSeq = 0;
    let detailSeq = 0;
    let attemptId = null;
    let detail = null;
    let action = null;
    let pending = false;

    function element(tag, text, className) {
        const node = document.createElement(tag);
        if (text !== undefined) {
            node.textContent = text;
        }
        if (className) {
            node.className = className;
        }

        return node;
    }

    function say(text, color) {
        message.textContent = text;
        message.className = text ? 'alert text-break alert-' + color : '';
    }

    async function getJson(url) {
        const response = await fetch(url, {credentials: 'same-origin', headers: {Accept: 'application/json'}});
        const body = await response.json();

        return {status: response.status, body};
    }

    async function loadList() {
        const sequence = ++listSeq;
        status.textContent = 'Đang tải danh sách…';
        retry.hidden = true;
        prev.disabled = true;
        next.disabled = true;
        let result = null;
        try {
            result = await getJson(`${root.dataset.listApi}?group=${group}&page=${page}`);
        } catch {
            // Lỗi mạng hoặc phản hồi không phải JSON: xử lý như lỗi tải.
        }
        if (sequence !== listSeq) {
            return;
        }
        if (result === null || result.status !== 200) {
            list.replaceChildren();
            status.textContent = result !== null && [401, 403].includes(result.status)
                ? DENIED : 'Không tải được danh sách.';
            retry.hidden = false;

            return;
        }
        const {items, pagination, counts} = result.body;
        groups.forEach(button => {
            button.querySelector('.badge').textContent = String(counts[button.dataset.group]);
        });
        list.replaceChildren(...items.map(listRow));
        status.textContent = items.length === 0 ? 'Không có lượt nào trong nhóm này.' : `Trang ${pagination.page}`;
        prev.disabled = pagination.page <= 1;
        next.disabled = !pagination.has_more;
    }

    function listRow(item) {
        const row = element('tr');
        const sortable = (text, value, className) => {
            const cell = element('td', text, className);
            cell.dataset.sortValue = String(value);

            return cell;
        };
        const state = element('td');
        state.append(element('span', label('attempt', item.status), 'cb-badge cb-badge-' + (TONE[item.status] ?? 'neutral')),
            element('div', label('state', item.reconciliation_state), 'small text-muted'));
        const cells = [
            element('td', item.booking_code, 'text-break font-monospace'),
            element('td', item.provider),
            sortable(vnd(item.amount_vnd), item.amount_vnd, 'text-end text-nowrap'),
            sortable(vnd(item.captured_amount_vnd), item.captured_amount_vnd ?? 0, 'text-end text-nowrap'),
            state,
            element('td', item.review_reasons.map(reason => label('reason', reason)).join(', ') || '—'),
            sortable(time(item.created_at), item.created_at, 'text-nowrap'),
        ];
        const open = element('button', 'Xem', 'btn btn-outline-primary btn-sm');
        open.type = 'button';
        open.dataset.open = String(item.attempt_id);
        open.setAttribute('aria-label', 'Xem đơn ' + item.booking_code);
        const last = element('td');
        last.append(open);
        row.append(...cells, last);

        return row;
    }

    async function loadDetail(focus = false) {
        const sequence = ++detailSeq;
        closeForm();
        let result = null;
        try {
            result = await getJson(`${root.dataset.detailApi}?attempt_id=${attemptId}`);
        } catch {
            // Như trên.
        }
        if (sequence !== detailSeq) {
            return;
        }
        if (result === null || result.status !== 200) {
            // Không giữ chi tiết cũ còn nút bấm.
            detail = null;
            panel.hidden = true;
            panelBody.replaceChildren();
            const reason = result === null ? 'Không tải được chi tiết.'
                : [401, 403].includes(result.status) ? DENIED
                    : ERRORS[result.body.error] ?? 'Không tải được chi tiết.';
            say([message.textContent, reason].filter(Boolean).join(' '), 'warning');

            return;
        }
        detail = result.body;
        // Form mở trong lúc đang tải giữ version cũ.
        closeForm();
        renderDetail();
        panel.hidden = false;
        if (focus) {
            $('payment-detail-title').focus();
        }
    }

    function facts(pairs) {
        const node = element('dl', undefined, 'row small mb-2');
        pairs.forEach(([name, value]) => {
            node.append(element('dt', name, 'col-sm-3'), element('dd', value, 'col-sm-9 text-break mb-1'));
        });

        return node;
    }

    function actionBar(names, target) {
        const bar = element('div', undefined, 'd-flex flex-wrap gap-2');
        names.filter(name => ACTIONS[name]).forEach(name => {
            const button = element('button', ACTIONS[name].title, 'btn btn-outline-primary btn-sm');
            button.type = 'button';
            button.dataset.action = name;
            button.dataset.target = String(target);
            button.disabled = pending;
            bar.append(button);
        });

        return bar;
    }

    function section(title, items, render) {
        const nodes = [element('h3', title, 'h5 mt-3')];
        if (items.length === 0) {
            nodes.push(element('p', 'Không có.', 'text-muted small'));
        } else {
            const listNode = element('ul', undefined, 'list-group');
            items.forEach(item => {
                const node = element('li', undefined, 'list-group-item text-break');
                node.append(...render(item));
                listNode.append(node);
            });
            nodes.push(listNode);
        }

        return nodes;
    }

    function renderDetail() {
        const {attempt, booking} = detail;
        $('payment-detail-title').textContent = 'Đơn ' + booking.code;
        const nodes = [facts([
            ['Trạng thái đơn', label('booking', booking.status)
                + (booking.winning ? ' (vé phát bằng lượt này)' : '')],
            ['Tổng đơn', vnd(booking.total_vnd)],
            ['Khách', [booking.customer_name, booking.customer_email, booking.customer_phone].filter(Boolean).join(' · ')],
            ['Hạn giữ đơn', time(booking.expires_at)],
            ['Lượt thanh toán', `${attempt.payment_code} · ${attempt.provider} · mã cổng ${attempt.merchant_ref}`],
            ['Mã giao dịch cổng', attempt.gateway_transaction_id ?? '—'],
            ['Cần trả / đã thu', `${vnd(attempt.amount_vnd)} / ${vnd(attempt.captured_amount_vnd)}`],
            ['Trạng thái lượt', `${label('attempt', attempt.status)} · ${label('state', attempt.reconciliation_state)}`],
            ['Tạo / khách trả', `${time(attempt.created_at)} / ${time(attempt.provider_paid_at)}`],
            ['Hỏi cổng lần cuối / kế tiếp', `${time(attempt.last_queried_at)} / ${time(attempt.next_reconcile_at)}`],
        ])];
        if (detail.busy) {
            nodes.push(element('p', 'Lượt đang được hỏi cổng: một số thao tác tạm khóa, tải lại sau một phút.',
                'alert alert-info'));
        }
        const reload = element('button', 'Tải lại chi tiết', 'btn btn-outline-secondary btn-sm mb-2');
        reload.type = 'button';
        reload.dataset.reload = '';
        nodes.push(reload, actionBar(detail.actions, attempt.id));
        nodes.push(...section('Review', detail.reviews, review => [
            element('div', `#${review.id} · ${label('reason', review.reason)} · ${label('review', review.status)}`,
                'fw-semibold'),
            facts([
                ['Mở lúc / đóng lúc', `${time(review.created_at)} / ${time(review.resolved_at)}`],
                ['Kết luận', review.resolution_code ? label('resolution', review.resolution_code) : '—'],
                ['Mã tham chiếu', review.action_reference ?? '—'],
                ['Ghi chú', review.notes ?? '—'],
            ]),
            actionBar(review.actions.concat(review.resolution_codes.length > 0 ? ['resolve'] : []), review.id),
        ]));
        nodes.push(...section('Hoàn tiền', detail.refunds, refund => [
            element('div', `${refund.code} · ${vnd(refund.amount_vnd)} · ${label('refund', refund.status)}`, 'fw-semibold'),
            facts([
                ['Lý do', refund.reason],
                ['Mã giao dịch hoàn', refund.provider_refund_id ?? '—'],
                ['Chứng từ / ghi chú', refund.evidence_reference ?? '—'],
                ['Tạo / đã hoàn lúc', `${time(refund.created_at)} / ${time(refund.provider_refunded_at)}`],
            ]),
            actionBar(refund.actions, refund.id),
        ]));
        nodes.push(...section('Thông báo của cổng', detail.notifications, row => [element('span',
            [time(row.received_at), row.source, row.result_code ?? '—', vnd(row.observed_amount_vnd),
                // `false` gồm cả kết quả tra cứu không mang chữ ký (không thấy, chưa rõ).
                row.signature_valid ? 'chữ ký đúng' : 'không kèm chữ ký hợp lệ'].join(' · '))]));
        nodes.push(...section('Nhật ký', detail.audit, row => [element('span',
            [time(row.created_at), row.action, `${row.entity_type} #${row.entity_id}`,
                row.actor_user_id === null ? row.actor_kind : `${row.actor_kind} #${row.actor_user_id}`,
                row.after === null ? '' : JSON.stringify(row.after)].filter(Boolean).join(' · '))]));
        panelBody.replaceChildren(...nodes);
    }

    function targetOf(kind, id) {
        if (kind === 'attempt') {
            return detail.attempt;
        }

        return (kind === 'review' ? detail.reviews : detail.refunds).find(item => item.id === id);
    }

    function fieldNode(name) {
        const spec = FIELDS[name];
        const wrap = element('div', undefined, 'col-md-6');
        const id = 'payment-field-' + name;
        const caption = element('label', spec.label, 'form-label');
        caption.htmlFor = id;
        const input = element(spec.select ? 'select' : 'input', undefined, spec.select ? 'form-select' : 'form-control');
        input.id = id;
        input.name = name;
        if (spec.select) {
            let codes = action.item.resolution_codes;
            if (name === 'outcome') {
                // Dòng đã "chưa rõ" chỉ còn chốt thành công hoặc thất bại.
                codes = action.item.status === 'unknown' ? ['succeeded', 'failed'] : ['succeeded', 'unknown', 'failed'];
            }
            input.append(new Option('— chọn —', ''), ...codes.map(code => new Option(label(spec.select, code), code)));
        } else {
            input.type = spec.type ?? 'text';
            input.autocomplete = 'off';
            if (spec.type === 'datetime-local') {
                input.step = '1';
            } else {
                input.maxLength = spec.maxlength;
                if (spec.inputmode) {
                    input.inputMode = spec.inputmode;
                }
            }
        }
        wrap.append(caption, input);

        return wrap;
    }

    function summaryText() {
        const {name, item} = action;
        const {attempt, booking} = detail;
        const order = 'đơn ' + booking.code;
        const typed = fields.querySelector('[name="amount_vnd"]')?.value.trim() ?? '';
        const amount = /^[1-9]\d*$/.test(typed) ? vnd(Number(typed)) : '(chưa nhập)';
        const moved = fields.querySelector('[name="transferred_vnd"]')?.value.trim() ?? '';
        const partial = fields.querySelector('[name="outcome"]')?.value === 'failed' && /^[1-9]\d*$/.test(moved)
            ? ` Sẽ ghi thêm khoản đã chuyển ${vnd(Number(moved))}.` : '';
        const texts = {
            requeue: `Đặt lại lịch hỏi cổng cho ${order}; hệ thống hỏi ở lượt chạy kế tiếp.`,
            dismiss: `Kết luận cổng không thu ${vnd(attempt.amount_vnd)} của ${order} và thôi hỏi cổng.`,
            record_capture: `Ghi nhận đã thu ${amount} cho ${order} (cần trả ${vnd(attempt.amount_vnd)}). Hệ thống `
                + 'tạo yêu cầu hoàn; không xác nhận đơn, không phát vé. Số tiền ghi rồi không sửa được.',
            request_refund: `Tạo yêu cầu hoàn ${vnd(detail.refund_remaining_vnd)} cho ${order} (toàn bộ phần chưa `
                + `hoàn của khoản đã thu ${vnd(attempt.captured_amount_vnd)}).`,
            record_external: `Ghi khoản đã hoàn ngoài ${amount} cho ${order}; đã thu `
                + `${vnd(attempt.captured_amount_vnd)}, còn được hoàn ${vnd(detail.refund_remaining_vnd)}. `
                + 'Ghi rồi không sửa được.',
            investigate: `Đánh dấu đang kiểm tra review #${item.id} của ${order}.`,
            resolve: `Đóng review #${item.id} (${label('reason', item.reason)}) của ${order}; đã thu `
                + `${vnd(attempt.captured_amount_vnd)}.`,
            approve: `Duyệt hoàn ${vnd(item.amount_vnd)} cho ${order}. ${SHORT_TRANSFER}`,
            cancel: `Hủy yêu cầu hoàn ${vnd(item.amount_vnd)} của ${order}.`,
            mark_processing: `Chuẩn bị chuyển ${vnd(item.amount_vnd)} cho khách của ${order}. Chỉ chuyển tiền sau khi `
                + `trang báo đã ghi; bị từ chối hoặc không rõ kết quả thì không chuyển. ${SHORT_TRANSFER}`,
            record_result: `Ghi kết quả chuyển ${vnd(item.amount_vnd)} của ${order}.${partial} Số tiền đã ghi không sửa `
                + `được. Chỉ người đã bấm "Bắt đầu chuyển tiền" được ghi thất bại. ${SHORT_TRANSFER}`,
        };

        return texts[name];
    }

    function openForm(name, targetId) {
        const spec = ACTIONS[name];
        const item = targetOf(spec.target, targetId);
        if (!item) {
            return;
        }
        // Giữ id, version và thông báo mới nhất đúng lúc người dùng xem.
        const body = spec.target === 'attempt' ? {attempt_id: item.id}
            : spec.target === 'review' ? {review_id: item.id}
                : {refund_id: item.id, version: item.version};
        if (name === 'resolve') {
            body.latest_notification_id = detail.latest_notification_id;
        } else if (name === 'request_refund') {
            body.expected_amount_vnd = detail.refund_remaining_vnd;
        }
        action = {name, item, body};
        say('', '');
        formTitle.textContent = spec.title;
        const names = spec.fields ?? [];
        fields.replaceChildren(...names.map(fieldNode));
        if (names.length > 0) {
            fields.append(element('div', 'Không nhập số tài khoản, tên khách hay mật khẩu.', 'form-text col-12'));
        }
        summary.textContent = summaryText();
        formError.textContent = '';
        submitButton.textContent = 'Xác nhận: ' + spec.title.toLowerCase();
        form.hidden = false;
        formTitle.focus();
    }

    function closeForm() {
        action = null;
        form.hidden = true;
        fields.replaceChildren();
        formError.textContent = '';
    }

    /** Kết quả khai không có tiền đi (chưa rõ, hoặc thất bại với 0) thì không kèm mã giao dịch hay giờ hoàn. */
    function movesNothing(name, body) {
        return ['provider_refund_id', 'refunded_at'].includes(name)
            && (body.outcome === 'unknown' || (body.outcome === 'failed' && body.transferred_vnd === '0'));
    }

    /** Ghi thất bại mà đã chuyển một phần: mã giao dịch, chứng từ và giờ đều bắt buộc. */
    function needsProof(name, body) {
        return ['provider_refund_id', 'evidence_reference', 'refunded_at'].includes(name)
            && body.outcome === 'failed' && /^[1-9]/.test(body.transferred_vnd ?? '');
    }

    /** @returns {?Object} body để gửi; null khi thiếu hoặc sai dạng (đã hiện lỗi). */
    function readForm() {
        const body = {...action.body};
        for (const name of ACTIONS[action.name].fields ?? []) {
            const spec = FIELDS[name];
            const input = fields.querySelector(`[name="${name}"]`);
            let value = input.value.trim();
            let problem = null;
            if (value === '' && !(OPTIONAL[action.name] ?? []).includes(name)) {
                problem = `Nhập "${spec.label}".`;
            } else if (name === 'amount_vnd' && !/^[1-9]\d*$/.test(value)) {
                problem = 'Số tiền chỉ gồm chữ số, không dấu chấm.';
            } else if (name === 'transferred_vnd' && body.outcome !== 'failed') {
                if (value !== '' && value !== '0') {
                    problem = 'Ô số đã chuyển chỉ dùng cho kết quả "Thất bại": chọn lại kết quả hoặc xóa ô này.';
                }
                value = '';
            } else if (name === 'transferred_vnd' && !/^(0|[1-9]\d*)$/.test(value)) {
                problem = 'Nhập số đã chuyển được, chỉ gồm chữ số; gõ 0 nếu chưa chuyển.';
            } else if (value !== '' && movesNothing(name, body)) {
                problem = `Đã nhập "${spec.label}" thì phải nêu số đã chuyển lớn hơn 0 (kết quả "Thất bại"), `
                    + 'hoặc xóa ô này.';
            } else if (needsProof(name, body) && value === '') {
                problem = `Đã chuyển tiền thì phải nhập "${spec.label}".`;
            } else if (spec.type === 'datetime-local' && value !== '') {
                // Việt Nam không đổi giờ theo mùa: độ lệch cố định.
                const parsed = new Date(value + '+07:00');
                if (Number.isNaN(parsed.getTime())) {
                    problem = `"${spec.label}" không hợp lệ.`;
                } else {
                    value = parsed.toISOString();
                }
            }
            if (problem !== null) {
                formError.textContent = problem;
                input.focus();

                return null;
            }
            body[name] = value;
        }

        return body;
    }

    function setPending(value) {
        pending = value;
        submitButton.disabled = value;
        cancelButton.disabled = value;
        panelBody.querySelectorAll('[data-action]').forEach(button => {
            button.disabled = value;
        });
    }

    async function send() {
        if (pending || action === null) {
            return;
        }
        formError.textContent = '';
        const body = readForm();
        if (body === null) {
            return;
        }
        const spec = ACTIONS[action.name];
        const {name, item} = action;
        const order = 'đơn ' + detail.booking.code;
        setPending(true);
        let result = null;
        try {
            const response = await fetch(root.dataset.actionApi + spec.path, {
                method: 'POST',
                credentials: 'same-origin',
                headers: {
                    'Content-Type': 'application/x-www-form-urlencoded',
                    [root.dataset.csrfHeader]: root.dataset.csrfToken,
                },
                body: new URLSearchParams(body).toString(),
            });
            result = {status: response.status, body: await response.json()};
        } catch {
            // Mất kết nối hoặc phản hồi hỏng: không biết server đã ghi chưa.
        }
        setPending(false);
        if (result !== null && result.status === 400) {
            formError.textContent = ERRORS[result.body.error] ?? ERRORS.invalid_request;

            return;
        }
        if (result !== null && [401, 403].includes(result.status)) {
            formError.textContent = DENIED;

            return;
        }
        // Thông báo luôn nêu đơn của thao tác vừa gửi.
        const head = `${spec.title} (${order}): `;
        const hold = name === 'mark_processing' ? ' Lần này không chuyển tiền.' : '';
        if (result !== null && result.status === 200) {
            const go = name === 'mark_processing'
                ? ` Bây giờ mới chuyển ${vnd(item.amount_vnd)}, rồi ghi kết quả.` : '';
            say(`${head}Đã ghi.${go}`, 'success');
        } else if (result !== null && [404, 409].includes(result.status)) {
            say(head + (ERRORS[result.body.error] ?? 'Thao tác bị từ chối; dữ liệu đã thay đổi.') + hold, 'warning');
        } else {
            say(head + UNKNOWN + hold, 'danger');
        }
        // Dữ liệu và version trong form đã cũ.
        closeForm();
        message.focus();
        loadDetail();
        loadList();
    }

    root.addEventListener('click', event => {
        const button = event.target.closest('button');
        if (button === null || pending) {
            return;
        }
        if (button.dataset.group) {
            group = button.dataset.group;
            page = 1;
            groups.forEach(other => {
                const active = other === button;
                other.classList.toggle('active', active);
                other.setAttribute('aria-pressed', String(active));
            });
            loadList();
        } else if (button.dataset.open) {
            attemptId = Number(button.dataset.open);
            // Bỏ ngay chi tiết cũ: không còn nút nào của đơn trước bấm được khi đơn mới đang tải.
            detail = null;
            panel.hidden = true;
            panelBody.replaceChildren();
            say('', '');
            loadDetail(true);
        } else if (button.dataset.action && detail !== null) {
            openForm(button.dataset.action, Number(button.dataset.target));
        } else if (button.dataset.reload !== undefined) {
            say('', '');
            loadDetail();
        }
    });
    prev.addEventListener('click', () => {
        page -= 1;
        loadList();
    });
    next.addEventListener('click', () => {
        page += 1;
        loadList();
    });
    retry.addEventListener('click', loadList);
    cancelButton.addEventListener('click', closeForm);
    panel.querySelector('[data-drawer-close]').addEventListener('click', () => {
        if (!pending) {
            // Bỏ lượt tải chi tiết đang chờ: đóng rồi thì không tự mở lại khi nó trả về.
            detailSeq += 1;
            closeForm();
            panel.hidden = true;
        }
    });
    fields.addEventListener('input', () => {
        if (action !== null) {
            summary.textContent = summaryText();
        }
    });
    form.addEventListener('submit', event => {
        event.preventDefault();
        send();
    });

    loadList();
    // Trang "Đơn đặt vé" mở thẳng một lượt bằng `?attempt_id=`.
    const linked = new URLSearchParams(window.location.search).get('attempt_id') ?? '';
    if (/^[1-9]\d*$/.test(linked)) {
        attemptId = Number(linked);
        loadDetail(true);
    }
})();
