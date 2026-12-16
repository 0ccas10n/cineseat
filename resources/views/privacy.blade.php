{{--
    Chính sách quyền riêng tư — `GET /privacy`. Google OAuth đòi link này khi chuyển app sang production; người duyệt
    không có cookie ngôn ngữ nên gửi họ `/privacy?lang=en`. Nội dung phải khớp dữ liệu web thật sự lưu: đổi scope
    Google, nhà cung cấp (thanh toán, mail, hosting) hay cách xóa dữ liệu thì sửa trang này.
--}}
@extends('layouts.main')

@section('title', __($page_title))

@section('content')
<div class="row">
    <div class="col-lg-8">
        <h1 class="h3">{{ __('Chính sách quyền riêng tư') }}</h1>
        <p class="text-body-secondary small">{{ __('Cập nhật lần cuối: :date', ['date' => '13/12/2026']) }}</p>
        <p>{{ __('CINEVERSE (cine-verse.app) là đồ án đặt vé xem phim, chạy thử, phi thương mại. Trang này cho biết web thu thập dữ liệu gì và dùng vào việc gì.') }}</p>

        <section aria-labelledby="privacy-data" class="mt-4">
            <h2 class="h5" id="privacy-data">{{ __('Dữ liệu thu thập') }}</h2>
            <ul>
                <li>{{ __('Tài khoản: họ tên, email, số điện thoại và mật khẩu (chỉ lưu dạng băm).') }}</li>
                <li>{{ __('Đặt vé: email và số điện thoại liên hệ, suất chiếu, ghế, bắp nước và trạng thái thanh toán.') }}</li>
                <li>{{ __('Nhật ký kỹ thuật: địa chỉ IP đã che phần cuối, thời điểm và đường dẫn truy cập.') }}</li>
            </ul>
        </section>

        <section aria-labelledby="privacy-google" class="mt-4">
            <h2 class="h5" id="privacy-google">{{ __('Dữ liệu từ tài khoản Google') }}</h2>
            <ul>
                <li>{{ __('Khi bạn chọn Đăng nhập với Google, web chỉ xin các quyền cơ bản openid, email và profile, và chỉ lưu: tên, địa chỉ email đã xác minh và mã định danh tài khoản Google.') }}</li>
                <li>{{ __('Dữ liệu này chỉ dùng để tạo tài khoản CINEVERSE và đăng nhập cho bạn. Web không nhận mật khẩu Google và không lưu token truy cập Google.') }}</li>
                <li>{{ __('Web không bán, không chia sẻ dữ liệu Google cho bên khác, không dùng cho quảng cáo và không dùng để huấn luyện mô hình AI.') }}</li>
                <li>
                    {{ __('Việc dùng dữ liệu nhận từ API của Google tuân theo') }}
                    <a href="https://developers.google.com/terms/api-services-user-data-policy" rel="noopener noreferrer">Google API Services User Data Policy</a>{{ __(', gồm cả các yêu cầu Limited Use.') }}
                </li>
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

        <section aria-labelledby="privacy-protection" class="mt-4">
            <h2 class="h5" id="privacy-protection">{{ __('Bảo vệ dữ liệu') }}</h2>
            <ul>
                <li>{{ __('Kết nối giữa trình duyệt và web được mã hóa bằng HTTPS.') }}</li>
                <li>{{ __('Mật khẩu chỉ lưu dạng băm; cookie phiên được mã hóa và script trên trang không đọc được.') }}</li>
                <li>{{ __('Cơ sở dữ liệu không mở ra Internet.') }}</li>
                <li>{{ __('Chỉ tài khoản quản trị và nhân viên được phân quyền mới xem được dữ liệu đặt vé, theo đúng phần việc của họ.') }}</li>
            </ul>
        </section>

        <section aria-labelledby="privacy-retention" class="mt-4">
            <h2 class="h5" id="privacy-retention">{{ __('Lưu trữ và xóa dữ liệu') }}</h2>
            <p>{{ __('Dữ liệu tài khoản và vé được lưu khi tài khoản còn hoạt động. Gửi email yêu cầu xóa tới địa chỉ ở mục Liên hệ: tài khoản và dữ liệu Google liên kết sẽ được xóa trong vòng 30 ngày. Bạn cũng có thể gỡ quyền truy cập của CINEVERSE bất cứ lúc nào tại') }}
                <a href="https://myaccount.google.com/permissions" rel="noopener noreferrer">myaccount.google.com/permissions</a>.</p>
        </section>

        <section aria-labelledby="privacy-contact" class="mt-4">
            <h2 class="h5" id="privacy-contact">{{ __('Liên hệ') }}</h2>
            <p>{{ __('Câu hỏi về quyền riêng tư hoặc yêu cầu xem, sửa, xóa dữ liệu, gửi tới:') }}
                <a href="mailto:support@cine-verse.app">support@cine-verse.app</a></p>
        </section>
    </div>
</div>
@endsection
