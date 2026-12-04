<!DOCTYPE html>
{{-- Layout trang quản trị và staff: nền sáng hoặc tối (theme.js), sidebar cố định từ 992 px, offcanvas dưới mức đó.
    Icon sidebar đứng cạnh link (không nằm trong `<a>`): test ghim chuỗi `href="/admin/movies">Phim</a>`.
    `admin-ui.js` gắn hành vi dùng chung (menu "…", sắp xếp cột, drawer) vào markup có sẵn của từng trang. --}}
@php
    $user = \Illuminate\Support\Facades\Auth::user();
    $signed_in = empty($nav_guest) && $user !== null;
    $current_path = '/' . ltrim(request()->path(), '/');
    // Trang con (tạo, chi tiết suất, nhập phim) vẫn đánh dấu mục cha.
    $current_section = match (true) {
        str_starts_with($current_path, '/admin/showtimes') => '/admin/showtimes',
        $current_path === '/admin/movies/import' => '/admin/movies',
        default => $current_path,
    };
    // [nhãn, icon Bootstrap Icons]
    $menu = [];
    if (!empty($admin_nav)) {
        $menu = [
            '' => ['/admin' => ['Tổng quan', 'grid-1x2']],
            'Nội dung' => [
                '/admin/movies' => ['Phim', 'film'],
                '/admin/showtimes' => ['Suất chiếu', 'calendar3'],
                '/admin/rooms' => ['Phòng chiếu', 'door-open'],
            ],
            'Bán vé' => [
                '/admin/bookings' => ['Đơn vé', 'ticket-perforated'],
                '/admin/payments' => ['Thanh toán', 'credit-card'],
                '/admin/price-rules' => ['Giá vé', 'tag'],
                '/admin/concessions' => ['Bắp nước', 'cup-straw'],
            ],
        ];
    }
    if (!empty($admin_nav) || !empty($staff_nav)) {
        $menu['Vận hành'] = ['/staff/checkin' => ['Check-in', 'qr-code-scan']] + (!empty($admin_nav) ? [
            '/admin/failed-mails' => ['Mail lỗi', 'envelope-exclamation'],
            '/admin/audit-logs' => ['Nhật ký', 'journal-text'],
        ] : []);
    }
    // Chữ cái đầu của tên gọi (từ cuối trong họ tên tiếng Việt) cho avatar.
    $initial = '';
    if ($signed_in) {
        $words = preg_split('/\s+/u', trim((string) $user->full_name), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $initial = mb_strtoupper(mb_substr((string) (end($words) ?: '?'), 0, 1));
    }
@endphp
<html lang="vi" class="cb-admin-root" data-bs-theme="light">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>@yield('title', 'Cinema Booking')</title>
    @include('layouts.partials.assets')
    <link href="/assets/css/admin.css" rel="stylesheet">
    <script src="/assets/js/theme.js" data-attr="data-bs-theme" data-key="cb-admin-theme" data-default="system"></script>
</head>
<body class="cb-admin">
    {{-- Phần bọc mới được cố định: Bootstrap chỉ tự đóng offcanvas khi qua breakpoint nếu chính nó không `fixed`. --}}
    <div class="cb-sidebar-column">
    <div class="offcanvas-lg offcanvas-start cb-sidebar" tabindex="-1" id="admin-sidebar" aria-labelledby="admin-sidebar-title">
        <div class="offcanvas-header">
            <p class="offcanvas-title cb-sidebar-brand" id="admin-sidebar-title">Cinema Booking</p>
            <button type="button" class="btn-close" data-bs-dismiss="offcanvas"
                    data-bs-target="#admin-sidebar" aria-label="Đóng menu"></button>
        </div>
        <nav class="offcanvas-body" aria-label="Menu quản trị">
            <p class="cb-sidebar-brand d-none d-lg-flex" aria-hidden="true"><span class="cb-sidebar-mark"></span>Cinema Booking</p>
            @foreach ($menu as $group => $links)
                @if ($group !== '')
                    <p class="cb-sidebar-group">{{ $group }}</p>
                @endif
                <ul class="nav flex-column">
                    @foreach ($links as $href => [$label, $icon])
                        <li class="nav-item"><i class="bi bi-{{ $icon }}" aria-hidden="true"></i><a class="nav-link{{ $current_section === $href ? ' active' : '' }}"@if ($current_section === $href) aria-current="page"@endif href="{{ $href }}">{{ $label }}</a></li>
                    @endforeach
                </ul>
            @endforeach
        </nav>
    </div>
    </div>

    <div class="cb-admin-main">
        <header class="cb-topbar">
            <button class="btn btn-outline-secondary btn-sm d-lg-none" type="button" data-bs-toggle="offcanvas"
                    data-bs-target="#admin-sidebar" aria-controls="admin-sidebar">
                <i class="bi bi-list" aria-hidden="true"></i><span class="visually-hidden">Mở menu</span>
            </button>
            <span class="cb-topbar-title">@yield('title', 'Cinema Booking')</span>
            @if (!empty($admin_nav))
                <form class="cb-topbar-search" role="search" action="/admin/bookings" method="get">
                    <label class="visually-hidden" for="admin-search">Tìm đơn vé</label>
                    <i class="bi bi-search" aria-hidden="true"></i>
                    <input class="form-control form-control-sm" id="admin-search" name="q" type="search"
                           maxlength="254" autocomplete="off" placeholder="Tìm đơn theo mã hoặc email">
                </form>
            @endif
            <button class="cb-theme-toggle ms-auto" type="button" data-theme-toggle
                    aria-label="Đổi giao diện sáng/tối">
                <i class="bi bi-moon" aria-hidden="true"></i><i class="bi bi-sun" aria-hidden="true"></i>
            </button>
            @if ($signed_in)
                <div class="dropdown">
                    <button class="cb-avatar-button" type="button" data-bs-toggle="dropdown" aria-expanded="false"
                            aria-label="Tài khoản của {{ $user->full_name }}">
                        <span class="cb-avatar" aria-hidden="true">{{ $initial }}</span>
                        <span class="cb-avatar-name">{{ $user->full_name }}</span>
                        <i class="bi bi-chevron-down" aria-hidden="true"></i>
                    </button>
                    <ul class="dropdown-menu dropdown-menu-end">
                        <li><a class="dropdown-item" href="/">Xem trang khách</a></li>
                        <li><a class="dropdown-item" href="/account/bookings">Vé của tôi</a></li>
                        <li><hr class="dropdown-divider"></li>
                        <li><a class="dropdown-item" href="/logout" data-bs-toggle="modal" data-bs-target="#logout-modal">Đăng xuất</a></li>
                    </ul>
                </div>
            @endif
        </header>
        <main class="cb-admin-content" id="admin-content">
            @yield('content')
        </main>
    </div>
    @if ($signed_in)
    @include('layouts.partials.logout-modal')
    @endif
    @include('layouts.partials.scripts')
    <script src="/assets/js/admin-ui.js" defer></script>
</body>
</html>
