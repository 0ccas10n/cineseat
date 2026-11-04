/**
 * Trang quản trị phòng — danh sách, chi tiết, thêm phòng (kèm lưới ghế) và sửa mã/tên (Task 5.3 batch 1).
 *
 * Đọc qua `/api/admin/rooms` và `/api/admin/rooms/detail`; ghi POST form-urlencoded tới
 * API tạo/sửa kèm header CSRF. Theo cùng nguyên tắc `admin-movies.js`:
 * 1. Dữ liệu API vào DOM bằng `textContent` / `createElement`, KHÔNG ghép chuỗi HTML.
 * 2. Chỉ phản hồi của lần tải mới nhất được cập nhật DOM (`listRequestId`/`detailRequestId`).
 * 3. Lỗi hoặc mất quyền thì ẩn và xoá dữ liệu cũ.
 * 4. Id/số từ API phải là số nguyên an toàn, nếu không thì từ chối cả phản hồi.
 * 5. Mỗi lần chỉ một thao tác ghi; mọi control ghi bị khóa trong lúc gửi.
 *    `commit_outcome_unknown` hoặc mất kết nối KHÔNG tự gửi lại và khóa thao tác ghi tới khi tải lại trang.
 * 6. Stale (`stale_room`) KHÔNG ghi đè: khóa nút lưu, yêu cầu tải lại bản mới.
 * 7. Sửa chỉ gửi `code`, `name`; rạp/số hàng/số cột chỉ gửi khi tạo.
 */
