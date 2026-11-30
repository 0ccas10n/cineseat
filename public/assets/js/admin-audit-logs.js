// Trang "Nhật ký" của quản trị: chỉ đọc. Dữ liệu động, kể cả nội dung đã ghi, chỉ hiện bằng textContent.
(() => {
    'use strict';

    const root = document.getElementById('admin-audit-logs');
    if (!root) {
        return;
    }
    const $ = id => document.getElementById(id);
    const form = $('audit-filter');
    const message = $('audit-message');
    const status = $('audit-status');
    const retry = $('audit-retry');
    const list = $('audit-list');
    const prev = $('audit-prev');
    const next = $('audit-next');

    const clock = new Intl.DateTimeFormat('vi-VN', {
        timeZone: 'Asia/Ho_Chi_Minh', dateStyle: 'short', timeStyle: 'medium',
    });

    let filters = {};
    let page = 1;
    let sequence = 0;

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

    function say(text) {
        message.textContent = text;
        message.className = text ? 'alert alert-warning' : '';
    }

    function item(entry) {
        const node = element('li', undefined, 'list-group-item text-break small');
        const actor = entry.actor_user_id === null ? entry.actor_kind : `${entry.actor_kind} #${entry.actor_user_id}`;
        node.append(element('div', [clock.format(new Date(entry.created_at)), entry.action,
            `${entry.entity_type} #${entry.entity_id}`, actor].join(' · ')));
        [['Trước', entry.before], ['Sau', entry.after]].forEach(([title, content]) => {
            if (content === null) {
                return;
            }
            // `pre-wrap`: chuỗi dài không đẩy trang tràn ngang.
            const block = element('pre', `${title}: ${JSON.stringify(content, null, 1)}`, 'mb-0 text-break');
            block.style.whiteSpace = 'pre-wrap';
            node.append(block);
        });

        return node;
    }

    async function load() {
        const mine = ++sequence;
        status.textContent = 'Đang tải nhật ký…';
        retry.hidden = true;
        prev.disabled = true;
        next.disabled = true;
        const query = new URLSearchParams({...filters, page: String(page)});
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
            list.replaceChildren();
            status.textContent = result !== null && [401, 403].includes(result.status)
                ? 'Phiên làm việc hết hạn hoặc không có quyền. Vui lòng tải lại trang.' : 'Không tải được nhật ký.';
            retry.hidden = false;

            return;
        }
        const {items, pagination} = result.body;
        list.replaceChildren(...items.map(item));
        status.textContent = items.length === 0 ? 'Không có dòng nào khớp.' : `Trang ${pagination.page}`;
        prev.disabled = pagination.page <= 1;
        next.disabled = !pagination.has_more;
    }

    form.addEventListener('submit', event => {
        event.preventDefault();
        const type = form.elements.entity_type.value;
        const id = form.elements.entity_id.value.trim();
        if (id !== '' && (type === '' || !/^[1-9]\d*$/.test(id))) {
            say(type === '' ? 'Muốn lọc theo mã số thì chọn loại đối tượng.' : 'Mã số chỉ gồm chữ số.');

            return;
        }
        say('');
        filters = {};
        if (type !== '') {
            filters.entity_type = type;
        }
        if (id !== '') {
            filters.entity_id = id;
        }
        page = 1;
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
