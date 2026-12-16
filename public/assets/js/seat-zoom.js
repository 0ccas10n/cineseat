/*
 * Phóng to/thu nhỏ sơ đồ ghế: nút +/−/vừa khung, chụm hai ngón trên màn cảm ứng, Ctrl + cuộn (pinch trên touchpad).
 * Chỉ đặt biến CSS `--seat-zoom` trên `.seat-map-frame` (cỡ ghế thật đổi theo nên vùng bấm và thanh cuộn đúng).
 * Kéo ngang dùng cuộn gốc của `.seat-map`. Không đụng trạng thái ghế của seat-map.js.
 */
(function () {
    'use strict';

    var MIN = 0.6;
    var MAX = 2;
    var STEP = 0.2;

    var frame = document.querySelector('.seat-map-frame');
    var viewport = frame ? frame.querySelector('.seat-map') : null;
    var inner = viewport ? viewport.querySelector('.seat-map-inner') : null;
    var zoomIn = document.getElementById('seat-zoom-in');
    var zoomOut = document.getElementById('seat-zoom-out');
    var zoomFit = document.getElementById('seat-zoom-fit');
    var level = document.getElementById('seat-zoom-level');
    if (!frame || !viewport || !inner || !zoomIn || !zoomOut || !zoomFit || !level) {
        return;
    }

    var zoom = 1;

    function clamp(value) {
        return Math.min(MAX, Math.max(MIN, Math.round(value * 100) / 100));
    }

    /** Đặt mức zoom, giữ nguyên điểm dưới `anchorX` (px tính từ mép trái khung cuộn). */
    function setZoom(next, anchorX) {
        next = clamp(next);
        if (anchorX === undefined) {
            anchorX = viewport.clientWidth / 2;
        }
        var contentX = (viewport.scrollLeft + anchorX) / zoom;
        zoom = next;
        frame.style.setProperty('--seat-zoom', String(zoom));
        viewport.scrollLeft = contentX * zoom - anchorX;
        level.textContent = Math.round(zoom * 100) + '%';
        zoomIn.disabled = zoom >= MAX;
        zoomOut.disabled = zoom <= MIN;
    }

    /** Mức vừa khung: cả hàng dài nhất nằm gọn trong khung cuộn (không vượt 100%). */
    function fitZoom() {
        var natural = inner.scrollWidth / zoom;
        var available = viewport.clientWidth - 10;
        if (natural <= 0 || available <= 0) {
            return 1;
        }
        return Math.min(1, available / natural);
    }

    zoomIn.addEventListener('click', function () { setZoom(zoom + STEP); });
    zoomOut.addEventListener('click', function () { setZoom(zoom - STEP); });
    zoomFit.addEventListener('click', function () { setZoom(fitZoom()); });

    // Ctrl + cuộn và pinch trên touchpad (trình duyệt gửi `wheel` kèm ctrlKey).
    viewport.addEventListener('wheel', function (event) {
        if (!event.ctrlKey) {
            return;
        }
        event.preventDefault();
        var rect = viewport.getBoundingClientRect();
        setZoom(zoom * Math.exp(-event.deltaY / 200), event.clientX - rect.left);
    }, { passive: false });

    // Chụm hai ngón. Dùng touch event vì pointer của ngón đầu bị hủy khi trình duyệt đã bắt đầu cuộn.
    var pinch = null;

    function distance(touches) {
        var dx = touches[0].clientX - touches[1].clientX;
        var dy = touches[0].clientY - touches[1].clientY;
        return Math.sqrt(dx * dx + dy * dy);
    }

    viewport.addEventListener('touchstart', function (event) {
        if (event.touches.length === 2) {
            var rect = viewport.getBoundingClientRect();
            pinch = {
                distance: distance(event.touches) || 1,
                zoom: zoom,
                anchorX: (event.touches[0].clientX + event.touches[1].clientX) / 2 - rect.left
            };
        }
    }, { passive: true });

    viewport.addEventListener('touchmove', function (event) {
        if (pinch === null || event.touches.length !== 2) {
            return;
        }
        event.preventDefault();
        setZoom(pinch.zoom * distance(event.touches) / pinch.distance, pinch.anchorX);
    }, { passive: false });

    viewport.addEventListener('touchend', function (event) {
        if (event.touches.length < 2) {
            pinch = null;
        }
    });

    [zoomIn, zoomOut, zoomFit, level].forEach(function (control) {
        control.hidden = false;
    });

    // Mở trang: phòng rộng hơn màn hình thì thu vừa khung để thấy cả phòng, khách phóng to khi cần.
    setZoom(fitZoom(), 0);
})();
