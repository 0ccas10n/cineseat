{{-- Nút đăng nhập Google (Q21). Controller truyền `google_url`; null khi chưa cấu hình client nên nút ẩn. --}}
@if (!empty($google_url))
<div class="my-3 text-center text-body-secondary small">{{ __('hoặc') }}</div>
<a class="btn btn-outline-secondary w-100" href="{{ $google_url }}">
    <i class="bi bi-google me-2" aria-hidden="true"></i>{{ __('Đăng nhập với Google') }}
</a>
@endif
