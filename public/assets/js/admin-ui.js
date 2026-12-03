/*
 * Hành vi dùng chung của trang quản trị, gắn vào markup có sẵn nên JS từng trang không phải đổi:
 * - Menu "…": ô thao tác cuối hàng của `table.cb-table-actions` có từ 2 nút trở lên được gom vào `<details>`.
 *   Nút được DI CHUYỂN (không clone) nên giữ nguyên listener và id.
 * - Sắp xếp: `th[data-sort="text|number|date"]` thành nút; sắp các hàng đang hiện theo `td[data-sort-value]`
 *   (không có thì theo chữ). shortcut: chỉ sắp trong trang đang xem vì API danh sách chưa có tham số sắp xếp.
 * - Drawer: `[data-drawer]` hiện thành panel phải bằng CSS khi bỏ `hidden`. Ở đây chỉ thêm: Escape bấm nút
 *   `[data-drawer-close]` (hoặc nút `[data-confirm-no]` nếu đang có hộp xác nhận/form thao tác), trả focus về nút đã mở.
 */
(function () {
    'use strict';

    var MENU_THRESHOLD = 2;

    // ---------------------------------------------------------------- Menu "…"

    function visibleActions(cell) {
        return Array.prototype.filter.call(cell.querySelectorAll('button, a.btn'), function (node) {
            return !node.hidden && !node.closest('[hidden]');
        });
    }

    function wrapRowActions(row) {
        var cell = row.lastElementChild;
        if (!cell || cell.tagName !== 'TD' || cell.querySelector('details.cb-row-menu')) {
            return;
        }
        if (visibleActions(cell).length < MENU_THRESHOLD) {
            return;
        }
        var menu = document.createElement('details');
        menu.className = 'cb-row-menu';
        var summary = document.createElement('summary');
        summary.setAttribute('aria-label', 'Thao tác cho hàng này');
        summary.innerHTML = '<i class="bi bi-three-dots" aria-hidden="true"></i>';
        var group = document.createElement('div');
        group.setAttribute('role', 'group');
        while (cell.firstChild) {
            group.appendChild(cell.firstChild);
        }
        menu.appendChild(summary);
        menu.appendChild(group);
        cell.appendChild(menu);
        // Chọn một thao tác thì đóng menu; listener của trang đã chạy trước (bubbling).
        group.addEventListener('click', function (event) {
            if (event.target.closest('button, a')) {
                menu.open = false;
            }
        });
    }

    function closeMenusExcept(keep) {
        Array.prototype.forEach.call(document.querySelectorAll('details.cb-row-menu[open]'), function (menu) {
            if (menu !== keep) {
                menu.open = false;
            }
        });
    }

    document.addEventListener('click', function (event) {
        closeMenusExcept(event.target.closest ? event.target.closest('details.cb-row-menu') : null);
    });

    // ---------------------------------------------------------------- Sắp xếp cột

    function sortValue(cell, kind) {
        if (!cell) {
            return kind === 'text' ? '' : -Infinity;
        }
        var raw = cell.hasAttribute('data-sort-value') ? cell.getAttribute('data-sort-value') : cell.textContent.trim();
        if (kind === 'number') {
            var number = Number(String(raw).replace(/[^\d.-]/g, ''));
            return isNaN(number) ? -Infinity : number;
        }
        if (kind === 'date') {
            var time = Date.parse(raw);
            return isNaN(time) ? -Infinity : time;
        }
        return String(raw);
    }

    function sortTable(table, column, kind, direction) {
        var body = table.tBodies[0];
        if (!body) {
            return;
        }
        var rows = Array.prototype.slice.call(body.rows);
        rows.sort(function (a, b) {
            var x = sortValue(a.cells[column], kind);
            var y = sortValue(b.cells[column], kind);
            var order = kind === 'text' ? String(x).localeCompare(String(y), 'vi') : (x < y ? -1 : (x > y ? 1 : 0));
            return direction === 'descending' ? -order : order;
        });
        // Chỉ chèn lại khi thứ tự đổi; bản ghi mutation do chính lần sắp này sinh ra được bỏ đi để observer
        // không gọi sắp lại mãi (observer chạy sau, khi cờ đã tắt).
        var changed = rows.some(function (row, index) {
            return body.rows[index] !== row;
        });
        if (!changed) {
            return;
        }
        rows.forEach(function (row) {
            body.appendChild(row);
        });
        if (table.cbObserver) {
            table.cbObserver.takeRecords();
        }
    }

    function setupSort(table) {
        Array.prototype.forEach.call(table.querySelectorAll('thead th[data-sort]'), function (head) {
            var button = document.createElement('button');
            button.type = 'button';
            button.className = 'cb-sort';
            button.title = 'Sắp xếp các hàng trong trang này';
            while (head.firstChild) {
                button.appendChild(head.firstChild);
            }
            head.appendChild(button);
            button.addEventListener('click', function () {
                var direction = head.getAttribute('aria-sort') === 'ascending' ? 'descending' : 'ascending';
                Array.prototype.forEach.call(table.querySelectorAll('thead th[aria-sort]'), function (other) {
                    other.removeAttribute('aria-sort');
                });
                head.setAttribute('aria-sort', direction);
                table.cbSort = {column: head.cellIndex, kind: head.getAttribute('data-sort'), direction: direction};
                sortTable(table, head.cellIndex, table.cbSort.kind, direction);
            });
        });
    }

    // ---------------------------------------------------------------- Theo dõi bảng

    function watchTable(table) {
        var body = table.tBodies[0];
        if (!body) {
            return;
        }
        var refresh = function () {
            if (table.classList.contains('cb-table-actions')) {
                Array.prototype.forEach.call(body.rows, wrapRowActions);
            }
            // Trang mới tải về giữ cách sắp xếp đang chọn.
            if (table.cbSort) {
                sortTable(table, table.cbSort.column, table.cbSort.kind, table.cbSort.direction);
            }
        };
        table.cbObserver = new MutationObserver(refresh);
        table.cbObserver.observe(body, {childList: true});
        refresh();
    }

    Array.prototype.forEach.call(document.querySelectorAll('table'), function (table) {
        if (table.querySelector('thead th[data-sort]')) {
            setupSort(table);
        }
        if (table.classList.contains('cb-table-actions') || table.cbSort !== undefined || table.querySelector('th[data-sort]')) {
            watchTable(table);
        }
    });

    // ---------------------------------------------------------------- Drawer

    // Drawer có thể chồng nhau (form sửa mở từ drawer chi tiết): drawer đứng trước trong DOM nằm trên cùng.
    var drawers = Array.prototype.slice.call(document.querySelectorAll('[data-drawer]'));
    // Vài phần tử được focus gần nhất, mới trước: trang thường chuyển focus vào drawer ngay khi mở,
    // trước khi observer kịp chạy, nên phải lùi lại tìm phần tử ngoài drawer vừa mở.
    var recentFocus = [];

    function insideDrawer(node) {
        return !!(node && node.closest && node.closest('[data-drawer]'));
    }

    function openDrawer() {
        for (var i = 0; i < drawers.length; i += 1) {
            if (!drawers[i].hidden) {
                return drawers[i];
            }
        }
        return null;
    }

    document.addEventListener('focusin', function (event) {
        recentFocus.unshift(event.target);
        recentFocus.length = Math.min(recentFocus.length, 8);
    });

    function openerOf(drawer) {
        for (var i = 0; i < recentFocus.length; i += 1) {
            if (!drawer.contains(recentFocus[i])) {
                return recentFocus[i];
            }
        }
        return document.activeElement;
    }

    // Drawer trên cùng là nơi duy nhất thao tác được. Chuột: lớp phủ chặn trang nền, drawer bên dưới bị tắt chuột
    // bằng class. Bàn phím: focus ra ngoài drawer trên cùng bị kéo về (trừ vùng thông báo kết quả của trang).
    // Không dùng `inert` cho nền vì sẽ tắt luôn vùng thông báo aria-live nằm ở đó.
    function applyLayers() {
        var top = openDrawer();
        drawers.forEach(function (drawer) {
            drawer.classList.toggle('cb-drawer-under', !drawer.hidden && drawer !== top);
        });
    }

    function focusables(root) {
        return Array.prototype.filter.call(root.querySelectorAll(
            'a[href], button, input, select, textarea, [tabindex]:not([tabindex="-1"])'
        ), function (node) {
            return !node.disabled && !node.closest('[hidden]');
        });
    }

    document.addEventListener('focusin', function (event) {
        var top = openDrawer();
        if (!top || top.contains(event.target) || event.target.closest('[data-page-message]')) {
            return;
        }
        var first = focusables(top)[0];
        (first || top).focus();
    });

    drawers.forEach(function (drawer) {
        drawer.cbOpener = null;
        var sync = function () {
            if (!drawer.hidden && drawer.cbOpener === null) {
                drawer.cbOpener = openerOf(drawer);
            } else if (drawer.hidden && drawer.cbOpener !== null) {
                var opener = drawer.cbOpener;
                drawer.cbOpener = null;
                var active = document.activeElement;
                // Không giật focus nếu trang đã tự chuyển focus ra ngoài (vd. tới thông báo kết quả).
                var lost = !active || active === document.body || drawer.contains(active);
                if (opener && opener.isConnected && !opener.closest('[hidden]') && lost) {
                    opener.focus();
                }
            }
            document.body.classList.toggle('cb-drawer-open', openDrawer() !== null);
            applyLayers();
        };
        new MutationObserver(sync).observe(drawer, {attributes: true, attributeFilter: ['hidden']});
        sync();
    });

    function clickVisible(root, selector) {
        var targets = root.querySelectorAll(selector);
        for (var i = 0; i < targets.length; i += 1) {
            if (!targets[i].closest('[hidden]') && !targets[i].disabled) {
                targets[i].click();
                return true;
            }
        }
        return false;
    }

    // Bấm vào lớp phủ (giả phần tử của body) cũng như bấm nút đóng.
    document.addEventListener('click', function (event) {
        var drawer = openDrawer();
        if (drawer && event.target === document.body) {
            clickVisible(drawer, '[data-confirm-no]') || clickVisible(drawer, '[data-drawer-close]');
        }
    });

    document.addEventListener('keydown', function (event) {
        if (event.key !== 'Escape') {
            return;
        }
        var menu = document.querySelector('details.cb-row-menu[open]');
        if (menu) {
            menu.open = false;
            menu.querySelector('summary').focus();
            return;
        }
        var drawer = openDrawer();
        if (!drawer) {
            // Hộp xác nhận đứng riêng trong trang (ngừng giá, gửi lại mail).
            if (clickVisible(document, '[role="alertdialog"] [data-confirm-no]')) {
                event.preventDefault();
            }
            return;
        }
        if (clickVisible(drawer, '[data-confirm-no]') || clickVisible(drawer, '[data-drawer-close]')) {
            event.preventDefault();
        }
    });
})();
