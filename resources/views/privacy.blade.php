{{--
    Chính sách quyền riêng tư — `GET /privacy`. Google OAuth đòi link này khi chuyển app sang production. Nội dung phải
    khớp dữ liệu web thật sự lưu; đổi nhà cung cấp (thanh toán, mail, hosting) thì sửa mục "Bên thứ ba".
--}}
@extends('layouts.main')

@section('title', __($page_title))

@section('content')
<div class="row">
    <div class="col-lg-8">
        <h1 class="h3">{{ __('Chính sách quyền riêng tư') }}</h1>
        <p>{{ __('CINEVERSE là đồ án đặt vé xem phim, chạy thử, phi thương mại. Trang này cho biết web thu thập dữ liệu gì và dùng vào việc gì.') }}</p>

        <section aria-labelledby="privacy-data" class="mt-4">
            <h2 class="h5" id="privacy-data">{{ __('Dữ liệu thu thập') }}</h2>
            <ul>
                <li>{{ __('Tài khoản: họ tên, email, số điện thoại và mật khẩu (chỉ lưu dạng băm).') }}</li>
                <li>{{ __('Đăng nhập bằng Google: tên, email đã xác minh và mã định danh tài khoản Google. Web không nhận mật khẩu Google.') }}</li>
                <li>{{ __('Đặt vé: email và số điện thoại liên hệ, suất chiếu, ghế, bắp nước và trạng thái thanh toán.') }}</li>
                <li>{{ __('Nhật ký kỹ thuật: địa chỉ IP đã che phần cuối, thời điểm và đường dẫn truy cập.') }}</li>
            </ul>
        </section>

        <section aria-labelledby="privacy-use" class="mt-4">
            <h2 class="h5" id="privacy-use">{{ __('Mục đích sử dụng') }}</h2>
            <p>{{ __('Dữ liệu chỉ dùng để đăng nhập, giữ ghế, xác nhận thanh toán, gửi email vé và chống lạm dụng. Web không bán dữ liệu và không dùng cho quảng cáo.') }}</p>
        </section>

        <section aria-labelledby="privacy-third-parties" class="mt-4">
            <h2 class="h5" id="privacy-third-parties">{{ __('Bên thứ ba') }}</h2>
            <ul>
                <li>{{ __('Google: đăng nhập bằng tài khoản Google.') }}</li>
                <li>{{ __('VNPay và payOS: xử lý thanh toán. Web không lưu số thẻ hay thông tin ngân hàng.') }}</li>
                <li>{{ __('Resend: gửi email xác nhận vé.') }}</li>
                <li>{{ __('Microsoft Azure: máy chủ chạy web và cơ sở dữ liệu.') }}</li>
            </ul>
        </section>

        <section aria-labelledby="privacy-cookies" class="mt-4">
            <h2 class="h5" id="privacy-cookies">{{ __('Cookie') }}</h2>
            <p>{{ __('Web chỉ dùng cookie cần thiết cho phiên đăng nhập, chống giả mạo yêu cầu và ngôn ngữ đã chọn; lựa chọn giao diện sáng/tối lưu trong trình duyệt. Không có cookie quảng cáo hay theo dõi.') }}</p>
        </section>

        <section aria-labelledby="privacy-rights" class="mt-4">
            <h2 class="h5" id="privacy-rights">{{ __('Quyền của bạn') }}</h2>
            <p>{{ __('Bạn xem được vé của mình ở mục Vé của tôi. Muốn sửa hoặc xóa tài khoản, hãy liên hệ quản trị viên CINEVERSE.') }}</p>
        </section>
    </div>
</div>
@endsection
