// Trang "Bắp nước" của quản trị: liệt kê, thêm, sửa tên/giá/bật tắt. Server kiểm mọi giá trị và token sửa.
// Dữ liệu động chỉ ghi bằng textContent.
(() => {
    'use strict';

    const root = document.getElementById('admin-concessions');
    if (!root) {
        return;
    }
    const $ = id => document.getElementById(id);
    const status = $('concession-status');
    const retry = $('concession-retry');
    const list = $('concession-list');
    const prev = $('concession-prev');
    const next = $('concession-next');
    const message = $('concession-message');
    const form = $('concession-form');
    const title = $('concession-form-title');
    const sku = $('concession-sku');
    const name = $('concession-name');
    const price = $('concession-price');
    const activeRow = $('concession-active-row');
    const active = $('concession-active');
    const formError = $('concession-form-error');
    const submitButton = $('concession-submit');
    const cancelButton = $('concession-cancel');
    const drawer = $('concession-drawer');
    const newButton = $('concession-new');

    const money = new Intl.NumberFormat('vi-VN');
    const ERRORS = {
        invalid_request: 'Dữ liệu gửi không hợp lệ.',
        invalid_sku: 'SKU gồm 1–64 chữ, số, gạch nối hoặc gạch dưới, bắt đầu bằng chữ hoặc số.',
        invalid_name: 'Tên phải có 1–150 ký tự, không thừa dấu cách ở hai đầu.',
        invalid_price: 'Giá phải từ 0 đến 10.000.000 đồng.',
        duplicate_sku: 'SKU này đã có.',
        concession_not_found: 'Không tìm thấy món này.',
        stale: 'Món này đã được sửa từ lần tải trước; xem lại rồi sửa tiếp.',
    };
    const DENIED = 'Phiên làm việc hết hạn hoặc không có quyền. Vui lòng tải lại trang.';
    const UNKNOWN = 'Không rõ thao tác đã được lưu chưa. Xem lại danh sách trước khi làm tiếp.';

    let page = 1;
    let sequence = 0;
    let editing = null;
    let pending = false;
    let loaded = false;
    // QA-06: món 0 đ được phép (vd nước lọc) nhưng phải bấm lần hai, tránh gõ nhầm thành bán miễn phí.
    let zeroPriceConfirmed = false;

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
        cancelButton.disabled = pending;
    }

    /** Mở drawer với form thêm (`null`) hoặc form sửa cho `item`. */
    function openDrawer(item) {
        say('', '');
        setForm(item);
        drawer.hidden = false;
        title.focus();
    }

    /** Về form thêm, hoặc mở form sửa cho `item`. */
    function setForm(item) {
        editing = item;
        zeroPriceConfirmed = false;
        form.reset();
        formError.textContent = '';
        title.textContent = item === null ? 'Thêm món mới' : 'Sửa món ' + item.sku;
        sku.disabled = item !== null;
        activeRow.hidden = item === null;
        submitButton.textContent = item === null ? 'Thêm' : 'Lưu';
        if (item !== null) {
            sku.value = item.sku;
            name.value = item.name;
            price.value = String(item.price_vnd);
            active.checked = item.is_active;
        }
    }

    function row(item) {
        const node = element('tr');
        const cells = [
            [item.sku, 'text-break'],
            [item.name, 'text-break'],
            [money.format(item.price_vnd) + ' đ', 'text-end text-nowrap'],
            [item.is_active ? 'Đang bán' : 'Đã ngừng', ''],
        ].map(([text, className]) => element('td', text, className));
        const edit = element('button', 'Sửa', 'btn btn-outline-primary btn-sm');
        edit.type = 'button';
        edit.dataset.edit = String(item.id);
        edit.setAttribute('aria-label', 'Sửa món ' + item.sku);
        edit.addEventListener('click', () => {
            if (!pending) {
                openDrawer(item);
            }
        });
        const last = element('td');
        last.append(edit);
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
        list.replaceChildren();
        refreshButtons();
        let result = null;
        try {
            const response = await fetch(`${root.dataset.api}?page=${page}`,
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
        const {items, pagination} = result.body;
        list.replaceChildren(...items.map(row));
        status.textContent = items.length === 0 ? 'Chưa có món nào.' : `Trang ${pagination.page}`;
        prev.disabled = pagination.page <= 1;
        next.disabled = !pagination.has_more;
        loaded = true;
        refreshButtons();
    }

    async function save() {
        if (pending || !loaded) {
            return;
        }
        formError.textContent = '';
        say('', '');
        const amount = price.value.trim();
        if (!/^(0|[1-9]\d*)$/.test(amount)) {
            formError.textContent = 'Giá chỉ gồm chữ số, không để trống.';
            price.focus();

            return;
        }
        const item = editing;
        const alreadyFree = item !== null && item.price_vnd === 0;
        if (amount === '0' && !alreadyFree && !zeroPriceConfirmed) {
            zeroPriceConfirmed = true;
            formError.textContent = 'Giá 0 đ: món sẽ được bán miễn phí. Bấm "'
                + submitButton.textContent + '" lần nữa để xác nhận, hoặc sửa giá.';
            price.focus();

            return;
        }
        const values = item === null
            ? {sku: sku.value.trim(), name: name.value.trim(), price_vnd: amount}
            : {
                concession_id: String(item.id), name: name.value.trim(), price_vnd: amount,
                is_active: active.checked ? '1' : '0', expected_updated_at: item.updated_at ?? '',
            };
        pending = true;
        refreshButtons();
        let result = null;
        try {
            const response = await fetch(root.dataset.api + (item === null ? '' : '/update'), {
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
            // Mất kết nối hoặc phản hồi hỏng: không biết server đã ghi chưa.
        }
        pending = false;
        refreshButtons();
        const code = result?.body.error;
        if (result !== null && [200, 201].includes(result.status)) {
            say(item === null ? 'Đã thêm món mới.' : 'Đã lưu.', 'success');
            if (item === null) {
                page = 1;
            }
        } else if (code === 'stale' || code === 'concession_not_found') {
            // Giá trị và token trong form đã cũ.
            say(ERRORS[code], 'warning');
        } else if (result !== null && [400, 401, 403, 409].includes(result.status)) {
            formError.textContent = [401, 403].includes(result.status) ? DENIED : ERRORS[code] ?? 'Thao tác bị từ chối.';

            return;
        } else {
            say(UNKNOWN, 'danger');
        }
        setForm(null);
        drawer.hidden = true;
        message.focus();
        load();
    }

    price.addEventListener('input', () => {
        zeroPriceConfirmed = false;
    });
    form.addEventListener('submit', event => {
        event.preventDefault();
        save();
    });
    cancelButton.addEventListener('click', () => {
        setForm(null);
        drawer.hidden = true;
    });
    newButton.addEventListener('click', () => {
        if (!pending) {
            openDrawer(null);
        }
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
