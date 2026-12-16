/**
 * Trang quản trị phim — danh sách, chi tiết, thêm, sửa và lưu trữ (Task 5.2).
 *
 * Đọc qua `/api/admin/movies` và `/api/admin/movies/detail`; ghi POST form-urlencoded tới
 * API tạo/sửa/lưu trữ kèm header CSRF.
 *
 * Nguyên tắc không được vi phạm:
 * 1. Dữ liệu API vào DOM bằng `textContent` / `createElement`, KHÔNG ghép chuỗi HTML.
 * 2. Chỉ phản hồi của lần tải mới nhất được cập nhật DOM (`listRequestId`/`detailRequestId`).
 * 3. Lỗi hoặc mất quyền thì ẩn và xoá dữ liệu cũ.
 * 4. Id từ API phải là số nguyên an toàn, nếu không thì từ chối cả phản hồi.
 * 5. Mỗi lần chỉ một thao tác ghi; mọi control ghi bị khóa trong lúc gửi.
 *    `commit_outcome_unknown` hoặc mất kết nối KHÔNG tự gửi lại và khóa thao tác ghi tới khi tải lại trang.
 * 6. Stale (`stale_movie`) KHÔNG ghi đè: khóa nút lưu, yêu cầu tải lại bản mới.
 * 7. Ảnh poster chỉ hiển thị khi là đường dẫn `/…` của site hoặc URL http(s); scheme khác không gán vào `src`.
 */
