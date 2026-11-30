// Trang "Mail lỗi" của quản trị: liệt kê và gửi lại sau khi xác nhận trong trang. Dữ liệu động chỉ ghi bằng
// textContent.
(() => {
    'use strict';

    const root = document.getElementById('admin-failed-mails');
    if (!root) {
        return;
    }
    const $ = id => document.getElementById(id);
    const status = $('mail-status');
    const retry = $('mail-retry');
    const message = $('mail-message');
    const confirmBox = $('mail-confirm');
    const confirmYes = $('mail-confirm-yes');
    const confirmNo = $('mail-confirm-no');
    const list = $('mail-list');
    const prev = $('mail-prev');
    const next = $('mail-next');

    const clock = new Intl.DateTimeFormat('vi-VN', {
        timeZone: 'Asia/Ho_Chi_Minh', dateStyle: 'short', timeStyle: 'medium',
    });
    const REASONS = {
        mail_transport: 'Không kết nối được máy chủ mail',
        mail_rejected: 'Máy chủ mail từ chối thư',
        mail_config: 'Cấu hình mail hoặc khóa sai',
        decrypt_failed: 'Không giải mã được nội dung (khóa đã đổi)',
        payload_invalid: 'Nội dung job hỏng',
        booking_mismatch: 'Nội dung không khớp đơn',
        render_failed: 'Không dựng được thư',
        storage_failure: 'Lỗi đọc dữ liệu',
        max_attempts: 'Hết số lần thử',
        timeout: 'Gửi quá thời gian',
        unreadable: 'Không đọc được job, không gửi lại được',
        unknown: 'Lỗi chưa rõ; xem log worker',
    };
    // Lỗi có thể xảy ra sau khi máy chủ mail đã nhận thư.
    const MAYBE_SENT = ['mail_transport', 'max_attempts', 'timeout', 'unknown'];
    const DENIED = 'Phiên làm việc hết hạn hoặc không có quyền. Vui lòng tải lại trang.';
    const ERRORS = {
        invalid_request: 'Dữ liệu gửi không hợp lệ.',
        failed_mail_not_found: 'Thư này không còn trong danh sách lỗi; có thể đã được gửi lại.',
        failed_mail_unreadable: 'Không đọc được job này nên không gửi lại được.',
    };

    let page = 1;
    let sequence = 0;
    let target = null;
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

    function closeConfirm() {
        target = null;
        confirmBox.hidden = true;
    }

    function row(item) {
        const node = element('tr');
        const code = item.booking_code ?? '—';
        const when = clock.format(new Date(item.failed_at));
        const cells = [[code, 'text-break'], [when, ''], [REASONS[item.reason] ?? item.reason, '']]
            .map(([text, className]) => element('td', text, className));
        const last = element('td');
        if (item.retryable) {
            const resend = element('button', 'Gửi lại', 'btn btn-outline-primary btn-sm');
            resend.type = 'button';
            resend.dataset.resend = item.uuid;
            resend.setAttribute('aria-label', 'Gửi lại thư của đơn ' + code);
            resend.addEventListener('click', () => {
                if (pending) {
                    return;
                }
                target = item.uuid;
                const risk = MAYBE_SENT.includes(item.reason)
                    ? ' Khách có thể đã nhận thư này; gửi lại sẽ thành thư thứ hai cùng link.' : '';
                $('mail-confirm-text').textContent = `Gửi lại thư xác nhận của đơn ${code} (lỗi lúc ${when})?${risk}`;
                say('', '');
                confirmBox.hidden = false;
                $('mail-confirm-text').focus();
            });
            last.append(resend);
        }
        node.append(...cells, last);

        return node;
    }

    async function load() {
        const mine = ++sequence;
        status.textContent = 'Đang tải danh sách…';
        retry.hidden = true;
        prev.disabled = true;
        next.disabled = true;
        closeConfirm();
        // Không còn nút của danh sách cũ trong lúc tải.
        list.replaceChildren();
        let result = null;
        try {
            const response = await fetch(`${root.dataset.api}?page=${page}`,
                {credentials: 'same-origin', headers: {Accept: 'application/json'}});
            result = {status: response.status, body: await response.json()};
        } catch {
            // Lỗi mạng hoặc phản hồi không phải JSON.
        }
        if (mine !== sequence) {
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
        list.replaceChildren(...items.map(row));
        status.textContent = items.length === 0 ? 'Không có thư lỗi nào.' : `Trang ${pagination.page}`;
        prev.disabled = pagination.page <= 1;
        next.disabled = !pagination.has_more;
    }

    async function resend() {
        if (pending || target === null) {
            return;
        }
        pending = true;
        confirmYes.disabled = true;
        confirmNo.disabled = true;
        let result = null;
        try {
            const response = await fetch(root.dataset.api + '/retry', {
                method: 'POST',
                credentials: 'same-origin',
                headers: {
                    'Content-Type': 'application/x-www-form-urlencoded',
                    [root.dataset.csrfHeader]: root.dataset.csrfToken,
                },
                body: new URLSearchParams({uuid: target}).toString(),
            });
            result = {status: response.status, body: await response.json()};
        } catch {
            // Mất kết nối hoặc phản hồi hỏng: không biết server đã xếp hàng chưa.
        }
        pending = false;
        confirmYes.disabled = false;
        confirmNo.disabled = false;
        if (result !== null && result.status === 200) {
            say('Đã đưa vào hàng gửi. Worker gửi trong ít phút; nếu lại lỗi, thư hiện lại ở đây.', 'success');
        } else if (result !== null && [401, 403].includes(result.status)) {
            say(DENIED, 'warning');
        } else if (result !== null && [400, 404, 409].includes(result.status)) {
            say(ERRORS[result.body.error] ?? 'Thao tác bị từ chối.', 'warning');
        } else {
            say('Không rõ thư đã được xếp hàng chưa. Xem lại danh sách trước khi làm tiếp.', 'danger');
        }
        message.focus();
        load();
    }

    confirmYes.addEventListener('click', resend);
    confirmNo.addEventListener('click', closeConfirm);
    prev.addEventListener('click', () => {
        page -= 1;
        load();
    });
    next.addEventListener('click', () => {
        page += 1;
        load();
    });
    retry.addEventListener('click', load);

    load();
})();
