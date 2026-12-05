/*
 * Theme sáng/tối, dùng cho cả trang quản trị và trang khách. Cấu hình bằng thuộc tính của thẻ <script>:
 * - `data-attr`: thuộc tính đặt trên <html> (admin: `data-bs-theme`; khách: `data-cb-theme`, vì trang khách giữ
 *   `data-bs-theme="dark"` cho các quy tắc Bootstrap của mình).
 * - `data-key`: khóa localStorage. `data-default`: `system` (theo hệ điều hành) hoặc `dark`.
 * Nạp đồng bộ trong <head> (CSP không cho script inline) để đặt theme trước khi vẽ, tránh nháy màu.
 */
(function () {
    'use strict';

    var config = document.currentScript ? document.currentScript.dataset : {};
    var ATTR = config.attr || 'data-bs-theme';
    var STORAGE_KEY = config.key || 'cb-admin-theme';
    var root = document.documentElement;
    var media = config.default === 'dark' || !window.matchMedia
        ? null : window.matchMedia('(prefers-color-scheme: dark)');

    function savedTheme() {
        try {
            var value = window.localStorage.getItem(STORAGE_KEY);
            return value === 'dark' || value === 'light' ? value : null;
        } catch (error) {
            // Chế độ riêng tư có thể chặn localStorage: vẫn đổi được theme trong trang hiện tại.
            return null;
        }
    }

    function currentTheme() {
        if (savedTheme()) {
            return savedTheme();
        }
        return media ? (media.matches ? 'dark' : 'light') : 'dark';
    }

    function syncButtons(theme) {
        var en = root.lang === 'en';
        var label = theme === 'dark'
            ? (en ? 'Switch to light theme' : 'Chuyển sang giao diện sáng')
            : (en ? 'Switch to dark theme' : 'Chuyển sang giao diện tối');
        Array.prototype.forEach.call(document.querySelectorAll('[data-theme-toggle]'), function (button) {
            button.setAttribute('aria-label', label);
            button.setAttribute('title', label);
            button.setAttribute('aria-pressed', theme === 'dark' ? 'true' : 'false');
        });
    }

    function apply(theme) {
        root.setAttribute(ATTR, theme);
        syncButtons(theme);
    }

    apply(currentTheme());

    if (media && media.addEventListener) {
        media.addEventListener('change', function () {
            if (!savedTheme()) {
                apply(currentTheme());
            }
        });
    }

    document.addEventListener('DOMContentLoaded', function () {
        syncButtons(root.getAttribute(ATTR));
    });

    document.addEventListener('click', function (event) {
        var button = event.target.closest ? event.target.closest('[data-theme-toggle]') : null;
        if (!button) {
            return;
        }
        var next = root.getAttribute(ATTR) === 'dark' ? 'light' : 'dark';
        try {
            window.localStorage.setItem(STORAGE_KEY, next);
        } catch (error) {
            // Không lưu được thì chỉ đổi trong trang này.
        }
        apply(next);
    });
}());
