<?php

declare(strict_types=1);

use App\Controllers\AccountBookingController;
use App\Controllers\AdminMovieController;
use App\Controllers\AdminMoviePageController;
use App\Controllers\AdminRoomController;
use App\Controllers\AdminRoomPageController;
use App\Controllers\AdminShowtimeController;
use App\Controllers\AdminShowtimePageController;
use App\Controllers\AuthController;
use App\Controllers\BookingController;
use App\Controllers\CheckoutController;
use App\Controllers\ConcessionController;
use App\Controllers\GuestBookingController;
use App\Controllers\HealthController;
use App\Controllers\HoldController;
use App\Controllers\HomeController;
use App\Controllers\PaymentController;
use App\Controllers\ShowtimeController;
use App\Controllers\StaffCheckinController;
use App\Core\AppContext;
use App\Core\Request;
use App\Core\Response;
use App\Core\Router;
use App\Core\View;
use App\Middleware\RoleMiddleware;
use App\Legacy\Models\Booking;
use App\Legacy\Models\BookingAccessToken;
use App\Legacy\Models\HealthModel;
use App\Legacy\Models\Concession;
use App\Legacy\Models\Movie;
use App\Legacy\Models\Room;
use App\Legacy\Models\Seat;
use App\Legacy\Models\Showtime;
use App\Legacy\Models\ShowtimeSeat;
use App\Services\AdminMovieService;
use App\Services\AdminRoomService;
use App\Services\BookingService;
use App\Services\HoldService;
use App\Services\IdempotencyService;
use App\Services\Payment\PaymentGatewayRegistry;
use App\Services\Payment\PaymentReadService;
use App\Services\Payment\PaymentService;
use App\Services\Crypto\TokenVault;
use App\Services\ShowtimeCanceller;
use App\Services\ShowtimeCreator;
use App\Services\ShowtimePublisher;
use App\Services\ShowtimeUpdater;
use App\Services\Ticket\BookingTicketReadService;
use App\Services\Ticket\TicketCheckinService;
use App\Services\Ticket\TicketQrRenderer;

/**
 * routes/legacy.php — khai báo route cho web.
 *
 * Trả về closure nhận Router + AppContext, đăng ký route + handler 404/405
 * + `before` hook (CSRF → rate limit).
 * Front controller (public/index.php) require file này rồi gọi closure.
 *
 * Lưu ý bảo mật (theo AGENTS.md mục 3.1 + docs/architecture.md mục 3):
 * - Không truyền dữ liệu user vào class/method để instantiate tùy ý.
 * - Controller được tạo với View + Database đã cấu hình sẵn.
 *
 * Phạm vi session:
 * - Trang public chỉ đọc session khi có cookie để hiển thị menu. /health không load session.
 * - Route Identity và API quản trị chạy session chain riêng, không chạy trùng.
 */
