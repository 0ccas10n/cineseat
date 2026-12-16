/** Gửi đúng form đã ký; ACK chỉ dẫn về trang đọc DB, không tự xác nhận vé. */
(function () {
    'use strict';

    // Dịch qua `window.cbT` (locale.js); thiếu nó (test jsdom) thì giữ tiếng Việt và chỉ thế tham số `:ten`.
    var t = window.cbT || function (text, params) {
        return (text == null ? '' : String(text)).replace(/:(\w+)/g, function (match, key) {
            return params && key in params ? String(params[key]) : match;
        });
    };
    var panel = document.getElementById('fake-payment-panel');
    if (!panel) { return; }
    var busy = false;
    var error = document.getElementById('fake-payment-error');
    var buttons = panel.querySelectorAll('button[type="submit"]');
    panel.querySelectorAll('form').forEach(function (form) {
        form.addEventListener('submit', function (event) {
            event.preventDefault();
            if (busy) { return; }
            busy = true;
            error.textContent = '';
            buttons.forEach(function (button) { button.disabled = true; });
            var body = new URLSearchParams(new FormData(form));
            fetch(form.getAttribute('action'), {
                method: 'POST', credentials: 'same-origin',
                headers: {'Content-Type': 'application/x-www-form-urlencoded;charset=UTF-8', Accept: 'application/json'},
                body: body.toString()
            }).then(function (response) {
                if (!response.ok) { throw new Error('ipn_rejected'); }
                return response.json();
            }).then(function (payload) {
                if (!payload || payload.ok !== true) { throw new Error('ipn_not_accepted'); }
                window.location.assign(form.dataset.returnUrl);
            }).catch(function () {
                error.textContent = t('Chưa nhận được xác nhận xử lý. Vui lòng thử lại; trạng thái đơn chỉ được xác định trên trang kết quả.');
                busy = false;
                buttons.forEach(function (button) { button.disabled = false; });
            });
        });
    });
})();
