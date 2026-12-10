/** Chỉ đọc trạng thái DB, không suy thanh toán từ URL hoặc tự ghi khi hết giờ. */
(function () {
    'use strict';

    // Dịch qua `window.cbT` (locale.js); thiếu nó (test jsdom) thì giữ tiếng Việt và chỉ thế tham số `:ten`.
    var t = window.cbT || function (text, params) {
        return (text == null ? '' : String(text)).replace(/:(\w+)/g, function (match, key) {
            return params && key in params ? String(params[key]) : match;
        });
    };
    var panel = document.getElementById('payment-status-panel');
    if (!panel || !panel.dataset.bookingCode) { return; }
    var state = document.getElementById('payment-state');
    var countdown = document.getElementById('payment-countdown');
    var review = document.getElementById('payment-review');
    var error = document.getElementById('payment-error');
    var retry = document.getElementById('payment-retry');
    var transfer = document.getElementById('payment-transfer');
    var signedIn = panel.dataset.signedIn === '1';
    var loginLink = document.getElementById('payment-login');
    if (loginLink) { loginLink.hidden = signedIn; }
    var cancelButton = document.getElementById('payment-cancel');
    var cancelConfirm = document.getElementById('payment-cancel-confirm');
    var cancelYes = document.getElementById('payment-cancel-yes');
    var cancelNo = document.getElementById('payment-cancel-no');
    var csrfToken = panel.dataset.csrfToken || '';
    var cancelling = false;
    var hasTransfer = fillTransfer();
    var timer = null;
    var countdownTimer = null;
    var controller = null;
    var busy = false;
    var stopped = false;
    var destroyed = false;
    var expiresMs = null;
    var offsetMs = 0;
    var expiryRead = null;

    /**
     * Điền QR và thông tin chuyển khoản server đã dựng cho lượt payOS đang chờ. Khung chỉ hiện khi lần đọc trạng thái
     * xác nhận lượt còn chờ trả; không có QR (lượt cũ) thì chỉ còn link sang trang payOS.
     */
    function fillTransfer() {
        if (!transfer || !transfer.dataset.transfer) { return false; }
        var data;
        try { data = JSON.parse(transfer.dataset.transfer); } catch (e) { return false; }
        if (!data || typeof data.checkout_url !== 'string' || !/^https:\/\/[^\s\\]+$/.test(data.checkout_url)) { return false; }
        document.getElementById('payment-transfer-link').href = data.checkout_url;
        var hasQr = typeof data.qr === 'string' && data.qr.indexOf('data:image/svg+xml;base64,') === 0;
        // `d-flex` của Bootstrap thắng thuộc tính `hidden`, nên ẩn bằng `d-none`.
        document.getElementById('payment-transfer-body').classList.toggle('d-none', !hasQr);
        document.getElementById('payment-transfer-hint').hidden = !hasQr;
        if (hasQr) {
            document.getElementById('payment-transfer-qr').src = data.qr;
            [['bank', 'bank'], ['name', 'account_name'], ['account', 'account_number'], ['amount', 'amount'], ['description', 'description']]
                .forEach(function (pair) {
                    document.getElementById('payment-transfer-' + pair[0]).textContent = String(data[pair[1]] || '');
                });
        }
        transfer.querySelectorAll('[data-copy]').forEach(function (button) {
            var label = button.textContent;
            button.addEventListener('click', function () {
                var text = document.getElementById(button.dataset.copy).textContent;
                if (!window.navigator.clipboard) { return; }
                window.navigator.clipboard.writeText(text).then(function () {
                    button.textContent = t('Đã chép');
                    window.setTimeout(function () { button.textContent = label; }, 2000);
                }).catch(function () { /* Trình duyệt chặn clipboard: khách vẫn tự chọn chữ để chép. */ });
            });
        });
        return true;
    }

    /** Đơn đã xác nhận: chuyển sang bước Nhận vé và chỉ đường tới vé (khách vãng lai nhận vé qua email). */
    function showTicket() {
        var payStep = document.getElementById('payment-step-pay');
        var ticketStep = document.getElementById('payment-step-ticket');
        if (payStep) {
            payStep.removeAttribute('aria-current');
            payStep.setAttribute('data-step-done', '');
        }
        if (ticketStep) { ticketStep.setAttribute('aria-current', 'step'); }
        var link = document.getElementById('payment-ticket-link');
        if (signedIn && link) {
            link.href = '/account/bookings/show?code=' + encodeURIComponent(panel.dataset.bookingCode);
            link.hidden = false;
        } else {
            document.getElementById('payment-ticket-note').hidden = false;
        }
    }

    /** Hiện nút hủy khi đơn còn chờ trả và kết quả thanh toán không mờ: lượt chưa rõ có thể đã được trả. */
    function setCancelVisible(visible) {
        if (!cancelButton) { return; }
        var show = visible && csrfToken !== '' && !cancelling;
        cancelButton.hidden = !show;
        if (!show && cancelConfirm) {
            cancelConfirm.hidden = true;
            cancelButton.setAttribute('aria-expanded', 'false');
        }
    }

    /** Hủy đơn qua API sẵn có (đóng lượt thanh toán, nhả ghế); xong thì đưa khách về trang chọn ghế của suất. */
    function cancelBooking() {
        if (cancelling || destroyed || csrfToken === '') { return; }
        cancelling = true;
        cancelYes.disabled = true;
        error.textContent = '';
        var body = new URLSearchParams();
        body.append('code', panel.dataset.bookingCode);
        fetch(panel.dataset.cancelApi, {
            method: 'POST', credentials: 'same-origin',
            headers: {Accept: 'application/json', 'Content-Type': 'application/x-www-form-urlencoded;charset=UTF-8', 'X-CSRF-Token': csrfToken},
            body: body.toString()
        }).then(function (response) {
            return response.json().catch(function () { return null; }).then(function (payload) {
                return {status: response.status, payload: payload};
            });
        }).then(function (result) {
            if (destroyed) { return; }
            if (result.status === 200 && result.payload && result.payload.ok === true) {
                stopped = true;
                clearTimers();
                if (controller) { controller.abort(); }
                if (transfer) { transfer.hidden = true; }
                countdown.hidden = true;
                setCancelVisible(false);
                state.textContent = t('Đã hủy đặt vé. Đang quay lại trang chọn ghế…');
                var showtimeId = panel.dataset.showtimeId || '';
                window.location.assign(/^[1-9][0-9]{0,18}$/.test(showtimeId)
                    ? '/showtimes/seats?showtime_id=' + showtimeId : '/');
                return;
            }
            var code = result.payload && typeof result.payload.error === 'string' ? result.payload.error : '';
            if (result.status === 401 || result.status === 403) {
                error.textContent = t('Phiên làm việc đã hết hạn nên chưa hủy được đơn. Hãy tải lại trang.');
            } else if (code === 'booking_not_cancellable' || code === 'booking_expired') {
                // Đơn đã xác nhận hoặc hết hạn trong lúc khách bấm: đọc lại trạng thái thật thay vì báo suông.
                busy = false;
                poll();
            } else {
                error.textContent = t('Chưa hủy được đơn. Vui lòng thử lại.');
            }
        }).catch(function () {
            if (!destroyed) { error.textContent = t('Chưa hủy được đơn. Vui lòng thử lại.'); }
        }).then(function () {
            cancelling = false;
            cancelYes.disabled = false;
        });
    }

    function clearTimers() {
        window.clearTimeout(timer);
        window.clearTimeout(countdownTimer);
        timer = null;
        countdownTimer = null;
    }

    function parseTime(value) {
        return typeof value === 'string' ? Date.parse(value.replace(/\.(\d{3})\d*Z$/, '.$1Z')) : NaN;
    }

    function tickCountdown() {
        if (stopped || destroyed || !Number.isFinite(expiresMs)) { return; }
        var left = Math.max(0, expiresMs - (Date.now() + offsetMs));
        countdown.hidden = false;
        var seconds = Math.ceil(left / 1000);
        countdown.textContent = t('Còn :time', { time: Math.floor(seconds / 60) + ':' + String(seconds % 60).padStart(2, '0') });
        if (left === 0 && expiryRead !== expiresMs && !busy) {
            expiryRead = expiresMs;
            poll();
            return;
        }
        if (left > 0) { countdownTimer = window.setTimeout(tickCountdown, 1000); }
    }

    function poll() {
        if (busy || stopped || destroyed) { return; }
        clearTimers();
        busy = true;
        retry.hidden = true;
        controller = new AbortController();
        fetch(panel.dataset.statusApi + '?code=' + encodeURIComponent(panel.dataset.bookingCode), {
            method: 'GET', credentials: 'same-origin', headers: {Accept: 'application/json'}, signal: controller.signal
        }).then(function (response) {
            if (destroyed || stopped) { return null; }
            if (response.status === 401) {
                stopped = true;
                if (transfer) { transfer.hidden = true; }
                setCancelVisible(false);
                state.textContent = t('Bạn đã hết phiên làm việc. Vui lòng đăng nhập lại hoặc về trang chủ.');
                countdown.textContent = '';
                countdown.hidden = true;
                if (loginLink) { loginLink.hidden = false; }
                return null;
            }
            if (response.status !== 200) { throw new Error('status_unavailable'); }
            return response.json();
        }).then(function (payload) {
            if (destroyed || stopped || payload === null) { return; }
            if (!payload || payload.ok !== true || !payload.booking) { throw new Error('invalid_status'); }
            error.textContent = '';
            var status = payload.booking.status;
            var paymentStatus = payload.payment && payload.payment.status;
            var terminal = ['confirmed', 'expired', 'cancelled'].indexOf(status) !== -1;
            var unknown = paymentStatus === 'unknown';
            var failed = status === 'pending_payment' && ['failed', 'expired'].indexOf(paymentStatus) !== -1;
            review.hidden = payload.requires_review !== true && (!unknown || terminal);
            var labels = {confirmed: t('Đặt vé thành công'), expired: t('Đơn đã hết hạn thanh toán'), cancelled: t('Đơn đã hủy')};
            state.textContent = terminal ? labels[status]
                : payload.requires_review === true ? t('Thanh toán cần đối soát')
                : unknown ? t('Chưa xác định được kết quả thanh toán, hệ thống đang đối soát')
                : failed ? t('Thanh toán không thành công. Quay lại trang đặt vé để thử lại nếu đơn còn hạn.')
                : t('Đang chờ kết quả thanh toán');
            stopped = terminal || payload.requires_review === true || failed;
            if (transfer) {
                transfer.hidden = !hasTransfer || stopped || unknown || paymentStatus !== 'pending';
            }
            setCancelVisible(status === 'pending_payment' && !unknown && payload.requires_review !== true);
            if (status === 'confirmed') { showTicket(); }
            if (stopped) {
                clearTimers();
                countdown.textContent = '';
                countdown.hidden = true;
                return;
            }
            expiresMs = parseTime(payload.booking.expires_at);
            var serverMs = parseTime(payload.server_now);
            offsetMs = Number.isFinite(serverMs) ? serverMs - Date.now() : 0;
            tickCountdown();
        }).catch(function () {
            if (destroyed || stopped) { return; }
            error.textContent = t('Chưa đọc được trạng thái thanh toán. Vui lòng thử lại.');
            retry.hidden = false;
        }).then(function () {
            busy = false;
            if (!destroyed && !stopped && retry.hidden) {
                // Bắt đầu chu kỳ tiếp theo sau khi toàn bộ fetch/json đã settled.
                timer = window.setTimeout(poll, 3000);
            }
        });
    }

    retry.addEventListener('click', poll);
    if (cancelButton && cancelConfirm && cancelYes && cancelNo) {
        cancelButton.addEventListener('click', function () {
            cancelConfirm.hidden = false;
            cancelButton.setAttribute('aria-expanded', 'true');
            cancelNo.focus();
        });
        cancelNo.addEventListener('click', function () {
            cancelConfirm.hidden = true;
            cancelButton.setAttribute('aria-expanded', 'false');
            cancelButton.focus();
        });
        cancelYes.addEventListener('click', function () {
            cancelConfirm.hidden = true;
            cancelButton.setAttribute('aria-expanded', 'false');
            cancelBooking();
        });
    }
    window.addEventListener('pagehide', function () {
        destroyed = true;
        clearTimers();
        if (controller) { controller.abort(); }
    });
    poll();
})();
