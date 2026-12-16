/**
 * Trang thanh toán — xem hold đang giữ, chọn combo, đặt vé, đếm ngược, hủy (Task 8.3, M1c).
 *
 * Tái dùng nguyên API đã có, KHÔNG thêm route mới: `/api/holds/current` (CSRF token +
 * hold), `/api/showtime-seats` (giá/mã ghế để xem trước), `/api/concessions` (danh mục
 * combo), `POST /api/bookings` (đặt vé), `GET /api/bookings/current` + `POST
 * /api/bookings/cancel` (xem/hủy đơn). Không gửi `Idempotency-Key` (D1 — khoá nút khi
 * đang gửi đã chặn double-submit; hold bị tiêu thụ dưới transaction chặn tạo đơn trùng).
 *
 * Hai giai đoạn hiển thị:
 * - `review`   — chưa đặt vé: xem ghế đang giữ (chỉ để xem trước, KHÔNG gửi giá lên
 *                server), chọn combo, điền liên hệ, đếm ngược theo hold.
 * - `created`  — đã đặt vé (`pending_payment`): tóm tắt lấy từ chính server (không còn
 *                dùng số xem trước), đếm ngược theo hạn thanh toán, có nút Hủy.
 * `no-hold`    — không có hold hiệu lực (chưa giữ ghế / hold hết hạn / bị thu hồi) ⇒
 *                chỉ còn liên kết quay lại trang chọn ghế.
 *
 * `sessionStorage` lưu `checkout:booking:<showtimeId> = <bookingCode>` để tải lại trang
 * vẫn thấy đúng đơn (client-only, không PII/giá — xem D2 trong plan). Nút "Tiếp tục thanh toán"
 * ở trang "Vé của tôi" mở `/checkout?showtime_id=…#booking=<bookingCode>`: mã trong fragment được
 * ghi vào `sessionStorage` rồi bỏ khỏi URL; server vẫn kiểm quyền qua `/api/bookings/current`.
 *
 * Dữ liệu API vào DOM bằng `textContent`/`createElement`, KHÔNG ghép chuỗi HTML.
 */
