// Lịch suất chiếu một ngày: hàng là phòng, cột là giờ 08:00–02:00 hôm sau theo giờ rạp. Chỉ đọc.
// Dữ liệu động chỉ ghi bằng textContent/createElement. Nút "Lịch | Danh sách" chuyển giữa lịch và bảng cũ.
(() => {
    'use strict';

    const root = document.getElementById('showtime-calendar');
    if (!root) {
        return;
    }
    const $ = id => document.getElementById(id);
    const form = $('showtime-calendar-filter');
    const cinema = $('showtime-calendar-cinema');
    const date = $('showtime-calendar-date');
    const status = $('showtime-calendar-status');
    const retry = $('showtime-calendar-retry');
    const grid = $('showtime-calendar-grid');

    // Phút tính từ 00:00 của ngày đang xem.
    const GRID_START = 8 * 60;
    const GRID_END = 26 * 60;
    const SPAN = GRID_END - GRID_START;
    const LANE_HEIGHT = 52;
    const STATUS = {
        draft: ['Nháp', 'neutral'],
        open: ['Đang mở bán', 'success'],
        closed: ['Đã đóng bán', 'warning'],
        completed: ['Đã chiếu xong', 'neutral'],
        cancelled: ['Đã hủy', 'danger'],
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

    function pad(value) {
        return String(value).padStart(2, '0');
    }

    function shiftDay(iso, days) {
        const day = new Date(iso + 'T00:00:00Z');
        day.setUTCDate(day.getUTCDate() + days);

        return day.toISOString().slice(0, 10);
    }

    /**
     * Phút (có phần lẻ theo giây) của mốc UTC tính từ 00:00 ngày `day` ở múi giờ rạp, âm nếu thuộc hôm trước.
     * Giữ phần giây để cắt khung và so trùng không làm tròn mất vài chục giây.
     */
    function minuteOf(iso, day, parts) {
        const values = {};
        const at = new Date(iso);
        // Lệch múi giờ là số phút nguyên nên phần giây của giờ rạp bằng phần giây của UTC.
        const fraction = (((at.getTime() % 60000) + 60000) % 60000) / 60000;
        parts.formatToParts(at).forEach(part => {
            values[part.type] = part.value;
        });
        const local = `${values.year}-${values.month}-${values.day}`;
        const days = (Date.parse(local + 'T00:00:00Z') - Date.parse(day + 'T00:00:00Z')) / 86400000;

        return days * 1440 + (Number(values.hour) % 24) * 60 + Number(values.minute) + fraction;
    }

    function clock(minute) {
        const inDay = ((Math.floor(minute) % 1440) + 1440) % 1440;

        return pad(Math.floor(inDay / 60)) + ':' + pad(inDay % 60);
    }

    /** Đánh dấu suất cùng phòng chiếm phòng giao nhau (bỏ suất đã hủy); kề nhau không tính. */
    function markOverlaps(items) {
        const live = items.filter(item => item.status !== 'cancelled');
        live.forEach((one, index) => {
            live.slice(index + 1).forEach(other => {
                if (one.from < other.to && other.from < one.to) {
                    one.overlap = true;
                    other.overlap = true;
                }
            });
        });
    }

    /** Xếp làn để khối giao nhau (kể cả suất hủy) không đè lên nhau. */
    function assignLanes(items) {
        const ends = [];
        items.forEach(item => {
            let lane = ends.findIndex(end => end <= item.from);
            if (lane === -1) {
                lane = ends.length;
                ends.push(0);
            }
            ends[lane] = item.to;
            item.lane = lane;
        });

        return Math.max(1, ends.length);
    }

    function block(item, detailPath) {
        const [label, tone] = STATUS[item.status] ?? [item.status, 'neutral'];
        const from = Math.max(item.from, GRID_START);
        const to = Math.min(item.to, GRID_END);
        const node = element('a', undefined, 'cb-cal-block');
        node.href = detailPath + '?showtime_id=' + encodeURIComponent(String(item.id));
        node.dataset.showtimeId = String(item.id);
        node.style.left = ((from - GRID_START) / SPAN * 100) + '%';
        node.style.width = ((to - from) / SPAN * 100) + '%';
        node.style.top = (item.lane * LANE_HEIGHT + 4) + 'px';
        node.classList.toggle('is-overlap', item.overlap === true);
        node.classList.toggle('is-cancelled', item.status === 'cancelled');
        node.classList.toggle('is-clipped-start', item.from < GRID_START);
        node.classList.toggle('is-clipped-end', item.to > GRID_END);
        const range = clock(item.from) + '–' + clock(item.end);
        node.title = `${range} · ${item.movie_title_snapshot} · ${label}` + (item.overlap ? ' · Trùng phòng' : '');
        const head = element('span', undefined, 'cb-cal-time');
        head.append(element('span', range));
        if (item.overlap) {
            head.append(element('span', 'Trùng', 'cb-cal-flag'));
        }
        node.append(head, element('span', item.movie_title_snapshot, 'cb-cal-title'),
            element('span', label, 'cb-badge cb-badge-' + tone));

        return node;
    }

    function hourHeader() {
        const row = element('div', undefined, 'cb-cal-row cb-cal-hours');
        row.append(element('div', 'Phòng', 'cb-cal-room'));
        const track = element('div', undefined, 'cb-cal-track');
        for (let minute = GRID_START; minute < GRID_END; minute += 60) {
            const mark = element('span', clock(minute), 'cb-cal-hour');
            mark.style.left = ((minute - GRID_START) / SPAN * 100) + '%';
            track.append(mark);
        }
        row.append(track);

        return row;
    }

    function render(body) {
        const timezone = body.cinemas.find(item => item.id === body.cinema_id)?.timezone ?? 'UTC';
        const parts = new Intl.DateTimeFormat('en-CA', {
            timeZone: timezone, year: 'numeric', month: '2-digit', day: '2-digit', hour: '2-digit', minute: '2-digit',
            hourCycle: 'h23',
        });
        const byRoom = new Map(body.rooms.map(room => [room.id, []]));
        let outside = 0;
        body.items.forEach(raw => {
            const item = {
                ...raw,
                from: minuteOf(raw.starts_at, body.date, parts),
                end: minuteOf(raw.ends_at, body.date, parts),
                to: minuteOf(raw.occupied_until, body.date, parts),
            };
            if (item.to <= GRID_START || item.from >= GRID_END || !byRoom.has(item.room_id)) {
                outside += 1;

                return;
            }
            byRoom.get(item.room_id).push(item);
        });
        const rows = body.rooms.map(room => {
            const items = byRoom.get(room.id).sort((a, b) => a.from - b.from || a.id - b.id);
            markOverlaps(items);
            const lanes = assignLanes(items);
            const row = element('div', undefined, 'cb-cal-row');
            row.dataset.roomId = String(room.id);
            const head = element('div', undefined, 'cb-cal-room');
            head.append(element('strong', room.code), element('span', room.name));
            const track = element('div', undefined, 'cb-cal-track');
            track.style.height = (lanes * LANE_HEIGHT + 8) + 'px';
            track.append(...items.map(item => block(item, root.dataset.detailPath)));
            row.append(head, track);

            return row;
        });
        grid.replaceChildren(hourHeader(), ...rows);
        const shown = body.items.length - outside;
        const notes = [];
        if (body.rooms.length === 0) {
            notes.push('Rạp này chưa có phòng.');
        } else if (shown === 0) {
            notes.push('Chưa có suất nào trong khung 08:00–02:00 của ngày này.');
        }
        if (outside > 0) {
            notes.push(`${outside} suất ngoài khung 08:00–02:00, xem ở Danh sách.`);
        }
        status.textContent = notes.join(' ');
    }

    async function load() {
        const mine = ++sequence;
        status.textContent = 'Đang tải lịch…';
        retry.hidden = true;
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
            grid.hidden = true;
            status.textContent = result !== null && [401, 403].includes(result.status)
                ? 'Phiên làm việc hết hạn hoặc không có quyền. Vui lòng tải lại trang.'
                : result?.status === 400 ? 'Ngày không hợp lệ.'
                    : result?.status === 404 ? 'Không tìm thấy rạp này.' : 'Không tải được lịch.';
            retry.hidden = false;

            return;
        }
        const body = result.body;
        cinema.replaceChildren(...body.cinemas.map(item => {
            const option = element('option', item.name);
            option.value = String(item.id);

            return option;
        }));
        if (body.cinema_id === null) {
            grid.hidden = true;
            status.textContent = 'Chưa có rạp nào.';

            return;
        }
        cinema.value = String(body.cinema_id);
        date.value = body.date;
        render(body);
        grid.hidden = false;
    }

    function request(day) {
        const values = new URLSearchParams();
        if (cinema.value !== '') {
            values.set('cinema_id', cinema.value);
        }
        if (day !== '') {
            values.set('date', day);
        }
        query = values.size > 0 ? '?' + values : '';
        load();
    }

    form.addEventListener('submit', event => {
        event.preventDefault();
        request(date.value);
    });
    form.addEventListener('click', event => {
        const step = event.target.closest('[data-day-step]');
        if (step !== null && /^\d{4}-\d\d-\d\d$/.test(date.value)) {
            request(shiftDay(date.value, Number(step.dataset.dayStep)));
        }
    });
    retry.addEventListener('click', load);

    // Chuyển "Lịch | Danh sách"; bảng cũ vẫn tải như trước, chỉ bị ẩn.
    const list = $('showtime-list-view');
    const switches = [...document.querySelectorAll('[data-showtimes-view]')];
    const showView = name => {
        const calendar = name === 'calendar';
        root.hidden = !calendar;
        list.hidden = calendar;
        switches.forEach(other => {
            const selected = other.dataset.showtimesView === name;
            other.classList.toggle('active', selected);
            other.setAttribute('aria-pressed', String(selected));
        });
    };
    switches.forEach(button => button.addEventListener('click', () => showView(button.dataset.showtimesView)));
    // `?page=` chỉ có ở link phân trang và nút "Quay lại danh sách", nên mở thẳng danh sách.
    if (new URLSearchParams(window.location.search).has('page')) {
        showView('list');
    }

    load();
})();
