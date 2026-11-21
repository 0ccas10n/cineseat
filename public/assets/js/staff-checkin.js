(() => {
    'use strict';

    const root = document.getElementById('staff-checkin');
    if (!root) {
        return;
    }
    const form = document.getElementById('checkin-form');
    const input = document.getElementById('checkin-token');
    const result = document.getElementById('checkin-result');
    const history = document.getElementById('checkin-history');
    const button = form.querySelector('button[type="submit"]');
    const scanTime = new Intl.DateTimeFormat('vi-VN', {
        timeZone: 'Asia/Ho_Chi_Minh', hour: '2-digit', minute: '2-digit', second: '2-digit'
    });
    const networkMessage = 'Không kết nối được máy chủ. Quét lại.';
    let pending = false;

    function render(message, color, ticket = {}, details = []) {
        result.className = 'alert alert-' + color;
        result.textContent = [message, ...details.filter(Boolean)].join(' · ');

        const item = document.createElement('li');
        item.className = 'list-group-item text-break';
        item.textContent = [scanTime.format(new Date()), message, ticket.seatCode, ticket.movieTitle]
            .filter(Boolean).join(' · ');
        history.prepend(item);
        if (history.children.length > 10) {
            history.lastElementChild.remove();
        }
    }

    function showOutcome(outcome, ticket) {
        switch (outcome) {
            case 'checked_in':
                render('Check-in thành công', 'success', ticket, [
                    ticket.seatCode, ticket.movieTitle, ticket.roomCode, ticket.startsAtLocal,
                    ticket.bookingCodeShort && 'Đơn ' + ticket.bookingCodeShort,
                    ticket.checkedInAtLocal && 'Check-in lúc ' + ticket.checkedInAtLocal,
                ]);
                break;
            case 'already_checked_in':
                render(ticket.checkedInAtLocal ? 'Vé đã check-in lúc ' + ticket.checkedInAtLocal : 'Vé đã check-in',
                    'warning', ticket, [ticket.seatCode, ticket.movieTitle]);
                break;
            case 'ticket_void':
                render('Vé đã hủy', 'warning');
                break;
            case 'ticket_not_found':
                render('Không tìm thấy vé', 'danger');
                break;
            case 'not_in_window':
                render('Ngoài giờ check-in', 'warning', ticket, [
                    ticket.startsAtLocal && 'Giờ chiếu ' + ticket.startsAtLocal,
                    ticket.windowOpensAtLocal && 'Mở check-in lúc ' + ticket.windowOpensAtLocal,
                ]);
                break;
            default:
                render(networkMessage, 'danger');
        }
    }

    form.addEventListener('submit', async event => {
        event.preventDefault();
        const token = input.value.trim();
        input.value = '';
        if (pending) {
            return;
        }
        if (!/^[A-Za-z0-9_-]{43}$/.test(token)) {
            render('Mã vé không hợp lệ', 'danger');
            input.focus();
            return;
        }

        pending = true;
        button.disabled = true;
        input.readOnly = true;
        try {
            const response = await fetch(root.dataset.checkinApi, {
                method: 'POST',
                credentials: 'same-origin',
                headers: {
                    'Content-Type': 'application/x-www-form-urlencoded',
                    [root.dataset.csrfHeader]: root.dataset.csrfToken,
                },
                body: new URLSearchParams({token}).toString(),
            });
            if (response.status === 401 || response.status === 403) {
                render('Phiên làm việc hết hạn hoặc không có quyền. Vui lòng tải lại trang.', 'warning');
            } else if (response.status >= 500) {
                render(networkMessage, 'danger');
            } else {
                const payload = await response.json();
                showOutcome(payload.result, payload.ticket ?? {});
            }
        } catch {
            render(networkMessage, 'danger');
        } finally {
            pending = false;
            button.disabled = false;
            input.readOnly = false;
            input.focus();
        }
    });
})();
