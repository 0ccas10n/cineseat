/**
 * Trang quản trị suất chiếu — danh sách, chi tiết (kèm sửa/publish/hủy) và form tạo.
 *
 * Dữ liệu đọc qua API JSON có sẵn (`/api/admin/showtimes`, `/api/admin/showtimes/detail`);
 * thao tác ghi POST form-urlencoded tới API tạo/sửa/publish/hủy kèm header CSRF.
 *
 * Nguyên tắc không được vi phạm:
 * 1. Dữ liệu API vào DOM bằng `textContent` / `createElement`, KHÔNG ghép chuỗi HTML.
 * 2. Chỉ phản hồi của lần tải mới nhất được cập nhật DOM (`requestId` tăng đơn điệu).
 * 3. Lỗi hoặc mất quyền thì ẩn và xoá dữ liệu cũ: dữ liệu đã hiện không được hiểu là hiện tại.
 * 4. Không làm tròn BIGINT: id trên URL giữ dạng chuỗi; id từ API (đã qua JSON.parse) phải là
 *    số nguyên an toàn, nếu không thì từ chối cả phản hồi thay vì hiển thị sai.
 * 5. Thời gian giữ chuỗi UTC gốc trong `<time datetime>`, hiển thị theo múi giờ của trang;
 *    giờ nhập trong form hiểu theo cùng múi giờ đó và đổi sang UTC trước khi gửi.
 * 6. Mỗi lần chỉ một thao tác ghi; `commit_outcome_unknown` KHÔNG tự gửi lại.
 */
