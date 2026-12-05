{{-- Trang 403: đã đăng nhập nhưng không có quyền, hoặc CSRF không hợp lệ. Không nêu lý do cụ thể. --}}
@extends('layouts.main')

@section('title', __($page_title))

@section('content')
<div class="text-center py-5">
    <h1 class="display-1 text-danger">403</h1>
    <h2>{{ __('Không có quyền truy cập') }}</h2>
    <p class="text-muted">{{ __('Tài khoản của bạn không được phép xem trang này.') }}</p>
    <a href="/" class="btn btn-primary">{{ __('Về trang chủ') }}</a>
</div>
@endsection
