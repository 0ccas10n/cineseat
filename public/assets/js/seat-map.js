/**
 * Sơ đồ ghế — chọn ghế cục bộ và giữ ghế thật qua `/api/holds` (Task 4.3).
 *
 * Chọn ghế trên máy là trạng thái CỤC BỘ. Chỉ khi bấm "Giữ ghế" và API trả thành
 * công trang mới báo "đang giữ"; đếm ngược tính theo `server_now` của API (không tin
 * đồng hồ máy). Không có `#hold-panel` thì trang chỉ chọn cục bộ như trước.
 *
 * Nguyên tắc không được vi phạm:
 * 1. Lỗi tải KHÔNG được biến thành "hết ghế" hay success rỗng: giữ sơ đồ
 *    cũ, đánh dấu chưa cập nhật, khoá chọn tới lần tải thành công kế tiếp.
 * 2. Ghế đã chọn mà không còn khả dụng bị bỏ chọn và được BÁO TÊN, không
 *    giữ lựa chọn sai âm thầm.
 * 3. Phản hồi chồng nhau không được ghi đè trạng thái mới: chỉ nhận phản hồi
 *    của lần tải mới nhất (`requestId` tăng đơn điệu).
 * 4. Mỗi lần chỉ một request ghi; kết quả chưa rõ (`commit_outcome_unknown`, mất mạng)
 *    hoặc mất phiên thì khoá nút giữ, KHÔNG tự gửi lại.
 *
 * Dữ liệu API đưa vào DOM bằng `textContent` / `createElement`, KHÔNG ghép
 * chuỗi HTML từ dữ liệu.
 */
