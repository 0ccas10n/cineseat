(() => {
    'use strict';

    // Dịch qua `window.cbT` (locale.js); thiếu nó (test jsdom) thì giữ tiếng Việt và chỉ thế tham số `:ten`.
    var t = window.cbT || function (text, params) {
        return (text == null ? '' : String(text)).replace(/:(\w+)/g, function (match, key) {
            return params && key in params ? String(params[key]) : match;
        });
    };

    const root = document.getElementById('guest-booking');
    if (!root) {
        return;
    }

    const state = document.getElementById('guest-booking-state');
    const error = document.getElementById('guest-booking-error');
    const retry = document.getElementById('guest-booking-retry');
    const detail = document.getElementById('guest-booking-detail');
    const seats = document.getElementById('guest-booking-seats');
    const concessions = document.getElementById('guest-booking-concessions');
    const tickets = document.getElementById('guest-booking-tickets');
    const concessionSection = document.getElementById('guest-booking-concession-section');
    const ticketSection = document.getElementById('guest-booking-ticket-section');
    const movie = detail.querySelector('[data-booking-field="movieTitle"]');
    const invalidLink = t('Liên kết không hợp lệ hoặc đã hết hạn.');
    const expiredSession = t('Phiên làm việc đã hết. Vui lòng mở lại liên kết trong email.');
    const loadError = t('Chưa thể tải đơn đặt vé. Vui lòng thử lại.');
    const fields = ['code', 'statusLabel', 'createdAtLocal', 'customerName', 'startsAtLocal', 'totalText'];
    let pending = false;

    const hash = location.hash;
    let token = new URLSearchParams(hash.slice(1)).get('token');
    try {
        if (hash !== '') {
            history.replaceState(null, '', '/bookings/view');
        }
    } catch {
        // Chỉ dùng liên kết khi đã xóa được fragment khỏi địa chỉ trang.
        showError(t('Vui lòng mở lại liên kết trong email.'));
        return;
    }
    if (token === null || token.length !== 43 || !/^[A-Za-z0-9_-]+$/.test(token)) {
        showError(invalidLink);
        return;
    }

    retry.addEventListener('click', load);
    load();

    function showError(message, canRetry = false) {
        state.hidden = true;
        error.textContent = message;
        retry.hidden = !canRetry;
    }

    function listItem(label, total) {
        const item = document.createElement('li');
        item.className = 'list-group-item d-flex flex-wrap justify-content-between gap-2';
        const text = document.createElement('span');
        text.textContent = label;
        const price = document.createElement('span');
        price.textContent = total;
        item.append(text, price);
        return item;
    }

    function ticketItem(ticket) {
        const item = document.createElement('li');
        item.className = 'col';
        const card = document.createElement('div');
        card.className = 'cb-ticket cb-ticket-info h-100';
        const heading = document.createElement('h3');
        heading.className = 'h4 cb-display mb-1';
        heading.textContent = t('Ghế :seat', { seat: ticket.seatCode });
        const status = document.createElement('p');
        status.textContent = t(ticket.stateLabel);
        status.className = 'cb-ticket-tear';
        card.append(heading, status);
        if (typeof ticket.qrDataUri === 'string' && ticket.qrDataUri.startsWith('data:image/svg+xml;base64,')) {
            const image = document.createElement('img');
            image.src = ticket.qrDataUri;
            image.alt = t('Mã QR vé ghế :seat', { seat: ticket.seatCode });
            image.width = 200;
            image.height = 200;
            image.className = 'img-fluid cb-qr d-block mx-auto';
            card.append(image);
        } else {
            const fallback = document.createElement('p');
            fallback.textContent = t('Mã QR tạm thời không hiển thị được');
            card.append(fallback);
        }
        item.append(card);
        return item;
    }

    function render(booking) {
        const textFields = [...fields, 'movieTitle', 'cinemaName', 'roomCode'];
        if (!booking || !textFields.every(key => typeof booking[key] === 'string')
            || !Array.isArray(booking.seats) || !Array.isArray(booking.concessions) || !Array.isArray(booking.tickets)) {
            throw new TypeError(t('Dữ liệu đơn không hợp lệ.'));
        }
        for (const key of fields) {
            // Nhãn trạng thái là chuỗi tiếng Việt của server; các trường khác là dữ liệu, t() trả nguyên.
            detail.querySelector('[data-booking-field="' + key + '"]').textContent = key === 'statusLabel' ? t(booking[key]) : booking[key];
        }
        // Màu theo mã trạng thái (CSS `.cb-status-*`); chữ vẫn là nguồn thông tin.
        detail.querySelector('[data-booking-field="statusLabel"]').className = 'cb-status cb-status-' + booking.status;
        movie.textContent = booking.movieTitle;
        detail.querySelector('[data-booking-field="venue"]').textContent = booking.cinemaName + ' · ' + booking.roomCode;
        seats.replaceChildren(...booking.seats.map(seat => listItem(seat.seatCode + ' · ' + t(seat.seatType), seat.priceText)));
        concessions.replaceChildren(...booking.concessions.map(line => listItem(line.name + ' × ' + line.quantity, line.lineTotalText)));
        tickets.replaceChildren(...booking.tickets.map(ticketItem));
        concessionSection.hidden = booking.concessions.length === 0;
        ticketSection.hidden = booking.tickets.length === 0;
        detail.hidden = false;
        state.hidden = true;
    }

    async function load() {
        if (pending || token === null) {
            return;
        }
        pending = true;
        state.hidden = false;
        error.textContent = '';
        retry.hidden = true;
        try {
            const response = await fetch(root.dataset.viewApi, {
                method: 'POST',
                credentials: 'same-origin',
                headers: {
                    Accept: 'application/json',
                    'Content-Type': 'application/x-www-form-urlencoded;charset=UTF-8',
                    [root.dataset.csrfHeader]: root.dataset.csrfToken,
                },
                body: 'token=' + encodeURIComponent(token),
            });
            if (response.status === 404) {
                token = null;
                showError(invalidLink);
                return;
            }
            if (response.status === 401 || response.status === 403) {
                token = null;
                showError(expiredSession);
                return;
            }
            if (response.status !== 200) {
                showError(loadError, true);
                return;
            }
            const result = await response.json();
            if (result?.ok !== true) {
                showError(loadError, true);
                return;
            }
            render(result.booking);
            token = null;
        } catch {
            showError(loadError, true);
        } finally {
            pending = false;
        }
    }
})();