(function () {
    'use strict';

    // Dịch qua `window.cbT` (locale.js); thiếu nó (test jsdom) thì giữ tiếng Việt và chỉ thế tham số `:ten`.
    var t = window.cbT || function (text, params) {
        return (text == null ? '' : String(text)).replace(/:(\w+)/g, function (match, key) {
            return params && key in params ? String(params[key]) : match;
        });
    };

    var panel = document.getElementById('checkout-panel');
    var messageBox = document.getElementById('checkout-message');
    var statusLine = document.getElementById('checkout-status');
    var countdownLine = document.getElementById('checkout-countdown');
    var seatsBox = document.getElementById('checkout-seats');
    var concessionsBox = document.getElementById('checkout-concessions');
    var summaryBox = document.getElementById('checkout-summary');
    var submitButton = document.getElementById('checkout-submit');
    var cancelButton = document.getElementById('checkout-cancel');
    var nameInput = document.getElementById('contact-name');
    var emailInput = document.getElementById('contact-email');
    var phoneInput = document.getElementById('contact-phone');
    var payButton = document.getElementById('checkout-pay');
    var paymentBox = document.getElementById('checkout-payment');
    var providersBox = document.getElementById('checkout-providers');
    var paymentMessage = document.getElementById('checkout-payment-message');
    var cancelConfirm = document.getElementById('checkout-cancel-confirm');
    var cancelYes = document.getElementById('checkout-cancel-yes');
    var cancelNo = document.getElementById('checkout-cancel-no');
    // Ô có câu cảnh báo đang hiện ở đầu trang; sửa ô đó thì xóa luôn câu cảnh báo.
    var fieldMessageInput = null;
    var contactInputs = [nameInput, emailInput, phoneInput].filter(function (input) { return input !== null; });

    if (!panel || !messageBox || !statusLine || !countdownLine || !seatsBox
        || !concessionsBox || !summaryBox || !submitButton || !cancelButton) {
        return;
    }

    var showtimeId = panel.getAttribute('data-showtime-id') || '';
    var bookingsApi = panel.getAttribute('data-bookings-api') || '/api/bookings';
    var holdsApi = panel.getAttribute('data-holds-api') || '/api/holds';
    var concessionsApi = panel.getAttribute('data-concessions-api') || '/api/concessions';
    var storageKey = 'checkout:booking:' + showtimeId;
    /** Lưu `hold_code` NGAY TRƯỚC khi gửi đặt vé — phục hồi khi kết quả gửi chưa rõ (M1 review). */
    var pendingHoldKey = 'checkout:pending-hold:' + showtimeId;

    /** 'loading' | 'no-hold' | 'review' | 'created' | 'closed'. */
    var phase = 'loading';
    var csrfToken = null;
    var csrfHeader = 'X-CSRF-Token';
    var writeBusy = false;
    var writeLocked = false;
    var countdownTimer = null;

    /** Hold đang xem (Phase A). {code, seatIds:number[], expiresMs, offsetMs} hoặc null. */
    var hold = null;
    /** Ghế đã tra theo giá thật (Phase A, chỉ để xem trước). [{code, priceVnd}] */
    var holdSeats = [];
    /** Danh mục combo [{id, name, priceVnd}]. */
    var concessionCatalog = [];
    /** concessionId(string) -> quantity hiện chọn (Phase A). */
    var concessionQty = {};

    /** Booking đang xem (Phase B). {code, status, expiresMs, offsetMs}. */
    var booking = null;
    var payKeys = {};
    var providers = [];
    try {
        var configured = JSON.parse(panel.getAttribute('data-payment-providers') || '[]');
        if (Array.isArray(configured)) {
            providers = configured.filter(function (p) { return p && typeof p.code === 'string' && p.code !== '' && typeof p.label === 'string'; });
        }
    } catch (e) {
        // Dữ liệu không hợp lệ không được sinh lựa chọn dự phòng.
    }
    if (providersBox && paymentMessage) {
        providers.forEach(function (provider, index) {
            var label = document.createElement('label');
            label.className = 'cb-choice';
            var radio = document.createElement('input');
            radio.type = 'radio';
            radio.name = 'payment-provider';
            radio.value = provider.code;
            radio.checked = index === 0;
            radio.className = 'form-check-input';
            label.appendChild(radio);
            label.appendChild(document.createTextNode(t(provider.label)));
            providersBox.appendChild(label);
            if (typeof provider.notice === 'string' && provider.notice !== '') {
                var notice = document.createElement('p');
                notice.id = 'payment-notice-' + index;
                notice.className = 'alert alert-warning small mb-2';
                notice.textContent = provider.notice;
                radio.setAttribute('aria-describedby', notice.id);
                providersBox.appendChild(notice);
            }
        });
        if (providers.length === 0) {
            paymentMessage.textContent = t('Chưa có cổng thanh toán khả dụng. Vui lòng quay lại sau.');
        }
    }

    /** Thanh bước: đơn đã tạo thì đang ở "Thanh toán", trước đó ở "Bắp nước". Chỉ đổi hiển thị. */
    function syncSteps() {
        var steps = document.getElementById('checkout-steps');
        if (!steps) { return; }
        var current = phase === 'created' ? 'payment' : 'concessions';
        var reached = false;
        Array.prototype.forEach.call(steps.querySelectorAll('li[data-step]'), function (step) {
            var isCurrent = step.getAttribute('data-step') === current;
            if (isCurrent) {
                step.setAttribute('aria-current', 'step');
                reached = true;
            } else {
                step.removeAttribute('aria-current');
            }
            if (!reached) {
                step.setAttribute('data-step-done', '');
            } else {
                step.removeAttribute('data-step-done');
            }
        });
    }

    function updatePaymentControls() {
        syncSteps();
        if (!payButton || !paymentBox) { return; }
        var pending = phase === 'created' && booking && booking.status === 'pending_payment';
        paymentBox.hidden = !pending || providers.length === 0;
        payButton.hidden = !pending || providers.length === 0;
        var left = booking && booking.expiresMs !== null ? booking.expiresMs - (Date.now() + booking.offsetMs) : 0;
        payButton.disabled = !pending || left < 120000 || writeBusy || writeLocked || csrfToken === null;
        if (pending && left < 120000 && providers.length > 0) {
            paymentMessage.textContent = t('Còn dưới 120 giây, không thể mở thanh toán mới.');
        }
    }

    /**
     * Cổng ngoài (server khai báo `redirect_prefix`) chỉ được tới đúng URL https đó: tiền tố kết thúc bằng `/` nhận
     * thêm đúng một đoạn chữ-số, tiền tố khác nhận thêm query. Cổng còn lại chỉ path cùng origin. Cả hai chặn
     * protocol-relative, backslash, khoảng trắng và ký tự điều khiển.
     */
    function isAllowedRedirect(code, url) {
        if (typeof url !== 'string' || /[\\\u0000-\u0020\u007f]/.test(url)) { return false; }
        var configured = providers.filter(function (p) { return p.code === code; })[0];
        if (configured && configured.redirect_prefix !== undefined) {
            var prefix = configured.redirect_prefix;
            if (typeof prefix !== 'string' || prefix.indexOf('https://') !== 0) { return false; }
            if (prefix.charAt(prefix.length - 1) === '/') {
                return url.indexOf(prefix) === 0 && /^[A-Za-z0-9]+$/.test(url.slice(prefix.length));
            }
            return url.indexOf(prefix + '?') === 0;
        }
        return /^\/(?!\/)/.test(url);
    }

    function submitPayment() {
        updatePaymentControls();
        if (!payButton || payButton.hidden || payButton.disabled) { return; }
        var selected = providersBox.querySelector('input:checked');
        if (!selected) { return; }
        var provider = selected.value;
        var keyName = 'checkout:pay:' + booking.code + ':' + provider;
        var key = payKeys[keyName];
        if (!key) {
            try { key = window.sessionStorage.getItem(keyName); } catch (e) { /* Bộ nhớ trong request vẫn giữ key. */ }
            key = key || window.crypto.randomUUID();
            payKeys[keyName] = key;
        }
        try { window.sessionStorage.setItem(keyName, key); } catch (e) { /* Không cản thao tác khi storage bị chặn. */ }
        writeBusy = true;
        providersBox.querySelectorAll('input').forEach(function (input) { input.disabled = true; });
        cancelButton.disabled = true;
        hideCancelConfirm();
        updatePaymentControls();
        var headers = { Accept: 'application/json', 'Content-Type': 'application/x-www-form-urlencoded;charset=UTF-8', 'Idempotency-Key': key };
        headers[csrfHeader] = csrfToken;
        var body = new URLSearchParams({booking_code: booking.code, provider: provider});
        fetch(bookingsApi + '/pay', {method: 'POST', headers: headers, body: body.toString(), credentials: 'same-origin'})
            .then(readJson).then(function (result) {
                var payload = result.payload;
                if ((result.status === 200 || result.status === 201) && payload && payload.ok === true && payload.payment) {
                    if (payload.payment.status === 'failed' || payload.payment.status === 'expired') {
                        var nextKey = window.crypto.randomUUID();
                        payKeys[keyName] = nextKey;
                        try {
                            window.sessionStorage.setItem(keyName, nextKey);
                        } catch {
                            try {
                                window.sessionStorage.removeItem(keyName);
                            } catch {
                                // shortcut: chỉ khi storage liên tục không ghi được key mới từ lúc nhận failed/expired qua các lần bấm lại đến khi reload thì có thể mất key mới; nâng cấp khi có nguồn trạng thái attempt từ server trước khi bấm.
                            }
                        }
                        // Lượt đã đóng: khách được chọn lại cổng (ví dụ đơn vượt trần của cổng vừa chọn).
                        providersBox.querySelectorAll('input').forEach(function (input) { input.disabled = false; });
                        showMessage(t('Lượt thanh toán trước không thành công. Bấm Thanh toán để thử lượt mới.'), 'warning');
                        return;
                    }
                    var url = payload.payment.redirect_url;
                    var target = '/payments/return?provider=' + encodeURIComponent(provider) + '&code=' + encodeURIComponent(booking.code);
                    if (payload.payment.status === 'pending' && isAllowedRedirect(provider, url)) {
                        target = url;
                    }
                    writeLocked = true;
                    window.location.assign(target);
                    return;
                }
                if (result.status === 401 || result.status === 403) {
                    lockWrites(t('Phiên làm việc đã hết hạn hoặc thay đổi. Vui lòng đăng nhập lại.'));
                } else if (result.status === 409) {
                    showMessage(t('Thanh toán đang xử lý hoặc đơn không còn đủ điều kiện. Hãy tải lại trạng thái; không đổi cổng thanh toán.'), 'warning');
                } else if (result.status === 429) {
                    showMessage(t('Bạn thao tác quá nhiều lần. Vui lòng thử lại sau ít phút.'), 'warning');
                } else {
                    showMessage(t('Chưa gửi được thanh toán. Vui lòng thử lại với cùng thao tác.'), 'danger');
                }
            }).catch(function () {
                showMessage(t('Mất kết nối. Chưa rõ kết quả thanh toán; thử lại sẽ dùng cùng mã yêu cầu.'), 'danger');
            }).then(function () {
                writeBusy = false;
                if (!writeLocked) { cancelButton.disabled = false; }
                updatePaymentControls();
            });
    }

    // ---------------------------------------------------------------
    // Tiện ích chung (khuôn `seat-map.js`)
    // ---------------------------------------------------------------

    function readJson(response) {
        return response
            .json()
            .catch(function () {
                return null;
            })
            .then(function (payload) {
                return { status: response.status, payload: payload };
            });
    }

    /** `…THH:MM:SS.uuuuuuZ` → ms; cắt còn 3 chữ số vì Date chỉ chắc chắn đọc ms. */
    function parseTime(value) {
        var ms = typeof value === 'string' ? Date.parse(value.replace(/\.(\d{3})\d*Z$/, '.$1Z')) : NaN;
        return Number.isNaN(ms) ? null : ms;
    }

    function formatPrice(value) {
        return String(value).replace(/\B(?=(\d{3})+(?!\d))/g, '.');
    }

    function setStatus(text) {
        statusLine.textContent = text;
    }

    /** Thông báo dùng textContent — không chèn HTML từ server. */
    function showMessage(text, variant, link) {
        fieldMessageInput = null;
        messageBox.textContent = '';
        if (text === '') {
            return;
        }
        var alert = document.createElement('div');
        alert.className = 'alert alert-' + variant;
        alert.setAttribute('role', variant === 'danger' ? 'alert' : 'status');
        alert.textContent = text;
        if (link) {
            alert.appendChild(document.createTextNode(' '));
            var anchor = document.createElement('a');
            anchor.className = 'alert-link';
            anchor.href = link.href;
            anchor.textContent = link.label;
            alert.appendChild(anchor);
        }
        messageBox.appendChild(alert);
    }

    /** Lỗi gắn ngay dưới ô nhập (Bootstrap `is-invalid` + `invalid-feedback`), focus vào ô đó. */
    function setFieldError(input, text) {
        fieldMessageInput = input;
        var feedbackId = input.id + '-error';
        var feedback = document.getElementById(feedbackId);
        if (!feedback) {
            feedback = document.createElement('div');
            feedback.id = feedbackId;
            feedback.className = 'invalid-feedback';
            input.insertAdjacentElement('afterend', feedback);
        }
        feedback.textContent = text;
        input.classList.add('is-invalid');
        input.setAttribute('aria-invalid', 'true');
        input.setAttribute('aria-describedby', feedbackId);
        input.focus();
    }

    function clearFieldError(input) {
        if (fieldMessageInput === input) {
            fieldMessageInput = null;
            showMessage('', 'info');
        }
        var feedback = document.getElementById(input.id + '-error');
        if (feedback) {
            feedback.parentNode.removeChild(feedback);
        }
        input.classList.remove('is-invalid');
        input.removeAttribute('aria-invalid');
        input.removeAttribute('aria-describedby');
    }

    function seatPageLink() {
        return { href: '/showtimes/seats?showtime_id=' + encodeURIComponent(showtimeId), label: t('Chọn ghế') };
    }

    function stopCountdown() {
        if (countdownTimer !== null) {
            window.clearInterval(countdownTimer);
            countdownTimer = null;
        }
    }

    function startCountdown(onTick) {
        stopCountdown();
        onTick();
        countdownTimer = window.setInterval(onTick, 1000);
    }

    function renderCountdown(label, remainingMs) {
        var seconds = Math.ceil(remainingMs / 1000);
        var mm = Math.floor(seconds / 60);
        var ss = seconds % 60;
        countdownLine.hidden = false;
        // `label` đã dịch, còn chỗ `:time`.
        countdownLine.textContent = label.replace(':time', (mm < 10 ? '0' : '') + mm + ':' + (ss < 10 ? '0' : '') + ss);
    }

    // ---------------------------------------------------------------
    // Bước 1: tải hold hiện tại (lấy CSRF token) + phục hồi đơn đã tạo
    // ---------------------------------------------------------------

    /** Mã đơn từ `#booking=<mã>` (nút tiếp tục thanh toán), xóa khỏi URL để không còn trong lịch sử. */
    function takeResumeCode() {
        var match = /^#booking=([0-9a-f]{48})$/.exec(window.location.hash);
        if (!match) {
            return null;
        }
        try {
            window.history.replaceState(null, '', window.location.pathname + window.location.search);
        } catch (e) {
            // Không xóa được fragment thì vẫn tiếp tục: mã chỉ nằm ở phía trình duyệt.
        }
        return match[1];
    }

    function boot() {
        setStatus(t('Đang tải…'));
        var resumeCode = takeResumeCode();
        var storedCode = null;
        try {
            if (resumeCode !== null) {
                window.sessionStorage.setItem(storageKey, resumeCode);
            }
            storedCode = window.sessionStorage.getItem(storageKey);
        } catch (e) {
            storedCode = null;
        }
        storedCode = storedCode || resumeCode;

        // Mở từ trình duyệt/tab khác có thể chưa có phiên khách: xin tạo phiên để có CSRF token đọc đơn.
        return fetchHoldCurrent(resumeCode !== null).then(function (holdPayload) {
            csrfToken = holdPayload.csrf_token;
            if (holdPayload.error) {
                setStatus(t('Không tải được trạng thái giữ ghế.'));
                showMessage(t('Không tải được trạng thái giữ ghế. Hãy tải lại trang.'), 'danger', { href: window.location.href, label: t('Tải lại trang') });
                return null;
            }

            csrfToken = holdPayload.csrf_token;
            if (typeof holdPayload.csrf_header === 'string' && holdPayload.csrf_header !== '') {
                csrfHeader = holdPayload.csrf_header;
            }

            if (csrfToken === null) {
                enterNoHold(t('Bạn chưa giữ ghế nào cho suất này.'));
                return null;
            }

            if (storedCode) {
                return fetchBookingCurrent(storedCode).then(function (result) {
                    if (result.status === 404) {
                        clearStoredCode();
                        return enterFromHold(holdPayload);
                    }
                    if (result.status === 200 && result.payload && result.payload.ok === true) {
                        // Trạng thái THẬT từ server (có thể không còn pending_payment) — `enterCreated`
                        // tự hiện đúng, không giả định "chờ thanh toán" (tránh kẹt ở đơn đã hết hạn/hủy).
                        enterCreated(result.payload);
                        return null;
                    }
                    // Lỗi tạm thời (503/mạng/…): KHÔNG xoá mã lưu — có thể vẫn còn đơn thật, chỉ
                    // chưa đọc được. Xoá nhầm sẽ làm mất khả năng phục hồi vĩnh viễn.
                    return showBookingFetchFailed();
                }).catch(showBookingFetchFailed);
            }

            return enterFromHold(holdPayload);
        });
    }

    function showBookingFetchFailed() {
        setStatus(t('Không tải được trạng thái đơn.'));
        showMessage(t('Không tải được trạng thái đơn đã đặt. Hãy tải lại trang để thử lại.'), 'danger', { href: window.location.href, label: t('Tải lại trang') });
        return null;
    }

    /**
     * Không có hold hiệu lực. Nếu còn `hold_code` đã gửi đặt vé mà chưa rõ kết quả
     * (`checkout:pending-hold:*` — xem `submitBooking()`), thử gửi lại CÙNG hold_code: server
     * coi hold đã `consumed` là an toàn trả lại đúng đơn đã tạo (không tạo đơn/trừ ghế lần hai).
     */
    function enterFromHold(holdPayload) {
        if (!holdPayload.hold) {
            var pendingCode = readPendingHoldCode();
            if (pendingCode) {
                return recoverPendingHold(pendingCode);
            }
            enterNoHold(t('Lượt giữ ghế đã hết hoặc không có.'));
            return null;
        }
        setHold(holdPayload.hold, holdPayload.server_now);
        return Promise.all([loadSeatDetails(), loadConcessions()]).then(function () {
            enterReview();
        });
    }

    function recoverPendingHold(pendingCode) {
        var body = new URLSearchParams();
        body.append('hold_code', pendingCode);
        var headers = {
            Accept: 'application/json',
            'Content-Type': 'application/x-www-form-urlencoded;charset=UTF-8'
        };
        headers[csrfHeader] = csrfToken;

        return fetch(bookingsApi, { method: 'POST', headers: headers, body: body.toString(), credentials: 'same-origin' })
            .then(readJson)
            .then(function (result) {
                clearPendingHoldCode();
                if ((result.status === 200 || result.status === 201) && result.payload && result.payload.ok === true) {
                    enterCreated(result.payload);
                    return null;
                }
                enterNoHold(t('Lượt giữ ghế đã hết hoặc không có.'));
                return null;
            })
            .catch(function () {
                // Vẫn chưa rõ — GIỮ pending-hold để lần tải trang kế tiếp thử lại, không tự lặp lại ngay.
                setStatus(t('Không kiểm tra được trạng thái giữ ghế trước đó.'));
                showMessage(t('Không kiểm tra được trạng thái giữ ghế trước đó. Hãy tải lại trang để thử lại.'), 'danger', { href: window.location.href, label: t('Tải lại trang') });
                return null;
            });
    }

    function fetchHoldCurrent(start) {
        var url = holdsApi + '/current?showtime_id=' + encodeURIComponent(showtimeId) + (start ? '&start=1' : '');
        return fetch(url, { headers: { Accept: 'application/json' }, credentials: 'same-origin' })
            .then(readJson)
            .then(function (result) {
                if (result.status === 200 && result.payload && result.payload.ok === true) {
                    return result.payload;
                }
                return { error: true };
            })
            .catch(function () {
                return { error: true };
            });
    }

    function fetchBookingCurrent(code) {
        var url = bookingsApi + '/current?code=' + encodeURIComponent(code);
        return fetch(url, { headers: { Accept: 'application/json' }, credentials: 'same-origin' }).then(readJson);
    }

    function readPendingHoldCode() {
        try {
            return window.sessionStorage.getItem(pendingHoldKey);
        } catch (e) {
            return null;
        }
    }

    function savePendingHoldCode(code) {
        try {
            window.sessionStorage.setItem(pendingHoldKey, code);
        } catch (e) {
            // sessionStorage không khả dụng — mất khả năng phục hồi, không chặn luồng hiện tại.
        }
    }

    function clearPendingHoldCode() {
        try {
            window.sessionStorage.removeItem(pendingHoldKey);
        } catch (e) {
            // bỏ qua.
        }
    }

    function setHold(json, serverNow) {
        var expiresMs = parseTime(json && json.expires_at);
        var serverMs = parseTime(serverNow);
        if (!json || typeof json.code !== 'string' || !Array.isArray(json.seat_ids) || expiresMs === null || serverMs === null) {
            hold = null;
            return;
        }
        hold = {
            code: json.code,
            seatIds: json.seat_ids.slice(),
            expiresMs: expiresMs,
            offsetMs: serverMs - Date.now()
        };
    }

    function loadSeatDetails() {
        return fetch('/api/showtime-seats?showtime_id=' + encodeURIComponent(showtimeId), {
            headers: { Accept: 'application/json' },
            credentials: 'same-origin'
        })
            .then(readJson)
            .then(function (result) {
                var byId = {};
                if (result.status === 200 && result.payload && result.payload.ok === true) {
                    (result.payload.seats || []).forEach(function (seat) {
                        byId[seat.seat_id] = seat;
                    });
                }
                holdSeats = hold.seatIds.map(function (seatId) {
                    var seat = byId[seatId];
                    return seat
                        ? { code: seat.code, priceVnd: seat.price_vnd }
                        : { code: '?', priceVnd: 0 };
                });
            })
            .catch(function () {
                holdSeats = hold.seatIds.map(function () {
                    return { code: '?', priceVnd: 0 };
                });
            });
    }

    function loadConcessions() {
        return fetch(concessionsApi, { headers: { Accept: 'application/json' }, credentials: 'same-origin' })
            .then(readJson)
            .then(function (result) {
                concessionCatalog = (result.status === 200 && result.payload && result.payload.ok === true)
                    ? (result.payload.concessions || []).map(function (row) {
                        return { id: row.id, name: row.name, priceVnd: row.price_vnd };
                    })
                    : [];
            })
            .catch(function () {
                concessionCatalog = [];
            });
    }

    // ---------------------------------------------------------------
    // Giai đoạn: no-hold
    // ---------------------------------------------------------------

    function enterNoHold(text) {
        phase = 'no-hold';
        updatePaymentControls();
        stopCountdown();
        setStatus(text);
        countdownLine.hidden = true;
        seatsBox.textContent = '';
        concessionsBox.textContent = '';
        summaryBox.textContent = '';
        submitButton.hidden = true;
        cancelButton.hidden = true;
        hideCancelConfirm();
        showMessage(text, 'warning', seatPageLink());
    }

    // ---------------------------------------------------------------
    // Giai đoạn: review (Phase A — chưa đặt vé)
    // ---------------------------------------------------------------

    function enterReview() {
        phase = 'review';
        syncSteps();
        setStatus(t('Xác nhận ghế, chọn combo rồi bấm Đặt vé.'));
        renderSeatsPreview();
        renderConcessionPicker();
        renderSummaryPreview();
        submitButton.hidden = false;
        cancelButton.hidden = true;
        startCountdown(function () {
            tickHoldCountdown();
        });
    }

    function tickHoldCountdown() {
        if (hold === null) {
            stopCountdown();
            return;
        }
        var left = hold.expiresMs - (Date.now() + hold.offsetMs);
        if (left <= 0) {
            stopCountdown();
            countdownLine.hidden = true;
            enterNoHold(t('Hết giờ giữ ghế.'));
            return;
        }
        renderCountdown(t('Còn :time'), left);
    }

    function renderSeatsPreview() {
        seatsBox.textContent = '';
        var list = document.createElement('ul');
        list.className = 'list-unstyled mb-0';
        holdSeats.forEach(function (seat) {
            var item = document.createElement('li');
            item.textContent = seat.code + ' — ' + t(':price đồng', { price: formatPrice(seat.priceVnd) });
            list.appendChild(item);
        });
        seatsBox.appendChild(list);
    }

    function renderConcessionPicker() {
        concessionsBox.textContent = '';
        if (concessionCatalog.length === 0) {
            return;
        }
        var list = document.createElement('ul');
        list.className = 'list-unstyled mb-0';
        concessionCatalog.forEach(function (item) {
            var qty = concessionQty[item.id] || 0;
            var row = document.createElement('li');
            row.className = 'd-flex align-items-center gap-2 mb-1';

            var label = document.createElement('span');
            label.className = 'flex-grow-1';
            label.textContent = item.name + ' — ' + t(':price đồng', { price: formatPrice(item.priceVnd) });

            var minus = document.createElement('button');
            minus.type = 'button';
            minus.className = 'btn btn-outline-secondary btn-sm';
            minus.setAttribute('data-combo-minus', String(item.id));
            minus.textContent = '-';

            var count = document.createElement('span');
            count.className = 'mx-1';
            count.setAttribute('data-combo-qty', String(item.id));
            count.textContent = String(qty);

            var plus = document.createElement('button');
            plus.type = 'button';
            plus.className = 'btn btn-outline-secondary btn-sm';
            plus.setAttribute('data-combo-plus', String(item.id));
            plus.textContent = '+';

            row.appendChild(label);
            row.appendChild(minus);
            row.appendChild(count);
            row.appendChild(plus);
            list.appendChild(row);
        });
        concessionsBox.appendChild(list);
    }

    function changeConcessionQty(id, delta) {
        var current = concessionQty[id] || 0;
        var next = current + delta;
        if (next < 0) {
            next = 0;
        }
        if (next > 20) {
            next = 20;
        }
        if (next === 0) {
            delete concessionQty[id];
        } else {
            concessionQty[id] = next;
        }
        var countEl = concessionsBox.querySelector('[data-combo-qty="' + id + '"]');
        if (countEl) {
            countEl.textContent = String(next);
        }
        renderSummaryPreview();
    }

    function seatSubtotal() {
        return holdSeats.reduce(function (sum, seat) {
            return sum + seat.priceVnd;
        }, 0);
    }

    function concessionLines() {
        return concessionCatalog
            .filter(function (item) {
                return (concessionQty[item.id] || 0) > 0;
            })
            .map(function (item) {
                return { concessionId: item.id, quantity: concessionQty[item.id], priceVnd: item.priceVnd };
            });
    }

    function renderSummaryPreview() {
        var combosTotal = concessionLines().reduce(function (sum, line) {
            return sum + line.priceVnd * line.quantity;
        }, 0);
        summaryBox.textContent = t('Tạm tính: :price đồng (giá tạm tính, xác nhận ở bước tiếp theo)', {
            price: formatPrice(seatSubtotal() + combosTotal)
        });
    }

    // ---------------------------------------------------------------
    // Đặt vé
    // ---------------------------------------------------------------

    function buildContact() {
        var contact = {};
        var name = nameInput ? nameInput.value.trim() : '';
        var email = emailInput ? emailInput.value.trim() : '';
        var phone = phoneInput ? phoneInput.value.trim() : '';
        if (name !== '') {
            contact.name = name;
        }
        if (email !== '') {
            contact.email = email;
        }
        if (phone !== '') {
            contact.phone = phone;
        }
        return contact;
    }

    function submitBooking() {
        if (phase !== 'review' || writeBusy || writeLocked || hold === null) {
            return;
        }
        writeBusy = true;
        submitButton.disabled = true;
        panel.setAttribute('aria-busy', 'true');
        // Gửi lại thì bỏ lỗi của lượt trước, kể cả khi lượt này thành công.
        showMessage('', 'info');
        contactInputs.forEach(clearFieldError);

        var body = new URLSearchParams();
        body.append('hold_code', hold.code);
        var contact = buildContact();
        Object.keys(contact).forEach(function (key) {
            body.append('contact[' + key + ']', contact[key]);
        });
        concessionLines().forEach(function (line, index) {
            body.append('concessions[' + index + '][concession_id]', String(line.concessionId));
            body.append('concessions[' + index + '][quantity]', String(line.quantity));
        });

        var headers = {
            Accept: 'application/json',
            'Content-Type': 'application/x-www-form-urlencoded;charset=UTF-8'
        };
        headers[csrfHeader] = csrfToken;

        // Lưu TRƯỚC khi gửi: nếu kết quả không về được (mạng rớt/commit_outcome_unknown), lần
        // tải trang kế tiếp vẫn có hold_code để hỏi lại server xem đơn đã tạo chưa (M1 review).
        savePendingHoldCode(hold.code);

        fetch(bookingsApi, { method: 'POST', headers: headers, body: body.toString(), credentials: 'same-origin' })
            .then(readJson)
            .then(function (result) {
                if ((result.status === 200 || result.status === 201) && result.payload && result.payload.ok === true) {
                    clearPendingHoldCode();
                    enterCreated(result.payload);
                    return;
                }
                handleCreateFailure(result);
            })
            .catch(function () {
                // Chưa rõ kết quả thật: GIỮ pending-hold để còn phục hồi được, không xoá ở đây.
                lockWrites(t('Mất kết nối khi gửi. Chưa rõ thao tác đã được ghi hay chưa. Đừng bấm lại; tải lại trang để xem trạng thái thật.'));
            })
            .then(function () {
                writeBusy = false;
                panel.removeAttribute('aria-busy');
                if (!writeLocked && phase === 'review') {
                    submitButton.disabled = false;
                }
            });
    }

    function handleCreateFailure(result) {
        var code = result.payload && typeof result.payload.error === 'string' ? result.payload.error : '';
        var status = result.status;

        // Mọi nhánh dưới đây là kết quả XÁC ĐỊNH (đơn chắc chắn chưa được tạo) — khác nhánh mất
        // mạng/commit_outcome_unknown (giữ nguyên pending-hold để còn phục hồi).
        if (status === 401 || status === 403) {
            clearPendingHoldCode();
            csrfToken = null;
            lockWrites(t('Phiên làm việc đã thay đổi hoặc hết hạn nên thao tác bị từ chối. Hãy tải lại trang.'));
            return;
        }
        if (code === 'commit_outcome_unknown') {
            lockWrites(t('Chưa rõ thao tác đã được ghi hay chưa. Đừng bấm lại; tải lại trang để xem trạng thái thật.'));
            return;
        }
        if (code === 'hold_not_found' || code === 'hold_not_active' || code === 'hold_expired') {
            clearPendingHoldCode();
            enterNoHold(t('Lượt giữ ghế không còn hiệu lực. Hãy chọn ghế lại.'));
            return;
        }
        if (code === 'showtime_not_on_sale') {
            clearPendingHoldCode();
            lockWrites(t('Suất chiếu không còn mở bán.'));
            return;
        }
        if (code === 'invalid_booking') {
            clearPendingHoldCode();
            var field = result.payload && result.payload.field;
            // Câu ở khung thông báo đầu trang vẫn giữ để trình đọc màn hình đọc qua `aria-live`.
            if (field === 'name' && nameInput) {
                showMessage(t('Vui lòng kiểm tra họ tên.'), 'warning');
                setFieldError(nameInput, t('Vui lòng kiểm tra họ tên.'));
            } else if (field === 'email' && emailInput) {
                showMessage(t('Vui lòng kiểm tra email.'), 'warning');
                setFieldError(emailInput, t('Vui lòng kiểm tra email.'));
            } else if (field === 'phone' && phoneInput) {
                showMessage(t('Vui lòng kiểm tra số điện thoại.'), 'warning');
                setFieldError(phoneInput, t('Vui lòng kiểm tra số điện thoại.'));
            } else {
                showMessage(t('Lựa chọn đồ ăn không hợp lệ, vui lòng kiểm tra lại.'), 'warning');
            }
            return;
        }
        if (status === 429) {
            clearPendingHoldCode();
            showMessage(t('Bạn thao tác quá nhiều lần. Vui lòng thử lại sau ít phút.'), 'warning');
            return;
        }
        clearPendingHoldCode();
        showMessage(t('Hệ thống đang bận, chưa đặt được vé. Vui lòng thử lại.'), 'danger');
    }

    /** Khoá vĩnh viễn: dừng LUÔN đếm ngược hold — không để nó tự đổi thông báo khoá này sau đó. */
    function lockWrites(text) {
        writeLocked = true;
        updatePaymentControls();
        stopCountdown();
        submitButton.disabled = true;
        cancelButton.disabled = true;
        hideCancelConfirm();
        showMessage(text, 'danger', { href: window.location.href, label: t('Tải lại trang') });
    }

    // ---------------------------------------------------------------
    // Giai đoạn: created (Phase B — đã đặt vé, chờ thanh toán)
    // ---------------------------------------------------------------

    /** Vào Phase B với trạng thái THẬT từ server — `applyBookingStatus` tự hiện đúng dù
     *  đơn không còn `pending_payment` (đọc lại sau tải trang, hoặc race hiếm khi vừa tạo). */
    function enterCreated(payload) {
        phase = 'created';
        stopCountdown();
        hold = null;
        writeLocked = false;
        submitButton.disabled = false;
        cancelButton.disabled = false;
        submitButton.hidden = true;
        seatsBox.textContent = '';
        concessionsBox.textContent = '';
        if (nameInput) {
            nameInput.disabled = true;
        }
        if (emailInput) {
            emailInput.disabled = true;
        }
        if (phoneInput) {
            phoneInput.disabled = true;
        }

        booking = {
            code: payload.booking.code,
            expiresMs: parseTime(payload.booking.expires_at),
            offsetMs: (parseTime(payload.server_now) || Date.now()) - Date.now()
        };

        applyBookingStatus(payload.booking);
    }

    function renderCreatedSummary(bookingJson) {
        summaryBox.textContent = '';
        var list = document.createElement('ul');
        list.className = 'list-unstyled mb-2';
        (bookingJson.items || []).forEach(function (item) {
            var row = document.createElement('li');
            row.textContent = item.seat_code + ' (' + t(item.seat_type) + ') — ' + t(':price đồng', { price: formatPrice(item.price_vnd) });
            list.appendChild(row);
        });
        (bookingJson.concessions || []).forEach(function (row) {
            var li = document.createElement('li');
            li.textContent = row.name + ' x' + row.quantity + ' — ' + t(':price đồng', { price: formatPrice(row.line_total_vnd) });
            list.appendChild(li);
        });
        summaryBox.appendChild(list);

        var total = document.createElement('p');
        total.className = 'fw-semibold mb-0';
        total.textContent = t('Tổng: :price đồng', { price: formatPrice(bookingJson.total_vnd) });
        summaryBox.appendChild(total);
    }

    function tickBookingCountdown() {
        updatePaymentControls();
        if (booking === null || booking.expiresMs === null) {
            stopCountdown();
            return;
        }
        var left = booking.expiresMs - (Date.now() + booking.offsetMs);
        if (left <= 0) {
            stopCountdown();
            countdownLine.hidden = true;
            cancelButton.disabled = true;
            hideCancelConfirm();
            refreshBookingStatus();
            return;
        }
        renderCountdown(t('Hết hạn thanh toán trong :time'), left);
    }

    function refreshBookingStatus() {
        if (booking === null) {
            return;
        }
        fetchBookingCurrent(booking.code).then(function (result) {
            if (result.status === 404) {
                clearStoredCode();
                enterNoHold(t('Đơn không còn tồn tại.'));
                return;
            }
            if (result.status === 200 && result.payload && result.payload.ok === true) {
                // Làm mới mốc hết hạn THẬT (lệch giờ hiếm khi sát mốc vẫn còn pending_payment).
                booking.expiresMs = parseTime(result.payload.booking.expires_at);
                booking.offsetMs = (parseTime(result.payload.server_now) || Date.now()) - Date.now();
                applyBookingStatus(result.payload.booking);
                return;
            }
            // Lỗi tạm thời: KHÔNG xoá mã lưu, chỉ báo chưa đọc được — đơn có thể vẫn còn hiệu lực.
            showMessage(t('Không kiểm tra được trạng thái đơn. Hãy tải lại trang.'), 'danger', { href: window.location.href, label: t('Tải lại trang') });
        }).catch(function () {
            showMessage(t('Không kiểm tra được trạng thái đơn. Hãy tải lại trang.'), 'danger', { href: window.location.href, label: t('Tải lại trang') });
        });
    }

    /** Cập nhật hiển thị theo trạng thái THẬT từ server, không tự suy đoán. */
    function applyBookingStatus(bookingJson) {
        booking.status = bookingJson.status;
        updatePaymentControls();
        renderCreatedSummary(bookingJson);
        if (bookingJson.status === 'pending_payment') {
            try {
                window.sessionStorage.setItem(storageKey, bookingJson.code);
            } catch (e) {
                // xem enterCreated()/clearStoredCode().
            }
            setStatus(t('Đơn :code — chờ thanh toán.', { code: bookingJson.code }));
            cancelButton.hidden = false;
            cancelButton.disabled = writeLocked;
            if (booking !== null && booking.expiresMs !== null) {
                startCountdown(function () {
                    tickBookingCountdown();
                });
            } else {
                countdownLine.hidden = true;
            }
            return;
        }
        stopCountdown();
        countdownLine.hidden = true;
        var labels = { cancelled: t('Đơn đã bị hủy.'), expired: t('Đơn đã hết hạn thanh toán.') };
        var text = labels[bookingJson.status] || t('Đơn hiện ở trạng thái: :status', { status: bookingJson.status });
        setStatus(text);
        cancelButton.hidden = true;
        hideCancelConfirm();
        clearStoredCode();
        showMessage(text, 'info', seatPageLink());
    }

    function showCancelConfirm() {
        if (phase !== 'created' || writeBusy || writeLocked || booking === null) {
            return;
        }
        if (!cancelConfirm || !cancelYes || !cancelNo) {
            // Thiếu khung xác nhận (HTML cũ trong cache): không hủy khi chưa hỏi lại.
            showMessage(t('Trang chưa tải đủ để hủy đơn. Hãy tải lại trang.'), 'warning', { href: window.location.href, label: t('Tải lại trang') });
            return;
        }
        cancelConfirm.hidden = false;
        cancelButton.setAttribute('aria-expanded', 'true');
        cancelNo.focus();
    }

    function hideCancelConfirm() {
        var hadFocus = cancelConfirm !== null && !cancelConfirm.hidden && cancelConfirm.contains(document.activeElement);
        if (cancelConfirm) {
            cancelConfirm.hidden = true;
        }
        cancelButton.setAttribute('aria-expanded', 'false');
        if (hadFocus) {
            focusAfterConfirm();
        }
    }

    /** Focus đang ở khung xác nhận mà khung đóng: về nút Hủy nếu còn bấm được, không thì về khung thông báo. */
    function focusAfterConfirm() {
        if (!cancelButton.hidden && !cancelButton.disabled) {
            cancelButton.focus();
            return;
        }
        messageBox.setAttribute('tabindex', '-1');
        messageBox.focus();
    }

    function clearStoredCode() {
        try {
            window.sessionStorage.removeItem(storageKey);
        } catch (e) {
            // bỏ qua — xem enterCreated().
        }
    }

    function cancelBooking(restoreFocus) {
        // Nút Hủy bị khóa (đang đọc lại đơn sau khi đồng hồ về 0) thì nút xác nhận cũng không được gửi.
        if (phase !== 'created' || writeBusy || writeLocked || booking === null || cancelButton.disabled) {
            return;
        }
        writeBusy = true;
        cancelButton.disabled = true;
        panel.setAttribute('aria-busy', 'true');

        var body = new URLSearchParams();
        body.append('code', booking.code);
        var headers = {
            Accept: 'application/json',
            'Content-Type': 'application/x-www-form-urlencoded;charset=UTF-8'
        };
        headers[csrfHeader] = csrfToken;

        fetch(bookingsApi + '/cancel', { method: 'POST', headers: headers, body: body.toString(), credentials: 'same-origin' })
            .then(readJson)
            .then(function (result) {
                if (result.status === 200 && result.payload && result.payload.ok === true) {
                    stopCountdown();
                    countdownLine.hidden = true;
                    clearStoredCode();
                    booking.status = 'cancelled';
                    updatePaymentControls();
                    setStatus(t('Đã hủy đặt vé.'));
                    cancelButton.hidden = true;
                    showMessage(t('Đã hủy đặt vé.'), 'info', seatPageLink());
                    return;
                }
                handleCancelFailure(result);
            })
            .catch(function () {
                lockWrites(t('Mất kết nối khi gửi. Chưa rõ thao tác đã được ghi hay chưa. Đừng bấm lại; tải lại trang để xem trạng thái thật.'));
            })
            .then(function () {
                writeBusy = false;
                panel.removeAttribute('aria-busy');
                if (!writeLocked && phase === 'created') {
                    cancelButton.disabled = false;
                }
                if (restoreFocus === true) {
                    focusAfterConfirm();
                }
            });
    }

    function handleCancelFailure(result) {
        var code = result.payload && typeof result.payload.error === 'string' ? result.payload.error : '';
        var status = result.status;

        if (status === 401 || status === 403) {
            csrfToken = null;
            lockWrites(t('Phiên làm việc đã thay đổi hoặc hết hạn nên thao tác bị từ chối. Hãy tải lại trang.'));
            return;
        }
        if (code === 'commit_outcome_unknown') {
            lockWrites(t('Chưa rõ thao tác đã được ghi hay chưa. Đừng bấm lại; tải lại trang để xem trạng thái thật.'));
            return;
        }
        if (code === 'booking_not_found') {
            clearStoredCode();
            enterNoHold(t('Đơn không còn tồn tại.'));
            return;
        }
        if (code === 'booking_not_cancellable' || code === 'booking_expired') {
            refreshBookingStatus();
            return;
        }
        showMessage(t('Hệ thống đang bận, chưa hủy được đơn. Vui lòng thử lại.'), 'danger');
    }

    // ---------------------------------------------------------------
    // Gắn sự kiện
    // ---------------------------------------------------------------

    submitButton.addEventListener('click', submitBooking);
    cancelButton.addEventListener('click', showCancelConfirm);
    if (cancelYes && cancelNo) {
        cancelYes.addEventListener('click', function () {
            hideCancelConfirm();
            cancelBooking(true);
        });
        cancelNo.addEventListener('click', function () {
            hideCancelConfirm();
            cancelButton.focus();
        });
    }
    contactInputs.forEach(function (input) {
        input.addEventListener('input', function () {
            clearFieldError(input);
        });
    });
    if (payButton) { payButton.addEventListener('click', submitPayment); }

    concessionsBox.addEventListener('click', function (event) {
        var minus = event.target.closest ? event.target.closest('[data-combo-minus]') : null;
        if (minus) {
            changeConcessionQty(minus.getAttribute('data-combo-minus'), -1);
            return;
        }
        var plus = event.target.closest ? event.target.closest('[data-combo-plus]') : null;
        if (plus) {
            changeConcessionQty(plus.getAttribute('data-combo-plus'), 1);
        }
    });

    boot();
})();