(function () {
    'use strict';

    // Dịch qua `window.cbT` (locale.js); thiếu nó (test jsdom) thì giữ tiếng Việt và chỉ thế tham số `:ten`.
    var t = window.cbT || function (text, params) {
        return (text == null ? '' : String(text)).replace(/:(\w+)/g, function (match, key) {
            return params && key in params ? String(params[key]) : match;
        });
    };

    var reloadButton = document.getElementById('seat-reload');
    var statusLine = document.getElementById('seat-status');
    var messageBox = document.getElementById('seat-message');
    var selectionList = document.getElementById('seat-selection');

    if (!reloadButton || !statusLine || !messageBox) {
        return;
    }

    var MAX_SEATS = 8;

    /** Số thứ tự lần tải — phản hồi cũ bị bỏ qua khi không khớp. */
    var requestId = 0;
    /** true khi dữ liệu trên màn hình KHÔNG còn đúng với DB. */
    var stale = false;
    /** true khi đang tải — chặn thao tác chọn trên dữ liệu chưa chắc đúng. */
    var loading = false;

    /** @type {Array<{seatId:number, code:string, price:number}>} */
    var selection = [];

    /** Trạng thái ghế theo seat_id từ lần tải gần nhất (bản server, chưa áp hold của mình). */
    var seatsById = {};

    /** Thông báo hiện sau lần tải sơ đồ kế tiếp (applySeats xoá khung thông báo). */
    var pendingNotice = null;

    // Khu giữ ghế (tuỳ chọn) ------------------------------------------
    var holdPanel = document.getElementById('hold-panel');
    var holdState = document.getElementById('hold-state');
    var holdCountdown = document.getElementById('hold-countdown');
    var holdSubmit = document.getElementById('hold-submit');
    var holdRelease = document.getElementById('hold-release');
    var holdEnabled = !!(holdPanel && holdState && holdCountdown && holdSubmit && holdRelease);
    var holdApi = holdEnabled ? holdPanel.getAttribute('data-hold-api') || '/api/holds' : '';
    var showtimeId = reloadButton.getAttribute('data-showtime-id') || '';

    /** Hold đang giữ: {code, seatIds:number[], expiresMs, offsetMs} hoặc null. */
    var hold = null;
    /** Lần tải sơ đồ kế tiếp đặt lựa chọn = đúng tập đang giữ. */
    var syncSelectionToHold = false;
    var csrfToken = null;
    var csrfHeader = 'X-CSRF-Token';
    var writeBusy = false;
    /** Khoá vĩnh viễn tới khi tải lại trang (kết quả chưa rõ / mất phiên / suất ngừng bán). */
    var writeLocked = false;
    var countdownTimer = null;
    /** Link "Tiếp tục thanh toán" (Task 8.3) — dựng động, view không có sẵn. */
    var holdContinueLink = null;
    /** Ghế đang focus thì bị khóa trong lúc tải: trả focus vào lưới khi mở lại. */
    var focusWasInGrid = false;

    // ---------------------------------------------------------------
    // Tải trạng thái
    // ---------------------------------------------------------------

    function loadSeats() {
        if (!showtimeId) {
            setStatus(t('Không xác định được suất chiếu.'));
            return Promise.resolve();
        }

        requestId += 1;
        var myRequestId = requestId;
        loading = true;
        setInteractionEnabled(false);
        setStatus(t('Đang tải trạng thái ghế…'));

        return fetch('/api/showtime-seats?showtime_id=' + encodeURIComponent(showtimeId), {
            headers: { Accept: 'application/json' },
            credentials: 'same-origin'
        })
            .then(function (response) {
                return response
                    .json()
                    .catch(function () {
                        throw { kind: 'bad-body' };
                    })
                    .then(function (payload) {
                        return { status: response.status, payload: payload };
                    });
            })
            .then(function (result) {
                // Phản hồi của lần tải cũ: bỏ qua, KHÔNG ghi đè trạng thái mới.
                if (myRequestId !== requestId) {
                    return;
                }

                if (result.status !== 200 || !result.payload || result.payload.ok !== true) {
                    throw { kind: 'api', code: (result.payload && result.payload.error) || '' };
                }
                // `ok:true` mà thiếu danh sách ghế là phản hồi hỏng, không phải "hết ghế".
                if (!Array.isArray(result.payload.seats)) {
                    throw { kind: 'bad-body' };
                }

                applySeats(result.payload.seats);
                stale = false;
                setStatus(t('Đã cập nhật :time.', { time: new Date().toLocaleTimeString(document.documentElement.lang === 'en' ? 'en-GB' : 'vi-VN') }));
            })
            .catch(function (error) {
                if (myRequestId !== requestId) {
                    return;
                }
                pendingNotice = null;
                handleLoadError(error);
            })
            .then(function () {
                if (myRequestId === requestId) {
                    loading = false;
                    setInteractionEnabled(!stale);
                }
            });
    }

    /**
     * Lỗi tải: giữ sơ đồ cũ, đánh dấu chưa cập nhật, khoá chọn. KHÔNG xoá
     * lưới và KHÔNG hiện "hết ghế".
     */
    function handleLoadError(error) {
        stale = true;
        if (focusWasInGrid) {
            // Lưới còn khóa vì dữ liệu cũ: đưa focus tới nút tải lại thay vì để nó rơi mất.
            focusWasInGrid = false;
            var now = document.activeElement;
            if (!now || now === document.body || now.disabled) {
                reloadButton.focus();
            }
        }

        var message;
        var code = error && error.kind === 'api' ? error.code : '';

        if (code === 'showtime_unavailable') {
            message = t('Suất chiếu không còn bán được. Sơ đồ dưới đây có thể đã cũ.');
        } else if (code === 'invalid_request') {
            message = t('Địa chỉ yêu cầu không hợp lệ.');
        } else if (error && error.kind === 'bad-body') {
            message = t('Máy chủ trả về dữ liệu không đọc được. Sơ đồ dưới đây có thể đã cũ.');
        } else {
            message = t('Không tải được trạng thái ghế. Sơ đồ dưới đây có thể đã cũ.');
        }

        setStatus(t('Dữ liệu chưa được cập nhật.'));
        showMessage(message, 'danger');
    }

    /**
     * Áp dữ liệu mới: cập nhật trạng thái từng ghế và loại lựa chọn không còn
     * khả dụng, rồi báo tên từng ghế bị loại.
     */
    function applySeats(seats) {
        seatsById = {};

        for (var i = 0; i < seats.length; i += 1) {
            seatsById[seats[i].seat_id] = seats[i];
        }

        if (syncSelectionToHold && hold) {
            selection = [];
            for (var h = 0; h < hold.seatIds.length; h += 1) {
                var heldSeat = seatsById[hold.seatIds[h]];
                if (heldSeat) {
                    selection.push({ seatId: heldSeat.seat_id, code: heldSeat.code, price: heldSeat.price_vnd });
                }
            }
        }
        syncSelectionToHold = false;

        var lost = [];
        var kept = [];

        for (var j = 0; j < selection.length; j += 1) {
            var chosen = selection[j];
            var fresh = effectiveSeat(seatsById[chosen.seatId]);

            if (fresh && fresh.selectable === true) {
                // Giá lấy lại từ dữ liệu MỚI, không dùng giá cũ đã lỗi thời.
                kept.push({ seatId: chosen.seatId, code: fresh.code, price: fresh.price_vnd });
            } else {
                lost.push(chosen.code);
            }
        }
        selection = kept;

        refreshButtons();

        var lostText = lost.length > 0 ? t('Ghế không còn khả dụng và đã bỏ chọn: :seats.', { seats: lost.join(', ') }) : '';
        if (pendingNotice !== null) {
            showMessage(pendingNotice.text + (lostText !== '' ? ' ' + lostText : ''), pendingNotice.variant, pendingNotice.link);
            pendingNotice = null;
        } else if (lostText !== '') {
            showMessage(lostText, 'warning');
        } else {
            showMessage('', 'info');
        }

        renderSelection();
        renderHold();
    }

    // ---------------------------------------------------------------
    // Trạng thái từng ghế
    // ---------------------------------------------------------------

    /**
     * Ghế server báo `held` nhưng thuộc hold của chính mình ⇒ coi là chọn được
     * (để bỏ chọn/đổi tập) và đánh dấu `mine`. Không đổi `seatsById`.
     */
    function effectiveSeat(seat) {
        if (!seat || !hold || seat.status !== 'held' || hold.seatIds.indexOf(seat.seat_id) === -1) {
            return seat;
        }
        var copy = {};
        for (var key in seat) {
            if (Object.prototype.hasOwnProperty.call(seat, key)) {
                copy[key] = seat[key];
            }
        }
        copy.selectable = true;
        copy.mine = true;
        return copy;
    }

    function refreshButtons() {
        var buttons = document.querySelectorAll('button[data-seat-id]');
        for (var k = 0; k < buttons.length; k += 1) {
            var current = effectiveSeat(seatsById[parseInt(buttons[k].getAttribute('data-seat-id'), 10)]);
            if (current) {
                applySeatState(buttons[k], current);
            }
        }
        syncRovingStop();
    }

    /** Đồng bộ 1 button với trạng thái hiệu lực. Ghế không `selectable` bị `disabled`. */
    function applySeatState(button, seat) {
        var isSelected = isChosen(seat.seat_id);

        button.setAttribute('data-status', seat.status);
        button.setAttribute('aria-pressed', isSelected ? 'true' : 'false');
        button.setAttribute('aria-label', seatLabel(seat, isSelected));
        button.disabled = seat.selectable !== true;

        if (seat.selectable !== true && isSelected) {
            // Vừa mất khả dụng: bỏ pressed ngay thay vì giữ nút bị khoá.
            button.setAttribute('aria-pressed', 'false');
        }

        button.className =
            'seat seat-status-' + seat.status
            + (seat.mine ? ' seat-mine' : '')
            + (seat.selectable === true ? '' : ' seat-locked');
    }

    /**
     * Nhãn bằng CHỮ (không chỉ màu): hàng, ghế, loại, giá, trạng thái, và
     * đã chọn hay chưa.
     */
    function seatLabel(seat, isSelected) {
        var parts = [
            t('Hàng :row', { row: seat.row_label }),
            t('ghế :seat', { seat: seat.code }),
            t(seat.seat_type),
            t(':price đồng', { price: formatPrice(seat.price_vnd) }),
            seat.mine ? t('bạn đang giữ') : t(seat.status_label)
        ];

        if (isSelected) {
            parts.push(t('đã chọn'));
        }
        if (seat.selectable !== true) {
            parts.push(t('không thể chọn'));
        }

        return parts.join(', ');
    }

    function findSeatButton(seatId) {
        return document.querySelector('button[data-seat-id="' + seatId + '"]');
    }

    function seatCode(seatId) {
        return seatsById[seatId] ? seatsById[seatId].code : String(seatId);
    }

    // ---------------------------------------------------------------
    // Chọn / bỏ chọn (chỉ trên máy)
    // ---------------------------------------------------------------

    function toggleSeat(button) {
        if (!button || stale || loading || writeBusy) {
            return;
        }

        var seatId = parseInt(button.getAttribute('data-seat-id'), 10);
        var seat = effectiveSeat(seatsById[seatId]);

        // Dữ liệu chưa tải (seatsById rỗng) hoặc ghế không còn trống ⇒ bỏ qua.
        if (!seat || seat.selectable !== true) {
            return;
        }

        if (isChosen(seatId)) {
            selection = selection.filter(function (item) {
                return item.seatId !== seatId;
            });
        } else {
            selection.push({ seatId: seatId, code: seat.code, price: seat.price_vnd });
        }

        refreshButtons();
        renderSelection();
    }

    function isChosen(seatId) {
        for (var i = 0; i < selection.length; i += 1) {
            if (selection[i].seatId === seatId) {
                return true;
            }
        }
        return false;
    }

    function selectionIds() {
        return selection.map(function (item) {
            return item.seatId;
        }).sort(function (a, b) {
            return a - b;
        });
    }

    function selectionMatchesHold() {
        return hold !== null && selectionIds().join(',') === hold.seatIds.slice().sort(function (a, b) {
            return a - b;
        }).join(',');
    }

    /**
     * Tóm tắt lựa chọn. Tổng tính lại từ giá trong lựa chọn (lấy từ dữ liệu
     * API mới nhất) — CHỈ để hiển thị, không phải giá thanh toán và không
     * tạo đơn.
     */
    function renderSelection() {
        if (!selectionList) {
            return;
        }

        selectionList.textContent = '';

        if (selection.length === 0) {
            var empty = document.createElement('li');
            empty.className = 'text-muted';
            empty.textContent = t('Chưa chọn ghế nào.');
            selectionList.appendChild(empty);
            return;
        }

        var total = 0;
        for (var i = 0; i < selection.length; i += 1) {
            total += selection[i].price;

            var item = document.createElement('li');

            var code = document.createElement('strong');
            code.textContent = selection[i].code;

            var price = document.createElement('span');
            price.className = 'text-muted';
            price.textContent = ' — ' + t(':price đồng', { price: formatPrice(selection[i].price) });

            var remove = document.createElement('button');
            remove.type = 'button';
            remove.className = 'btn btn-link btn-sm p-0 ms-2';
            remove.setAttribute('data-seat-remove', String(selection[i].seatId));
            remove.textContent = t('Bỏ chọn');
            remove.setAttribute('aria-label', t('Bỏ chọn ghế :seat', { seat: selection[i].code }));

            item.appendChild(code);
            item.appendChild(price);
            item.appendChild(remove);
            selectionList.appendChild(item);
        }

        var note;
        if (selectionMatchesHold()) {
            note = t('(đang giữ)');
        } else if (hold !== null) {
            note = t('(khác ghế đang giữ — bấm cập nhật để đổi)');
        } else {
            note = t('(chưa giữ chỗ)');
        }

        var summary = document.createElement('li');
        summary.className = 'fw-semibold';
        summary.textContent =
            t('Tổng :count ghế: :price đồng', { count: selection.length, price: formatPrice(total) }) + ' ' + note;
        selectionList.appendChild(summary);
    }

    // ---------------------------------------------------------------
    // Giữ ghế qua API
    // ---------------------------------------------------------------

    /** `…THH:MM:SS.uuuuuuZ` → ms; cắt còn 3 chữ số vì Date chỉ chắc chắn đọc ms. */
    function parseTime(value) {
        var ms = typeof value === 'string' ? Date.parse(value.replace(/\.(\d{3})\d*Z$/, '.$1Z')) : NaN;
        return Number.isNaN(ms) ? null : ms;
    }

    function setHold(json, serverNow) {
        var expiresMs = parseTime(json && json.expires_at);
        var serverMs = parseTime(serverNow);
        if (!json || typeof json.code !== 'string' || !Array.isArray(json.seat_ids) || expiresMs === null || serverMs === null) {
            clearHold();
            return;
        }
        hold = {
            code: json.code,
            seatIds: json.seat_ids.slice(),
            expiresMs: expiresMs,
            // Lệch giữa đồng hồ server và máy: đếm ngược theo giờ server.
            offsetMs: serverMs - Date.now()
        };
        syncSelectionToHold = true;
        startCountdown();
        renderHold();
    }

    function clearHold() {
        hold = null;
        stopCountdown();
        renderHold();
    }

    function remainingMs() {
        return hold === null ? 0 : hold.expiresMs - (Date.now() + hold.offsetMs);
    }

    function startCountdown() {
        stopCountdown();
        tick();
        countdownTimer = window.setInterval(tick, 1000);
    }

    function stopCountdown() {
        if (countdownTimer !== null) {
            window.clearInterval(countdownTimer);
            countdownTimer = null;
        }
    }

    function tick() {
        if (hold === null) {
            stopCountdown();
            return;
        }
        var left = remainingMs();
        if (left <= 0) {
            onCountdownEnded();
            return;
        }
        var seconds = Math.ceil(left / 1000);
        var mm = Math.floor(seconds / 60);
        var ss = seconds % 60;
        holdCountdown.textContent = t('Còn :time', { time: (mm < 10 ? '0' : '') + mm + ':' + (ss < 10 ? '0' : '') + ss });
    }

    /**
     * Hết giờ trên máy: hỏi lại server (nguồn sự thật), không tự giữ lại. Server chỉ trả
     * hold khi `expires_at > server_now`, nên thời gian còn lại tính lại luôn dương và
     * lần kiểm kế tiếp cách ít nhất một nhịp đếm (1 giây).
     */
    function onCountdownEnded() {
        clearHold();
        pendingNotice = { text: t('Đã hết thời gian giữ ghế. Hãy chọn và giữ lại nếu còn trống.'), variant: 'warning' };
        loadCurrent(false)
            .catch(function () {
                return null;
            })
            .then(loadSeats);
    }

    function renderHold() {
        if (!holdEnabled) {
            return;
        }
        ensureHoldContinueLink();
        if (hold === null) {
            holdState.textContent = t('Bạn chưa giữ ghế nào.');
            holdCountdown.textContent = '';
        } else {
            holdState.textContent = t('Bạn đang giữ :count ghế: :seats.', {
                count: hold.seatIds.length,
                seats: hold.seatIds.map(seatCode).join(', ')
            });
        }
        holdCountdown.hidden = hold === null;
        holdRelease.hidden = hold === null;
        if (holdContinueLink) {
            holdContinueLink.hidden = hold === null;
            if (hold !== null) {
                holdContinueLink.href = '/checkout?showtime_id=' + encodeURIComponent(showtimeId);
            }
        }
        holdSubmit.textContent = hold === null ? t('Giữ ghế đã chọn') : t('Cập nhật ghế đang giữ');
        // Một nút chính mỗi lúc: đang giữ thì bước tiếp theo là thanh toán.
        holdSubmit.className = hold === null ? 'btn btn-primary' : 'btn btn-outline-primary';
        holdSubmit.disabled = writeBusy || writeLocked;
        holdRelease.disabled = writeBusy || writeLocked;
    }

    /** Dựng link "Tiếp tục thanh toán" một lần, cạnh nút Bỏ giữ (Task 8.3 — D3). */
    function ensureHoldContinueLink() {
        if (holdContinueLink !== null) {
            return;
        }
        holdContinueLink = document.createElement('a');
        holdContinueLink.id = 'hold-continue';
        holdContinueLink.className = 'btn btn-primary';
        holdContinueLink.textContent = t('Tiếp tục thanh toán');
        holdContinueLink.hidden = true;
        holdRelease.parentNode.appendChild(holdContinueLink);
    }

    /**
     * `GET /api/holds/current`. `start` = true chỉ khi khách bấm giữ ghế mà chưa có
     * token: server mới tạo session khách. Áp token và hold (nếu có) vào trạng thái.
     */
    function loadCurrent(start) {
        var url = holdApi + '/current?showtime_id=' + encodeURIComponent(showtimeId) + (start ? '&start=1' : '');
        return fetch(url, { headers: { Accept: 'application/json' }, credentials: 'same-origin' })
            .then(readJson)
            .then(function (result) {
                if (result.status !== 200 || !result.payload || result.payload.ok !== true) {
                    throw { kind: 'api', status: result.status };
                }
                var payload = result.payload;
                csrfToken = typeof payload.csrf_token === 'string' ? payload.csrf_token : null;
                if (typeof payload.csrf_header === 'string' && payload.csrf_header !== '') {
                    csrfHeader = payload.csrf_header;
                }
                if (payload.hold) {
                    setHold(payload.hold, payload.server_now);
                } else {
                    clearHold();
                }
                return payload;
            });
    }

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

    function ensureToken() {
        return csrfToken !== null ? Promise.resolve() : loadCurrent(true).then(function () {
            if (csrfToken === null) {
                throw { kind: 'api', status: 401 };
            }
        });
    }

    /** POST form-urlencoded kèm header CSRF; `seat_ids[]` lặp theo từng ghế. */
    function postWrite(path, fields, seatIds) {
        var body = new URLSearchParams();
        Object.keys(fields).forEach(function (key) {
            body.append(key, fields[key]);
        });
        (seatIds || []).forEach(function (id) {
            body.append('seat_ids[]', String(id));
        });
        var headers = {
            Accept: 'application/json',
            'Content-Type': 'application/x-www-form-urlencoded;charset=UTF-8'
        };
        headers[csrfHeader] = csrfToken;

        return fetch(holdApi + path, {
            method: 'POST',
            headers: headers,
            body: body.toString(),
            credentials: 'same-origin'
        }).then(readJson);
    }

    function runWrite(work) {
        if (!holdEnabled || writeBusy || writeLocked) {
            return;
        }
        writeBusy = true;
        holdPanel.setAttribute('aria-busy', 'true');
        renderHold();

        work()
            .catch(function (error) {
                // Không biết request đã tới server chưa ⇒ xử lý như kết quả chưa rõ.
                if (error && error.kind === 'api') {
                    handleWriteFailure({ status: error.status, payload: null });
                } else {
                    lockWrites(t('Mất kết nối khi gửi. Chưa rõ thao tác đã được ghi hay chưa. Đừng bấm lại; tải lại trang để xem trạng thái thật.'));
                }
            })
            .then(function () {
                writeBusy = false;
                holdPanel.removeAttribute('aria-busy');
                renderHold();
            });
    }

    function submitHold() {
        if (writeBusy || writeLocked) {
            return;
        }
        var ids = selectionIds();
        if (ids.length === 0) {
            showMessage(hold !== null
                ? t('Chọn ít nhất 1 ghế để cập nhật. Muốn trả hết ghế, bấm "Bỏ giữ".')
                : t('Chọn ít nhất 1 ghế trống rồi bấm giữ.'), 'warning');
            return;
        }
        if (ids.length > MAX_SEATS) {
            showMessage(t('Mỗi lần giữ tối đa :max ghế.', { max: MAX_SEATS }), 'warning');
            return;
        }

        runWrite(function () {
            return ensureToken().then(function () {
                return hold !== null
                    ? postWrite('/replace', { code: hold.code }, ids)
                    : postWrite('', { showtime_id: showtimeId }, ids);
            }).then(function (result) {
                if ((result.status === 200 || result.status === 201) && result.payload && result.payload.ok === true) {
                    setHold(result.payload.hold, result.payload.server_now);
                    pendingNotice = { text: t('Đã giữ :count ghế. Hãy hoàn tất trước khi hết giờ.', { count: ids.length }), variant: 'success' };
                    return loadSeats();
                }
                return handleWriteFailure(result);
            });
        });
    }

    function releaseHold() {
        if (hold === null || writeBusy || writeLocked) {
            return;
        }
        var code = hold.code;
        runWrite(function () {
            return ensureToken().then(function () {
                return postWrite('/release', { code: code });
            }).then(function (result) {
                if (result.status === 200 && result.payload && result.payload.ok === true) {
                    clearHold();
                    pendingNotice = { text: t('Đã bỏ giữ ghế.'), variant: 'info' };
                    return loadSeats();
                }
                return handleWriteFailure(result);
            });
        });
    }

    function handleWriteFailure(result) {
        var code = result.payload && typeof result.payload.error === 'string' ? result.payload.error : '';
        var status = result.status;

        if (status === 401 || status === 403) {
            csrfToken = null;
            lockWrites(t('Phiên làm việc đã thay đổi hoặc hết hạn nên thao tác bị từ chối.'));
            return Promise.resolve();
        }
        if (code === 'commit_outcome_unknown') {
            lockWrites(t('Chưa rõ thao tác đã được ghi hay chưa. Đừng bấm lại; tải lại trang để xem trạng thái thật.'));
            return Promise.resolve();
        }
        if (code === 'seats_unavailable') {
            var taken = Array.isArray(result.payload.seat_ids) ? result.payload.seat_ids.map(seatCode).join(', ') : '';
            pendingNotice = { text: taken
                ? t('Ghế đã có người khác giữ: :seats. Đã tải lại sơ đồ.', { seats: taken })
                : t('Ghế đã có người khác giữ. Đã tải lại sơ đồ.'), variant: 'warning' };
            return loadSeats();
        }
        if (code === 'hold_expired') {
            clearHold();
            pendingNotice = { text: t('Lượt giữ ghế đã hết hạn. Hãy chọn và giữ lại nếu còn trống.'), variant: 'warning' };
            return loadSeats();
        }
        if (code === 'hold_not_found' || code === 'hold_not_active' || code === 'active_hold_exists') {
            clearHold();
            pendingNotice = {
                text: code === 'active_hold_exists'
                    ? t('Bạn đã có lượt giữ ghế khác cho suất này (có thể ở tab khác). Đã tải lại.')
                    : t('Lượt giữ ghế không còn hiệu lực. Đã tải lại.'),
                variant: 'warning'
            };
            return loadCurrent(false).catch(function () {
                return null;
            }).then(loadSeats);
        }
        if (code === 'showtime_not_on_sale') {
            lockWrites(t('Suất chiếu không còn mở bán.'));
            return Promise.resolve();
        }
        if (status === 429) {
            showMessage(t('Bạn thao tác quá nhiều lần. Vui lòng thử lại sau ít phút.'), 'warning');
        } else if (code === 'invalid_seats' || code === 'invalid_request') {
            showMessage(t('Lựa chọn ghế không hợp lệ (tối đa :max ghế). Hãy chọn lại.', { max: MAX_SEATS }), 'warning');
        } else {
            showMessage(t('Hệ thống đang bận, chưa giữ được ghế. Vui lòng thử lại.'), 'danger');
        }
        return Promise.resolve();
    }

    function lockWrites(text) {
        writeLocked = true;
        showMessage(text, 'danger', { href: window.location.href, label: t('Tải lại trang') });
        renderHold();
    }

    // ---------------------------------------------------------------
    // Bàn phím: một điểm dừng Tab cho cả lưới, mũi tên chuyển ghế kề
    // ---------------------------------------------------------------

    function onKeydown(event) {
        var button = event.target;

        if (!button || button.tagName !== 'BUTTON' || !button.hasAttribute('data-seat-id')) {
            return;
        }

        var column = parseInt(button.style.gridColumn, 10);
        if (Number.isNaN(column)) {
            return;
        }

        var row = button.parentNode;
        var offsetX = 0;
        var offsetY = 0;

        switch (event.key) {
            case 'ArrowLeft':
                offsetX = -1;
                break;
            case 'ArrowRight':
                offsetX = 1;
                break;
            case 'ArrowUp':
                offsetY = -1;
                break;
            case 'ArrowDown':
                offsetY = 1;
                break;
            default:
                return;
        }

        // Bỏ qua ghế khóa và cột trống: đi tiếp theo hướng phím tới ghế bật kế tiếp, để mọi ghế còn trống đều tới được
        // bằng bàn phím khi lưới chỉ có một điểm dừng Tab.
        var target = offsetY !== 0 ? nearestInNextRows(row.parentNode, column, offsetY) : nextInRow(row, column, offsetX);

        if (!target) {
            // Tới mép lưới hoặc không còn ghế bật theo hướng đó: giữ focus tại chỗ.
            return;
        }

        event.preventDefault();
        target.focus();
    }

    /**
     * Roving tabindex: cả lưới chỉ có MỘT điểm dừng Tab (ghế `tabindex=0`), các ghế còn lại `-1` và đi tới bằng mũi
     * tên. Giữ điểm dừng hiện tại nếu ghế đó còn bật, không thì lấy ghế bật đầu tiên. Không ghế nào bật (đang tải)
     * thì giữ nguyên, vì nút `disabled` không nhận focus.
     */
    function syncRovingStop() {
        var buttons = document.querySelectorAll('button[data-seat-id]');
        var stop = null;
        var first = null;
        for (var i = 0; i < buttons.length; i += 1) {
            if (buttons[i].disabled) {
                continue;
            }
            if (first === null) {
                first = buttons[i];
            }
            if (stop === null && buttons[i].getAttribute('tabindex') === '0') {
                stop = buttons[i];
            }
        }
        stop = stop || first;
        if (stop !== null) {
            setRovingStop(stop, buttons);
        }
    }

    function setRovingStop(stop, buttons) {
        var all = buttons || document.querySelectorAll('button[data-seat-id]');
        for (var i = 0; i < all.length; i += 1) {
            all[i].setAttribute('tabindex', all[i] === stop ? '0' : '-1');
        }
    }

    function nextInRow(row, column, step) {
        var best = null;
        var buttons = row.querySelectorAll('button[data-seat-id]');
        for (var i = 0; i < buttons.length; i += 1) {
            var col = parseInt(buttons[i].style.gridColumn, 10);
            if (buttons[i].disabled || Number.isNaN(col) || (col - column) * step <= 0) {
                continue;
            }
            if (best === null || Math.abs(col - column) < Math.abs(parseInt(best.style.gridColumn, 10) - column)) {
                best = buttons[i];
            }
        }
        return best;
    }

    /** Hàng kế theo hướng có ít nhất một ghế bật; lấy ghế bật gần cột hiện tại nhất. */
    function nearestInNextRows(rowElement, column, step) {
        var rows = Array.prototype.slice.call(document.querySelectorAll('.seat-row'));
        for (var r = rows.indexOf(rowElement) + step; r >= 0 && r < rows.length; r += step) {
            var best = null;
            var buttons = rows[r].querySelectorAll('button[data-seat-id]');
            for (var i = 0; i < buttons.length; i += 1) {
                var col = parseInt(buttons[i].style.gridColumn, 10);
                if (buttons[i].disabled || Number.isNaN(col)) {
                    continue;
                }
                if (best === null || Math.abs(col - column) < Math.abs(parseInt(best.style.gridColumn, 10) - column)) {
                    best = buttons[i];
                }
            }
            if (best !== null) {
                return best;
            }
        }
        return null;
    }

    // ---------------------------------------------------------------
    // Trợ giúp hiển thị
    // ---------------------------------------------------------------

    function setStatus(text) {
        statusLine.textContent = text;
    }

    /** Thông báo dùng textContent — không chèn HTML từ server. */
    function showMessage(text, variant, link) {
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

    /**
     * Tạm khoá chọn khi dữ liệu đang tải hoặc đã cũ. Nút tải lại LUÔN bật
     * để người dùng thoát được trạng thái kẹt.
     */
    function setInteractionEnabled(enabled) {
        var active = document.activeElement;
        if (!enabled && active && active.tagName === 'BUTTON' && active.hasAttribute('data-seat-id')) {
            // Khóa nút đang focus làm focus rơi về body; nhớ để trả lại khi lưới mở lại.
            focusWasInGrid = true;
        }
        var buttons = document.querySelectorAll('button[data-seat-id]');
        for (var i = 0; i < buttons.length; i += 1) {
            var seat = effectiveSeat(seatsById[parseInt(buttons[i].getAttribute('data-seat-id'), 10)]);
            if (seat && seat.selectable === true) {
                buttons[i].disabled = !enabled;
            }
        }
        syncRovingStop();
        if (enabled && focusWasInGrid) {
            focusWasInGrid = false;
            var now = document.activeElement;
            // Chỉ trả focus khi người dùng chưa tự chuyển đi nơi khác (focus rơi về body, hoặc còn nằm trên nút đã khóa).
            if (!now || now === document.body || now.disabled) {
                var stop = document.querySelector('button[data-seat-id][tabindex="0"]:not([disabled])');
                (stop || reloadButton).focus();
            }
        }
    }

    function formatPrice(value) {
        return String(value).replace(/\B(?=(\d{3})+(?!\d))/g, '.');
    }

    // ---------------------------------------------------------------
    // Gắn sự kiện
    // ---------------------------------------------------------------

    reloadButton.addEventListener('click', function () {
        loadSeats();
    });

    document.addEventListener('click', function (event) {
        var remove = event.target.closest ? event.target.closest('[data-seat-remove]') : null;
        if (remove) {
            toggleSeat(findSeatButton(parseInt(remove.getAttribute('data-seat-remove'), 10)));
            return;
        }

        var button = event.target.closest ? event.target.closest('button[data-seat-id]') : null;
        if (button) {
            toggleSeat(button);
        }
    });

    document.addEventListener('keydown', onKeydown);
    // Ghế vừa nhận focus (chuột, mũi tên) trở thành điểm dừng Tab mới của lưới.
    document.addEventListener('focus', function (event) {
        var target = event.target;
        if (target && target.tagName === 'BUTTON' && target.hasAttribute('data-seat-id') && !target.disabled) {
            setRovingStop(target);
        }
    }, true);

    renderSelection();
    if (holdEnabled) {
        holdSubmit.addEventListener('click', submitHold);
        holdRelease.addEventListener('click', releaseHold);
        renderHold();
        // Hold sẵn có (tải lại trang khi đang giữ) phải biết TRƯỚC khi áp sơ đồ.
        loadCurrent(false)
            .catch(function () {
                pendingNotice = { text: t('Chưa kiểm tra được ghế bạn đang giữ. Bấm "Tải lại trạng thái ghế" để thử lại.'), variant: 'warning' };
            })
            .then(loadSeats);
    } else {
        loadSeats();
    }
})();