(function () {
    'use strict';

    var root = document.getElementById('admin-movies');
    var messageBox = document.getElementById('admin-movies-message');
    if (!root || !messageBox) {
        return;
    }

    var CANONICAL_ID = /^[1-9][0-9]*$/;
    var DATE_PATTERN = /^(\d{4})-(\d{2})-(\d{2})$/;
    var UTC_PATTERN = /^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}\.\d{6}Z$/;
    var PER_PAGE = 20;
    var FORM_FIELDS = ['title', 'title_en', 'original_title', 'overview', 'overview_en', 'duration_minutes',
        'release_date', 'age_rating', 'poster_path', 'poster_path_en', 'status'];
    var STATUS_LABELS = {
        draft: ['Nháp', 'cb-status-badge-draft'],
        published: ['Đã công bố', 'cb-status-badge-published'],
        archived: ['Đã lưu trữ', 'cb-status-badge-archived']
    };
    var FIELD_LABELS = {
        title: 'Tên phim',
        title_en: 'Tên tiếng Anh',
        original_title: 'Tên gốc',
        overview: 'Tóm tắt',
        overview_en: 'Tóm tắt tiếng Anh',
        duration_minutes: 'Thời lượng',
        release_date: 'Ngày khởi chiếu',
        age_rating: 'Phân loại độ tuổi',
        poster_path: 'Ảnh poster',
        poster_path_en: 'Ảnh poster tiếng Anh',
        status: 'Trạng thái'
    };
    var FIELD_HINTS = {
        title: 'không được rỗng, tối đa 200 ký tự, không chứa ký tự điều khiển.',
        title_en: 'tối đa 200 ký tự, không chứa ký tự điều khiển.',
        original_title: 'tối đa 255 ký tự.',
        overview: 'quá dài hoặc chứa ký tự không cho phép.',
        overview_en: 'quá dài hoặc chứa ký tự không cho phép.',
        duration_minutes: 'phải là số phút nguyên từ 1 đến 65535.',
        release_date: 'phải là ngày có thật.',
        age_rating: 'tối đa 16 ký tự.',
        poster_path: 'phải là đường dẫn bắt đầu bằng / hoặc URL http(s).',
        poster_path_en: 'phải là đường dẫn bắt đầu bằng / hoặc URL http(s).',
        status: 'chỉ chọn Nháp hoặc Đã công bố.'
    };
    var ACTION_ERRORS = {
        invalid_request: 'Dữ liệu gửi lên không đúng định dạng. Tải lại trang rồi thử lại.',
        movie_not_found: 'Không tìm thấy phim này.',
        movie_archived: 'Phim đã được lưu trữ nên không sửa được nữa. Khôi phục phim trước.',
        movie_not_archived: 'Phim không còn ở trạng thái lưu trữ.',
        slug_conflict: 'Không tạo được slug chưa dùng cho tên phim này. Thử lại sau.',
        inconsistent_movie_state: 'Dữ liệu phim không nhất quán nên thao tác không thực hiện được.',
        service_unavailable: 'Hệ thống đang lỗi tạm thời, thao tác chưa được thực hiện. Vui lòng thử lại sau.'
    };

    var csrfToken = root.getAttribute('data-csrf-token') || '';
    var csrfHeader = root.getAttribute('data-csrf-header') || '';
    var listApi = root.getAttribute('data-list-api') || '';
    var detailApi = root.getAttribute('data-detail-api') || '';
    var createApi = root.getAttribute('data-create-api') || '';
    var updateApi = root.getAttribute('data-update-api') || '';
    var archiveApi = root.getAttribute('data-archive-api') || '';
    var restoreApi = root.getAttribute('data-restore-api') || '';
    var pageText = root.getAttribute('data-page') || '';

    var statusLine = document.getElementById('admin-movies-status');
    var retryButton = document.getElementById('admin-movies-retry');
    var results = document.getElementById('admin-movies-results');
    var rows = document.getElementById('admin-movies-rows');
    var emptyNote = document.getElementById('admin-movies-empty');
    var caption = document.getElementById('admin-movies-caption');
    var pager = document.getElementById('admin-movies-pager');
    var prevLink = document.getElementById('admin-movies-prev');
    var nextLink = document.getElementById('admin-movies-next');
    var currentLabel = document.getElementById('admin-movies-current');
    var newButton = document.getElementById('admin-movie-new');
    var form = document.getElementById('admin-movie-form');
    var formTitle = document.getElementById('admin-movie-form-title');
    var formSubmit = document.getElementById('admin-movie-form-submit');
    var formClose = document.getElementById('admin-movie-form-close');
    var detailPanel = document.getElementById('admin-movie-detail-panel');
    var detailTitle = document.getElementById('admin-movie-detail-title');
    var detailList = document.getElementById('admin-movie-detail');
    var posterBox = document.getElementById('admin-movie-poster');
    var actions = document.getElementById('admin-movie-actions');
    var editButton = document.getElementById('admin-movie-edit');
    var archiveButton = document.getElementById('admin-movie-archive');
    var archiveConfirm = document.getElementById('admin-movie-archive-confirm');
    var archiveQuestion = document.getElementById('admin-movie-archive-question');
    var archiveYes = document.getElementById('admin-movie-archive-yes');
    var archiveNo = document.getElementById('admin-movie-archive-no');
    var restoreActions = document.getElementById('admin-movie-restore-actions');
    var restoreButton = document.getElementById('admin-movie-restore');
    var detailClose = document.getElementById('admin-movie-detail-close');

    if (!statusLine || !retryButton || !results || !rows || !emptyNote || !pager || !prevLink || !nextLink
        || !currentLabel || !newButton || !form || !formTitle || !formSubmit || !formClose || !detailPanel
        || !detailTitle || !detailList || !posterBox || !actions || !editButton || !archiveButton
        || !archiveConfirm || !archiveQuestion || !archiveYes || !archiveNo || !detailClose
        || !restoreActions || !restoreButton) {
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

    function text(value, nullable) {
        if (typeof value === 'string') {
            return value;
        }
        if (value === null && nullable) {
            return null;
        }
        throw badData();
    }

    function positiveInteger(value) {
        if (typeof value === 'number' && Number.isSafeInteger(value) && value > 0) {
            return value;
        }
        throw badData();
    }

    function dateText(value) {
        if (value === null) {
            return null;
        }
        if (typeof value === 'string' && DATE_PATTERN.test(value)) {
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

    /** Phim từ API sau khi kiểm kiểu từng trường; trường thiếu/sai kiểu ⇒ bad-data. */
    function listItem(item) {
        if (!item || typeof item !== 'object') {
            throw badData();
        }
        return {
            id: positiveInteger(item.id),
            title: text(item.title, false),
            duration_minutes: positiveInteger(item.duration_minutes),
            release_date: dateText(item.release_date),
            age_rating: text(item.age_rating, true),
            status: text(item.status, false)
        };
    }

    function detailItem(movie) {
        if (!movie || typeof movie !== 'object') {
            throw badData();
        }
        return {
            id: positiveInteger(movie.id),
            slug: text(movie.slug, false),
            title: text(movie.title, false),
            title_en: text(movie.title_en, true),
            original_title: text(movie.original_title, true),
            overview: text(movie.overview, true),
            overview_en: text(movie.overview_en, true),
            duration_minutes: positiveInteger(movie.duration_minutes),
            release_date: dateText(movie.release_date),
            age_rating: text(movie.age_rating, true),
            poster_path: text(movie.poster_path, true),
            poster_path_en: text(movie.poster_path_en, true),
            status: text(movie.status, false),
            created_at: utcText(movie.created_at),
            updated_at: utcText(movie.updated_at)
        };
    }

    function statusBadge(status) {
        var known = Object.prototype.hasOwnProperty.call(STATUS_LABELS, status) ? STATUS_LABELS[status] : null;
        var badge = document.createElement('span');
        badge.className = 'cb-status-badge' + (known !== null ? ' ' + known[1] : '');
        badge.textContent = known !== null ? known[0] : status;
        return badge;
    }

    /**
     * Đường dẫn `/…` (không `//`, không `\`, không khoảng trắng) hoặc URL http(s) có authority
     * `host[:port]` hợp lệ (nhãn chữ/số Unicode cho phép IDN, dấu chấm cuối tùy chọn, hoặc IPv6
     * trong `[]`; port 1..65535; không userinfo); còn lại null. Cùng quy tắc với
     * `AdminMovieService::isHttpUrl()`.
     */
    function safePosterUrl(value) {
        if (typeof value !== 'string' || value === '' || Array.from(value).length > 500
            || /[\s\\\u0000-\u001f\u007f]/.test(value)) {
            return null;
        }
        if (/^\/(?!\/)/.test(value)) {
            return value;
        }
        var parts = /^(https?):\/\/([^\/?#]*)(?:[\/?#][\s\S]*)?$/i.exec(value);
        var hostPort = parts ? /^(\[[^\]]+\]|[^:\[\]@]+)(?::([0-9]{1,5}))?$/.exec(parts[2]) : null;
        if (!hostPort || (hostPort[2] !== undefined && (Number(hostPort[2]) < 1 || Number(hostPort[2]) > 65535))) {
            return null;
        }
        var host = hostPort[1];
        if (host.charAt(0) !== '[' && (Array.from(host).length > 254
            || !/^[\p{L}\p{N}](?:[\p{L}\p{N}\p{M}-]{0,61}[\p{L}\p{N}\p{M}])?(?:\.[\p{L}\p{N}](?:[\p{L}\p{N}\p{M}-]{0,61}[\p{L}\p{N}\p{M}])?)*\.?$/u.test(host))) {
            return null;
        }
        try {
            // URL parser kiểm IPv6 và xác nhận không có userinfo.
            var url = new URL(value);
            return (url.protocol === 'http:' || url.protocol === 'https:') && url.username === '' && url.password === ''
                ? value
                : null;
        } catch (error) {
            return null;
        }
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

    function syncControls() {
        var locked = busy || writesLocked !== null;
        newButton.disabled = locked;
        editButton.disabled = locked;
        archiveButton.disabled = locked;
        archiveYes.disabled = locked;
        restoreButton.disabled = locked;
        archiveNo.disabled = busy;
        formControls().forEach(function (control) {
            control.disabled = locked && control !== formClose ? true : busy;
        });
        formSubmit.disabled = locked || staleLocked;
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
     * Mất phiên/quyền: xóa danh sách, chi tiết, record đang chọn (kèm token), nội dung form và
     * câu hỏi lưu trữ; khóa ghi. Tăng request id để phản hồi đến muộn không vẽ lại dữ liệu cũ.
     */
    function discardLoadedState() {
        listRequestId += 1;
        results.hidden = true;
        clear(rows);
        emptyNote.hidden = true;
        pager.hidden = true;
        retryButton.hidden = true;
        closeForm();
        FORM_FIELDS.forEach(function (name) {
            field(name).value = '';
        });
        hideDetail();
        archiveQuestion.textContent = '';
        lockWrites('auth');
    }

    function authLost(kind, text, action) {
        discardLoadedState();
        showMessage(kind, text, action);
    }

    /** Báo lỗi của thao tác ghi; khóa ghi khi chưa rõ kết quả hoặc mất quyền. */
    function reportWriteFailure(result) {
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
        if (code === 'stale_movie') {
            staleLocked = true;
            syncControls();
            showMessage('warning', 'Phim vừa được thay đổi ở nơi khác nên thay đổi của bạn CHƯA được lưu. '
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
        if (code === 'invalid_movie') {
            var field = result.payload && typeof result.payload.field === 'string' ? result.payload.field : '';
            markInvalid(field);
            var label = Object.prototype.hasOwnProperty.call(FIELD_LABELS, field) ? FIELD_LABELS[field] : 'Dữ liệu';
            var hint = Object.prototype.hasOwnProperty.call(FIELD_HINTS, field) ? FIELD_HINTS[field] : 'không hợp lệ.';
            showMessage('danger', label + ' ' + hint);
            return;
        }
        if (code === 'movie_has_active_showtimes') {
            var drafts = result.payload && Number.isSafeInteger(result.payload.draft_showtimes) ? result.payload.draft_showtimes : 0;
            var opens = result.payload && Number.isSafeInteger(result.payload.open_showtimes) ? result.payload.open_showtimes : 0;
            showMessage('danger', 'Không lưu trữ được: phim còn ' + drafts + ' suất nháp và ' + opens
                + ' suất đang mở bán. Hủy các suất nháp và chờ suất đang mở bán kết thúc trước khi lưu trữ.');
            return;
        }
        var known = Object.prototype.hasOwnProperty.call(ACTION_ERRORS, code) ? ACTION_ERRORS[code] : null;
        showMessage('danger', known !== null ? known : 'Thao tác không thành công (mã ' + result.status + ').');
    }

    function networkFailure() {
        // Không biết request đã tới máy chủ hay chưa: xử lý như chưa rõ kết quả.
        lockWrites('unknown');
        showMessage('warning', 'Mất kết nối khi gửi. Chưa rõ thao tác đã được ghi hay chưa; '
            + 'tải lại trang để kiểm tra trước khi thử lại.', reloadPageAction());
    }

    /** Một thao tác ghi tại một thời điểm; không bao giờ tự gửi lại. */
    function runWrite(url, fields, onSuccess) {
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
                reportWriteFailure(result);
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
                : 'Không tải được danh sách phim. Vui lòng thử lại.');
        }
    }

    function renderList(payload) {
        if (!Array.isArray(payload.items) || !payload.pagination || typeof payload.pagination.has_more !== 'boolean') {
            throw badData();
        }
        var items = payload.items.map(listItem);
        var fragment = document.createDocumentFragment();
        items.forEach(function (movie) {
            var tr = document.createElement('tr');
            [String(movie.id), movie.title, movie.duration_minutes + ' phút', movie.release_date || '—', movie.age_rating || '—']
                .forEach(function (value) {
                    var td = document.createElement('td');
                    td.textContent = value;
                    tr.appendChild(td);
                });
            var statusCell = document.createElement('td');
            statusCell.appendChild(statusBadge(movie.status));
            tr.appendChild(statusCell);
            var actionCell = document.createElement('td');
            var view = document.createElement('button');
            view.type = 'button';
            view.className = 'btn btn-outline-secondary btn-sm';
            view.textContent = 'Xem';
            view.setAttribute('data-movie-id', String(movie.id));
            view.setAttribute('aria-label', 'Xem phim ' + movie.title);
            view.addEventListener('click', function () {
                openDetail(movie.id, null);
            });
            actionCell.appendChild(view);
            tr.appendChild(actionCell);
            fragment.appendChild(tr);
        });

        clear(rows);
        rows.appendChild(fragment);
        emptyNote.hidden = items.length > 0;
        emptyNote.textContent = page === 1 ? 'Chưa có phim nào.' : 'Trang này không có phim.';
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
        detailRequestId += 1;
        current = null;
        detailPanel.hidden = true;
        actions.hidden = true;
        restoreActions.hidden = true;
        archiveConfirm.hidden = true;
        archiveButton.setAttribute('aria-expanded', 'false');
        detailTitle.textContent = 'Chi tiết phim';
        clear(detailList);
        clear(posterBox);
    }

    function renderDetail(movie) {
        current = movie;
        clear(detailList);
        clear(posterBox);
        detailTitle.textContent = movie.title;

        var poster = safePosterUrl(movie.poster_path);
        // CSP (M8a D3) chỉ cho ảnh https hoặc cùng origin.
        if (poster !== null && /^http:/i.test(poster) && new URL(poster).origin !== window.location.origin) {
            var insecure = document.createElement('p');
            insecure.className = 'text-muted small';
            insecure.textContent = 'Ảnh http không hiển thị được; hãy dùng URL https.';
            posterBox.appendChild(insecure);
        } else if (poster !== null) {
            var img = document.createElement('img');
            img.className = 'img-fluid rounded border';
            img.alt = 'Poster ' + movie.title;
            img.loading = 'lazy';
            img.src = poster;
            posterBox.appendChild(img);
        } else if (movie.poster_path !== null) {
            var note = document.createElement('p');
            note.className = 'text-muted small';
            note.textContent = 'Đường dẫn ảnh không thuộc dạng được phép hiển thị.';
            posterBox.appendChild(note);
        }

        addRow('ID', String(movie.id));
        addRow('Slug', movie.slug);
        addRow('Tên gốc', movie.original_title);
        addRow('Tên tiếng Anh', movie.title_en);
        addRow('Thời lượng', movie.duration_minutes + ' phút');
        addRow('Ngày khởi chiếu', movie.release_date);
        addRow('Phân loại độ tuổi', movie.age_rating);
        addRow('Trạng thái', statusBadge(movie.status));
        addRow('Ảnh poster', movie.poster_path);
        addRow('Ảnh poster tiếng Anh', movie.poster_path_en);
        var overview = document.createElement('div');
        overview.style.whiteSpace = 'pre-line';
        overview.textContent = movie.overview === null ? '—' : movie.overview;
        addRow('Tóm tắt', overview);
        var overviewEn = document.createElement('div');
        overviewEn.style.whiteSpace = 'pre-line';
        overviewEn.textContent = movie.overview_en === null ? '—' : movie.overview_en;
        addRow('Tóm tắt tiếng Anh', overviewEn);
        addRow('Cập nhật (UTC)', movie.updated_at);

        // Phim đã lưu trữ chỉ còn thao tác khôi phục về nháp.
        actions.hidden = movie.status === 'archived';
        restoreActions.hidden = movie.status !== 'archived';
        archiveConfirm.hidden = true;
        archiveButton.setAttribute('aria-expanded', 'false');
        detailPanel.hidden = false;
        syncControls();
    }

    function detailFailure(status) {
        hideDetail();
        if (status === 404) {
            showMessage('warning', 'Không tìm thấy phim này.');
        } else if (status === 401 || status === 403) {
            authLost('warning', 'Không có quyền xem chi tiết phim hoặc phiên đã hết hạn.', { href: '/login', label: 'Đăng nhập lại' });
        } else {
            showMessage('danger', 'Không tải được chi tiết phim. Vui lòng thử lại.');
        }
    }

    /** `notice` hiện sau khi tải xong (ví dụ kết quả lưu). */
    function openDetail(movieId, notice) {
        if (writesLocked === 'auth') {
            return;
        }
        detailRequestId += 1;
        var myRequestId = detailRequestId;
        if (notice === null) {
            clear(messageBox);
        }

        getJson(detailApi + '?movie_id=' + encodeURIComponent(String(movieId)))
            .then(function (result) {
                if (myRequestId !== detailRequestId) {
                    return;
                }
                if (result.status !== 200 || !result.payload || result.payload.ok !== true) {
                    detailFailure(result.status);
                    return;
                }
                var movie;
                try {
                    movie = detailItem(result.payload.movie);
                } catch (error) {
                    detailFailure(0);
                    return;
                }
                staleLocked = false;
                renderDetail(movie);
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
    // Form thêm / sửa
    // ==============================================================

    function field(name) {
        return form.elements.namedItem(name);
    }

    function clearInvalid() {
        FORM_FIELDS.forEach(function (name) {
            var input = field(name);
            if (input) {
                input.classList.remove('is-invalid');
                input.removeAttribute('aria-invalid');
            }
        });
    }

    function markInvalid(name) {
        clearInvalid();
        var input = FORM_FIELDS.indexOf(name) >= 0 ? field(name) : null;
        if (input) {
            input.classList.add('is-invalid');
            input.setAttribute('aria-invalid', 'true');
            input.focus();
        }
    }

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
        var source = mode === 'edit' ? current : null;
        FORM_FIELDS.forEach(function (name) {
            var value = source !== null ? source[name] : null;
            if (name === 'status') {
                value = source !== null ? source.status : 'draft';
            }
            field(name).value = value === null || value === undefined ? '' : String(value);
        });
        formTitle.textContent = mode === 'edit' ? 'Sửa phim: ' + current.title : 'Thêm phim';
        form.hidden = false;
        archiveConfirm.hidden = true;
        newButton.setAttribute('aria-expanded', mode === 'create' ? 'true' : 'false');
        editButton.setAttribute('aria-expanded', mode === 'edit' ? 'true' : 'false');
        syncControls();
        formTitle.focus();
    }

    function readForm() {
        var fields = {};
        FORM_FIELDS.forEach(function (name) {
            fields[name] = String(field(name).value);
        });
        return fields;
    }

    newButton.addEventListener('click', function () {
        if (busy || writesLocked !== null) {
            return;
        }
        hideDetail();
        openForm('create');
    });

    editButton.addEventListener('click', function () {
        if (busy || writesLocked !== null || current === null || current.status === 'archived') {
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
        var fields = readForm();
        clearInvalid();
        if (fields.title.trim() === '') {
            markInvalid('title');
            showMessage('danger', FIELD_LABELS.title + ' ' + FIELD_HINTS.title);
            return;
        }
        var badPoster = ['poster_path', 'poster_path_en'].filter(function (name) {
            return fields[name] !== '' && safePosterUrl(fields[name]) === null;
        })[0];
        if (badPoster !== undefined) {
            markInvalid(badPoster);
            showMessage('danger', FIELD_LABELS[badPoster] + ' ' + FIELD_HINTS[badPoster]);
            return;
        }

        if (formMode === 'create') {
            runWrite(createApi, fields, function (payload) {
                var createdId;
                try {
                    createdId = positiveInteger(payload.movie_id);
                } catch (error) {
                    lockWrites('unknown');
                    showMessage('warning', 'Phim có thể đã được tạo nhưng phản hồi không đọc được. Tải lại trang để kiểm tra.', reloadPageAction());
                    return;
                }
                closeForm();
                page = 1;
                loadList();
                openDetail(createdId, { kind: 'success', text: 'Đã thêm phim.' });
            });
            return;
        }

        var editing = current;
        fields.movie_id = String(editing.id);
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

    // ==============================================================
    // Lưu trữ
    // ==============================================================

    archiveButton.addEventListener('click', function () {
        if (busy || writesLocked !== null || current === null || current.status === 'archived') {
            return;
        }
        closeForm();
        archiveQuestion.textContent = 'Lưu trữ phim "' + current.title + '"? Phim sẽ ẩn khỏi trang công khai, '
            + 'bản ghi và lịch sử suất chiếu được giữ nguyên. Có thể khôi phục lại về nháp sau.';
        archiveConfirm.hidden = false;
        archiveButton.setAttribute('aria-expanded', 'true');
        archiveNo.focus();
    });

    archiveNo.addEventListener('click', function () {
        if (busy) {
            return;
        }
        archiveConfirm.hidden = true;
        archiveButton.setAttribute('aria-expanded', 'false');
        archiveButton.focus();
    });

    archiveYes.addEventListener('click', function () {
        if (busy || writesLocked !== null || current === null) {
            return;
        }
        var target = current;
        runWrite(archiveApi, {
            movie_id: String(target.id),
            expected_updated_at: target.updated_at === null ? '' : target.updated_at
        }, function (payload) {
            loadList();
            openDetail(target.id, {
                kind: 'success',
                text: payload.outcome === 'already_archived' ? 'Phim đã được lưu trữ từ trước.' : 'Đã lưu trữ phim.'
            });
        });
    });

    // ==============================================================
    // Khôi phục (đưa về nháp, thao tác đảo được nên không cần bước xác nhận)
    // ==============================================================

    restoreButton.addEventListener('click', function () {
        if (busy || writesLocked !== null || current === null || current.status !== 'archived') {
            return;
        }
        var target = current;
        runWrite(restoreApi, {
            movie_id: String(target.id),
            expected_updated_at: target.updated_at === null ? '' : target.updated_at
        }, function () {
            loadList();
            openDetail(target.id, { kind: 'success', text: 'Đã khôi phục phim về nháp. Công bố lại để phim hiện trên trang công khai.' });
        });
    });

    syncControls();
    loadList();
})();
