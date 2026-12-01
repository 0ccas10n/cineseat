// Trang tổng quan quản trị: chỉ đọc. Dữ liệu động chỉ ghi bằng textContent.
(() => {
    'use strict';

    const root = document.getElementById('admin-dashboard');
    if (!root) {
        return;
    }
    const $ = id => document.getElementById(id);
    const form = $('dashboard-filter');
    const cinema = $('dashboard-cinema');
    const date = $('dashboard-date');
    const status = $('dashboard-status');
    const retry = $('dashboard-retry');
    const numbers = $('dashboard-numbers');

    const money = new Intl.NumberFormat('vi-VN');
    const vnd = value => money.format(value) + ' đ';
    const DAY = [
        ['bookings_confirmed', 'Đơn đã xác nhận', String],
        ['tickets_sold', 'Vé đã bán', String],
        ['gross_captured_vnd', 'Tiền thu', vnd],
        ['refunded_vnd', 'Đã hoàn', vnd],
        ['net_vnd', 'Còn lại', vnd],
    ];
    const NOW = [
        ['open_reviews', 'Review đang mở', '/admin/payments'],
        ['attention_attempts', 'Lượt thanh toán cần xử lý', '/admin/payments'],
        ['failed_mails', 'Mail gửi lỗi', '/admin/failed-mails'],
    ];

    let sequence = 0;
    let query = '';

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

    function card(metric, title, value, link) {
        const column = element('div', undefined, 'col');
        column.dataset.metric = metric;
        const box = element('div', undefined, 'border rounded p-2 h-100');
        const number = element('div', value, 'h4 mb-0 text-break');
        number.dataset.value = '';
        box.append(element('div', title, 'small text-muted'), number);
        if (link) {
            const anchor = element('a', 'Xem', 'small');
            anchor.href = link;
            anchor.setAttribute('aria-label', 'Xem ' + title);
            box.append(anchor);
        }
        column.append(box);

        return column;
    }

    async function load() {
        const mine = ++sequence;
        status.textContent = 'Đang tải số liệu…';
        retry.hidden = true;
        numbers.hidden = true;
        let result = null;
        try {
            const response = await fetch(root.dataset.api + query,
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
                ? 'Phiên làm việc hết hạn hoặc không có quyền. Vui lòng tải lại trang.'
                : result?.status === 400 ? 'Ngày không hợp lệ.' : 'Không tải được số liệu.';
            retry.hidden = false;

            return;
        }
        const {cinemas, cinema_id: chosen, date: day, summary} = result.body;
        cinema.replaceChildren(...cinemas.map(item => {
            const option = element('option', item.name);
            option.value = String(item.id);

            return option;
        }));
        if (summary === null) {
            status.textContent = 'Chưa có rạp nào.';

            return;
        }
        cinema.value = String(chosen);
        date.value = day;
        $('dashboard-day').replaceChildren(...DAY.map(([key, title, format]) => card(key, title, format(summary[key]))));
        $('dashboard-now').replaceChildren(...NOW.map(([key, title, link]) => card(key, title, String(summary[key]),
            link)));
        numbers.hidden = false;
        status.textContent = '';
    }

    form.addEventListener('submit', event => {
        event.preventDefault();
        const values = new URLSearchParams();
        if (cinema.value !== '') {
            values.set('cinema_id', cinema.value);
        }
        if (date.value !== '') {
            values.set('date', date.value);
        }
        query = values.size > 0 ? '?' + values : '';
        load();
    });
    retry.addEventListener('click', load);

    load();
})();