(function () {
    'use strict';

    var root = document.getElementById('admin-showtimes');
    var messageBox = document.getElementById('admin-showtimes-message');

    if (!root || !messageBox) {
        return;
    }

    var CANONICAL_ID = /^[1-9][0-9]*$/;
    var UTC_PATTERN = /^(\d{4})-(\d{2})-(\d{2})T(\d{2}):(\d{2}):(\d{2})\.(\d{6})Z$/;
    var LOCAL_INPUT_PATTERN = /^(\d{4})-(\d{2})-(\d{2})T(\d{2}):(\d{2})(?::(\d{2}))?$/;
    var NON_NEGATIVE_INTEGER = /^(?:0|[1-9][0-9]{0,4})$/;
    var STATUS_LABELS = {
        draft: ['Nháp', 'cb-status-badge-draft'],
        open: ['Đang mở bán', 'cb-status-badge-open'],
        closed: ['Đã đóng bán', 'cb-status-badge-closed'],
        completed: ['Đã chiếu xong', 'cb-status-badge-completed'],
        cancelled: ['Đã hủy', 'cb-status-badge-cancelled']
    };
    var ACTION_ERRORS = {
        invalid_request: 'Dữ liệu gửi lên không đúng định dạng. Kiểm tra lại các trường.',
        invalid_showtime: 'Lịch không hợp lệ: giờ bắt đầu phải ở tương lai, mở bán trước đóng bán, '
            + 'đóng bán không muộn hơn giờ bắt đầu; phim phải đã công bố, phòng và rạp phải đang hoạt động.',
        room_busy: 'Phòng đã có suất khác trùng khung giờ này (tính cả thời gian dọn phòng).',
        stale_showtime: 'Suất vừa được thay đổi ở nơi khác. Dữ liệu mới đã được tải lại; kiểm tra rồi sửa lại.',
        showtime_not_editable: 'Chỉ sửa được suất nháp.',
        showtime_not_cancellable: 'Chỉ hủy được suất nháp chưa mở bán.',
        inconsistent_showtime_state: 'Trạng thái suất không nhất quán (đã có ghế, giữ chỗ hoặc đặt vé) nên không thực hiện được.',
        room_changed: 'Phòng của suất đã thay đổi trong lúc xử lý. Tải lại rồi thử lại.',
        showtime_not_found: 'Không tìm thấy suất chiếu.',
        movie_not_published: 'Phim chưa được công bố.',
        cinema_inactive: 'Rạp đang ngừng hoạt động.',
        room_inactive: 'Phòng đang ngừng hoạt động.',
        starts_in_past: 'Giờ bắt đầu đã qua.',
        invalid_time_window: 'Khung giờ mở/đóng bán không hợp lệ.',
        no_seats: 'Phòng chưa có ghế.',
        no_active_seat: 'Phòng không có ghế nào đang hoạt động.',
        invalid_row_mapping: 'Sơ đồ ghế của phòng không hợp lệ.',
        seat_type_inactive: 'Có loại ghế đang ngừng hoạt động.',
        price_missing: 'Thiếu bảng giá cho một số loại ghế.',
        price_conflict: 'Có nhiều quy tắc giá trùng nhau.',
        invalid_price_rule: 'Có quy tắc giá không hợp lệ.',
        pricing_indeterminate: 'Không xác định được giá vé.',
        showtime_not_publishable: 'Suất này không publish được.',
        service_unavailable: 'Hệ thống đang lỗi tạm thời. Vui lòng thử lại sau.'
    };

    var view = root.getAttribute('data-view');
    var timeZone = root.getAttribute('data-display-timezone') || 'UTC';
    var csrfToken = root.getAttribute('data-csrf-token') || '';
    var csrfHeader = root.getAttribute('data-csrf-header') || '';
    var formatter = null;
    var partsFormatter = null;
    try {
        formatter = new Intl.DateTimeFormat('vi-VN', {
            timeZone: timeZone,
            year: 'numeric',
            month: '2-digit',
            day: '2-digit',
            hour: '2-digit',
            minute: '2-digit',
            second: '2-digit',
            hourCycle: 'h23'
        });
        partsFormatter = new Intl.DateTimeFormat('en-US', {
            timeZone: timeZone,
            year: 'numeric',
            month: '2-digit',
            day: '2-digit',
            hour: '2-digit',
            minute: '2-digit',
            second: '2-digit',
            hourCycle: 'h23'
        });
    } catch (error) {
        // Múi giờ không hỗ trợ: hiển thị chuỗi UTC gốc, không đoán giờ địa phương, không cho nhập giờ.
        formatter = null;
        partsFormatter = null;
    }

    var requestId = 0;
    var loading = false;
    var focusAfterLoad = false;
    var busy = false;
    /** Thông báo hiện sau lần tải thành công kế tiếp (load() xoá khung thông báo khi bắt đầu). */
    var pendingNotice = null;

    // ==============================================================
    // Tiện ích hiển thị
    // ==============================================================

    function badData() {
        return { kind: 'bad-data' };
    }

    function clear(node) {
        while (node.firstChild) {
            node.removeChild(node.firstChild);
        }
    }

    /** Chuỗi bắt buộc; null hiện "—"; kiểu khác là dữ liệu sai. */
    function text(value, nullable) {
        if (typeof value === 'string') {
            return value;
        }
        if (value === null && nullable) {
            return '—';
        }
        throw badData();
    }

    /** Id dương từ API: chỉ chấp nhận số nguyên an toàn, không làm tròn. */
    function idText(value) {
        if (typeof value === 'number' && Number.isSafeInteger(value) && value > 0) {
            return String(value);
        }
        throw badData();
    }

    function nonNegativeInteger(value) {
        if (typeof value === 'number' && Number.isSafeInteger(value) && value >= 0) {
            return String(value);
        }
        throw badData();
    }

    function parseUtc(value) {
        var m = UTC_PATTERN.exec(value);
        if (!m) {
            return null;
        }
        var parts = m.slice(1, 7).map(Number);
        var date = new Date(Date.UTC(parts[0], parts[1] - 1, parts[2], parts[3], parts[4], parts[5]));
        // Từ chối ngày không tồn tại (ví dụ tháng 13) thay vì để Date tự dời ngày.
        if (date.getUTCFullYear() !== parts[0] || date.getUTCMonth() !== parts[1] - 1
            || date.getUTCDate() !== parts[2] || date.getUTCHours() !== parts[3]
            || date.getUTCMinutes() !== parts[4] || date.getUTCSeconds() !== parts[5]) {
            return null;
        }
        return date;
    }

    /** `<time datetime="UTC gốc">giờ hiển thị</time>`; null hiện "—". */
    function timeNode(value, nullable) {
        if (value === null && nullable) {
            var dash = document.createElement('span');
            dash.textContent = '—';
            return dash;
        }
        if (typeof value !== 'string') {
            throw badData();
        }
        var date = parseUtc(value);
        if (date === null) {
            throw badData();
        }
        var node = document.createElement('time');
        node.setAttribute('datetime', value);
        node.setAttribute('title', value + ' (UTC)');
        node.textContent = formatter !== null ? formatter.format(date) : value + ' (UTC)';
        return node;
    }

    function statusBadge(value) {
        var status = text(value, false);
        var known = Object.prototype.hasOwnProperty.call(STATUS_LABELS, status) ? STATUS_LABELS[status] : null;
        var badge = document.createElement('span');
        badge.className = 'cb-status-badge' + (known !== null ? ' ' + known[1] : '');
        badge.textContent = known !== null ? known[0] : status;
        return badge;
    }

    function showMessage(kind, message, link) {
        clear(messageBox);
        var alert = document.createElement('div');
        alert.className = 'alert alert-' + kind + ' mb-0';
        alert.setAttribute('role', kind === 'info' || kind === 'success' ? 'status' : 'alert');
        alert.textContent = message;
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

    // ==============================================================
    // Giờ nhập theo múi giờ trang ↔ UTC
    // ==============================================================

    /** Các thành phần lịch của mốc `ms` tại múi giờ trang. */
    function zonedParts(ms) {
        var out = {};
        partsFormatter.formatToParts(new Date(ms)).forEach(function (part) {
            if (part.type !== 'literal') {
                out[part.type] = Number(part.value);
            }
        });
        return out;
    }

    function zonedOffset(ms) {
        var p = zonedParts(ms);
        return Date.UTC(p.year, p.month - 1, p.day, p.hour, p.minute, p.second) - ms;
    }

    function pad(value, length) {
        var s = String(value);
        while (s.length < length) {
            s = '0' + s;
        }
        return s;
    }

    /**
     * `YYYY-MM-DDTHH:MM[:SS]` (giờ trang) → chuỗi UTC RFC 3339, hoặc null nếu sai hoặc là giờ
     * không tồn tại (khoảng nhảy giờ mùa hè). Giờ lặp lại lấy một trong hai mốc hợp lệ.
     */
    function localInputToUtc(value) {
        var m = LOCAL_INPUT_PATTERN.exec(value);
        if (!m || partsFormatter === null) {
            return null;
        }
        var y = Number(m[1]);
        var mo = Number(m[2]);
        var d = Number(m[3]);
        var h = Number(m[4]);
        var mi = Number(m[5]);
        var s = m[6] === undefined ? 0 : Number(m[6]);
        var wall = Date.UTC(y, mo - 1, d, h, mi, s);
        var guess = wall - zonedOffset(wall);
        var utc = wall - zonedOffset(guess);
        var p = zonedParts(utc);
        if (p.year !== y || p.month !== mo || p.day !== d || p.hour !== h || p.minute !== mi || p.second !== s) {
            return null;
        }
        return new Date(utc).toISOString();
    }

    /** Chuỗi UTC của API → giá trị `datetime-local` theo giờ trang (giây chỉ ghi khi khác 0). */
    function utcToLocalInput(value) {
        var date = typeof value === 'string' ? parseUtc(value) : null;
        if (date === null || partsFormatter === null) {
            return '';
        }
        var p = zonedParts(date.getTime());
        return pad(p.year, 4) + '-' + pad(p.month, 2) + '-' + pad(p.day, 2)
            + 'T' + pad(p.hour, 2) + ':' + pad(p.minute, 2)
            + (p.second !== 0 ? ':' + pad(p.second, 2) : '');
    }

    // ==============================================================
    // Gửi thao tác ghi
    // ==============================================================

    function postForm(url, fields) {
        var body = new URLSearchParams();
        Object.keys(fields).forEach(function (key) {
            body.append(key, fields[key]);
        });
        var headers = {
            Accept: 'application/json',
            'Content-Type': 'application/x-www-form-urlencoded;charset=UTF-8'
        };
        headers[csrfHeader] = csrfToken;

        return fetch(url, {
            method: 'POST',
            headers: headers,
            body: body.toString(),
            credentials: 'same-origin',
            cache: 'no-store'
        }).then(function (response) {
            return response
                .json()
                .catch(function () {
                    return null;
                })
                .then(function (payload) {
                    return { status: response.status, payload: payload };
                });
        });
    }

    function errorCode(result) {
        var payload = result.payload;
        return payload && typeof payload.error === 'string' ? payload.error : '';
    }

    /**
     * Báo lỗi của thao tác ghi. Trả 'auth' khi mất quyền/phiên, 'unknown' khi chưa rõ đã ghi chưa.
     */
    function reportActionFailure(result) {
        var code = errorCode(result);
        if (result.status === 401) {
            showMessage('warning', 'Phiên đăng nhập đã hết hạn hoặc bạn chưa đăng nhập.', {
                href: '/login',
                label: 'Đăng nhập lại'
            });
            return 'auth';
        }
        if (result.status === 403 && code === 'invalid_csrf') {
            showMessage('warning', 'Phiên làm việc đã thay đổi nên thao tác bị từ chối.', {
                href: window.location.href,
                label: 'Tải lại trang'
            });
            return 'auth';
        }
        if (result.status === 403) {
            showMessage('danger', 'Tài khoản hiện tại không có quyền quản trị.');
            return 'auth';
        }
        if (code === 'commit_outcome_unknown') {
            showMessage('warning', 'Chưa rõ thao tác đã được ghi hay chưa. Đừng gửi lại; '
                + 'tải lại trang để kiểm tra trạng thái hiện tại.', {
                href: window.location.href,
                label: 'Tải lại trang'
            });
            return 'unknown';
        }
        var known = Object.prototype.hasOwnProperty.call(ACTION_ERRORS, code) ? ACTION_ERRORS[code] : null;
        showMessage('danger', known !== null ? known : 'Thao tác không thành công (mã ' + result.status + '). Vui lòng thử lại.');
        return 'error';
    }

    function networkFailure() {
        // Không biết request đã tới máy chủ hay chưa: xử lý như chưa rõ kết quả, không tự gửi lại.
        showMessage('warning', 'Mất kết nối khi gửi. Chưa rõ thao tác đã được ghi hay chưa; '
            + 'tải lại trang để kiểm tra trước khi thử lại.', {
            href: window.location.href,
            label: 'Tải lại trang'
        });
    }

    /**
     * Đọc 6 trường lịch từ form; lỗi nhập thì báo và trả null.
     * `prefill` (form sửa): giờ nào còn đúng giá trị đã điền sẵn thì gửi lại chuỗi UTC gốc,
     * vì input chỉ tới giây còn DATETIME(6) có microsecond — đổi qua Date sẽ làm mất phần đó.
     */
    function readScheduleFields(form, prefill) {
        var labels = { starts_at: 'Bắt đầu', sales_open_at: 'Mở bán', sales_close_at: 'Đóng bán' };
        var fields = {};
        var names = Object.keys(labels);
        for (var i = 0; i < names.length; i++) {
            var input = form.elements.namedItem(names[i]);
            var original = prefill ? prefill[names[i]] : null;
            var utc = null;
            if (input) {
                utc = original && original.utc !== null && input.value === original.input
                    ? original.utc
                    : localInputToUtc(input.value);
            }
            if (utc === null) {
                showMessage('danger', 'Trường "' + labels[names[i]] + '" trống hoặc không phải giờ hợp lệ.');
                if (input) {
                    input.focus();
                }
                return null;
            }
            fields[names[i]] = utc;
        }
        var format = form.elements.namedItem('format').value;
        var language = form.elements.namedItem('language').value;
        var cleanup = form.elements.namedItem('cleanup_minutes').value;
        if (format === '' || language === '') {
            showMessage('danger', 'Định dạng và ngôn ngữ không được để trống.');
            return null;
        }
        if (!NON_NEGATIVE_INTEGER.test(cleanup) || Number(cleanup) > 65535) {
            showMessage('danger', 'Thời gian dọn phòng phải là số nguyên từ 0 đến 65535.');
            form.elements.namedItem('cleanup_minutes').focus();
            return null;
        }
        fields.format = format;
        fields.language = language;
        fields.cleanup_minutes = cleanup;
        return fields;
    }

    function setControlsDisabled(controls, disabled) {
        controls.forEach(function (control) {
            control.disabled = disabled;
        });
    }

    // ==============================================================
    // Form tạo
    // ==============================================================

    if (view === 'create') {
        var createForm = document.getElementById('admin-showtime-form');
        if (!createForm) {
            return;
        }
        var createApi = root.getAttribute('data-create-api') || '';
        var createDetailPath = root.getAttribute('data-detail-path') || '';
        var createControls = Array.prototype.slice.call(createForm.querySelectorAll('button, input, select'));

        if (partsFormatter === null) {
            setControlsDisabled(createControls, true);
            showMessage('danger', 'Trình duyệt không hỗ trợ múi giờ ' + timeZone + ' nên không nhập giờ được.');
            return;
        }

        /** Đã tạo, mất quyền hoặc chưa rõ kết quả: không gửi thêm, kể cả submit không qua nút. */
        var createLocked = false;

        createForm.addEventListener('submit', function (event) {
            event.preventDefault();
            if (busy || createLocked) {
                return;
            }
            clear(messageBox);
            var movieId = createForm.elements.namedItem('movie_id').value;
            var roomId = createForm.elements.namedItem('room_id').value;
            if (!CANONICAL_ID.test(movieId) || !CANONICAL_ID.test(roomId)) {
                showMessage('danger', 'Hãy chọn phim và phòng.');
                return;
            }
            var fields = readScheduleFields(createForm);
            if (fields === null) {
                return;
            }
            fields.movie_id = movieId;
            fields.room_id = roomId;

            busy = true;
            root.setAttribute('aria-busy', 'true');
            setControlsDisabled(createControls, true);
            var keepLocked = false;

            postForm(createApi, fields)
                .then(function (result) {
                    if (result.status === 201 && result.payload && result.payload.ok === true) {
                        var id;
                        try {
                            id = idText(result.payload.showtime_id);
                        } catch (error) {
                            keepLocked = true;
                            showMessage('success', 'Đã tạo suất nháp nhưng không mở được trang chi tiết.', {
                                href: '/admin/showtimes',
                                label: 'Xem danh sách'
                            });
                            return;
                        }
                        keepLocked = true;
                        showMessage('success', 'Đã tạo suất nháp #' + id + '. Đang mở trang chi tiết…');
                        window.location.assign(createDetailPath + '?showtime_id=' + encodeURIComponent(id));
                        return;
                    }
                    keepLocked = reportActionFailure(result) !== 'error';
                })
                .catch(function () {
                    keepLocked = true;
                    networkFailure();
                })
                .then(function () {
                    busy = false;
                    root.removeAttribute('aria-busy');
                    // Đã tạo, mất quyền hoặc chưa rõ kết quả: khoá form để không tạo trùng.
                    createLocked = keepLocked;
                    setControlsDisabled(createControls, keepLocked);
                });
        });
        return;
    }

    var statusLine = document.getElementById('admin-showtimes-status');
    var retryButton = document.getElementById('admin-showtimes-retry');
    var results = document.getElementById('admin-showtimes-results');
    var caption = document.getElementById('admin-showtimes-caption');

    if (!statusLine || !retryButton || !results || !caption) {
        return;
    }

    function setStatus(message) {
        statusLine.textContent = message;
    }

    // ==============================================================
    // Vòng tải dùng chung
    // ==============================================================

    function setLoading(isLoading) {
        loading = isLoading;
        if (isLoading) {
            root.setAttribute('aria-busy', 'true');
            retryButton.hidden = true;
            setStatus('Đang tải…');
        } else {
            root.removeAttribute('aria-busy');
        }
    }

    /** Ẩn và xoá dữ liệu đã hiện, để không bị hiểu là dữ liệu hiện tại. */
    function hideResults() {
        results.hidden = true;
        clearRenderedData();
    }

    function showFailure(error) {
        hideResults();
        var status = error && error.kind === 'http' ? error.status : 0;
        var retryable = false;

        if (status === 401) {
            setStatus('Không tải được: phiên đăng nhập không còn hiệu lực.');
            showMessage('warning', 'Phiên đăng nhập đã hết hạn hoặc bạn chưa đăng nhập.', {
                href: '/login',
                label: 'Đăng nhập lại'
            });
        } else if (status === 403) {
            setStatus('Không tải được: không có quyền.');
            showMessage('danger', 'Tài khoản hiện tại không có quyền quản trị.');
        } else if (status === 404 && view === 'detail') {
            setStatus('Không tìm thấy suất chiếu.');
            showMessage('warning', 'Không tìm thấy suất chiếu này. Có thể id không tồn tại.');
        } else if (status === 400 || (error && error.kind === 'bad-request')) {
            setStatus('Tham số không hợp lệ.');
            showMessage('warning', 'Tham số trên địa chỉ trang không hợp lệ.');
        } else if (error && error.kind === 'bad-data') {
            retryable = true;
            setStatus('Không hiển thị được dữ liệu.');
            showMessage('danger', 'Dữ liệu trả về không đúng định dạng nên không được hiển thị.');
        } else {
            retryable = true;
            setStatus('Không tải được dữ liệu.');
            showMessage('danger', 'Không tải được dữ liệu. Vui lòng thử lại.');
        }

        retryButton.hidden = !retryable;
    }

    function load() {
        requestId += 1;
        var myRequestId = requestId;
        setLoading(true);
        clear(messageBox);

        fetch(apiUrl(), {
            headers: { Accept: 'application/json' },
            credentials: 'same-origin',
            cache: 'no-store'
        })
            .then(function (response) {
                return response
                    .json()
                    .catch(function () {
                        return null;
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
                    throw { kind: 'http', status: result.status };
                }
                render(result.payload);
                setStatus('Đã tải lúc ' + new Date().toLocaleTimeString('vi-VN') + '.');
                if (pendingNotice !== null) {
                    showMessage(pendingNotice.kind, pendingNotice.text);
                }
                if (focusAfterLoad && !results.hidden) {
                    caption.focus();
                }
            })
            .catch(function (error) {
                if (myRequestId !== requestId) {
                    return;
                }
                showFailure(error);
            })
            .then(function () {
                if (myRequestId === requestId) {
                    pendingNotice = null;
                    focusAfterLoad = false;
                    setLoading(false);
                }
            });
    }

    retryButton.addEventListener('click', function () {
        if (loading || busy) {
            return;
        }
        focusAfterLoad = true;
        load();
    });

    // ==============================================================
    // Danh sách
    // ==============================================================

    var apiUrl;
    var render;
    var clearRenderedData;

    if (view === 'list') {
        var rows = document.getElementById('admin-showtimes-rows');
        var pager = document.getElementById('admin-showtimes-pager');
        var prevLink = document.getElementById('admin-showtimes-prev');
        var nextLink = document.getElementById('admin-showtimes-next');
        var currentLabel = document.getElementById('admin-showtimes-current');
        var listApi = root.getAttribute('data-list-api') || '';
        var detailPath = root.getAttribute('data-detail-path') || '';
        var pageText = root.getAttribute('data-page') || '';

        if (!rows || !pager || !prevLink || !nextLink || !currentLabel) {
            return;
        }

        var setLinkVisible = function (link, visible, page) {
            link.hidden = !visible;
            link.parentNode.hidden = !visible;
            if (visible) {
                link.href = '?page=' + encodeURIComponent(String(page));
            }
        };

        clearRenderedData = function () {
            clear(rows);
            pager.hidden = true;
        };

        apiUrl = function () {
            return listApi + '?page=' + encodeURIComponent(pageText);
        };

        render = function (payload) {
            var items = payload.items;
            var pagination = payload.pagination;
            if (!Array.isArray(items) || !pagination || typeof pagination.has_more !== 'boolean'
                || String(pagination.page) !== pageText) {
                throw badData();
            }

            // Dựng toàn bộ trước khi đụng DOM: một dòng sai thì không hiển thị nửa vời.
            var fragment = document.createDocumentFragment();
            items.forEach(function (item) {
                if (!item || typeof item !== 'object') {
                    throw badData();
                }
                var id = idText(item.id);
                var tr = document.createElement('tr');

                var idCell = document.createElement('td');
                idCell.textContent = id;
                tr.appendChild(idCell);

                var titleCell = document.createElement('td');
                titleCell.textContent = text(item.movie_title_snapshot, false);
                tr.appendChild(titleCell);

                var placeCell = document.createElement('td');
                placeCell.textContent = text(item.cinema_name, false) + ' · ' + text(item.room_code, false);
                tr.appendChild(placeCell);

                var startCell = document.createElement('td');
                startCell.appendChild(timeNode(item.starts_at, false));
                tr.appendChild(startCell);

                var endCell = document.createElement('td');
                endCell.appendChild(timeNode(item.ends_at, false));
                tr.appendChild(endCell);

                var formatCell = document.createElement('td');
                formatCell.textContent = text(item.format, false) + ' · ' + text(item.language, false);
                tr.appendChild(formatCell);

                var statusCell = document.createElement('td');
                statusCell.appendChild(statusBadge(item.status));
                tr.appendChild(statusCell);

                var actionCell = document.createElement('td');
                var link = document.createElement('a');
                link.className = 'btn btn-outline-primary btn-sm';
                link.href = detailPath + '?showtime_id=' + encodeURIComponent(id);
                link.textContent = 'Xem';
                link.setAttribute('aria-label', 'Xem chi tiết suất chiếu #' + id);
                actionCell.appendChild(link);
                tr.appendChild(actionCell);

                fragment.appendChild(tr);
            });

            var page = Number(pageText);
            clear(rows);
            rows.appendChild(fragment);
            caption.textContent = 'Suất chiếu — trang ' + pageText + ' (giờ ' + timeZone + ')';
            currentLabel.textContent = 'Trang ' + pageText;
            setLinkVisible(prevLink, page > 1, page - 1);
            // Không có tổng số: chỉ hiện "Trang sau" khi API báo còn dữ liệu.
            setLinkVisible(nextLink, pagination.has_more && page < Number.MAX_SAFE_INTEGER, page + 1);
            pager.hidden = prevLink.hidden && nextLink.hidden;

            if (items.length === 0) {
                results.hidden = true;
                if (page === 1) {
                    showMessage('info', 'Chưa có suất chiếu nào.');
                } else {
                    showMessage('info', 'Không có suất chiếu ở trang ' + pageText + '.', {
                        href: '?page=1',
                        label: 'Về trang 1'
                    });
                }
            } else {
                results.hidden = false;
            }
        };

        if (!CANONICAL_ID.test(pageText) || !Number.isSafeInteger(Number(pageText))) {
            showFailure({ kind: 'bad-request' });
            return;
        }
    } else if (view === 'detail') {
        // ==============================================================
        // Chi tiết + sửa / publish / hủy
        // ==============================================================

        var detailList = document.getElementById('admin-showtime-detail');
        var actions = document.getElementById('admin-showtime-actions');
        var editButton = document.getElementById('admin-showtime-edit');
        var publishButton = document.getElementById('admin-showtime-publish');
        var cancelButton = document.getElementById('admin-showtime-cancel');
        var editForm = document.getElementById('admin-showtime-form');
        var closeFormButton = document.getElementById('admin-showtime-form-close');
        var detailApi = root.getAttribute('data-detail-api') || '';
        var updateApi = root.getAttribute('data-update-api') || '';
        var publishApi = root.getAttribute('data-publish-api') || '';
        var cancelApi = root.getAttribute('data-cancel-api') || '';
        // Giữ dạng chuỗi: id có thể vượt Number.MAX_SAFE_INTEGER.
        var showtimeId = root.getAttribute('data-showtime-id') || '';
        /** Bản đã kiểm của lần tải gần nhất; null khi chưa có hoặc đã xoá. */
        var current = null;
        /** Giờ lúc mở form của bản `current`: tên trường → {input, utc gốc}; null khi chưa mở. */
        var prefill = null;
        /** Đã mất quyền hoặc chưa rõ kết quả ghi: không cho thao tác tới khi tải lại trang. */
        var actionsLocked = false;

        if (!detailList || !actions || !editButton || !publishButton || !cancelButton
            || !editForm || !closeFormButton) {
            return;
        }

        var actionControls = Array.prototype.slice.call(actions.querySelectorAll('button'))
            .concat(Array.prototype.slice.call(editForm.querySelectorAll('button, input')));

        var addRow = function (fragment, label, content) {
            var dt = document.createElement('dt');
            dt.className = 'col-sm-4';
            dt.textContent = label;
            var dd = document.createElement('dd');
            dd.className = 'col-sm-8';
            if (typeof content === 'string') {
                dd.textContent = content;
            } else {
                dd.appendChild(content);
            }
            fragment.appendChild(dt);
            fragment.appendChild(dd);
        };

        var closeForm = function () {
            editForm.hidden = true;
            editButton.setAttribute('aria-expanded', 'false');
        };

        var openForm = function () {
            var fields = {
                starts_at: utcToLocalInput(current.starts_at),
                sales_open_at: utcToLocalInput(current.sales_open_at),
                sales_close_at: utcToLocalInput(current.sales_close_at),
                format: current.format,
                language: current.language,
                cleanup_minutes: String(current.cleanup_minutes)
            };
            Object.keys(fields).forEach(function (name) {
                editForm.elements.namedItem(name).value = fields[name];
            });
            // Đọc lại `.value` sau khi gán: trình duyệt có thể chuẩn hoá chuỗi datetime-local.
            prefill = {};
            ['starts_at', 'sales_open_at', 'sales_close_at'].forEach(function (name) {
                prefill[name] = { input: editForm.elements.namedItem(name).value, utc: current[name] };
            });
            editForm.hidden = false;
            editButton.setAttribute('aria-expanded', 'true');
            editForm.elements.namedItem('starts_at').focus();
        };

        var syncActions = function () {
            var draft = current !== null && current.status === 'draft' && !actionsLocked;
            actions.hidden = !draft;
            // Token đồng thời thiếu thì không sửa được (API bắt buộc `expected_updated_at`).
            editButton.hidden = !draft || current.updated_at === null || partsFormatter === null;
            if (!draft || editButton.hidden) {
                closeForm();
            }
        };

        clearRenderedData = function () {
            clear(detailList);
            current = null;
            prefill = null;
            syncActions();
        };

        apiUrl = function () {
            return detailApi + '?showtime_id=' + encodeURIComponent(showtimeId);
        };

        render = function (payload) {
            var s = payload.showtime;
            if (!s || typeof s !== 'object') {
                throw badData();
            }
            // Id phản hồi phải đúng id đã yêu cầu; id không an toàn thì idText() đã từ chối.
            if (idText(s.id) !== showtimeId) {
                throw badData();
            }

            var fragment = document.createDocumentFragment();
            addRow(fragment, 'ID', showtimeId);
            addRow(fragment, 'Phim', text(s.movie_title_snapshot, false) + ' (phim #' + idText(s.movie_id) + ')');
            addRow(fragment, 'Rạp', text(s.cinema_name, false));
            addRow(fragment, 'Phòng', text(s.room_code, false) + ' (phòng #' + idText(s.room_id) + ')');
            addRow(fragment, 'Trạng thái', statusBadge(s.status));
            addRow(fragment, 'Bắt đầu', timeNode(s.starts_at, false));
            addRow(fragment, 'Kết thúc', timeNode(s.ends_at, false));
            addRow(fragment, 'Phòng bận tới', timeNode(s.occupied_until, false));
            addRow(fragment, 'Mở bán', timeNode(s.sales_open_at, true));
            addRow(fragment, 'Đóng bán', timeNode(s.sales_close_at, true));
            addRow(fragment, 'Định dạng', text(s.format, false));
            addRow(fragment, 'Ngôn ngữ', text(s.language, false));
            addRow(fragment, 'Thời lượng phim', nonNegativeInteger(s.duration_minutes_snapshot) + ' phút');
            addRow(fragment, 'Thời gian dọn phòng', nonNegativeInteger(s.cleanup_minutes) + ' phút');
            addRow(fragment, 'Phiên bản sơ đồ ghế', nonNegativeInteger(s.layout_version));
            addRow(fragment, 'Tạo lúc', timeNode(s.created_at, true));
            addRow(fragment, 'Cập nhật lúc', timeNode(s.updated_at, true));

            clear(detailList);
            detailList.appendChild(fragment);
            // Chỉ giữ giá trị đã qua kiểm ở trên; token `updated_at` giữ nguyên chuỗi gốc.
            current = {
                status: s.status,
                starts_at: s.starts_at,
                sales_open_at: s.sales_open_at,
                sales_close_at: s.sales_close_at,
                format: s.format,
                language: s.language,
                cleanup_minutes: s.cleanup_minutes,
                updated_at: s.updated_at
            };
            // Bản mới (sau lưu/stale/tải lại) phải mở form lại mới có baseline; không dùng baseline cũ.
            prefill = null;
            results.hidden = false;
            closeForm();
            syncActions();
        };

        /** Chạy một thao tác ghi; `onSuccess(payload)` trả thông báo hiện sau khi tải lại. */
        var runAction = function (url, fields, onSuccess) {
            if (busy || loading || actionsLocked) {
                return;
            }
            busy = true;
            root.setAttribute('aria-busy', 'true');
            setControlsDisabled(actionControls, true);
            clear(messageBox);

            postForm(url, fields)
                .then(function (result) {
                    if (result.status === 200 && result.payload && result.payload.ok === true) {
                        pendingNotice = { kind: 'success', text: onSuccess(result.payload) };
                        return true;
                    }
                    if (errorCode(result) === 'stale_showtime') {
                        pendingNotice = { kind: 'warning', text: ACTION_ERRORS.stale_showtime };
                        return true;
                    }
                    var outcome = reportActionFailure(result);
                    if (outcome !== 'error') {
                        actionsLocked = true;
                        if (outcome === 'auth') {
                            // Mất quyền: dữ liệu đã hiện không còn được coi là hiện tại.
                            hideResults();
                            setStatus('Không còn quyền xem dữ liệu này.');
                        } else {
                            syncActions();
                        }
                    }
                    return false;
                })
                .catch(function () {
                    actionsLocked = true;
                    syncActions();
                    networkFailure();
                    return false;
                })
                .then(function (reload) {
                    busy = false;
                    root.removeAttribute('aria-busy');
                    setControlsDisabled(actionControls, false);
                    if (reload) {
                        focusAfterLoad = true;
                        load();
                    }
                });
        };

        editButton.addEventListener('click', function () {
            if (current === null || busy) {
                return;
            }
            if (editForm.hidden) {
                clear(messageBox);
                openForm();
            } else {
                closeForm();
            }
        });

        closeFormButton.addEventListener('click', function () {
            closeForm();
            editButton.focus();
        });

        editForm.addEventListener('submit', function (event) {
            event.preventDefault();
            if (current === null || busy) {
                return;
            }
            clear(messageBox);
            var fields = readScheduleFields(editForm, prefill);
            if (fields === null) {
                return;
            }
            fields.showtime_id = showtimeId;
            fields.expected_updated_at = current.updated_at;
            runAction(updateApi, fields, function (payload) {
                return payload.outcome === 'unchanged' ? 'Không có thay đổi nào để lưu.' : 'Đã lưu lịch mới.';
            });
        });

        publishButton.addEventListener('click', function () {
            if (current === null || busy) {
                return;
            }
            if (!window.confirm('Publish suất #' + showtimeId + '? Sau khi mở bán sẽ không sửa hoặc hủy được ở đây.')) {
                return;
            }
            runAction(publishApi, { showtime_id: showtimeId }, function (payload) {
                return payload.outcome === 'already_open'
                    ? 'Suất đã được publish từ trước.'
                    : 'Đã publish suất chiếu.';
            });
        });

        cancelButton.addEventListener('click', function () {
            if (current === null || busy) {
                return;
            }
            if (!window.confirm('Hủy suất #' + showtimeId + '? Suất đã hủy không khôi phục được.')) {
                return;
            }
            runAction(cancelApi, { showtime_id: showtimeId }, function () {
                return 'Đã hủy suất chiếu.';
            });
        });

        if (!CANONICAL_ID.test(showtimeId)) {
            showFailure({ kind: 'bad-request' });
            return;
        }
    } else {
        return;
    }

    load();
})();
