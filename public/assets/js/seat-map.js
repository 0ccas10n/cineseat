/**
 * Sơ đồ ghế — chọn ghế CỤC BỘ (Task 4.3 phần consumer).
 *
 * Phạm vi: hiển thị trạng thái ghế từ API + chọn/bỏ chọn trên máy người
 * dùng. KHÔNG giữ ghế thật: không POST, không session, không countdown.
 * Trước khi có bước giữ ghế, lựa chọn ở đây KHÔNG bảo đảm ghế còn trống —
 * trang hiện đã nói rõ điều đó.
 *
 * Ba nguyên tắc không được vi phạm:
 * 1. Lỗi tải KHÔNG được biến thành "hết ghế" hay success rỗng: giữ sơ đồ
 *    cũ, đánh dấu chưa cập nhật, khoá chọn tới lần tải thành công kế tiếp.
 * 2. Ghế đã chọn mà không còn `available` bị bỏ chọn và được BÁO TÊN, không
 *    giữ lựa chọn sai âm thầm.
 * 3. Phản hồi chồng nhau không được ghi đè trạng thái mới: chỉ nhận phản hồi
 *    của lần tải mới nhất (`requestId` tăng đơn điệu).
 *
 * Dữ liệu API đưa vào DOM bằng `textContent` / `createElement`, KHÔNG ghép
 * chuỗi HTML từ dữ liệu.
 */