return static function (Router $router, AppContext $context): void {
$view = new View();
$database = $context->database();
    $paymentRegistry = PaymentGatewayRegistry::fromConfig($context->paymentConfig(), $context->appEnv());
    $paymentControllerFactory = static fn(): PaymentController => new PaymentController(
        $context,
        new PaymentReadService($database, $paymentRegistry),
        new IdempotencyService($database),
        $paymentRegistry,
        $view,
        static fn(): PaymentService => new PaymentService($database, $paymentRegistry, TokenVault::fromKeySpec($context->appKeys()))
    );

    $router->post('/api/bookings/pay', static fn(Request $r): Response => $paymentControllerFactory()->pay($r));
    $router->get('/api/bookings/payment-status', static fn(Request $r): Response => $paymentControllerFactory()->status($r));
    $router->get('/payments/return', static fn(Request $r): Response => $paymentControllerFactory()->returned($r));
    if ($context->appEnv() !== 'production' && $paymentRegistry->isEnabled('fake')) {
        $router->get('/payments/fake/pay', static fn(Request $r): Response => $paymentControllerFactory()->fakePay($r));
        $router->post('/api/payments/fake/ipn', static fn(Request $r): Response => $paymentControllerFactory()->fakeIpn($r));
    }

    $homeControllerFactory = static fn(): HomeController => new HomeController(
        $view,
        new Movie($database)
    );
    $healthControllerFactory = static fn(): HealthController => new HealthController(
        $view,
        new HealthModel($database)
    );
    $authControllerFactory = static fn(): AuthController => new AuthController($context, $view);
    $showtimeControllerFactory = static fn(): ShowtimeController => new ShowtimeController(
        $view,
        new Showtime($database),
        new ShowtimeSeat($database)
    );
    $adminShowtimeControllerFactory = static fn(): AdminShowtimeController => new AdminShowtimeController(
        new ShowtimeCreator($database),
        new ShowtimePublisher($database),
        new Showtime($database),
        new ShowtimeCanceller($database),
        new ShowtimeUpdater($database)
    );
    $adminMovieControllerFactory = static fn(): AdminMovieController => new AdminMovieController(
        new Movie($database),
        new AdminMovieService($database)
    );
    $adminMoviePageControllerFactory = static fn(): AdminMoviePageController => new AdminMoviePageController(
        $view,
        $context
    );
    $adminRoomControllerFactory = static fn(): AdminRoomController => new AdminRoomController(
        new Room($database),
        new AdminRoomService($database),
        new Seat($database)
    );
    $adminRoomPageControllerFactory = static fn(): AdminRoomPageController => new AdminRoomPageController(
        $view,
        $context,
        new Room($database)
    );
    $holdControllerFactory = static fn(): HoldController => new HoldController(
        $context,
        new HoldService($database),
        new IdempotencyService($database)
    );
    $bookingControllerFactory = static fn(): BookingController => new BookingController(
        $context,
        new BookingService($database),
        new IdempotencyService($database)
    );
    $concessionControllerFactory = static fn(): ConcessionController => new ConcessionController(
        new Concession($database)
    );
    $checkoutControllerFactory = static fn(): CheckoutController => new CheckoutController(
        $view,
        new Showtime($database),
        $paymentRegistry
    );
    // Múi giờ hiển thị lấy thẳng từ config, không phụ thuộc entrypoint đã gọi date_default_timezone_set().
    $displayTimezone = (string) ((require dirname(__DIR__) . '/config/cinema/app.php')['timezone'] ?? 'UTC');
    $isAccountPath = static fn (string $path): bool => $path === '/account' || str_starts_with($path, '/account/');
    $accountBookingControllerFactory = static fn (): AccountBookingController => new AccountBookingController(
        $context,
        $view,
        new Booking($database),
        static fn (): BookingTicketReadService => new BookingTicketReadService(
            $database,
            TokenVault::fromKeySpec($context->appKeys()),
            new TicketQrRenderer(),
            $displayTimezone
        )
    );
    $router->get(
        '/account/bookings',
        static fn (Request $request): Response => $accountBookingControllerFactory()->index($request, $displayTimezone)
    );
    $router->get(
        '/account/bookings/show',
        static fn (Request $request): Response => $accountBookingControllerFactory()->show($request)
    );
    $guestBookingControllerFactory = static fn (): GuestBookingController => new GuestBookingController(
        $context,
        $view,
        new Booking($database),
        new BookingAccessToken($database),
        static fn (): BookingTicketReadService => new BookingTicketReadService(
            $database,
            TokenVault::fromKeySpec($context->appKeys()),
            new TicketQrRenderer(),
            $displayTimezone
        )
    );
    $router->get(
        '/bookings/view',
        static fn (Request $request): Response => $guestBookingControllerFactory()->page($request)
    );
    $router->post(
        '/api/bookings/view',
        static fn (Request $request): Response => $guestBookingControllerFactory()->view($request)
    );
    $staffCheckinControllerFactory = static fn (): StaffCheckinController => new StaffCheckinController(
        $context,
        $view,
        static fn (): TicketCheckinService => new TicketCheckinService($database, $displayTimezone)
    );
    $router->get(
        '/staff/checkin',
        static fn (Request $request): Response => $staffCheckinControllerFactory()->page($request)
    );
    $router->post(
        '/api/staff/checkins',
        static fn (Request $request): Response => $staffCheckinControllerFactory()->checkIn($request)
    );
    $adminShowtimePageControllerFactory = static fn(): AdminShowtimePageController => new AdminShowtimePageController(
        $view,
        $displayTimezone,
        $context,
        new Movie($database),
        new Room($database)
    );

    /**
     * Route Identity — giữ nguyên session chain cho các form public.
     *
     * @var list<string> $identityPaths
     */
    $identityPaths = ['/login', '/register', '/logout'];

    $assignNav = static function () use ($context, $view): void {
        $row = $context->currentSessionRow();
        $view->assign('nav_authenticated', $row !== null && $row['user_id'] !== null);
    };
    $isHtmlRead = static fn (Request $request): bool => in_array($request->getMethod(), ['GET', 'HEAD'], true)
        && $request->getPath() !== '/health'
        && !str_starts_with($request->getPath(), '/api/');

    $router->before(static function (Request $request) use (
        $context,
        $view,
        $assignNav,
        $isHtmlRead,
        $identityPaths,
        $isAccountPath,
        $accountBookingControllerFactory,
        $guestBookingControllerFactory,
        $adminShowtimePageControllerFactory,
        $holdControllerFactory,
        $bookingControllerFactory
    ): ?Response {
        // Guard quản trị chạy đúng một lần và không rơi xuống chuỗi Identity.
        $path = $request->getPath();
        if ($path === '/api/admin' || str_starts_with($path, '/api/admin/')) {
            return (new RoleMiddleware($context))->handle($request);
        }

        // Trang quản trị: cùng chuỗi kiểm tra, phản hồi chặn là HTML. `/administrator`, `/admin-x` không khớp.
        if ($path === '/admin' || str_starts_with($path, '/admin/')) {
            $code = (new RoleMiddleware($context))->authorize($request);
            if ($code === null) {
                // Chỉ trang admin đã qua guard mới hiện menu quản trị trong layout.
                $view->assign('admin_nav', true);
                if ($isHtmlRead($request)) {
                    $assignNav();
                }
                return null;
            }
            if ($code === RoleMiddleware::FORBIDDEN && $isHtmlRead($request)) {
                $assignNav();
            }
            return $adminShowtimePageControllerFactory()->guardFailure($code);
        }

        // Vùng staff (F1b): cùng chuỗi kiểm tra permission; `/staffing`, `/api/staff-x` không khớp.
        if ($path === '/api/staff' || str_starts_with($path, '/api/staff/')) {
            $failure = (new RoleMiddleware($context))->handle($request);
            return $path === '/api/staff/checkins' ? $failure?->withHeader('Cache-Control', 'no-store') : $failure;
        }
        if ($path === '/staff' || str_starts_with($path, '/staff/')) {
            $code = (new RoleMiddleware($context))->authorize($request);
            if (($code === null || $code === RoleMiddleware::FORBIDDEN) && $isHtmlRead($request)) {
                $assignNav();
            }
            if ($code === null) {
                // shortcut: ngoài vùng /staff thì staff vào bằng bookmark, thêm menu staff toàn cục khi có thêm trang staff.
                $view->assign('staff_nav', true);
            }
            return $code === null ? null : $adminShowtimePageControllerFactory()->guardFailure($code);
        }

        // API giữ ghế: load → refresh session; POST cần session (401) + CSRF (403) và chỉ
        // tạo hold mới tính rate limit. GET không tạo session ở đây (controller quyết theo `start`).
        if ($path === '/api/holds' || str_starts_with($path, '/api/holds/')) {
            $session = $context->loadSession($request);
            if ($session !== null && !$context->refreshSession()) {
                $session = null;
            }
            if ($request->getMethod() !== 'POST') {
                return null;
            }
            if ($session === null) {
                return $holdControllerFactory()->error(401, 'no_session');
            }
            $token = $request->getPost($context->csrf->fieldName())
                ?? $request->getHeader($context->csrf->headerName());
            if (!$context->csrf->validateToken((int) $session['id'], is_scalar($token) ? (string) $token : null)) {
                return $holdControllerFactory()->error(403, 'invalid_csrf');
            }
            if ($path === '/api/holds') {
                $limited = $context->rateLimit->handle($request, 'hold', $session);
                return $limited?->withHeader('Content-Type', 'application/json; charset=utf-8');
            }
            return null;
        }

        // GET chỉ load; pay hoãn refresh đến sau validation/crypto để request bị từ chối không ghi.
        if (in_array($path, ['/api/bookings/pay', '/api/bookings/payment-status', '/payments/return', '/payments/fake/pay'], true)) {
            try {
                $context->loadSession($request);
            } catch (PDOException $e) {
                error_log('[payments] session storage failure: ' . \App\Core\ExceptionSummary::of($e));
                if ($path === '/payments/return' || $path === '/payments/fake/pay') {
                    $headers = ['Content-Type' => 'text/html; charset=utf-8', 'Cache-Control' => 'no-store'];
                    if ($path === '/payments/fake/pay') {
                        $headers['Referrer-Policy'] = 'no-referrer';
                    }
                    return new Response(503, $headers, $view->setLayout('')->render('health/unavailable', [
                        'page_title' => '503 — Service Unavailable',
                    ]));
                }
                return new Response(503, ['Content-Type' => 'application/json; charset=utf-8', 'Cache-Control' => 'no-store'], '{"ok":false}');
            }
            if ($isHtmlRead($request)) {
                $assignNav();
            }
            return null;
        }
        if ($path === '/bookings/view' && $request->getMethod() === 'GET') {
            try {
                if ($context->loadSession($request) !== null) {
                    $context->refreshSession();
                }
            } catch (PDOException $failure) {
                error_log('[bookings.view] unavailable: ' . $failure::class);
                return $guestBookingControllerFactory()->unavailablePage();
            }
            $assignNav();
            return null;
        }

        // API đặt vé dùng session/CSRF riêng để không rơi xuống chuỗi Identity hay tính rate limit hold.
        if ($path === '/api/bookings' || str_starts_with($path, '/api/bookings/')) {
            $session = $context->loadSession($request);
            if ($session !== null && !$context->refreshSession()) {
                $session = null;
            }
            if ($request->getMethod() !== 'POST') {
                return null;
            }
            if ($session === null) {
                return $bookingControllerFactory()->error(401, 'no_session');
            }
            $token = $request->getPost($context->csrf->fieldName())
                ?? $request->getHeader($context->csrf->headerName());
            if (!$context->csrf->validateToken((int) $session['id'], is_scalar($token) ? (string) $token : null)) {
                return $bookingControllerFactory()->error(403, 'invalid_csrf');
            }
            return null;
        }

        if ($isAccountPath($path)) {
            $code = (new RoleMiddleware($context))->authenticate($request);
            if ($code === null && $isHtmlRead($request)) {
                $assignNav();
            }
            return match ($code) {
                null => null,
                RoleMiddleware::UNAUTHENTICATED => Response::redirect('/login')->withHeader('Cache-Control', 'no-store'),
                default => $accountBookingControllerFactory()->unavailable(),
            };
        }

        if (!in_array($path, $identityPaths, true)) {
            if ($isHtmlRead($request)) {
                $context->loadSession($request);
                $assignNav();
            }
            return null;
        }

        // ① Load session (CHỈ SELECT). Lỗi storage nổi lên entrypoint → 503.
        $session = $context->loadSession($request);

        // ② Refresh idle expiry (UPDATE). Chỉ route Identity mới tới đây.
        if ($session !== null && !$context->refreshSession()) {
            // Session vừa mất đủ điều kiện (revoke / idle hết / absolute hết /
            // stale writer). Bỏ row khỏi context, KHÔNG dùng tiếp row cũ.
            $session = null;
        }

        if ($request->getMethod() !== 'POST') {
            // GET: controller tự tạo guest khi cần token CSRF.
            if ($isHtmlRead($request)) {
                $assignNav();
            }
            return null;
        }

        // ③ CSRF — POST không có session hợp lệ → 403. KHÔNG tạo guest:
        // attacker gửi POST không cookie sẽ tự tạo session vô hạn, và token
        // vừa cấp sẽ thuộc session do chính attacker quyết.
        if ($session === null) {
            return Response::forbidden('CSRF token không hợp lệ.');
        }

        $token = $request->getInput($context->csrf->fieldName())
            ?? $request->getHeader($context->csrf->headerName());
        if (!$context->csrf->validateToken(
            (int) $session['id'],
            is_scalar($token) ? (string) $token : null
        )) {
            return Response::forbidden('CSRF token không hợp lệ.');
        }

        // ④ Rate limit — chỉ login/register. Chạy SAU CSRF (rẻ hơn, và
        // request forged không được tiêu quota của người khác).
        $action = match ($request->getPath()) {
            '/login' => 'login',
            '/register' => 'register',
            default => null,
        };
        if ($action !== null) {
            return $context->rateLimit->handle($request, $action, $context->currentSessionRow());
        }

        return null;
    });

    $router->get('/', static fn(Request $request): Response => $homeControllerFactory()->index($request));

    // GET /movies?slug=... — trang chi tiết phim + lịch chiếu (Task 4.2).
    // Exact-match: `/movies` KHÔNG phải prefix của route khác, nên slug đi qua
    // query string. Route public chỉ đọc session cho menu.
    $router->get('/movies', static fn(Request $request): Response => $homeControllerFactory()->detail($request));

    // GET /showtimes/seats?showtime_id=N — sơ đồ ghế (Task 4.3 phần consumer).
    // Exact-match + query string; route public chỉ đọc session cho menu.
    $router->get('/showtimes/seats', static fn(Request $request): Response => $showtimeControllerFactory()->seatsPage($request));

    // GET /api/showtime-seats?showtime_id=N — trạng thái ghế JSON cho AJAX.
    // Cùng bộ kiểm như trang: id sai → JSON 400, suất không bán → 404.
    $router->get('/api/showtime-seats', static fn(Request $request): Response => $showtimeControllerFactory()->seatsApi($request));

    // GET /checkout?showtime_id=N — khung trang thanh toán (Task 8.3).
    // Route public chỉ đọc session cho menu; checkout.js tải dữ liệu động qua API.
    $router->get('/checkout', static fn(Request $request): Response => $checkoutControllerFactory()->index($request));

    // API giữ ghế (Task 4.3 bước 6); session/CSRF/rate limit ở before-hook `/api/holds`.
    $router->get('/api/holds/current', static fn(Request $request): Response => $holdControllerFactory()->current($request));
    $router->post('/api/holds', static fn(Request $request): Response => $holdControllerFactory()->create($request));
    $router->post('/api/holds/replace', static fn(Request $request): Response => $holdControllerFactory()->replace($request));
    $router->post('/api/holds/release', static fn(Request $request): Response => $holdControllerFactory()->release($request));

    $router->get('/api/bookings/current', static fn(Request $request): Response => $bookingControllerFactory()->current($request));
    $router->post('/api/bookings', static fn(Request $request): Response => $bookingControllerFactory()->create($request));
    $router->post('/api/bookings/cancel', static fn(Request $request): Response => $bookingControllerFactory()->cancel($request));

    // GET /api/concessions — danh mục đồ ăn công khai (M1b); không rơi vào nhánh before-hook `/api/bookings`.
    $router->get('/api/concessions', static fn(Request $request): Response => $concessionControllerFactory()->list($request));

    // GET /health: Router → HealthController → HealthModel → View.
    // Model thực hiện SELECT NOW(); controller và view không truy vấn DB.
    $router->get('/health', static function (Request $request) use ($healthControllerFactory): Response {
        return $healthControllerFactory()->check($request);
    });

    $router->get('/login', static fn(Request $request): Response => $authControllerFactory()->loginForm($request));
    $router->post('/login', static fn(Request $request): Response => $authControllerFactory()->loginSubmit($request));
    $router->get('/register', static fn(Request $request): Response => $authControllerFactory()->registerForm($request));
    $router->post('/register', static fn(Request $request): Response => $authControllerFactory()->registerSubmit($request));
    $router->get('/logout', static fn(Request $request): Response => $authControllerFactory()->logoutForm($request));
    $router->post('/logout', static fn(Request $request): Response => $authControllerFactory()->logoutSubmit($request));

    // Trang quản trị suất chiếu; guard `/admin` đã kiểm admin trước handler. Mọi thao tác ghi đi qua API JSON.
    $router->get(
        '/admin/showtimes',
        static fn(Request $request): Response => $adminShowtimePageControllerFactory()->index($request)
    );
    $router->get(
        '/admin/showtimes/detail',
        static fn(Request $request): Response => $adminShowtimePageControllerFactory()->detail($request)
    );
    $router->get(
        '/admin/showtimes/create',
        static fn(Request $request): Response => $adminShowtimePageControllerFactory()->create($request)
    );

    // Danh sách quản trị; GET chỉ cần admin guard, không yêu cầu CSRF.
    $router->get(
        '/api/admin/showtimes',
        static fn(Request $request): Response => $adminShowtimeControllerFactory()->index($request)
    );

    // Chi tiết quản trị; GET chỉ cần admin guard, không yêu cầu CSRF.
    $router->get(
        '/api/admin/showtimes/detail',
        static fn(Request $request): Response => $adminShowtimeControllerFactory()->detail($request)
    );

    // Tạo draft; guard `/api/admin/` đã xác thực admin + CSRF trước handler.
    $router->post(
        '/api/admin/showtimes',
        static fn(Request $request): Response => $adminShowtimeControllerFactory()->create($request)
    );

    // Publish draft; dùng cùng admin/CSRF guard, Publisher tự quản lý transaction.
    $router->post(
        '/api/admin/showtimes/publish',
        static fn(Request $request): Response => $adminShowtimeControllerFactory()->publish($request)
    );

    // Sửa lịch suất draft; dùng cùng admin/CSRF guard, Updater tự quản lý transaction.
    $router->post(
        '/api/admin/showtimes/update',
        static fn(Request $request): Response => $adminShowtimeControllerFactory()->update($request)
    );

    // Hủy suất; dùng cùng admin/CSRF guard như publish.
    $router->post(
        '/api/admin/showtimes/cancel',
        static fn(Request $request): Response => $adminShowtimeControllerFactory()->cancel($request)
    );

    // Danh sách phim quản trị (mọi status); GET chỉ cần admin guard, không yêu cầu CSRF.
    $router->get(
        '/api/admin/movies',
        static fn(Request $request): Response => $adminMovieControllerFactory()->index($request)
    );

    // Chi tiết phim quản trị (mọi status); GET chỉ cần admin guard.
    $router->get(
        '/api/admin/movies/detail',
        static fn(Request $request): Response => $adminMovieControllerFactory()->detail($request)
    );

    // Tạo / sửa / lưu trữ phim; guard `/api/admin/` đã xác thực admin + CSRF, service sở hữu transaction.
    $router->post(
        '/api/admin/movies',
        static fn(Request $request): Response => $adminMovieControllerFactory()->create($request)
    );
    $router->post(
        '/api/admin/movies/update',
        static fn(Request $request): Response => $adminMovieControllerFactory()->update($request)
    );
    $router->post(
        '/api/admin/movies/archive',
        static fn(Request $request): Response => $adminMovieControllerFactory()->archive($request)
    );

    // Trang quản trị phim; mọi dữ liệu và thao tác ghi đi qua API JSON ở trên.
    $router->get(
        '/admin/movies',
        static fn(Request $request): Response => $adminMoviePageControllerFactory()->index($request)
    );

    // Danh sách / chi tiết phòng quản trị (mọi trạng thái); GET chỉ cần admin guard.
    $router->get(
        '/api/admin/rooms',
        static fn(Request $request): Response => $adminRoomControllerFactory()->index($request)
    );
    $router->get(
        '/api/admin/rooms/detail',
        static fn(Request $request): Response => $adminRoomControllerFactory()->detail($request)
    );
    // Sơ đồ ghế của phòng (Task 5.3 batch 2); chỉ đọc.
    $router->get(
        '/api/admin/rooms/seats',
        static fn(Request $request): Response => $adminRoomControllerFactory()->seatMap($request)
    );

    // Tạo phòng kèm lưới ghế / sửa tên-mã; guard `/api/admin/` đã xác thực admin + CSRF, service sở hữu transaction.
    $router->post(
        '/api/admin/rooms',
        static fn(Request $request): Response => $adminRoomControllerFactory()->create($request)
    );
    $router->post(
        '/api/admin/rooms/update',
        static fn(Request $request): Response => $adminRoomControllerFactory()->update($request)
    );
    // Đổi loại / khóa / mở ghế theo lô (Task 5.3 batch 2); không chạm showtime_seats đã publish.
    $router->post(
        '/api/admin/rooms/seats/update',
        static fn(Request $request): Response => $adminRoomControllerFactory()->updateSeats($request)
    );

    // Trang quản trị phòng; mọi dữ liệu phòng và thao tác ghi đi qua API JSON ở trên.
    $router->get(
        '/admin/rooms',
        static fn(Request $request): Response => $adminRoomPageControllerFactory()->index($request)
    );

    $isApiPath = static fn (string $path): bool => $path === '/api' || str_starts_with($path, '/api/');
    $apiError = static function (int $status, string $error, array $headers = []): Response {
        return new Response(
            $status,
            [
                'Content-Type' => 'application/json; charset=utf-8',
                'Cache-Control' => 'no-store',
            ] + $headers,
            json_encode(['ok' => false, 'error' => $error], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)
        );
    };

    $router->setNotFoundHandler(
        static function (Request $request) use (
            $isAccountPath,
            $accountBookingControllerFactory,
            $isApiPath,
            $apiError,
            $homeControllerFactory,
            $isHtmlRead,
            $view
        ): Response|string {
            if ($isAccountPath($request->getPath())) {
                return $accountBookingControllerFactory()->notFound();
            }
            if ($isApiPath($request->getPath())) {
                return $apiError(404, 'not_found');
            }
            http_response_code(404);
            if ($isHtmlRead($request)) {
                return $view->setLayout('main')->render('errors/404', [
                    'page_title' => '404 — Không tìm thấy trang',
                ]);
            }
            return $homeControllerFactory()->notFound($request);
        }
    );

    $router->setMethodNotAllowedHandler(
        static function (Request $request, array $allowed) use (
            $isAccountPath,
            $isApiPath,
            $apiError,
            $homeControllerFactory,
            $isHtmlRead,
            $view
        ): Response|string {
            if ($isAccountPath($request->getPath())) {
                return Response::methodNotAllowed(
                    $homeControllerFactory()->methodNotAllowed($request, $allowed),
                    $allowed,
                    ['Content-Type' => 'text/html; charset=utf-8', 'Cache-Control' => 'no-store']
                );
            }
            if ($isApiPath($request->getPath())) {
                return $apiError(405, 'method_not_allowed', ['Allow' => implode(', ', $allowed)]);
            }
            http_response_code(405);
            header('Allow: ' . implode(', ', $allowed));
            if ($isHtmlRead($request)) {
                return $view->setLayout('main')->render('errors/405', [
                    'page_title' => '405 — Phương thức không được phép',
                    'method' => $request->getMethod(),
                    'path' => $request->getPath(),
                    'allow' => $allowed,
                ]);
            }
            return $homeControllerFactory()->methodNotAllowed($request, $allowed);
        }
    );
};
