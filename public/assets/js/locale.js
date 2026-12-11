/*
 * Nút chuyển ngôn ngữ (Tiếng Việt / English) của trang khách. Ghi cookie `cb_locale` (SetLocale đọc ở server) rồi
 * tải lại trang để HTML được dựng lại bằng ngôn ngữ mới. Tắt JS thì nút không làm gì; trang vẫn ở tiếng Việt.
 * `window.cbT(text, params)` dịch chuỗi trong JS trang khách theo `window.CB_LANG` (lang/en.js, chỉ nạp ở trang
 * tiếng Anh) rồi thế tham số `:ten`. Nạp `defer` trong <head> nên có trước các script `defer` của trang.
 */
(function () {
    'use strict';

    window.cbT = function (text, params) {
        var dictionary = window.CB_LANG || {};
        if (text == null) {
            return '';
        }
        var translated = Object.prototype.hasOwnProperty.call(dictionary, text) ? dictionary[text] : text;
        return String(translated).replace(/:(\w+)/g, function (match, key) {
            return params && Object.prototype.hasOwnProperty.call(params, key) ? String(params[key]) : match;
        });
    };

    document.addEventListener('click', function (event) {
        var button = event.target.closest ? event.target.closest('[data-locale-switch]') : null;
        if (!button) {
            return;
        }
        var locale = button.getAttribute('data-locale-switch') === 'en' ? 'en' : 'vi';
        document.cookie = 'cb_locale=' + locale + '; path=/; max-age=31536000; SameSite=Lax';
        // Nhớ tab đang mở (Đang chiếu / Sắp chiếu) để dựng lại đúng tab sau khi tải lại.
        var activeTab = document.querySelector('#movie-tabs .nav-link.active');
        try {
            if (activeTab && activeTab.id) {
                sessionStorage.setItem('cb_tab', activeTab.id);
            }
        } catch (error) {
            // sessionStorage bị chặn: chấp nhận về tab mặc định.
        }
        window.location.reload();
    });

    window.addEventListener('load', function () {
        var id = null;
        try {
            id = sessionStorage.getItem('cb_tab');
            sessionStorage.removeItem('cb_tab');
        } catch (error) {
            return;
        }
        var tab = id ? document.getElementById(id) : null;
        if (tab && !tab.classList.contains('active') && tab.closest('#movie-tabs')) {
            tab.click();
        }
    });
}());