(function () {
    'use strict';

    var reloadButton = document.getElementById('seat-reload');
    var statusLine = document.getElementById('seat-status');
    var messageBox = document.getElementById('seat-message');
    var selectionList = document.getElementById('seat-selection');

    if (!reloadButton || !statusLine || !messageBox) {
        return;
    }

    /** Số thứ tự lần tải — phản hồi cũ bị bỏ qua khi không khớp. */
    var requestId = 0;
    /** true khi dữ liệu trên màn hình KHÔNG còn đúng với DB. */
    var stale = false;
    /** true khi đang tải — chặn thao tác chọn trên dữ liệu chưa chắc đúng. */
    var loading = false;

    /** @type {Array<{seatId:number, code:string, price:number}>} */
    var selection = [];

    /** Trạng thái ghế theo seat_id từ lần tải gần nhất. */
    var seatsById = {};

    // ---------------------------------------------------------------
    // Tải trạng thái
    // ---------------------------------------------------------------

    function loadSeats() {
        var showtimeId = reloadButton.getAttribute('data-showtime-id');
        if (!showtimeId) {
            setStatus('Không xác định được suất chiếu.');
            return;
        }

        requestId += 1;
        var myRequestId = requestId;
        loading = true;
        setInteractionEnabled(false);
        setStatus('Đang tải trạng thái ghế…');

        fetch('/api/showtime-seats?showtime_id=' + encodeURIComponent(showtimeId), {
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

                applySeats(result.payload.seats || []);
                stale = false;
                setStatus('Đã cập nhật ' + new Date().toLocaleTimeString('vi-VN') + '.');
            })
            .catch(function (error) {
                if (myRequestId !== requestId) {
                    return;
                }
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

        var message;
        var code = error && error.kind === 'api' ? error.code : '';

        if (code === 'showtime_unavailable') {
            message = 'Suất chiếu không còn bán được. Sơ đồ dưới đây có thể đã cũ.';
        } else if (code === 'invalid_request') {
            message = 'Địa chỉ yêu cầu không hợp lệ.';
        } else if (error && error.kind === 'bad-body') {
            message = 'Máy chủ trả về dữ liệu không đọc được. Sơ đồ dưới đây có thể đã cũ.';
        } else {
            message = 'Không tải được trạng thái ghế. Sơ đồ dưới đây có thể đã cũ.';
        }

        setStatus('Dữ liệu chưa được cập nhật.');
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

        var lost = [];
        var kept = [];

        for (var j = 0; j < selection.length; j += 1) {
            var chosen = selection[j];
            var fresh = seatsById[chosen.seatId];

            if (fresh && fresh.selectable === true) {
                // Giá lấy lại từ dữ liệu MỚI, không dùng giá cũ đã lỗi thời.
                kept.push({ seatId: chosen.seatId, code: fresh.code, price: fresh.price_vnd });
            } else {
                lost.push(chosen.code);
            }
        }
        selection = kept;

        var buttons = document.querySelectorAll('button[data-seat-id]');
        for (var k = 0; k < buttons.length; k += 1) {
            var current = seatsById[parseInt(buttons[k].getAttribute('data-seat-id'), 10)];
            if (current) {
                applySeatState(buttons[k], current);
            }
        }

        if (lost.length > 0) {
            showMessage('Ghế không còn khả dụng và đã bỏ chọn: ' + lost.join(', ') + '.', 'warning');
        } else {
            showMessage('', 'info');
        }

        renderSelection();
    }

    // ---------------------------------------------------------------
    // Trạng thái từng ghế
    // ---------------------------------------------------------------

    /**
     * Đồng bộ 1 button với trạng thái server. Ghế không `selectable` bị
     * `disabled` (kể cả hết hạn — batch này KHÔNG làm expiry).
     */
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
            'seat seat-status-' + seat.status + (seat.selectable === true ? '' : ' seat-locked');
    }

    /**
     * Nhãn bằng CHỮ (không chỉ màu): hàng, ghế, loại, giá, trạng thái, và
     * đã chọn hay chưa.
     */
    function seatLabel(seat, isSelected) {
        var parts = [
            'Hàng ' + seat.row_label,
            'ghế ' + seat.code,
            seat.seat_type,
            formatPrice(seat.price_vnd) + ' đồng',
            seat.status_label
        ];

        if (isSelected) {
            parts.push('đã chọn');
        }
        if (seat.selectable !== true) {
            parts.push('không thể chọn');
        }

        return parts.join(', ');
    }

    function findSeatButton(seatId) {
        return document.querySelector('button[data-seat-id="' + seatId + '"]');
    }

    // ---------------------------------------------------------------
    // Chọn / bỏ chọn (chỉ trên máy)
    // ---------------------------------------------------------------

    function toggleSeat(button) {
        if (!button || stale || loading) {
            return;
        }

        var seatId = parseInt(button.getAttribute('data-seat-id'), 10);
        var seat = seatsById[seatId];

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

        var buttons = document.querySelectorAll('button[data-seat-id]');
        for (var i = 0; i < buttons.length; i += 1) {
            var current = seatsById[parseInt(buttons[i].getAttribute('data-seat-id'), 10)];
            if (current) {
                applySeatState(buttons[i], current);
            }
        }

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
            empty.textContent = 'Chưa chọn ghế nào.';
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
            price.textContent = ' — ' + formatPrice(selection[i].price) + ' đồng';

            var remove = document.createElement('button');
            remove.type = 'button';
            remove.className = 'btn btn-link btn-sm p-0 ms-2';
            remove.setAttribute('data-seat-remove', String(selection[i].seatId));
            remove.textContent = 'Bỏ chọn';
            remove.setAttribute('aria-label', 'Bỏ chọn ghế ' + selection[i].code);

            item.appendChild(code);
            item.appendChild(price);
            item.appendChild(remove);
            selectionList.appendChild(item);
        }

        var summary = document.createElement('li');
        summary.className = 'fw-semibold';
        summary.textContent =
            'Tổng ' + selection.length + ' ghế: ' + formatPrice(total) + ' đồng (chưa giữ chỗ)';
        selectionList.appendChild(summary);
    }

    // ---------------------------------------------------------------
    // Bàn phím: mũi tên chuyển ghế kề (button KHÔNG tự có)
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

        var target;

        if (offsetY !== 0) {
            var rows = Array.prototype.slice.call(document.querySelectorAll('.seat-row'));
            var index = rows.indexOf(row.parentNode);
            var targetRow = rows[index + offsetY];
            if (!targetRow) {
                return;
            }
            // Ưu tiên ghế cùng cột, không có thì lấy ghế đầu hàng kế.
            target =
                seatAtColumn(targetRow, column) ||
                targetRow.querySelector('button[data-seat-id]');
        } else {
            target = seatAtColumn(row, column + offsetX);
        }

        if (!target || target.disabled) {
            // Tới mép lưới hoặc ghế bị khoá: giữ focus tại chỗ, không nhảy.
            return;
        }

        event.preventDefault();
        target.focus();
    }

    function seatAtColumn(scope, column) {
        var buttons = scope.querySelectorAll('button[data-seat-id]');
        for (var i = 0; i < buttons.length; i += 1) {
            if (parseInt(buttons[i].style.gridColumn, 10) === column) {
                return buttons[i];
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
    function showMessage(text, variant) {
        messageBox.textContent = '';

        if (text === '') {
            return;
        }

        var alert = document.createElement('div');
        alert.className = 'alert alert-' + variant;
        alert.setAttribute('role', variant === 'danger' ? 'alert' : 'status');
        alert.textContent = text;
        messageBox.appendChild(alert);
    }

    /**
     * Tạm khoá chọn khi dữ liệu đang tải hoặc đã cũ. Nút tải lại LUÔN bật
     * để người dùng thoát được trạng thái kẹt.
     */
    function setInteractionEnabled(enabled) {
        var buttons = document.querySelectorAll('button[data-seat-id]');
        for (var i = 0; i < buttons.length; i += 1) {
            var seat = seatsById[parseInt(buttons[i].getAttribute('data-seat-id'), 10)];
            if (seat && seat.selectable === true) {
                buttons[i].disabled = !enabled;
            }
        }
    }

    function formatPrice(value) {
        return String(value).replace(/\B(?=(\d{3})+(?!\d))/g, '.');
    }

    // ---------------------------------------------------------------
    // Gắn sự kiện
    // ---------------------------------------------------------------

    reloadButton.addEventListener('click', loadSeats);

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

    renderSelection();
    loadSeats();
})();