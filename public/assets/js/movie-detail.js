/*
 * Trang chi tiết phim: biến chip ngày (liên kết neo `#ngay-YYYY-MM-DD`) thành bộ lọc chỉ hiện một ngày.
 * Không có JS thì liên kết vẫn cuộn tới ngày và mọi ngày đều hiện. Chỉ đổi hiển thị, không gọi API.
 */
(function () {
    'use strict';

    var nav = document.querySelector('.cb-day-nav');
    if (!nav) {
        return;
    }

    var links = Array.prototype.slice.call(nav.querySelectorAll('a[href^="#ngay-"]'));
    var groups = links.map(function (link) {
        return document.getElementById(link.getAttribute('href').slice(1));
    });
    if (links.length === 0 || groups.indexOf(null) !== -1) {
        return;
    }

    function select(index) {
        links.forEach(function (link, i) {
            if (i === index) {
                link.setAttribute('aria-current', 'true');
            } else {
                link.removeAttribute('aria-current');
            }
            groups[i].hidden = i !== index;
        });
    }

    links.forEach(function (link, index) {
        link.addEventListener('click', function (event) {
            event.preventDefault();
            select(index);
            if (window.history && typeof window.history.replaceState === 'function') {
                window.history.replaceState(null, '', link.getAttribute('href'));
            }
            if (typeof link.scrollIntoView === 'function') {
                link.scrollIntoView({ block: 'nearest', inline: 'center' });
            }
        });
    });

    // Mở trang bằng liên kết có `#ngay-...` thì chọn đúng ngày đó, không thì ngày đầu tiên.
    var initial = 0;
    links.forEach(function (link, index) {
        if (link.getAttribute('href') === window.location.hash) {
            initial = index;
        }
    });
    select(initial);
})();
