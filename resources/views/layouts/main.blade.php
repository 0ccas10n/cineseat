<!DOCTYPE html>
{{-- Layout trang khách (theme tối). Trang quản trị và staff dùng `layouts.admin`; trang lỗi vẫn dùng layout này. --}}
@php
    // `nav_guest`: trang không được đọc phiên (hoặc trang chặn method ghi) luôn hiện menu khách.
    $signed_in = empty($nav_guest) && \Illuminate\Support\Facades\Auth::user() !== null;
    $current_path = '/' . ltrim(request()->path(), '/');
    // Trang giữ token hoặc mã QR khai báo `local_scripts_only`: không script từ xa, menu luôn mở.
    $local_scripts_only = $__env->hasSection('local_scripts_only');
@endphp
<html lang="vi" data-bs-theme="dark">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>@yield('title', 'Cinema Booking')</title>
    @if (!empty($page_description))
    <meta name="description" content="{{ $page_description }}">
    @endif
    @include('layouts.partials.assets')
</head>
<body class="d-flex flex-column min-vh-100">
    <nav class="navbar {{ $local_scripts_only ? 'navbar-expand cb-navbar-static' : 'navbar-expand-lg' }} cb-navbar" aria-label="Menu chính">
        <div class="@yield('container_class', 'container')">
            <a class="navbar-brand" href="/"><i class="bi bi-film" aria-hidden="true"></i>Cinema Booking</a>
            @unless ($local_scripts_only)
            <button class="navbar-toggler" type="button" data-bs-toggle="collapse" data-bs-target="#main-nav"
                    aria-controls="main-nav" aria-expanded="false" aria-label="Mở hoặc đóng menu">
                <span class="navbar-toggler-icon" aria-hidden="true"></span>
            </button>
            @endunless
            <div class="{{ $local_scripts_only ? '' : 'collapse ' }}navbar-collapse" id="main-nav">
                <ul class="navbar-nav ms-auto">
                    {{-- Chỉ trang admin đã qua guard mới đặt cờ này. --}}
                    @if (!empty($admin_nav))
                    <li class="nav-item"><a class="nav-link{{ $current_path === '/admin' ? ' active' : '' }}"@if ($current_path === '/admin') aria-current="page"@endif href="/admin">Quản trị</a></li>
                    @endif
                    @if (!empty($admin_nav) || !empty($staff_nav))
                    <li class="nav-item"><a class="nav-link{{ $current_path === '/staff/checkin' ? ' active' : '' }}"@if ($current_path === '/staff/checkin') aria-current="page"@endif href="/staff/checkin">Check-in</a></li>
                    @endif
                    @if ($signed_in)
                    <li class="nav-item"><a class="nav-link{{ $current_path === '/account/bookings' ? ' active' : '' }}"@if ($current_path === '/account/bookings') aria-current="page"@endif href="/account/bookings">Vé của tôi</a></li>
                    <li class="nav-item"><a class="nav-link" href="/logout">Đăng xuất</a></li>
                    @else
                    <li class="nav-item"><a class="nav-link{{ $current_path === '/login' ? ' active' : '' }}"@if ($current_path === '/login') aria-current="page"@endif href="/login">Đăng nhập</a></li>
                    <li class="nav-item"><a class="nav-link{{ $current_path === '/register' ? ' active' : '' }}"@if ($current_path === '/register') aria-current="page"@endif href="/register">Đăng ký</a></li>
                    @endif
                </ul>
            </div>
        </div>
    </nav>
    <main class="@yield('container_class', 'container') py-4 flex-grow-1">
        @yield('content')
    </main>
    <footer class="cb-footer py-3">
        <div class="@yield('container_class', 'container') d-flex flex-wrap justify-content-between align-items-center column-gap-4">
            <small>&copy; {{ date('Y') }} Cinema Booking</small>
            <ul class="list-unstyled d-flex gap-3 mb-0 small">
                <li><a href="/">Trang chủ</a></li>
                @if ($signed_in)
                <li><a href="/account/bookings">Vé của tôi</a></li>
                @endif
                <li><a href="/about">Giới thiệu</a></li>
            </ul>
        </div>
    </footer>
    @unless ($local_scripts_only)
    @include('layouts.partials.scripts')
    @endunless
</body>
</html>
