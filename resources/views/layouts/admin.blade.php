<!DOCTYPE html>
{{-- Layout trang quản trị và staff: theme sáng, sidebar cố định từ 992 px, offcanvas dưới mức đó. --}}
@php
    $signed_in = empty($nav_guest) && \Illuminate\Support\Facades\Auth::user() !== null;
    $current_path = '/' . ltrim(request()->path(), '/');
    // Trang con (tạo, chi tiết suất, nhập phim) vẫn đánh dấu mục cha.
    $current_section = match (true) {
        str_starts_with($current_path, '/admin/showtimes') => '/admin/showtimes',
        $current_path === '/admin/movies/import' => '/admin/movies',
        default => $current_path,
    };
    $menu = [];
    if (!empty($admin_nav)) {
        $menu = [
            '' => ['/admin' => 'Quản trị'],
            'Nội dung' => [
                '/admin/movies' => 'Phim',
                '/admin/rooms' => 'Phòng',
                '/admin/showtimes' => 'Suất chiếu',
                '/admin/price-rules' => 'Giá vé',
                '/admin/concessions' => 'Bắp nước',
            ],
        ];
    }
    if (!empty($admin_nav) || !empty($staff_nav)) {
        $menu['Vận hành'] = (!empty($admin_nav) ? [
            '/admin/bookings' => 'Đơn đặt vé',
            '/admin/payments' => 'Thanh toán',
        ] : []) + ['/staff/checkin' => 'Check-in'] + (!empty($admin_nav) ? [
            '/admin/failed-mails' => 'Mail lỗi',
            '/admin/audit-logs' => 'Nhật ký',
        ] : []);
    }
@endphp
<html lang="vi" data-bs-theme="light">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>@yield('title', 'Cinema Booking')</title>
    @include('layouts.partials.assets')
    <link href="/assets/css/admin.css" rel="stylesheet">
</head>
<body class="cb-admin">
    {{-- Phần bọc mới được cố định: Bootstrap chỉ tự đóng offcanvas khi qua breakpoint nếu chính nó không `fixed`. --}}
    <div class="cb-sidebar-column">
    <div class="offcanvas-lg offcanvas-start cb-sidebar" tabindex="-1" id="admin-sidebar" aria-labelledby="admin-sidebar-title">
        <div class="offcanvas-header">
            <p class="offcanvas-title cb-sidebar-brand" id="admin-sidebar-title">Cinema Booking</p>
            <button type="button" class="btn-close btn-close-white" data-bs-dismiss="offcanvas"
                    data-bs-target="#admin-sidebar" aria-label="Đóng menu"></button>
        </div>
        <nav class="offcanvas-body" aria-label="Menu quản trị">
            <p class="cb-sidebar-brand d-none d-lg-block" aria-hidden="true">Cinema Booking</p>
            @foreach ($menu as $group => $links)
                @if ($group !== '')
                    <p class="cb-sidebar-group">{{ $group }}</p>
                @endif
                <ul class="nav flex-column">
                    @foreach ($links as $href => $label)
                        <li class="nav-item"><a class="nav-link{{ $current_section === $href ? ' active' : '' }}"@if ($current_section === $href) aria-current="page"@endif href="{{ $href }}">{{ $label }}</a></li>
                    @endforeach
                </ul>
            @endforeach
        </nav>
    </div>
    </div>

    <div class="cb-admin-main">
        <nav class="navbar cb-topbar" aria-label="Tài khoản">
            <div class="container-fluid justify-content-start gap-2">
                <button class="btn btn-outline-secondary d-lg-none" type="button" data-bs-toggle="offcanvas"
                        data-bs-target="#admin-sidebar" aria-controls="admin-sidebar">
                    <i class="bi bi-list me-1" aria-hidden="true"></i> Menu
                </button>
                <span class="cb-topbar-title">@yield('title', 'Cinema Booking')</span>
                <ul class="navbar-nav flex-row flex-wrap align-items-center column-gap-3 ms-auto">
                    <li class="nav-item"><a class="nav-link" href="/">Xem trang khách</a></li>
                    @if ($signed_in)
                    <li class="nav-item navbar-text text-break">Đang đăng nhập: <strong>{{ \Illuminate\Support\Facades\Auth::user()->full_name }}</strong></li>
                    <li class="nav-item"><a class="nav-link" href="/account/bookings">Vé của tôi</a></li>
                    <li class="nav-item"><a class="nav-link" href="/logout">Đăng xuất</a></li>
                    @endif
                </ul>
            </div>
        </nav>
        <main class="container-fluid cb-admin-content" id="admin-content">
            @yield('content')
        </main>
    </div>
    @include('layouts.partials.scripts')
</body>
</html>
