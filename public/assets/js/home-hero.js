// Nút tạm dừng / chạy tiếp banner trượt trang chủ. Bootstrap JS nạp sau file này (cùng `defer`),
// nên chỉ lấy instance carousel lúc người dùng bấm.
document.addEventListener('DOMContentLoaded', () => {
    const carousel = document.getElementById('hero-carousel');
    const button = carousel?.querySelector('[data-hero-pause]');
    if (!carousel || !button) {
        return;
    }

    // Người dùng chọn giảm chuyển động: không tự chuyển, bấm nút để chạy.
    let paused = window.matchMedia('(prefers-reduced-motion: reduce)').matches;
    const render = () => {
        button.setAttribute('aria-pressed', String(paused));
        // Trang tiếng Anh đặt <html lang="en"> (SetLocale); chuỗi còn lại của trang đã dịch ở server.
        const en = document.documentElement.lang === 'en';
        button.setAttribute('aria-label', paused
            ? (en ? 'Resume autoplay' : 'Tiếp tục tự chuyển')
            : (en ? 'Pause autoplay' : 'Tạm dừng tự chuyển'));
    };
    const apply = () => {
        const Carousel = window.bootstrap?.Carousel;
        if (!Carousel) {
            return;
        }
        // Bootstrap tự chạy lại sau khi trượt tay hoặc rời chuột nếu `ride` bật, nên tạo lại instance với cấu hình mới.
        Carousel.getInstance(carousel)?.dispose();
        const instance = new Carousel(carousel, paused ? { ride: false, interval: false } : { ride: 'carousel', interval: 7000 });
        if (!paused) {
            instance.cycle();
        }
    };

    button.addEventListener('click', () => {
        paused = !paused;
        render();
        apply();
    });
    render();
    if (paused) {
        window.addEventListener('load', apply);
    }
});
