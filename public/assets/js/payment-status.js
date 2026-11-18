/** Chỉ đọc trạng thái DB, không suy thanh toán từ URL hoặc tự ghi khi hết giờ. */
(function () {
    'use strict';
    var panel = document.getElementById('payment-status-panel');
    if (!panel || !panel.dataset.bookingCode) { return; }
    var state = document.getElementById('payment-state');
    var countdown = document.getElementById('payment-countdown');
    var review = document.getElementById('payment-review');
    var error = document.getElementById('payment-error');
    var retry = document.getElementById('payment-retry');
    var timer = null;
    var countdownTimer = null;
    var controller = null;
    var busy = false;
    var stopped = false;
    var destroyed = false;
    var expiresMs = null;
    var offsetMs = 0;
    var expiryRead = null;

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
        var seconds = Math.ceil(left / 1000);
        countdown.textContent = 'Còn ' + Math.floor(seconds / 60) + ':' + String(seconds % 60).padStart(2, '0');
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
                state.textContent = 'Bạn đã hết phiên làm việc. Vui lòng đăng nhập lại hoặc về trang chủ.';
                countdown.textContent = '';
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
            var labels = {confirmed: 'Đặt vé thành công', expired: 'Đơn đã hết hạn thanh toán', cancelled: 'Đơn đã hủy'};
            state.textContent = terminal ? labels[status]
                : payload.requires_review === true ? 'Thanh toán cần đối soát'
                : unknown ? 'Chưa xác định được kết quả thanh toán, hệ thống đang đối soát'
                : failed ? 'Thanh toán không thành công. Quay lại trang đặt vé để thử lại nếu đơn còn hạn.'
                : 'Đang chờ kết quả thanh toán';
            stopped = terminal || payload.requires_review === true || failed;
            if (stopped) {
                clearTimers();
                countdown.textContent = '';
                return;
            }
            expiresMs = parseTime(payload.booking.expires_at);
            var serverMs = parseTime(payload.server_now);
            offsetMs = Number.isFinite(serverMs) ? serverMs - Date.now() : 0;
            tickCountdown();
        }).catch(function () {
            if (destroyed || stopped) { return; }
            error.textContent = 'Chưa đọc được trạng thái thanh toán. Vui lòng thử lại.';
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
    window.addEventListener('pagehide', function () {
        destroyed = true;
        clearTimers();
        if (controller) { controller.abort(); }
    });
    poll();
})();
