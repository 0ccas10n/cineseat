/**
 * Trang quản trị suất chiếu (chỉ đọc) — danh sách và chi tiết.
 *
 * Dữ liệu tải qua API JSON có sẵn (`/api/admin/showtimes`, `/api/admin/showtimes/detail`);
 * trang không gửi request ghi nào.
 *
 * Nguyên tắc không được vi phạm:
 * 1. Dữ liệu API vào DOM bằng `textContent` / `createElement`, KHÔNG ghép chuỗi HTML.
 * 2. Chỉ phản hồi của lần tải mới nhất được cập nhật DOM (`requestId` tăng đơn điệu).
 * 3. Lỗi hoặc mất quyền thì ẩn và xoá dữ liệu cũ: dữ liệu đã hiện không được hiểu là hiện tại.
 * 4. Không làm tròn BIGINT: id trên URL giữ dạng chuỗi; id từ API (đã qua JSON.parse) phải là
 *    số nguyên an toàn, nếu không thì từ chối cả phản hồi thay vì hiển thị sai.
 * 5. Thời gian giữ chuỗi UTC gốc trong `<time datetime>`, hiển thị theo múi giờ của trang.
 */
(function () {
    'use strict';

    var root = document.getElementById('admin-showtimes');
    var statusLine = document.getElementById('admin-showtimes-status');
    var retryButton = document.getElementById('admin-showtimes-retry');
    var messageBox = document.getElementById('admin-showtimes-message');
    var results = document.getElementById('admin-showtimes-results');
    var caption = document.getElementById('admin-showtimes-caption');

    if (!root || !statusLine || !retryButton || !messageBox || !results || !caption) {
        return;
    }

    var CANONICAL_ID = /^[1-9][0-9]*$/;
    var UTC_PATTERN = /^(\d{4})-(\d{2})-(\d{2})T(\d{2}):(\d{2}):(\d{2})\.(\d{6})Z$/;
    var STATUS_LABELS = {
        draft: ['Nháp', 'text-bg-secondary'],
        open: ['Đang mở bán', 'text-bg-success'],
        closed: ['Đã đóng bán', 'text-bg-warning'],
        completed: ['Đã chiếu xong', 'text-bg-dark'],
        cancelled: ['Đã hủy', 'text-bg-danger']
    };

    var view = root.getAttribute('data-view');
    var timeZone = root.getAttribute('data-display-timezone') || 'UTC';
    var formatter = null;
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
    } catch (error) {
        // Múi giờ không hỗ trợ: hiển thị chuỗi UTC gốc, không đoán giờ địa phương.
        formatter = null;
    }

    var requestId = 0;
    var loading = false;
    var focusAfterLoad = false;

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
        badge.className = 'badge ' + (known !== null ? known[1] : 'text-bg-light border');
        badge.textContent = known !== null ? known[0] : status;
        return badge;
    }

    function setStatus(message) {
        statusLine.textContent = message;
    }

    function showMessage(kind, message, link) {
        clear(messageBox);
        var alert = document.createElement('div');
        alert.className = 'alert alert-' + kind + ' mb-0';
        alert.setAttribute('role', kind === 'info' ? 'status' : 'alert');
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
                    focusAfterLoad = false;
                    setLoading(false);
                }
            });
    }

    retryButton.addEventListener('click', function () {
        if (loading) {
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
        // Chi tiết
        // ==============================================================

        var detailList = document.getElementById('admin-showtime-detail');
        var detailApi = root.getAttribute('data-detail-api') || '';
        // Giữ dạng chuỗi: id có thể vượt Number.MAX_SAFE_INTEGER.
        var showtimeId = root.getAttribute('data-showtime-id') || '';

        if (!detailList) {
            return;
        }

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

        clearRenderedData = function () {
            clear(detailList);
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
            results.hidden = false;
        };

        if (!CANONICAL_ID.test(showtimeId)) {
            showFailure({ kind: 'bad-request' });
            return;
        }
    } else {
        return;
    }

    load();
})();
