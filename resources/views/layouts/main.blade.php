<!DOCTYPE html>
{{-- Layout trang khách (theme tối, có thể đổi sang sáng bằng theme.js). Trang quản trị và staff dùng `layouts.admin`; trang lỗi vẫn dùng layout này. --}}
@php
    // `nav_guest`: trang không được đọc phiên (hoặc trang chặn method ghi) luôn hiện menu khách.
    $nav_user = empty($nav_guest) ? \Illuminate\Support\Facades\Auth::user() : null;
    $signed_in = $nav_user !== null;
    // Link quản trị/check-in theo quyền thật của tài khoản, để admin thấy đường vào từ mọi trang khách.
    $nav_gate = $signed_in ? \Illuminate\Support\Facades\Gate::forUser($nav_user) : null;
    $nav_admin = !empty($admin_nav) || ($nav_gate?->allows('bookings.view') ?? false);
    $nav_checkin = $nav_admin || !empty($staff_nav) || ($nav_gate?->allows('checkin.perform') ?? false);
    $current_path = '/' . ltrim(request()->path(), '/');
    // Mở bằng `?lang=` thì link chính sách giữ ngôn ngữ đó: Google OAuth đòi link trên trang chủ trùng link đã khai.
    $privacy_url = \App\Http\Middleware\SetLocale::keepQuery('/privacy');
    // Trang giữ token hoặc mã QR khai báo `local_scripts_only`: không script từ xa, menu luôn mở.
    $local_scripts_only = $__env->hasSection('local_scripts_only');
    // Popup đăng xuất cần Bootstrap JS; trang `/logout` đã là trang xác nhận.
    $logout_modal = $signed_in && !$local_scripts_only && $current_path !== '/logout';
@endphp
<html lang="{{ app()->getLocale() }}" data-bs-theme="dark">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>@yield('title', 'CINEVERSE')</title>
    @if (!empty($page_description))
    <meta name="description" content="{{ __($page_description) }}">
    @endif
    @include('layouts.partials.assets')
    <script src="/assets/js/theme.js" data-attr="data-cb-theme" data-key="cb-site-theme" data-default="dark"></script>
    @if (app()->getLocale() === 'en')
    <script src="/assets/js/lang/en.js" defer></script>
    @endif
    <script src="/assets/js/locale.js" defer></script>
</head>
<body class="d-flex flex-column min-vh-100">
    <nav class="navbar {{ $local_scripts_only ? 'navbar-expand cb-navbar-static' : 'navbar-expand-lg' }} cb-navbar" aria-label="{{ __('Menu chính') }}">
        <div class="@yield('container_class', 'container')">
            <a class="navbar-brand" href="/">@include('layouts.partials.brand')</a>
            @unless ($local_scripts_only)
            <button class="navbar-toggler" type="button" data-bs-toggle="collapse" data-bs-target="#main-nav"
                    aria-controls="main-nav" aria-expanded="false" aria-label="{{ __('Mở hoặc đóng menu') }}">
                <span class="navbar-toggler-icon" aria-hidden="true"></span>
            </button>
            @endunless
            <div class="{{ $local_scripts_only ? '' : 'collapse ' }}navbar-collapse" id="main-nav">
                <ul class="navbar-nav ms-auto">
                    @if ($nav_admin)
                    <li class="nav-item"><a class="nav-link{{ $current_path === '/admin' ? ' active' : '' }}"@if ($current_path === '/admin') aria-current="page"@endif href="/admin">{{ __('Quản trị') }}</a></li>
                    @endif
                    @if ($nav_checkin)
                    <li class="nav-item"><a class="nav-link{{ $current_path === '/staff/checkin' ? ' active' : '' }}"@if ($current_path === '/staff/checkin') aria-current="page"@endif href="/staff/checkin">Check-in</a></li>
                    @endif
                    <li class="nav-item cb-nav-tool d-flex align-items-center">
                        <button class="cb-theme-toggle" type="button" data-theme-toggle aria-label="{{ __('Đổi giao diện sáng/tối') }}">
                            <i class="bi bi-moon" aria-hidden="true"></i><i class="bi bi-sun" aria-hidden="true"></i>
                        </button>
                    </li>
                    {{-- Nút ghi bằng ngôn ngữ đích để người không đọc được ngôn ngữ hiện tại vẫn tìm thấy. --}}
                    <li class="nav-item cb-nav-tool d-flex align-items-center">
                        @if (app()->getLocale() === 'en')
                        <button class="cb-theme-toggle cb-locale-toggle" type="button" data-locale-switch="vi" lang="vi" title="Tiếng Việt" aria-label="Chuyển sang tiếng Việt">VI</button>
                        @else
                        <button class="cb-theme-toggle cb-locale-toggle" type="button" data-locale-switch="en" lang="en" title="English" aria-label="Switch to English">EN</button>
                        @endif
                    </li>
                    @if ($signed_in)
                    <li class="nav-item"><a class="nav-link{{ $current_path === '/account/bookings' ? ' active' : '' }}"@if ($current_path === '/account/bookings') aria-current="page"@endif href="/account/bookings">{{ __('Vé của tôi') }}</a></li>
                    <li class="nav-item cb-nav-user"><span class="cb-nav-user-name" title="{{ __('Đang đăng nhập') }}"><i class="bi bi-person-circle" aria-hidden="true"></i>{{ $nav_user->full_name }}</span></li>
                    <li class="nav-item"><a class="nav-link" href="/logout"@if ($logout_modal) data-bs-toggle="modal" data-bs-target="#logout-modal"@endif>{{ __('Đăng xuất') }}</a></li>
                    @else
                    <li class="nav-item"><a class="nav-link{{ $current_path === '/login' ? ' active' : '' }}"@if ($current_path === '/login') aria-current="page"@endif href="/login">{{ __('Đăng nhập') }}</a></li>
                    <li class="nav-item"><a class="nav-link{{ $current_path === '/register' ? ' active' : '' }}"@if ($current_path === '/register') aria-current="page"@endif href="/register">{{ __('Đăng ký') }}</a></li>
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
            <small>&copy; {{ date('Y') }} CINEVERSE</small>
            <ul class="list-unstyled d-flex gap-3 mb-0 small">
                <li><a href="/">{{ __('Trang chủ') }}</a></li>
                @if ($signed_in)
                <li><a href="/account/bookings">{{ __('Vé của tôi') }}</a></li>
                @endif
                <li><a href="/about">{{ __('Giới thiệu') }}</a></li>
                <li><a href="{{ $privacy_url }}">{{ __('Quyền riêng tư') }}</a></li>
            </ul>
        </div>
    </footer>
    @unless ($local_scripts_only)
    @include('layouts.partials.scripts')
    @endunless
    @if ($logout_modal)
    @include('layouts.partials.logout-modal')
    @endif
</body>
</html>