(function () {
    'use strict';

    var root = document.getElementById('admin-rooms');
    var messageBox = document.getElementById('admin-rooms-message');
    if (!root || !messageBox) {
        return;
    }

    var CANONICAL_ID = /^[1-9][0-9]*$/;
    var UTC_PATTERN = /^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}\.\d{6}Z$/;
    var CODE_PATTERN = /^[A-Za-z0-9][A-Za-z0-9_-]{0,31}$/;
    var PER_PAGE = 20;
    var CREATE_FIELDS = ['cinema_id', 'code', 'name', 'row_count', 'col_count'];
    var UPDATE_FIELDS = ['code', 'name'];
    var FIELD_LABELS = {
        cinema_id: 'Rạp',
        code: 'Mã phòng',
        name: 'Tên phòng',
        row_count: 'Số hàng',
        col_count: 'Số cột',
        seat_ids: 'Danh sách ghế',
        seat_type_code: 'Loại ghế'
    };
    var FIELD_HINTS = {
        cinema_id: 'phải là rạp đang hoạt động.',
        code: 'gồm 1–32 ký tự chữ/số không dấu, "-" hoặc "_", bắt đầu bằng chữ/số.',
        name: 'không được rỗng, tối đa 100 ký tự, không chứa ký tự điều khiển.',
        row_count: 'phải là số nguyên trong giới hạn cho phép.',
        col_count: 'phải là số nguyên trong giới hạn cho phép.'
    };
    var ACTION_ERRORS = {
        invalid_request: 'Dữ liệu gửi lên không đúng định dạng. Tải lại trang rồi thử lại.',
        room_not_found: 'Không tìm thấy phòng này.',
        room_code_conflict: 'Mã phòng đã được dùng trong rạp này. Chọn mã khác.',
        seat_type_unavailable: 'Chưa có loại ghế thường đang hoạt động nên chưa tạo được phòng.',
        inconsistent_room_state: 'Dữ liệu phòng không nhất quán nên thao tác không thực hiện được.',
        service_unavailable: 'Hệ thống đang lỗi tạm thời, thao tác chưa được thực hiện. Vui lòng thử lại sau.'
    };

    var csrfToken = root.getAttribute('data-csrf-token') || '';
    var csrfHeader = root.getAttribute('data-csrf-header') || '';
    var listApi = root.getAttribute('data-list-api') || '';
    var detailApi = root.getAttribute('data-detail-api') || '';
    var createApi = root.getAttribute('data-create-api') || '';
    var updateApi = root.getAttribute('data-update-api') || '';
    var pageText = root.getAttribute('data-page') || '';

    var statusLine = document.getElementById('admin-rooms-status');
    var retryButton = document.getElementById('admin-rooms-retry');
    var results = document.getElementById('admin-rooms-results');
    var rows = document.getElementById('admin-rooms-rows');
    var emptyNote = document.getElementById('admin-rooms-empty');
    var pager = document.getElementById('admin-rooms-pager');
    var prevLink = document.getElementById('admin-rooms-prev');
    var nextLink = document.getElementById('admin-rooms-next');
    var currentLabel = document.getElementById('admin-rooms-current');
    var newButton = document.getElementById('admin-room-new');
    var form = document.getElementById('admin-room-form');
    var formTitle = document.getElementById('admin-room-form-title');
    var formSubmit = document.getElementById('admin-room-form-submit');
    var formClose = document.getElementById('admin-room-form-close');
    var createOnly = document.getElementById('admin-room-create-only');
    var editNote = document.getElementById('admin-room-edit-note');
    var seatPreview = document.getElementById('admin-room-seat-preview');
    var detailPanel = document.getElementById('admin-room-detail-panel');
    var detailTitle = document.getElementById('admin-room-detail-title');
    var detailList = document.getElementById('admin-room-detail');
    var actions = document.getElementById('admin-room-actions');
    var editButton = document.getElementById('admin-room-edit');
    var detailClose = document.getElementById('admin-room-detail-close');
    // Sơ đồ ghế (batch 2): chỉ tải khi bấm "Xem sơ đồ ghế", không tự tải theo chi tiết.
    var seatMapApi = root.getAttribute('data-seat-map-api') || '';
    var seatMapOpen = document.getElementById('admin-room-seatmap-open');
    var seatMapSection = document.getElementById('admin-room-seatmap');
    var seatGrid = document.getElementById('admin-room-seat-grid');
    var seatStatus = document.getElementById('admin-room-seatmap-status');
    var seatTypeSelect = document.getElementById('rm-seat-type');
    var seatUpdateApi = root.getAttribute('data-seat-update-api') || '';
    var seatSelected = document.getElementById('admin-room-seat-selected');
    var seatSetType = document.getElementById('admin-room-seat-set-type');
    var seatDeactivate = document.getElementById('admin-room-seat-deactivate');
    var seatActivate = document.getElementById('admin-room-seat-activate');
    var seatClear = document.getElementById('admin-room-seat-clear');

    if (!seatSelected || !seatSetType || !seatDeactivate || !seatActivate || !seatClear) {
        return;
    }
    if (!statusLine || !retryButton || !results || !rows || !emptyNote || !pager || !prevLink || !nextLink
        || !currentLabel || !newButton || !form || !formTitle || !formSubmit || !formClose || !createOnly
        || !editNote || !seatPreview || !detailPanel || !detailTitle || !detailList || !actions || !editButton
        || !detailClose || !seatMapOpen || !seatMapSection || !seatGrid || !seatStatus || !seatTypeSelect) {
        return;
    }

    var page = CANONICAL_ID.test(pageText) && Number.isSafeInteger(Number(pageText)) ? Number(pageText) : 1;
    var listRequestId = 0;
    var detailRequestId = 0;
    var busy = false;
    /** Khác null ⇒ thao tác ghi bị khóa tới khi tải lại trang (chưa rõ kết quả / mất quyền). */
    var writesLocked = null;
    /** Form sửa gặp stale: không cho lưu tới khi tải lại bản mới. */
    var staleLocked = false;
    var current = null;
    var formMode = null;
    var seatMapRequestId = 0;
    /** Sơ đồ đang hiển thị (đã kiểm dữ liệu) của `current`, hoặc null. */
    var seatMap = null;
    /** Id ghế đang chọn (khóa là chuỗi id). */
    var selectedSeats = {};

    // ==============================================================
    // Tiện ích hiển thị và kiểm dữ liệu
    // ==============================================================

    function badData() {
        return { kind: 'bad-data' };
    }

    function clear(node) {
        while (node.firstChild) {
            node.removeChild(node.firstChild);
        }
    }

    function text(value) {
        if (typeof value === 'string') {
            return value;
        }
        throw badData();
    }

    function positiveInteger(value) {
        if (typeof value === 'number' && Number.isSafeInteger(value) && value > 0) {
            return value;
        }
        throw badData();
    }

    function count(value) {
        if (typeof value === 'number' && Number.isSafeInteger(value) && value >= 0) {
            return value;
        }
        throw badData();
    }

    function bool(value) {
        if (typeof value === 'boolean') {
            return value;
        }
        throw badData();
    }

    function utcText(value) {
        if (value === null) {
            return null;
        }
        if (typeof value === 'string' && UTC_PATTERN.test(value)) {
            return value;
        }
        throw badData();
    }

    function listItem(item) {
        if (!item || typeof item !== 'object') {
            throw badData();
        }
        return {
            id: positiveInteger(item.id),
            cinema_name: text(item.cinema_name),
            code: text(item.code),
            name: text(item.name),
            row_count: positiveInteger(item.row_count),
            col_count: positiveInteger(item.col_count),
            seat_count: count(item.seat_count),
            is_active: bool(item.is_active)
        };
    }

    function detailItem(room) {
        if (!room || typeof room !== 'object') {
            throw badData();
        }
        return {
            id: positiveInteger(room.id),
            cinema_id: positiveInteger(room.cinema_id),
            cinema_code: text(room.cinema_code),
            cinema_name: text(room.cinema_name),
            code: text(room.code),
            name: text(room.name),
            row_count: positiveInteger(room.row_count),
            col_count: positiveInteger(room.col_count),
            layout_version: positiveInteger(room.layout_version),
            is_active: bool(room.is_active),
            seat_count: count(room.seat_count),
            active_seat_count: count(room.active_seat_count),
            created_at: utcText(room.created_at),
            updated_at: utcText(room.updated_at)
        };
    }

    function activeBadge(active) {
        var badge = document.createElement('span');
        badge.className = 'badge ' + (active ? 'text-bg-success' : 'text-bg-secondary');
        badge.textContent = active ? 'Hoạt động' : 'Ngừng';
        return badge;
    }

    function showMessage(kind, message, action) {
        clear(messageBox);
        var alert = document.createElement('div');
        alert.className = 'alert alert-' + kind + ' mb-0';
        alert.setAttribute('role', kind === 'info' || kind === 'success' ? 'status' : 'alert');
        alert.appendChild(document.createTextNode(message));
        if (action) {
            alert.appendChild(document.createTextNode(' '));
            var control;
            if (action.href) {
                control = document.createElement('a');
                control.className = 'alert-link';
                control.href = action.href;
            } else {
                control = document.createElement('button');
                control.type = 'button';
                control.className = 'btn btn-link alert-link p-0 align-baseline';
                control.addEventListener('click', action.onClick);
            }
            control.textContent = action.label;
            alert.appendChild(control);
        }
        messageBox.appendChild(alert);
    }

    function reloadPageAction() {
        return { href: window.location.href, label: 'Tải lại trang' };
    }

    // ==============================================================
    // Mạng
    // ==============================================================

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

    function getJson(url) {
        return fetch(url, {
            headers: { Accept: 'application/json' },
            credentials: 'same-origin',
            cache: 'no-store'
        }).then(readJson);
    }

    function postForm(url, fields) {
        var body = new URLSearchParams();
        Object.keys(fields).forEach(function (key) {
            // Mảng ⇒ `key[]` lặp lại (PHP đọc thành mảng); chuỗi giữ nguyên như caller batch 1.
            if (Array.isArray(fields[key])) {
                fields[key].forEach(function (value) {
                    body.append(key + '[]', value);
                });
                return;
            }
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
        }).then(readJson);
    }

    function errorCode(result) {
        var payload = result.payload;
        return payload && typeof payload.error === 'string' ? payload.error : '';
    }

    // ==============================================================
    // Khóa thao tác ghi
    // ==============================================================

    function formControls() {
        return Array.prototype.slice.call(form.querySelectorAll('input, select, textarea, button'));
    }

    function isCreateOnly(control) {
        return createOnly.contains(control);
    }

    function syncControls() {
        var locked = busy || writesLocked !== null;
        newButton.disabled = locked;
        editButton.disabled = locked;
        formControls().forEach(function (control) {
            if (formMode === 'edit' && isCreateOnly(control)) {
                // Khi sửa, rạp/kích thước không gửi đi và không sửa được.
                control.disabled = true;
                return;
            }
            control.disabled = locked && control !== formClose ? true : busy;
        });
        formSubmit.disabled = locked || staleLocked;
        var selectedCount = selectedSeatIds().length;
        var seatWriteBlocked = locked || staleLocked || seatMap === null || selectedCount === 0;
        seatSetType.disabled = seatWriteBlocked || seatTypeSelect.options.length === 0;
        seatDeactivate.disabled = seatWriteBlocked;
        seatActivate.disabled = seatWriteBlocked;
        seatClear.disabled = busy || selectedCount === 0;
        seatSelected.textContent = selectedCount === 0 ? 'Chưa chọn ghế nào.' : 'Đã chọn ' + selectedCount + ' ghế.';
        if (busy) {
            root.setAttribute('aria-busy', 'true');
        } else {
            root.removeAttribute('aria-busy');
        }
    }

    function lockWrites(reason) {
        writesLocked = reason;
        syncControls();
    }

    /**
     * Mất phiên/quyền: xóa danh sách, chi tiết, record đang chọn (kèm token) và nội dung form; khóa ghi.
     * Tăng request id để phản hồi đến muộn không vẽ lại dữ liệu cũ.
     */
    function discardLoadedState() {
        listRequestId += 1;
        results.hidden = true;
        clear(rows);
        emptyNote.hidden = true;
        pager.hidden = true;
        retryButton.hidden = true;
        closeForm();
        CREATE_FIELDS.forEach(function (name) {
            field(name).value = '';
        });
        seatPreview.textContent = '';
        hideDetail();
        lockWrites('auth');
    }

    function authLost(kind, message, action) {
        discardLoadedState();
        showMessage(kind, message, action);
    }

    /**
     * Báo lỗi của thao tác ghi; khóa ghi khi chưa rõ kết quả hoặc mất quyền.
     * `messages` (tùy chọn) thay câu trong ACTION_ERRORS cho đúng ngữ cảnh của luồng gọi.
     */
    function reportWriteFailure(result, messages) {
        var code = errorCode(result);
        if (result.status === 401) {
            authLost('warning', 'Phiên đăng nhập đã hết hạn hoặc bạn chưa đăng nhập.', {
                href: '/login',
                label: 'Đăng nhập lại'
            });
            return;
        }
        if (result.status === 403 && code === 'invalid_csrf') {
            authLost('warning', 'Phiên làm việc đã thay đổi nên thao tác bị từ chối.', reloadPageAction());
            return;
        }
        if (result.status === 403) {
            authLost('danger', 'Tài khoản hiện tại không có quyền quản trị.');
            return;
        }
        if (code === 'commit_outcome_unknown') {
            lockWrites('unknown');
            showMessage('warning', 'Chưa rõ thao tác đã được ghi hay chưa. Đừng gửi lại; '
                + 'tải lại trang để kiểm tra trạng thái hiện tại.', reloadPageAction());
            return;
        }
        if (code === 'stale_room') {
            staleLocked = true;
            syncControls();
            showMessage('warning', 'Phòng vừa được thay đổi ở nơi khác nên thay đổi của bạn CHƯA được lưu. '
                + 'Tải bản mới nhất rồi sửa lại.', {
                label: 'Tải lại dữ liệu mới',
                onClick: function () {
                    if (current !== null && !busy) {
                        closeForm();
                        openDetail(current.id, null);
                    }
                }
            });
            return;
        }
        if (code === 'invalid_room') {
            var name = result.payload && typeof result.payload.field === 'string' ? result.payload.field : '';
            markInvalid(name);
            var label = Object.prototype.hasOwnProperty.call(FIELD_LABELS, name) ? FIELD_LABELS[name] : 'Dữ liệu';
            var hint = Object.prototype.hasOwnProperty.call(FIELD_HINTS, name) ? FIELD_HINTS[name] : 'không hợp lệ.';
            showMessage('danger', label + ' ' + hint);
            return;
        }
        if (code === 'room_code_conflict') {
            markInvalid('code');
        }
        var known = messages && Object.prototype.hasOwnProperty.call(messages, code) ? messages[code]
            : (Object.prototype.hasOwnProperty.call(ACTION_ERRORS, code) ? ACTION_ERRORS[code] : null);
        showMessage('danger', known !== null ? known : 'Thao tác không thành công (mã ' + result.status + ').');
    }

    function networkFailure() {
        // Không biết request đã tới máy chủ hay chưa: xử lý như chưa rõ kết quả.
        lockWrites('unknown');
        showMessage('warning', 'Mất kết nối khi gửi. Chưa rõ thao tác đã được ghi hay chưa; '
            + 'tải lại trang để kiểm tra trước khi thử lại.', reloadPageAction());
    }

    /** Một thao tác ghi tại một thời điểm; không bao giờ tự gửi lại. */
    function runWrite(url, fields, onSuccess, messages) {
        if (busy || writesLocked !== null) {
            return;
        }
        busy = true;
        syncControls();
        clear(messageBox);

        postForm(url, fields)
            .then(function (result) {
                if ((result.status === 200 || result.status === 201) && result.payload && result.payload.ok === true) {
                    onSuccess(result.payload);
                    return;
                }
                reportWriteFailure(result, messages);
            })
            .catch(function () {
                networkFailure();
            })
            .then(function () {
                busy = false;
                syncControls();
            });
    }

    // ==============================================================
    // Danh sách
    // ==============================================================

    function setPagerLink(link, visible, target) {
        link.hidden = !visible;
        link.href = visible ? '?page=' + target : '#';
    }

    function listFailure(status, kind) {
        results.hidden = true;
        clear(rows);
        pager.hidden = true;
        retryButton.hidden = true;
        if (status === 401) {
            statusLine.textContent = 'Không tải được: phiên đăng nhập không còn hiệu lực.';
            authLost('warning', 'Phiên đăng nhập đã hết hạn hoặc bạn chưa đăng nhập.', { href: '/login', label: 'Đăng nhập lại' });
        } else if (status === 403) {
            statusLine.textContent = 'Không tải được: không có quyền.';
            authLost('danger', 'Tài khoản hiện tại không có quyền quản trị.');
        } else if (status === 400) {
            statusLine.textContent = 'Tham số không hợp lệ.';
            showMessage('warning', 'Tham số trên địa chỉ trang không hợp lệ.');
        } else {
            retryButton.hidden = false;
            statusLine.textContent = kind === 'bad-data' ? 'Không hiển thị được dữ liệu.' : 'Không tải được dữ liệu.';
            showMessage('danger', kind === 'bad-data'
                ? 'Dữ liệu trả về không đúng định dạng nên không được hiển thị.'
                : 'Không tải được danh sách phòng. Vui lòng thử lại.');
        }
    }

    function renderList(payload) {
        if (!Array.isArray(payload.items) || !payload.pagination || typeof payload.pagination.has_more !== 'boolean') {
            throw badData();
        }
        var items = payload.items.map(listItem);
        var fragment = document.createDocumentFragment();
        items.forEach(function (room) {
            var tr = document.createElement('tr');
            [String(room.id), room.cinema_name, room.code, room.name, room.row_count + ' × ' + room.col_count, String(room.seat_count)]
                .forEach(function (value) {
                    var td = document.createElement('td');
                    td.textContent = value;
                    tr.appendChild(td);
                });
            var statusCell = document.createElement('td');
            statusCell.appendChild(activeBadge(room.is_active));
            tr.appendChild(statusCell);
            var actionCell = document.createElement('td');
            var view = document.createElement('button');
            view.type = 'button';
            view.className = 'btn btn-outline-secondary btn-sm';
            view.textContent = 'Xem';
            view.setAttribute('data-room-id', String(room.id));
            view.setAttribute('aria-label', 'Xem phòng ' + room.code + ' ' + room.name);
            view.addEventListener('click', function () {
                openDetail(room.id, null);
            });
            actionCell.appendChild(view);
            tr.appendChild(actionCell);
            fragment.appendChild(tr);
        });

        clear(rows);
        rows.appendChild(fragment);
        emptyNote.hidden = items.length > 0;
        emptyNote.textContent = page === 1 ? 'Chưa có phòng nào.' : 'Trang này không có phòng.';
        results.hidden = false;
        currentLabel.textContent = 'Trang ' + page;
        setPagerLink(prevLink, page > 1, page - 1);
        setPagerLink(nextLink, payload.pagination.has_more, page + 1);
        pager.hidden = false;
    }

    function loadList() {
        // Đã mất quyền: không tải lại dữ liệu đã xóa (cần đăng nhập/tải lại trang).
        if (writesLocked === 'auth') {
            return;
        }
        listRequestId += 1;
        var myRequestId = listRequestId;
        statusLine.textContent = 'Đang tải danh sách…';
        retryButton.hidden = true;

        getJson(listApi + '?page=' + page + '&per_page=' + PER_PAGE)
            .then(function (result) {
                if (myRequestId !== listRequestId) {
                    return;
                }
                if (result.status !== 200 || !result.payload || result.payload.ok !== true) {
                    listFailure(result.status, 'http');
                    return;
                }
                try {
                    renderList(result.payload);
                } catch (error) {
                    listFailure(0, 'bad-data');
                    return;
                }
                statusLine.textContent = 'Đã tải lúc ' + new Date().toLocaleTimeString('vi-VN') + '.';
            })
            .catch(function () {
                if (myRequestId === listRequestId) {
                    listFailure(0, 'network');
                }
            });
    }

    retryButton.addEventListener('click', function () {
        loadList();
    });

    // ==============================================================
    // Chi tiết
    // ==============================================================

    function addRow(label, value) {
        var dt = document.createElement('dt');
        dt.className = 'col-sm-4';
        dt.textContent = label;
        var dd = document.createElement('dd');
        dd.className = 'col-sm-8';
        if (value instanceof Node) {
            dd.appendChild(value);
        } else {
            dd.textContent = value === null || value === '' ? '—' : value;
        }
        detailList.appendChild(dt);
        detailList.appendChild(dd);
    }

    function hideDetail() {
        hideSeatMap();
        detailRequestId += 1;
        current = null;
        detailPanel.hidden = true;
        actions.hidden = true;
        detailTitle.textContent = 'Chi tiết phòng';
        clear(detailList);
    }

    function renderDetail(room) {
        current = room;
        clear(detailList);
        detailTitle.textContent = room.code + ' — ' + room.name;

        addRow('ID', String(room.id));
        addRow('Rạp', room.cinema_name + ' (' + room.cinema_code + ')');
        addRow('Mã phòng', room.code);
        addRow('Tên phòng', room.name);
        addRow('Kích thước', room.row_count + ' hàng × ' + room.col_count + ' cột');
        addRow('Số ghế', room.seat_count + ' (đang hoạt động: ' + room.active_seat_count + ')');
        addRow('Phiên bản sơ đồ', String(room.layout_version));
        addRow('Trạng thái', activeBadge(room.is_active));
        addRow('Cập nhật (UTC)', room.updated_at);

        actions.hidden = false;
        detailPanel.hidden = false;
        syncControls();
    }

    function detailFailure(status) {
        hideDetail();
        if (status === 404) {
            showMessage('warning', 'Không tìm thấy phòng này.');
        } else if (status === 401 || status === 403) {
            authLost('warning', 'Không có quyền xem chi tiết phòng hoặc phiên đã hết hạn.', { href: '/login', label: 'Đăng nhập lại' });
        } else {
            showMessage('danger', 'Không tải được chi tiết phòng. Vui lòng thử lại.');
        }
    }

    /** `notice` hiện sau khi tải xong (ví dụ kết quả lưu). */
    function openDetail(roomId, notice) {
        if (writesLocked === 'auth') {
            return;
        }
        // Chi tiết mới (phòng khác hoặc tải lại): sơ đồ cũ không còn đúng ⇒ xoá, phản hồi sơ đồ đang treo bị bỏ.
        hideSeatMap();
        detailRequestId += 1;
        var myRequestId = detailRequestId;
        if (notice === null) {
            clear(messageBox);
        }

        getJson(detailApi + '?room_id=' + encodeURIComponent(String(roomId)))
            .then(function (result) {
                if (myRequestId !== detailRequestId) {
                    return;
                }
                if (result.status !== 200 || !result.payload || result.payload.ok !== true) {
                    detailFailure(result.status);
                    return;
                }
                var room;
                try {
                    room = detailItem(result.payload.room);
                } catch (error) {
                    detailFailure(0);
                    return;
                }
                staleLocked = false;
                renderDetail(room);
                if (notice !== null) {
                    showMessage(notice.kind, notice.text);
                }
                detailTitle.focus();
            })
            .catch(function () {
                if (myRequestId === detailRequestId) {
                    detailFailure(0);
                }
            });
    }

    detailClose.addEventListener('click', function () {
        if (busy) {
            return;
        }
        closeForm();
        hideDetail();
    });

    // ==============================================================
    // Sơ đồ ghế (Task 5.3 batch 2)
    // ==============================================================

    function seatMapItem(payload) {
        if (!payload || !payload.room || typeof payload.room !== 'object'
            || !Array.isArray(payload.seat_types) || !Array.isArray(payload.seats)) {
            throw badData();
        }
        var room = {
            id: positiveInteger(payload.room.id),
            row_count: positiveInteger(payload.room.row_count),
            col_count: positiveInteger(payload.room.col_count),
            updated_at: utcText(payload.room.updated_at)
        };
        var seatTypes = payload.seat_types.map(function (type) {
            if (!type || typeof type !== 'object') {
                throw badData();
            }
            return { code: text(type.code), name: text(type.name) };
        });
        var seats = payload.seats.map(function (seat) {
            if (!seat || typeof seat !== 'object') {
                throw badData();
            }
            var item = {
                id: positiveInteger(seat.id),
                code: text(seat.code),
                row_label: text(seat.row_label),
                row_index: positiveInteger(seat.row_index),
                col_index: positiveInteger(seat.col_index),
                seat_type_code: text(seat.seat_type_code),
                is_active: bool(seat.is_active)
            };
            if (item.row_index > room.row_count || item.col_index > room.col_count) {
                throw badData();
            }
            return item;
        });
        return { room: room, seatTypes: seatTypes, seats: seats };
    }

    /** Id đang chọn theo thứ tự trên sơ đồ (tất định). */
    function selectedSeatIds() {
        if (seatMap === null) {
            return [];
        }
        return seatMap.seats
            .filter(function (seat) {
                return selectedSeats[String(seat.id)] === true;
            })
            .map(function (seat) {
                return String(seat.id);
            });
    }

    function clearSelection() {
        selectedSeats = {};
        Array.prototype.forEach.call(seatGrid.querySelectorAll('button[data-seat-id]'), function (button) {
            button.setAttribute('aria-pressed', 'false');
        });
        syncControls();
    }

    function hideSeatMap() {
        seatMapRequestId += 1;
        seatMap = null;
        selectedSeats = {};
        seatMapSection.hidden = true;
        seatMapOpen.setAttribute('aria-expanded', 'false');
        clear(seatGrid);
        clear(seatTypeSelect);
        seatStatus.textContent = '';
        syncControls();
    }

    function seatButton(seat) {
        var button = document.createElement('button');
        button.type = 'button';
        var vip = seat.seat_type_code === 'vip';
        button.className = 'btn btn-sm ' + (!seat.is_active ? 'btn-secondary' : (vip ? 'btn-outline-warning' : 'btn-outline-primary'));
        button.setAttribute('data-seat-id', String(seat.id));
        button.setAttribute('aria-pressed', 'false');
        // Loại/khóa thể hiện bằng chữ, không chỉ bằng màu.
        button.textContent = seat.code + (vip ? ' · VIP' : '') + (seat.is_active ? '' : ' · khóa');
        button.addEventListener('click', function () {
            var key = String(seat.id);
            var selected = selectedSeats[key] !== true;
            if (selected) {
                selectedSeats[key] = true;
            } else {
                delete selectedSeats[key];
            }
            button.setAttribute('aria-pressed', selected ? 'true' : 'false');
            syncControls();
        });
        return button;
    }

    function renderSeatMap(map) {
        seatMap = map;
        selectedSeats = {};
        clear(seatGrid);
        clear(seatTypeSelect);
        var byPosition = {};
        map.seats.forEach(function (seat) {
            byPosition[seat.row_index + ':' + seat.col_index] = seat;
        });
        for (var r = 1; r <= map.room.row_count; r += 1) {
            var rowLabel = r <= 26 ? String.fromCharCode(64 + r) : String(r);
            var row = document.createElement('div');
            row.className = 'd-flex flex-wrap align-items-center gap-1 mb-1';
            row.setAttribute('role', 'group');
            var label = document.createElement('span');
            label.className = 'small text-muted me-1';
            row.appendChild(label);
            for (var c = 1; c <= map.room.col_count; c += 1) {
                var seat = byPosition[r + ':' + c];
                if (seat) {
                    rowLabel = seat.row_label;
                    row.appendChild(seatButton(seat));
                } else {
                    // Ô không có ghế (lối đi): để trống, không phải nút.
                    var hole = document.createElement('span');
                    hole.className = 'text-muted px-2';
                    hole.setAttribute('aria-hidden', 'true');
                    hole.textContent = '·';
                    row.appendChild(hole);
                }
            }
            label.textContent = rowLabel;
            row.setAttribute('aria-label', 'Hàng ' + rowLabel);
            seatGrid.appendChild(row);
        }
        map.seatTypes.forEach(function (type) {
            var option = document.createElement('option');
            option.value = type.code;
            option.textContent = type.name;
            seatTypeSelect.appendChild(option);
        });
        var activeCount = map.seats.filter(function (seat) {
            return seat.is_active;
        }).length;
        seatStatus.textContent = 'Phòng có ' + map.seats.length + ' ghế (' + activeCount + ' đang hoạt động).';
        seatMapSection.hidden = false;
        seatMapOpen.setAttribute('aria-expanded', 'true');
        syncControls();
    }

    function seatMapFailure(status) {
        hideSeatMap();
        if (status === 401 || status === 403) {
            authLost('warning', 'Không có quyền xem sơ đồ ghế hoặc phiên đã hết hạn.', { href: '/login', label: 'Đăng nhập lại' });
        } else if (status === 404) {
            showMessage('warning', 'Không tìm thấy phòng này.');
        } else {
            showMessage('danger', 'Không tải được sơ đồ ghế. Vui lòng thử lại.');
        }
    }

    function loadSeatMap(roomId) {
        if (writesLocked === 'auth') {
            return;
        }
        seatMapRequestId += 1;
        var myRequestId = seatMapRequestId;

        getJson(seatMapApi + '?room_id=' + encodeURIComponent(String(roomId)))
            .then(function (result) {
                if (myRequestId !== seatMapRequestId) {
                    return;
                }
                if (result.status !== 200 || !result.payload || result.payload.ok !== true) {
                    seatMapFailure(result.status);
                    return;
                }
                var map;
                try {
                    map = seatMapItem(result.payload);
                    // Phản hồi phải đúng phòng đang mở.
                    if (current === null || map.room.id !== current.id) {
                        throw badData();
                    }
                } catch (error) {
                    seatMapFailure(0);
                    return;
                }
                renderSeatMap(map);
            })
            .catch(function () {
                if (myRequestId === seatMapRequestId) {
                    seatMapFailure(0);
                }
            });
    }

    seatMapOpen.addEventListener('click', function () {
        if (busy || current === null) {
            return;
        }
        loadSeatMap(current.id);
    });

    /** Một action cho lô ghế đang chọn; token là `updated_at` của lần đọc sơ đồ gần nhất. */
    function applySeatAction(action) {
        var seatIds = selectedSeatIds();
        if (busy || writesLocked !== null || staleLocked || seatMap === null || seatIds.length === 0) {
            return;
        }
        var fields = {
            room_id: String(seatMap.room.id),
            expected_updated_at: seatMap.room.updated_at === null ? '' : seatMap.room.updated_at,
            action: action,
            seat_ids: seatIds
        };
        if (action === 'set_type') {
            fields.seat_type_code = String(seatTypeSelect.value);
        }
        var roomId = seatMap.room.id;
        runWrite(seatUpdateApi, fields, function (payload) {
            if (payload.outcome === 'unchanged') {
                // Không có ghế nào đổi: không báo thay đổi, giữ sơ đồ và token hiện tại.
                showMessage('info', 'Không có ghế nào thay đổi.');
                return;
            }
            var changed = Number.isSafeInteger(payload.changed_count) ? payload.changed_count : 0;
            // Tải lại chi tiết (số ghế hoạt động) và sơ đồ; token mới đến từ lần đọc này.
            openDetail(roomId, { kind: 'success', text: 'Đã cập nhật ' + changed + ' ghế.' });
            loadSeatMap(roomId);
        }, { seat_type_unavailable: 'Loại ghế đã chọn hiện không khả dụng.' });
    }

    seatSetType.addEventListener('click', function () {
        applySeatAction('set_type');
    });
    seatDeactivate.addEventListener('click', function () {
        applySeatAction('deactivate');
    });
    seatActivate.addEventListener('click', function () {
        applySeatAction('activate');
    });
    seatClear.addEventListener('click', function () {
        if (!busy) {
            clearSelection();
        }
    });

    // ==============================================================
    // Form thêm / sửa
    // ==============================================================

    function field(name) {
        return form.elements.namedItem(name);
    }

    function clearInvalid() {
        CREATE_FIELDS.forEach(function (name) {
            var input = field(name);
            if (input) {
                input.classList.remove('is-invalid');
                input.removeAttribute('aria-invalid');
            }
        });
    }

    function markInvalid(name) {
        clearInvalid();
        var input = CREATE_FIELDS.indexOf(name) >= 0 ? field(name) : null;
        if (input) {
            input.classList.add('is-invalid');
            input.setAttribute('aria-invalid', 'true');
            input.focus();
        }
    }

    function updatePreview() {
        var rowsValue = Number(field('row_count').value);
        var colsValue = Number(field('col_count').value);
        var maxRows = Number(field('row_count').getAttribute('max'));
        var maxCols = Number(field('col_count').getAttribute('max'));
        if (Number.isInteger(rowsValue) && Number.isInteger(colsValue) && rowsValue >= 1 && colsValue >= 1
            && rowsValue <= maxRows && colsValue <= maxCols) {
            var lastRow = String.fromCharCode(64 + rowsValue);
            seatPreview.textContent = 'Sẽ tạo ' + (rowsValue * colsValue) + ' ghế thường: hàng A–' + lastRow
                + ', cột 1–' + colsValue + ' (mã ghế A1 … ' + lastRow + colsValue + ').';
        } else {
            seatPreview.textContent = '';
        }
    }

    field('row_count').addEventListener('input', updatePreview);
    field('col_count').addEventListener('input', updatePreview);

    function closeForm() {
        form.hidden = true;
        formMode = null;
        staleLocked = false;
        clearInvalid();
        newButton.setAttribute('aria-expanded', 'false');
        editButton.setAttribute('aria-expanded', 'false');
        syncControls();
    }

    function openForm(mode) {
        formMode = mode;
        staleLocked = false;
        clearInvalid();
        CREATE_FIELDS.forEach(function (name) {
            field(name).value = mode === 'edit' && UPDATE_FIELDS.indexOf(name) >= 0 ? current[name] : '';
        });
        createOnly.hidden = mode === 'edit';
        editNote.hidden = mode !== 'edit';
        updatePreview();
        formTitle.textContent = mode === 'edit' ? 'Sửa phòng: ' + current.code : 'Thêm phòng';
        form.hidden = false;
        newButton.setAttribute('aria-expanded', mode === 'create' ? 'true' : 'false');
        editButton.setAttribute('aria-expanded', mode === 'edit' ? 'true' : 'false');
        syncControls();
        formTitle.focus();
    }

    function readForm(names) {
        var fields = {};
        names.forEach(function (name) {
            fields[name] = String(field(name).value);
        });
        return fields;
    }

    /** Kiểm sớm ở trình duyệt cho phản hồi nhanh; server vẫn là nơi quyết định. */
    function precheck(fields) {
        if (fields.cinema_id !== undefined && !CANONICAL_ID.test(fields.cinema_id)) {
            return 'cinema_id';
        }
        if (!(formMode === 'edit' && current !== null && fields.code === current.code) && !CODE_PATTERN.test(fields.code)) {
            return 'code';
        }
        if (fields.name.trim() === '') {
            return 'name';
        }
        return null;
    }

    newButton.addEventListener('click', function () {
        if (busy || writesLocked !== null) {
            return;
        }
        hideDetail();
        openForm('create');
    });

    editButton.addEventListener('click', function () {
        if (busy || writesLocked !== null || current === null) {
            return;
        }
        openForm('edit');
    });

    formClose.addEventListener('click', function () {
        if (!busy) {
            closeForm();
        }
    });

    form.addEventListener('submit', function (event) {
        event.preventDefault();
        if (busy || writesLocked !== null || staleLocked || formMode === null) {
            return;
        }
        var fields = readForm(formMode === 'create' ? CREATE_FIELDS : UPDATE_FIELDS);
        clearInvalid();
        var invalid = precheck(fields);
        if (invalid !== null) {
            markInvalid(invalid);
            showMessage('danger', FIELD_LABELS[invalid] + ' ' + FIELD_HINTS[invalid]);
            return;
        }

        if (formMode === 'create') {
            runWrite(createApi, fields, function (payload) {
                var createdId;
                try {
                    createdId = positiveInteger(payload.room_id);
                } catch (error) {
                    lockWrites('unknown');
                    showMessage('warning', 'Phòng có thể đã được tạo nhưng phản hồi không đọc được. Tải lại trang để kiểm tra.', reloadPageAction());
                    return;
                }
                var seats = Number.isSafeInteger(payload.seat_count) ? payload.seat_count : 0;
                closeForm();
                page = 1;
                loadList();
                openDetail(createdId, { kind: 'success', text: 'Đã thêm phòng với ' + seats + ' ghế.' });
            });
            return;
        }

        var editing = current;
        fields.room_id = String(editing.id);
        fields.expected_updated_at = editing.updated_at === null ? '' : editing.updated_at;
        runWrite(updateApi, fields, function (payload) {
            var unchanged = payload.outcome === 'unchanged';
            closeForm();
            loadList();
            openDetail(editing.id, unchanged
                ? { kind: 'info', text: 'Không có thay đổi nào để lưu.' }
                : { kind: 'success', text: 'Đã lưu thay đổi.' });
        });
    });

    syncControls();
    loadList();
})();
