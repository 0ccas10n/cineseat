// Trang "Giá vé" của quản trị: liệt kê, tạo, ngừng. Server kiểm mọi giá trị; ngừng phải xác nhận trong trang.
// Dữ liệu động chỉ ghi bằng textContent.
(() => {
    'use strict';

    const root = document.getElementById('admin-price-rules');
    if (!root) {
        return;
    }
    const $ = id => document.getElementById(id);
    const cinema = $('price-cinema');
    const status = $('price-status');
    const retry = $('price-retry');
    const list = $('price-list');
    const prev = $('price-prev');
    const next = $('price-next');
    const message = $('price-message');
    const confirmBox = $('price-confirm');
    const confirmYes = $('price-confirm-yes');
    const confirmNo = $('price-confirm-no');
    const form = $('price-form');
    const formError = $('price-form-error');
    const drawer = $('price-drawer');
    const submitButton = $('price-submit');

    const money = new Intl.NumberFormat('vi-VN');
    const vnd = value => money.format(value) + ' đ';
    const DAYS = ['T2', 'T3', 'T4', 'T5', 'T6', 'T7', 'CN'];
    const ERRORS = {
        invalid_request: 'Dữ liệu gửi không hợp lệ.',
        invalid_price: 'Giá phải từ 1.000 đến 10.000.000 đồng.',
        invalid_priority: 'Ưu tiên phải từ 0 đến 1000.',
        invalid_format: 'Định dạng phải có 1–20 ký tự, không thừa dấu cách.',
        invalid_validity: 'Khoảng hiệu lực không hợp lệ: giờ kết thúc phải sau giờ bắt đầu.',
        invalid_time_window: 'Khung giờ cần đủ hai đầu và khác nhau.',
        invalid_weekdays: 'Thứ áp dụng không hợp lệ.',
        cinema_not_found: 'Không tìm thấy rạp.',
        seat_type_not_found: 'Loại ghế không còn dùng được; tải lại trang.',
        price_rule_not_found: 'Không tìm thấy giá này.',
        price_rule_overlap: 'Đã có giá cùng ưu tiên chồng lên khoảng này: ngừng giá cũ hoặc đổi ưu tiên.',
    };
    const DENIED = 'Phiên làm việc hết hạn hoặc không có quyền. Vui lòng tải lại trang.';
    const UNKNOWN = 'Không rõ thao tác đã được lưu chưa. Xem lại danh sách trước khi làm tiếp.';

    let page = 1;
    let sequence = 0;
    let timezone = 'UTC';
    let target = null;
    let pending = false;
    let loaded = false;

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

    function say(text, color) {
        message.textContent = text;
        message.className = text ? 'alert text-break alert-' + color : '';
    }

    function refreshButtons() {
        submitButton.disabled = pending || !loaded;
        confirmYes.disabled = pending;
        confirmNo.disabled = pending;
        cinema.disabled = pending;
    }

    function closeConfirm() {
        target = null;
        confirmBox.hidden = true;
    }

    function fill(select, items) {
        const chosen = select.value;
        select.replaceChildren(...items.map(item => {
            const option = element('option', item.name);
            option.value = String(item.id);

            return option;
        }));
        if (items.some(item => String(item.id) === chosen)) {
            select.value = chosen;
        }
    }

    function validity(rule) {
        if (!rule.valid_from && !rule.valid_until) {
            return 'Không giới hạn';
        }
        const clock = new Intl.DateTimeFormat('vi-VN', {timeZone: timezone, dateStyle: 'short', timeStyle: 'short'});
        const at = value => value ? clock.format(new Date(value)) : 'không giới hạn';

        return `${at(rule.valid_from)} → ${at(rule.valid_until)}`;
    }

    function weekdays(mask) {
        return mask === null ? 'Mọi ngày'
            : DAYS.filter((_, index) => (mask & (1 << index)) !== 0).join(', ') || 'Không ngày nào';
    }

    function row(rule) {
        const node = element('tr');
        const hours = rule.local_start_time === null && rule.local_end_time === null
            ? 'Cả ngày' : `${rule.local_start_time ?? '?'}–${rule.local_end_time ?? '?'}`;
        const cells = [
            [rule.seat_type.name, 'text-break'],
            [rule.format, ''],
            [vnd(rule.price_vnd), 'text-end text-nowrap'],
            [String(rule.priority), 'text-end'],
            [validity(rule), ''],
            [weekdays(rule.weekday_mask), ''],
            [hours, 'text-nowrap'],
            [rule.is_active ? 'Đang áp dụng' : 'Đã ngừng', ''],
        ].map(([text, className]) => element('td', text, className));
        const last = element('td');
        if (rule.is_active) {
            const stop = element('button', 'Ngừng', 'btn btn-outline-danger btn-sm');
            stop.type = 'button';
            stop.dataset.stop = String(rule.id);
            stop.setAttribute('aria-label', `Ngừng giá ${vnd(rule.price_vnd)} của ${rule.seat_type.name}`);
            stop.addEventListener('click', () => {
                if (pending) {
                    return;
                }
                target = rule.id;
                $('price-confirm-text').textContent = `Ngừng giá ${vnd(rule.price_vnd)} · ${rule.seat_type.name} · `
                    + `${rule.format} · ưu tiên ${rule.priority}? Không bật lại được.`;
                confirmBox.hidden = false;
                $('price-confirm-text').focus();
            });
            last.append(stop);
        }
        node.append(...cells, last);

        return node;
    }

    async function load() {
        const mine = ++sequence;
        status.textContent = 'Đang tải danh sách…';
        retry.hidden = true;
        prev.disabled = true;
        next.disabled = true;
        loaded = false;
        closeConfirm();
        list.replaceChildren();
        refreshButtons();
        const query = new URLSearchParams(cinema.value === '' ? {} : {cinema_id: cinema.value});
        query.set('page', String(page));
        let result = null;
        try {
            const response = await fetch(`${root.dataset.api}?${query}`,
                {credentials: 'same-origin', headers: {Accept: 'application/json'}});
            result = {status: response.status, body: await response.json()};
        } catch {
            // Lỗi mạng hoặc phản hồi không phải JSON.
        }
        if (mine !== sequence) {
            return;
        }
        if (result === null || result.status !== 200) {
            status.textContent = result !== null && [401, 403].includes(result.status)
                ? DENIED : 'Không tải được danh sách.';
            retry.hidden = false;

            return;
        }
        const body = result.body;
        fill(cinema, body.cinemas);
        cinema.value = String(body.cinema_id ?? '');
        timezone = body.cinemas.find(item => item.id === body.cinema_id)?.timezone ?? 'UTC';
        fill($('price-seat-type'), body.seat_types);
        $('price-formats').replaceChildren(...body.formats.map(format => {
            const option = element('option');
            option.value = format;

            return option;
        }));
        list.replaceChildren(...body.items.map(row));
        status.textContent = body.items.length === 0 ? 'Rạp này chưa có giá nào.' : `Trang ${body.pagination.page}`;
        prev.disabled = body.pagination.page <= 1;
        next.disabled = !body.pagination.has_more;
        loaded = body.cinema_id !== null;
        refreshButtons();
    }

    /** @returns {Promise<{status:number,body:object}|null>} null khi không biết server đã ghi chưa */
    async function send(path, values) {
        pending = true;
        refreshButtons();
        let result = null;
        try {
            const response = await fetch(root.dataset.api + path, {
                method: 'POST',
                credentials: 'same-origin',
                headers: {
                    'Content-Type': 'application/x-www-form-urlencoded',
                    [root.dataset.csrfHeader]: root.dataset.csrfToken,
                },
                body: new URLSearchParams(values).toString(),
            });
            result = {status: response.status, body: await response.json()};
        } catch {
            // Mất kết nối hoặc phản hồi hỏng.
        }
        pending = false;
        refreshButtons();

        return result;
    }

    function explain(result) {
        if ([401, 403].includes(result.status)) {
            return DENIED;
        }

        return ERRORS[result.body.error] ?? 'Thao tác bị từ chối.';
    }

    async function create() {
        if (pending || !loaded) {
            return;
        }
        formError.textContent = '';
        say('', '');
        const field = name => form.elements[name].value.trim();
        const values = {cinema_id: cinema.value};
        ['seat_type_id', 'format', 'price_vnd', 'priority', 'valid_from', 'valid_until', 'local_start_time',
            'local_end_time'].forEach(name => {
            values[name] = field(name);
        });
        const mask = [...$('price-weekdays').querySelectorAll('input:checked')]
            .reduce((sum, box) => sum | Number(box.value), 0);
        values.weekday_mask = mask === 0 ? '' : String(mask);
        const wrong = ['price_vnd', 'priority'].find(name => !/^(0|[1-9]\d*)$/.test(values[name]));
        if (wrong !== undefined) {
            formError.textContent = 'Giá và ưu tiên chỉ gồm chữ số, không để trống.';
            form.elements[wrong].focus();

            return;
        }
        const result = await send('', values);
        if (result !== null && result.status === 201) {
            drawer.hidden = true;
            say('Đã tạo giá mới.', 'success');
            page = 1;
            load();
        } else if (result !== null && [400, 401, 403, 404, 409].includes(result.status)) {
            formError.textContent = explain(result);
        } else {
            drawer.hidden = true;
            say(UNKNOWN, 'danger');
            load();
        }
    }

    async function stop() {
        if (pending || target === null) {
            return;
        }
        const result = await send('/deactivate', {rule_id: String(target)});
        if (result !== null && result.status === 200) {
            say('Đã ngừng giá.', 'success');
        } else if (result !== null && [400, 401, 403, 404, 409].includes(result.status)) {
            say(explain(result), 'warning');
        } else {
            say(UNKNOWN, 'danger');
        }
        message.focus();
        load();
    }

    form.addEventListener('submit', event => {
        event.preventDefault();
        create();
    });
    confirmYes.addEventListener('click', stop);
    $('price-new').addEventListener('click', () => {
        formError.textContent = '';
        say('', '');
        drawer.hidden = false;
        $('price-drawer-title').focus();
    });
    $('price-form-close').addEventListener('click', () => {
        if (!pending) {
            drawer.hidden = true;
        }
    });
    confirmNo.addEventListener('click', closeConfirm);
    cinema.addEventListener('change', () => {
        page = 1;
        say('', '');
        load();
    });
    prev.addEventListener('click', () => {
        page -= 1;
        load();
    });
    next.addEventListener('click', () => {
        page += 1;
        load();
    });
    retry.addEventListener('click', load);

    load();
})();
