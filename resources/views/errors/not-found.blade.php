<div class="text-center py-5">
    <h1 class="display-1 text-danger">404</h1>
    <h2>{{ __('Không tìm thấy trang') }}</h2>
    <p class="text-muted">{{ __('Trang bạn yêu cầu không tồn tại trên hệ thống.') }}</p>
    <a href="/" class="btn btn-primary">{{ __('Về trang chủ') }}</a>
</div>{{-- Fragment 404 không layout; comment ở cuối, không xuống dòng, để body giống view cũ từng byte. --}}