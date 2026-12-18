// Trang "Đơn đặt vé" của quản trị: đọc, và gửi lại mail xác nhận. Dữ liệu động chỉ ghi bằng textContent.
(() => {
    'use strict';

    const root = document.getElementById('admin-bookings');
    if (!root) {
        return;
    }
    const $ = id => document.getElementById(id);
    const status = $('bookings-status');
    const retry = $('bookings-retry');
    const list = $('bookings-list');
    const prev = $('bookings-prev');
    const next = $('bookings-next');
    const message = $('bookings-message');
    const form = $('bookings-filter');
    const panel = $('booking-detail');
    const panelBody = $('booking-detail-body');

    const money = new Intl.NumberFormat('vi-VN');
    const clock = new Intl.DateTimeFormat('vi-VN', {
        timeZone: 'Asia/Ho_Chi_Minh', dateStyle: 'short', timeStyle: 'short',
    });
    const vnd = value => value === null || value === undefined ? '—' : money.format(value) + ' đ';
    const time = value => value ? clock.format(new Date(value)) : '—';

    const LABELS = {
        booking: {pending_payment: 'Chờ thanh toán', confirmed: 'Đã thanh toán', cancelled: 'Đã hủy', expired: 'Hết hạn'},
        attempt: {
            creating: 'Đang tạo', pending: 'Chờ cổng', unknown: 'Chưa rõ', succeeded: 'Đã thu',
            failed: 'Thất bại', expired: 'Hết hạn',
        },
        state: {pending: 'Chờ đối soát', manual_review: 'Chờ người xử lý', settled: 'Đã chốt'},
        ticket: {issued: 'Đã phát', checked_in: 'Đã vào rạp', void: 'Đã vô hiệu'},
        reason: {
            late_capture: 'Tiền tới sau khi đơn đóng', duplicate_capture: 'Thu trùng',
            amount_mismatch: 'Lệch số tiền', unknown_outcome: 'Chưa rõ kết quả',
        },
        review: {open: 'Mở', investigating: 'Đang kiểm tra', refund_required: 'Cần hoàn tiền', resolved: 'Đã đóng'},
        refund: {
            requested: 'Chờ duyệt', approved: 'Đã duyệt', processing: 'Đang chuyển', unknown: 'Chưa rõ kết quả',
            succeeded: 'Đã hoàn', failed: 'Thất bại', cancelled: 'Đã hủy',
        },
    };
    const label = (kind, code) => LABELS[kind][code] ?? code ?? '—';
    const TONE = {confirmed: 'success', pending_payment: 'warning', cancelled: 'danger'};
    const DENIED = 'Phiên làm việc hết hạn hoặc không có quyền. Vui lòng tải lại trang.';

    let filters = {};
    let page = 1;
    let listSeq = 0;
    let detailSeq = 0;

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

    function say(text) {
        message.textContent = text;
        message.className = text ? 'alert alert-warning text-break' : '';
    }

    async function getJson(url) {
        try {
            const response = await fetch(url, {credentials: 'same-origin', headers: {Accept: 'application/json'}});

            return {status: response.status, body: await response.json()};
        } catch {
            // Lỗi mạng hoặc phản hồi không phải JSON.
            return null;
        }
    }

    async function loadList() {
        const sequence = ++listSeq;
        status.textContent = 'Đang tải danh sách…';
        retry.hidden = true;
        prev.disabled = true;
        next.disabled = true;
        const query = new URLSearchParams({...filters, page: String(page)});
        const result = await getJson(`${root.dataset.listApi}?${query}`);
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
        const {items, pagination} = result.body;
        list.replaceChildren(...items.map(listRow));
        status.textContent = items.length === 0 ? 'Không có đơn nào khớp.' : `Trang ${pagination.page}`;
        prev.disabled = pagination.page <= 1;
        next.disabled = !pagination.has_more;
    }

    function badge(item) {
        const cell = element('td');
        cell.append(element('span', label('booking', item.status), 'cb-badge cb-badge-' + (TONE[item.status] ?? 'neutral')));

        return cell;
    }

    function stacked(top, bottom) {
        const cell = element('td', undefined, 'text-break');
        cell.append(element('div', top), element('div', bottom, 'small text-muted'));

        return cell;
    }

    function sortable(text, value, className) {
        const cell = element('td', text, className);
        cell.dataset.sortValue = String(value);

        return cell;
    }

    function listRow(item) {
        const row = element('tr');
        const cells = [
            element('td', item.code, 'text-break font-monospace'),
            badge(item),
            stacked(item.customer_name, item.customer_email),
            stacked(item.showtime.movie_title, `${time(item.showtime.starts_at)} · suất #${item.showtime.id}`),
            sortable(String(item.seat_count), item.seat_count, 'text-end'),
            sortable(vnd(item.total_vnd), item.total_vnd, 'text-end text-nowrap'),
            sortable(time(item.created_at), item.created_at, 'text-nowrap'),
        ];
        const open = element('button', 'Xem', 'btn btn-outline-primary btn-sm');
        open.type = 'button';
        open.dataset.open = item.code;
        open.setAttribute('aria-label', 'Xem đơn ' + item.code);
        const last = element('td');
        last.append(open);
        row.append(...cells, last);

        return row;
    }

    function facts(pairs) {
        const node = element('dl', undefined, 'row small mb-2');
        pairs.forEach(([name, value]) => {
            node.append(element('dt', name, 'col-sm-3'), element('dd', value, 'col-sm-9 text-break mb-1'));
        });

        return node;
    }

    function section(title, items, render) {
        const nodes = [element('h3', title, 'h5 mt-3')];
        if (items.length === 0) {
            nodes.push(element('p', 'Không có.', 'text-muted small'));
        } else {
            const listNode = element('ul', undefined, 'list-group');
            items.forEach(item => {
                const node = element('li', undefined, 'list-group-item text-break small');
                node.append(...[render(item)].flat());
                listNode.append(node);
            });
            nodes.push(listNode);
        }

        return nodes;
    }

    function line(...parts) {
        return element('div', parts.join(' · '));
    }

    function paymentLine(payment) {
        // Trang Thanh toán cần quyền riêng; người không có quyền nhận 403 ở đó.
        const link = element('a', 'Mở ở trang Thanh toán');
        link.href = '/admin/payments?attempt_id=' + encodeURIComponent(String(payment.attempt_id));

        return [
            line(payment.payment_code, payment.provider,
                `${label('attempt', payment.status)} · ${label('state', payment.reconciliation_state)}`,
                `cần trả ${vnd(payment.amount_vnd)}`, `đã thu ${vnd(payment.captured_amount_vnd)}`,
                `tạo ${time(payment.created_at)}`, ...(payment.winning ? ['vé phát bằng lượt này'] : [])),
            link,
        ];
    }

    const RESEND_ERRORS = {
        booking_not_confirmed: 'Đơn chưa thanh toán nên không có mail xác nhận.',
        booking_not_found: 'Không tìm thấy đơn này.',
    };

    async function postResend(code) {
        try {
            const response = await fetch(root.dataset.resendApi, {
                method: 'POST',
                credentials: 'same-origin',
                headers: {
                    'Content-Type': 'application/x-www-form-urlencoded',
                    Accept: 'application/json',
                    [root.dataset.csrfHeader]: root.dataset.csrfToken,
                },
                body: new URLSearchParams({code}).toString(),
            });

            return {status: response.status, body: await response.json()};
        } catch {
            // Lỗi mạng hoặc phản hồi không phải JSON.
            return null;
        }
    }

    // Gửi lại mail xác nhận: xác nhận ngay trong trang (không dùng hộp thoại của trình duyệt).
    function resendBlock(booking) {
        const box = element('div', undefined, 'mb-3');
        const result = element('div', undefined, 'small mt-2');
        result.setAttribute('role', 'status');
        const start = element('button', 'Gửi lại mail xác nhận', 'btn btn-outline-primary btn-sm');
        start.type = 'button';
        const ask = element('div', undefined, 'cb-confirm');
        ask.hidden = true;
        const question = element('p', `Gửi lại mail xác nhận tới ${booking.customer_email}? Khách vãng lai sẽ nhận link xem đơn mới.`,
            'mb-2 text-break');
        const yes = element('button', 'Gửi', 'btn btn-primary btn-sm me-2');
        yes.type = 'button';
        const no = element('button', 'Bỏ qua', 'btn btn-outline-secondary btn-sm');
        no.type = 'button';
        ask.append(question, yes, no);

        start.addEventListener('click', () => {
            result.textContent = '';
            ask.hidden = false;
            start.hidden = true;
        });
        no.addEventListener('click', () => {
            ask.hidden = true;
            start.hidden = false;
        });
        yes.addEventListener('click', async () => {
            yes.disabled = true;
            no.disabled = true;
            const outcome = await postResend(booking.code);
            yes.disabled = false;
            no.disabled = false;
            ask.hidden = true;
            start.hidden = false;
            if (outcome !== null && outcome.status === 200) {
                result.textContent = 'Đã xếp mail vào hàng đợi; thư sẽ tới trong ít phút.';
            } else if (outcome !== null && [401, 403].includes(outcome.status)) {
                result.textContent = DENIED;
            } else {
                result.textContent = RESEND_ERRORS[outcome?.body?.error] ?? 'Không gửi lại được; thử lại sau.';
            }
        });
        box.append(start, ask, result);

        return box;
    }

    function renderDetail(detail) {
        const booking = detail.booking;
        const show = booking.showtime;
        $('booking-detail-title').textContent = 'Đơn ' + booking.code;
        panelBody.replaceChildren(
            ...(booking.status === 'confirmed' ? [resendBlock(booking)] : []),
            facts([
                ['Trạng thái', label('booking', booking.status)],
                ['Khách', [booking.customer_name, booking.customer_email, booking.customer_phone]
                    .filter(Boolean).join(' · ')],
                ['Suất chiếu', `${show.movie_title} · ${time(show.starts_at)} · ${show.cinema_name} · `
                    + `${show.room_name} · #${show.id}`],
                ['Tạm tính / giảm / tổng',
                    `${vnd(booking.subtotal_vnd)} / ${vnd(booking.discount_vnd)} / ${vnd(booking.total_vnd)}`],
                ['Tạo / xác nhận', `${time(booking.created_at)} / ${time(booking.confirmed_at)}`],
                ['Hạn thanh toán', time(booking.expires_at)],
            ]),
            ...section('Ghế', detail.items, item => line(item.seat_code, item.seat_type, item.ticket_type,
                vnd(item.final_price_vnd))),
            ...section('Bắp nước', detail.concessions, item => line(`${item.name} (${item.sku})`,
                `${item.quantity} × ${vnd(item.unit_price_vnd)}`, vnd(item.line_total_vnd))),
            ...section('Thanh toán', detail.payments, paymentLine),
            ...section('Vé', detail.tickets, ticket => line(ticket.code, ticket.seat_code,
                label('ticket', ticket.state), `phát ${time(ticket.issued_at)}`,
                `vào rạp ${time(ticket.checked_in_at)}`)),
            ...section('Review', detail.reviews, review => line(`#${review.id}`, label('reason', review.reason),
                label('review', review.status), `mở ${time(review.created_at)}`,
                `đóng ${time(review.resolved_at)}`)),
            ...section('Hoàn tiền', detail.refunds, refund => line(refund.code, vnd(refund.amount_vnd),
                label('refund', refund.status), `tạo ${time(refund.created_at)}`,
                `hoàn ${time(refund.refunded_at)}`)),
            ...section('Nhật ký', detail.audit, entry => line(time(entry.created_at), entry.action,
                `${entry.entity_type} #${entry.entity_id}`,
                entry.actor_user_id === null ? entry.actor_kind : `${entry.actor_kind} #${entry.actor_user_id}`)),
        );
    }

    async function openDetail(code) {
        const sequence = ++detailSeq;
        // Bỏ ngay chi tiết cũ: không đọc nhầm đơn trước khi đơn mới đang tải.
        panel.hidden = true;
        panelBody.replaceChildren();
        say('');
        const result = await getJson(`${root.dataset.detailApi}?code=${encodeURIComponent(code)}`);
        if (sequence !== detailSeq) {
            return;
        }
        if (result === null || result.status !== 200) {
            say(result !== null && [401, 403].includes(result.status) ? DENIED
                : result?.status === 404 ? 'Không tìm thấy đơn này.' : 'Không tải được chi tiết; bấm Xem lại.');

            return;
        }
        renderDetail(result.body);
        panel.hidden = false;
        $('booking-detail-title').focus();
    }

    form.addEventListener('submit', event => {
        event.preventDefault();
        const values = {};
        ['q', 'status', 'showtime_id'].forEach(name => {
            const value = form.elements[name].value.trim();
            if (value !== '') {
                values[name] = value;
            }
        });
        if (values.showtime_id !== undefined && !/^[1-9]\d*$/.test(values.showtime_id)) {
            say('Mã suất chỉ gồm chữ số.');
            form.elements.showtime_id.focus();

            return;
        }
        say('');
        filters = values;
        page = 1;
        loadList();
    });
    list.addEventListener('click', event => {
        const button = event.target.closest('button[data-open]');
        if (button !== null) {
            openDetail(button.dataset.open);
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
    panel.querySelector('[data-drawer-close]').addEventListener('click', () => {
        panel.hidden = true;
    });

    // Ô tìm kiếm ở header và link từ trang khác mở trang này kèm `?q=`/`?status=`/`?showtime_id=`.
    const initial = new URLSearchParams(window.location.search);
    const VALID = {
        q: value => value.length <= 254,
        status: value => Object.hasOwn(LABELS.booking, value),
        showtime_id: value => /^[1-9]\d{0,18}$/.test(value),
    };
    Object.entries(VALID).forEach(([name, valid]) => {
        const value = (initial.get(name) ?? '').trim();
        if (value !== '' && valid(value)) {
            filters[name] = value;
            form.elements[name].value = value;
        }
    });

    loadList();
})();
