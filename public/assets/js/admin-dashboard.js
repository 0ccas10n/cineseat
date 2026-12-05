// Trang tổng quan quản trị: chỉ đọc. Dữ liệu động chỉ ghi bằng textContent/createElement.
(() => {
    'use strict';

    const root = document.getElementById('admin-dashboard');
    if (!root) {
        return;
    }
    const $ = id => document.getElementById(id);
    const SVG = 'http://www.w3.org/2000/svg';
    const form = $('dashboard-filter');
    const cinema = $('dashboard-cinema');
    const date = $('dashboard-date');
    const status = $('dashboard-status');
    const retry = $('dashboard-retry');
    const numbers = $('dashboard-numbers');

    const money = new Intl.NumberFormat('vi-VN');
    const upToThree = new Intl.NumberFormat('vi-VN', {maximumFractionDigits: 3});
    // Nhãn cột luôn tính theo triệu ("0,075 tr"), từ 1 tỷ ghi "T"; làm tròn ra 1.000 tr thì đã là "1 T".
    const compact = value => {
        if (value === 0) {
            return '0';
        }
        const millions = Number((value / 1e6).toFixed(3));
        return Math.abs(millions) >= 1000 ? upToThree.format(value / 1e9) + ' T' : upToThree.format(millions) + ' tr';
    };
    const percent = new Intl.NumberFormat('vi-VN', {style: 'percent', maximumFractionDigits: 1});
    const clock = new Intl.DateTimeFormat('vi-VN', {timeZone: 'Asia/Ho_Chi_Minh', dateStyle: 'short', timeStyle: 'short'});
    const vnd = value => money.format(value) + ' đ';
    const dayMonth = iso => iso.slice(8, 10) + '/' + iso.slice(5, 7);
    const time = value => value ? clock.format(new Date(value)) : '—';

    const NOW = [
        ['open_reviews', 'Review thanh toán đang mở', '/admin/payments'],
        ['attention_attempts', 'Lượt thanh toán cần xử lý', '/admin/payments'],
        ['failed_mails', 'Mail gửi lỗi', '/admin/failed-mails'],
    ];
    // [nhãn, kiểu badge]
    const BOOKING = {
        confirmed: ['Đã thanh toán', 'success'],
        pending_payment: ['Chờ thanh toán', 'warning'],
        cancelled: ['Đã hủy', 'danger'],
        expired: ['Hết hạn', 'neutral'],
    };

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

    function svg(tag, attributes) {
        const node = document.createElementNS(SVG, tag);
        Object.entries(attributes).forEach(([name, value]) => node.setAttribute(name, String(value)));

        return node;
    }

    function kpi(metric, title, value, note) {
        const box = element('div', undefined, 'cb-kpi');
        box.dataset.metric = metric;
        const number = element('div', value, 'cb-kpi-value');
        number.dataset.value = '';
        box.append(element('div', title, 'cb-kpi-label'), number, element('div', note, 'cb-kpi-note'));

        return box;
    }

    function pending(metric, title, value, link) {
        const anchor = element('a', undefined, 'cb-now-item');
        anchor.href = link;
        anchor.dataset.metric = metric;
        const number = element('span', value, 'cb-now-value');
        number.dataset.value = '';
        anchor.append(element('span', title), number);

        return anchor;
    }

    function kpis(summary) {
        const capacity = summary.seats_capacity;
        const fill = capacity > 0 ? percent.format(summary.seats_sold / capacity) : '—';

        return [
            kpi('revenue', 'Doanh thu thuần', vnd(summary.net_vnd),
                'Thu ' + vnd(summary.gross_captured_vnd) + ' · hoàn ' + vnd(summary.refunded_vnd)),
            kpi('tickets', 'Vé đã bán', money.format(summary.tickets_sold),
                money.format(summary.bookings_confirmed) + ' đơn đã xác nhận'),
            kpi('fill', 'Tỉ lệ lấp đầy', fill, capacity > 0
                ? money.format(summary.seats_sold) + ' / ' + money.format(capacity) + ' ghế'
                : 'Không có suất trong ngày'),
            kpi('showtimes', 'Suất chiếu trong ngày', money.format(summary.showtimes_count),
                'Không tính suất nháp, đã hủy'),
        ];
    }

    // Cột theo ngày; giá trị âm (hoàn nhiều hơn thu) vẽ xuống dưới trục 0. Cột cuối là ngày đang chọn.
    function drawTrend(trend) {
        const chart = $('dashboard-trend');
        const width = 700;
        const top = 24;
        const bottom = 190;
        const slot = width / trend.length;
        const values = trend.map(day => day.net_vnd);
        const high = Math.max(0, ...values);
        const low = Math.min(0, ...values);
        const span = high - low || 1;
        const y = value => top + (high - value) / span * (bottom - top);
        const nodes = [svg('line', {x1: 0, x2: width, y1: y(0), y2: y(0), class: 'cb-trend-axis'})];
        trend.forEach((day, index) => {
            const x = index * slot + slot * 0.2;
            const barWidth = slot * 0.6;
            const last = index === trend.length - 1;
            const bar = svg('rect', {
                x, width: barWidth, y: Math.min(y(day.net_vnd), y(0)),
                height: Math.max(Math.abs(y(day.net_vnd) - y(0)), day.net_vnd === 0 ? 0 : 1),
                rx: 3, class: last ? 'cb-trend-bar is-last' : 'cb-trend-bar',
            });
            bar.dataset.date = day.date;
            bar.dataset.value = String(day.net_vnd);
            const tip = svg('title', {});
            tip.textContent = dayMonth(day.date) + ': ' + vnd(day.net_vnd) + ', ' + day.tickets_sold + ' vé';
            bar.append(tip);
            const value = svg('text', {x: x + barWidth / 2, y: Math.min(y(day.net_vnd), y(0)) - 6,
                class: 'cb-trend-value', 'text-anchor': 'middle'});
            value.textContent = compact(day.net_vnd);
            const label = svg('text', {x: x + barWidth / 2, y: 212, class: 'cb-trend-label', 'text-anchor': 'middle'});
            label.textContent = dayMonth(day.date);
            if (last) {
                label.setAttribute('font-weight', '600');
            }
            nodes.push(bar, value, label);
        });
        chart.replaceChildren(...nodes);
        const total = values.reduce((sum, value) => sum + value, 0);
        $('dashboard-trend-total').textContent = 'Tổng ' + vnd(total);
        $('dashboard-trend-label').textContent = 'Doanh thu thuần 7 ngày đến ' + dayMonth(trend.at(-1).date) + ': '
            + trend.map(day => dayMonth(day.date) + ' ' + vnd(day.net_vnd)).join('; ') + '.';
    }

    async function getJson(url) {
        try {
            const response = await fetch(url, {credentials: 'same-origin', headers: {Accept: 'application/json'}});

            return {status: response.status, body: await response.json()};
        } catch {
            // Lỗi mạng hoặc phản hồi không phải JSON.
            return null;
        }
    }

    async function load() {
        const mine = ++sequence;
        status.textContent = 'Đang tải số liệu…';
        retry.hidden = true;
        numbers.hidden = true;
        const result = await getJson(root.dataset.api + query);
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
        const {cinemas, cinema_id: chosen, date: day, summary, trend} = result.body;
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
        $('dashboard-kpis').replaceChildren(...kpis(summary));
        drawTrend(trend);
        $('dashboard-now').replaceChildren(...NOW.map(([key, title, link]) =>
            pending(key, title, money.format(summary[key]), link)));
        numbers.hidden = false;
        status.textContent = '';
    }

    async function loadRecent() {
        const note = $('dashboard-recent-status');
        const result = await getJson(root.dataset.recentApi);
        if (result === null || result.status !== 200) {
            note.textContent = 'Không tải được đơn gần đây.';

            return;
        }
        const items = result.body.items;
        note.textContent = items.length === 0 ? 'Chưa có đơn nào.' : '';
        note.hidden = items.length > 0;
        $('dashboard-recent').replaceChildren(...items.map(booking => {
            const row = element('tr');
            const code = element('a', booking.code, 'font-monospace');
            code.href = '/admin/bookings?q=' + encodeURIComponent(booking.code);
            const customer = element('td');
            customer.append(element('div', booking.customer_name), element('div', booking.customer_email,
                'small text-muted'));
            const showtime = element('td');
            showtime.append(element('div', booking.showtime.movie_title), element('div',
                time(booking.showtime.starts_at), 'small text-muted'));
            const [text, tone] = BOOKING[booking.status] ?? [booking.status, 'neutral'];
            const badge = element('td');
            badge.append(element('span', text, 'cb-badge cb-badge-' + tone));
            const codeCell = element('td');
            codeCell.append(code);
            row.append(codeCell, customer, showtime, element('td', vnd(booking.total_vnd), 'text-end text-nowrap'),
                badge, element('td', time(booking.created_at), 'text-nowrap'));

            return row;
        }));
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
    loadRecent();
})();
