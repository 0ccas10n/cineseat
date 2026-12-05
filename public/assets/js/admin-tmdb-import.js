// Trang "Nhập từ TMDB": tìm phim, xem trước, xác nhận nhập hoặc đồng bộ lại, danh sách đã nhập. Bước xác nhận chỉ gửi
// id, dấu vân tay bản đã xem và token; server tự đọc lại dữ liệu. Dữ liệu động chỉ ghi bằng textContent.
(() => {
    'use strict';

    const root = document.getElementById('admin-tmdb');
    if (!root) {
        return;
    }
    const $ = id => document.getElementById(id);
    const searchForm = $('tmdb-search');
    const query = $('tmdb-query');
    const searchButton = $('tmdb-search-submit');
    const message = $('tmdb-message');
    // Thông báo tìm kiếm tách khỏi thông báo xem trước và nhập, để request về muộn không che nhau.
    const searchStatus = $('tmdb-search-status');
    const previewBox = $('tmdb-preview');
    const previewTitle = $('tmdb-preview-title');
    const warning = $('tmdb-preview-warning');
    const currentHead = $('tmdb-current-head');
    const rows = $('tmdb-preview-rows');
    const durationBlock = $('tmdb-duration-block');
    const duration = $('tmdb-duration');
    const confirmButton = $('tmdb-confirm');
    const cancelButton = $('tmdb-cancel');
    const results = $('tmdb-results');
    const resultsList = $('tmdb-results-list');
    const resultsEmpty = $('tmdb-results-empty');
    const resultsPage = $('tmdb-results-page');
    const resultsPrev = $('tmdb-results-prev');
    const resultsNext = $('tmdb-results-next');
    const importedStatus = $('tmdb-imported-status');
    const importedRetry = $('tmdb-imported-retry');
    const importedRows = $('tmdb-imported-rows');
    const importedPrev = $('tmdb-imported-prev');
    const importedNext = $('tmdb-imported-next');

    const MAX_DURATION = 65535;
    const STATUS_LABELS = {draft: 'Nháp', published: 'Đã công bố', archived: 'Đã lưu trữ'};
    const ERRORS = {
        invalid_request: 'Dữ liệu gửi không hợp lệ.',
        tmdb_not_configured: 'Máy chủ chưa cấu hình token TMDB (CINEMA_TMDB_READ_TOKEN).',
        tmdb_unauthorized: 'TMDB từ chối token. Kiểm tra đã dùng đúng "API Read Access Token".',
        tmdb_not_found: 'TMDB không có phim này.',
        tmdb_rate_limited: 'TMDB đang giới hạn tần suất. Chờ vài giây rồi thử lại.',
        tmdb_unavailable: 'Không lấy được dữ liệu từ TMDB. Thử lại sau.',
        already_imported: 'Phim này vừa được nhập. Hãy xem lại bản xem trước mới.',
        stale: 'Phim đã được sửa sau khi bạn xem. Hãy xem lại bản xem trước mới.',
        preview_changed: 'Dữ liệu TMDB đã đổi. Hãy kiểm tra bản xem trước mới rồi xác nhận lại.',
        movie_archived: 'Phim đã lưu trữ, không đồng bộ được.',
        adult_movie: 'Không nhập phim người lớn.',
        duration_required: 'TMDB chưa có thời lượng: nhập số phút rồi xác nhận.',
        invalid_duration: 'Thời lượng phải từ 1 đến 65535 phút.',
        unauthenticated: 'Phiên làm việc đã hết. Hãy đăng nhập lại.',
        forbidden: 'Bạn không có quyền thực hiện việc này.',
        invalid_csrf: 'Phiên làm việc đã đổi. Tải lại trang rồi thử lại.',
    };
    const FAILED = 'Yêu cầu thất bại. Thử lại sau.';
    const UNKNOWN = 'Chưa rõ phim đã được lưu hay chưa. Xem danh sách phim đã nhập trước khi làm lại.';
    // Bản xem trước đang giữ không còn đúng: tải lại rồi mới cho xác nhận.
    const RELOAD = ['already_imported', 'stale', 'preview_changed'];
    // Trường so sánh: khóa dữ liệu, nhãn, kiểu hiển thị.
    const FIELDS = [
        ['title', 'Tên phim'], ['title_en', 'Tên tiếng Anh'], ['original_title', 'Tên gốc'], ['overview', 'Mô tả'],
        ['overview_en', 'Mô tả tiếng Anh'],
        ['duration_minutes', 'Thời lượng (phút)'], ['release_date', 'Ngày phát hành'],
        ['age_rating', 'Phân loại độ tuổi'], ['poster_path', 'Poster', 'image'],
        ['poster_path_en', 'Poster tiếng Anh', 'image'], ['backdrop_path', 'Ảnh nền', 'image'],
        ['trailer_key', 'Trailer (mã YouTube)'], ['genres', 'Thể loại', 'genres'],
    ];

    let searchSequence = 0;
    let previewSequence = 0;
    let importedSequence = 0;
    let searchText = '';
    let searchPage = 1;
    let totalPages = 0;
    let found = [];
    // Phim vừa nhập ở trang này: kết quả tìm đọc trước lúc lưu vẫn phải hiện "Đã nhập".
    const importedNow = new Map();
    let preview = null;
    let pending = false;
    let importedPage = 1;

    function element(tag, text, className) {
        const node = document.createElement(tag);
        if (text !== undefined) {
            node.textContent = text;
        }
        if (className) {
            node.className = className;
        }

        return node;
    }

    function show(node, text, color) {
        node.textContent = text;
        node.className = 'mb-3' + (text ? ' alert text-break alert-' + color : '');
    }

    const say = (text, color) => show(message, text, color);
    const saySearch = (text, color) => show(searchStatus, text, color);

    /** Chỉ `https` tuyệt đối; `local` cho thêm đường dẫn của chính site (không `//`) ở dữ liệu đang có. */
    function safeImage(value, local) {
        if (typeof value !== 'string' || /[\s\\\u0000-\u001f\u007f]/.test(value)) {
            return null;
        }

        return /^https:\/\//i.test(value) || (local && /^\/(?!\/)/.test(value)) ? value : null;
    }

    function image(source, alt, height) {
        const node = element('img', undefined, 'rounded');
        node.src = source;
        node.alt = alt;
        node.height = height;
        node.loading = 'lazy';

        return node;
    }

    /** @returns {{status:number, ok:boolean, data:object|null}} `status` 0 khi không có phản hồi. */
    async function call(url, init) {
        try {
            const response = await window.fetch(url, {
                credentials: 'same-origin',
                ...init,
                headers: {Accept: 'application/json', ...(init && init.headers)},
            });
            let data = null;
            try {
                data = await response.json();
            } catch (error) {
                data = null;
            }

            return {status: response.status, ok: response.ok && data !== null && data.ok === true, data};
        } catch (error) {
            return {status: 0, ok: false, data: null};
        }
    }

    function errorText(reply) {
        const code = reply.data && reply.data.error;

        return ERRORS[code] || FAILED;
    }

    function badge(text, color) {
        return element('span', text, 'badge text-bg-' + color + ' ms-2');
    }

    function resultItem(item) {
        const node = element('li', undefined, 'list-group-item d-flex gap-3 align-items-start');
        const poster = safeImage(item.poster_url, false);
        if (poster !== null) {
            node.append(image(poster, 'Poster ' + item.title, 90));
        }
        const text = element('div', undefined, 'flex-grow-1 text-break');
        const heading = element('p', item.title, 'fw-semibold mb-0');
        if (item.movie_id !== null) {
            heading.append(badge('Đã nhập (phim #' + item.movie_id + ')', 'secondary'));
        }
        const detail = [item.original_title, item.release_date].filter(Boolean).join(' · ');
        text.append(heading, element('p', detail, 'small text-muted mb-0'),
            element('p', item.overview || '', 'small mb-0'));
        const button = element('button', 'Xem trước', 'btn btn-outline-primary btn-sm flex-shrink-0');
        button.type = 'button';
        button.dataset.preview = String(item.tmdb_id);
        button.setAttribute('aria-label', 'Xem trước ' + item.title);
        button.addEventListener('click', () => openPreview(item.tmdb_id));
        node.append(text, button);

        return node;
    }

    function renderResults() {
        resultsList.replaceChildren(...found.map(item => resultItem(
            {...item, movie_id: item.movie_id ?? importedNow.get(item.tmdb_id) ?? null})));
        results.hidden = false;
        resultsEmpty.hidden = found.length > 0;
        resultsPage.textContent = totalPages > 0 ? 'Trang ' + searchPage + '/' + totalPages : '';
        resultsPrev.disabled = searchPage <= 1;
        resultsNext.disabled = searchPage >= totalPages;
    }

    /** Từ khóa và số trang chỉ đổi khi có kết quả, để phân trang luôn khớp danh sách đang hiện. */
    async function search(text, page) {
        const mine = ++searchSequence;
        saySearch('Đang tìm…', 'info');
        searchButton.disabled = true;
        resultsPrev.disabled = true;
        resultsNext.disabled = true;
        const reply = await call(root.dataset.searchApi + '?q=' + encodeURIComponent(text) + '&page=' + page);
        if (mine !== searchSequence) {
            return;
        }
        searchButton.disabled = false;
        if (!reply.ok) {
            saySearch(errorText(reply), 'danger');
            resultsPrev.disabled = searchPage <= 1;
            resultsNext.disabled = searchPage >= totalPages;
            return;
        }
        saySearch('', '');
        searchText = text;
        found = reply.data.items;
        searchPage = reply.data.pagination.page;
        totalPages = reply.data.pagination.total_pages;
        renderResults();
    }

    function closePreview() {
        previewSequence++;
        preview = null;
        previewBox.hidden = true;
        rows.replaceChildren();
        duration.value = '';
    }

    function value(data, key, kind, local, title) {
        const raw = data[key];
        if (kind === 'genres') {
            const label = genre => genre.name + (genre.name_en ? ' / ' + genre.name_en : '');

            return element('span', raw && raw.length > 0 ? raw.map(label).join(', ') : '—');
        }
        if (kind === 'image') {
            const source = safeImage(raw, local);

            return source === null ? element('span', '—')
                : image(source, (key === 'backdrop_path' ? 'Ảnh nền ' : 'Poster ') + title, 120);
        }
        const empty = raw === null || raw === undefined || raw === '';

        return element('span', empty ? '—' : String(raw));
    }

    /** TMDB trống thì giữ giá trị đang có nên không tính là đổi. */
    function changes(current, next, key, kind) {
        // Trường bù từ bản tiếng Anh chỉ lấp chỗ trống: bản đang có được giữ nên không tính là đổi.
        // Cùng tiêu chí "trống" với máy chủ (null hoặc chuỗi chỉ có khoảng trắng).
        const hasValue = current[key] !== null && current[key] !== undefined && String(current[key]).trim() !== '';
        if ((next.fallback_fields || []).includes(key) && hasValue) {
            return false;
        }
        if (kind === 'genres') {
            // Máy chủ giữ tên tiếng Anh đang có khi TMDB trả trống, nên so với giá trị sẽ được lưu.
            const currentEnglish = new Map(current[key].map(genre => [genre.tmdb_id, genre.name_en ?? null]));
            const shape = (list, fallback) => JSON.stringify(list.map(genre => [genre.tmdb_id, genre.name,
                genre.name_en ?? (fallback ? currentEnglish.get(genre.tmdb_id) ?? null : null)]));

            return next[key].length > 0 && shape(next[key], true) !== shape(current[key], false);
        }

        return next[key] !== null && next[key] !== current[key];
    }

    function renderPreview() {
        const {tmdb, existing} = preview;
        previewTitle.textContent = 'Xem trước: ' + tmdb.title;
        currentHead.hidden = existing === null;
        rows.replaceChildren(...FIELDS.map(([key, label, kind]) => {
            const row = element('tr');
            const head = element('th', label);
            head.scope = 'row';
            row.append(head);
            const next = element('td', undefined, 'text-break');
            next.append(value(tmdb, key, kind, false, tmdb.title));
            if (existing !== null) {
                const current = element('td', undefined, 'text-break');
                current.append(value(existing, key, kind, true, existing.title));
                row.append(current);
                const empty = kind === 'genres' ? tmdb[key].length === 0 : tmdb[key] === null;
                if (empty) {
                    next.append(element('span', ' (giữ giá trị đang có)', 'small text-muted'));
                } else if (changes(existing, tmdb, key, kind)) {
                    row.className = 'table-warning';
                    head.append(badge('Sẽ đổi', 'warning'));
                }
            }
            row.append(next);

            return row;
        }));

        const archived = existing !== null && existing.status === 'archived';
        let notice = '';
        if (archived) {
            notice = ERRORS.movie_archived;
        } else if (preview.same_title_movie_id !== null) {
            notice = 'Đã có phim #' + preview.same_title_movie_id
                + ' trùng tên, nhập thủ công. Nhập từ TMDB sẽ tạo thêm một phim mới.';
        }
        warning.textContent = notice;
        warning.hidden = notice === '';
        durationBlock.hidden = !(existing === null && tmdb.duration_minutes === null);
        confirmButton.textContent = existing === null ? 'Xác nhận nhập' : 'Đồng bộ lại';
        confirmButton.disabled = pending || archived;
    }

    /** `keep` giữ thông báo lỗi vừa hiện khi tải lại bản xem trước. */
    async function openPreview(tmdbId, keep) {
        if (pending) {
            return;
        }
        const mine = ++previewSequence;
        preview = null;
        confirmButton.disabled = true;
        if (!keep) {
            duration.value = '';
            say('Đang tải bản xem trước…', 'info');
        }
        const reply = await call(root.dataset.previewApi + '?tmdb_id=' + encodeURIComponent(tmdbId));
        if (mine !== previewSequence) {
            return;
        }
        if (!reply.ok) {
            closePreview();
            say(errorText(reply), 'danger');
            return;
        }
        if (!keep) {
            say('', '');
        }
        preview = reply.data;
        renderPreview();
        previewBox.hidden = false;
        previewTitle.focus();
    }

    async function confirmImport() {
        if (pending || preview === null || confirmButton.disabled) {
            return;
        }
        const {tmdb, existing} = preview;
        let minutes = '';
        if (!durationBlock.hidden) {
            minutes = duration.value.trim();
            if (!/^[1-9][0-9]{0,4}$/.test(minutes) || Number(minutes) > MAX_DURATION) {
                say(ERRORS.invalid_duration, 'danger');
                duration.focus();
                return;
            }
        }
        pending = true;
        confirmButton.disabled = true;
        cancelButton.disabled = true;
        say('Đang lưu…', 'info');
        const reply = await call(root.dataset.importApi, {
            method: 'POST',
            headers: {
                'Content-Type': 'application/x-www-form-urlencoded;charset=UTF-8',
                [root.dataset.csrfHeader]: root.dataset.csrfToken,
            },
            body: new URLSearchParams({
                tmdb_id: String(tmdb.tmdb_id),
                fingerprint: tmdb.fingerprint,
                movie_id: existing === null ? '' : String(existing.movie_id),
                expected_updated_at: existing === null ? '' : existing.updated_at || '',
                duration_minutes: minutes,
            }).toString(),
        });
        pending = false;
        cancelButton.disabled = false;

        if (reply.ok) {
            const {outcome, movie_id: movieId} = reply.data;
            closePreview();
            say({
                created: 'Đã nhập phim #' + movieId + ' ở trạng thái nháp. Công bố ở trang Phim.',
                updated: 'Đã đồng bộ phim #' + movieId + '.',
                unchanged: 'Phim #' + movieId + ' không có thay đổi; đã ghi giờ đồng bộ.',
            }[outcome], 'success');
            importedNow.set(tmdb.tmdb_id, movieId);
            if (!results.hidden) {
                renderResults();
            }
            message.focus();
            loadImported();
            return;
        }
        const code = reply.data && reply.data.error;
        // Không có phản hồi đọc được cũng là chưa rõ kết quả: không gửi lại.
        if (code === 'commit_unknown' || reply.data === null) {
            closePreview();
            say(UNKNOWN, 'warning');
            loadImported();
            return;
        }
        say(errorText(reply), 'danger');
        if (RELOAD.includes(code)) {
            openPreview(tmdb.tmdb_id, true);
            return;
        }
        confirmButton.disabled = false;
    }

    function importedRow(item) {
        const row = element('tr');
        const synced = item.metadata_synced_at === null ? 'Chưa đồng bộ'
            : new Date(item.metadata_synced_at).toLocaleString('vi-VN', {timeZone: 'Asia/Ho_Chi_Minh'});
        const syncedCell = element('td', synced);
        if (item.stale) {
            syncedCell.append(badge('Cần đồng bộ', 'warning'));
        }
        const action = element('td');
        if (item.status !== 'archived') {
            const button = element('button', 'Đồng bộ', 'btn btn-outline-primary btn-sm');
            button.type = 'button';
            button.dataset.sync = String(item.tmdb_id);
            button.setAttribute('aria-label', 'Đồng bộ ' + item.title);
            button.addEventListener('click', () => openPreview(item.tmdb_id));
            action.append(button);
        }
        row.append(element('td', String(item.movie_id)), element('td', item.title, 'text-break'),
            element('td', String(item.tmdb_id)), element('td', STATUS_LABELS[item.status] || item.status),
            syncedCell, action);

        return row;
    }

    async function loadImported() {
        const mine = ++importedSequence;
        importedStatus.textContent = 'Đang tải danh sách…';
        importedRetry.hidden = true;
        importedPrev.disabled = true;
        importedNext.disabled = true;
        const reply = await call(root.dataset.importedApi + '?page=' + importedPage);
        if (mine !== importedSequence) {
            return;
        }
        if (!reply.ok) {
            importedRows.replaceChildren();
            importedStatus.textContent = errorText(reply);
            importedRetry.hidden = false;
            return;
        }
        importedRows.replaceChildren(...reply.data.items.map(importedRow));
        importedStatus.textContent = reply.data.items.length === 0 ? 'Chưa có phim nào được nhập từ TMDB.'
            : 'Trang ' + importedPage + ', đồng bộ cũ nhất trước.';
        importedPrev.disabled = importedPage <= 1;
        importedNext.disabled = !reply.data.pagination.has_more;
    }

    searchForm.addEventListener('submit', event => {
        event.preventDefault();
        const text = query.value.trim();
        if (text === '') {
            saySearch('Nhập tên phim cần tìm.', 'danger');
            query.focus();
            return;
        }
        if (pending) {
            return;
        }
        search(text, 1);
    });
    resultsPrev.addEventListener('click', () => search(searchText, searchPage - 1));
    resultsNext.addEventListener('click', () => search(searchText, searchPage + 1));
    confirmButton.addEventListener('click', confirmImport);
    cancelButton.addEventListener('click', () => {
        closePreview();
        say('', '');
        query.focus();
    });
    importedRetry.addEventListener('click', loadImported);
    importedPrev.addEventListener('click', () => {
        importedPage--;
        loadImported();
    });
    importedNext.addEventListener('click', () => {
        importedPage++;
        loadImported();
    });

    loadImported();
})();
