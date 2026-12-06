<?php

declare(strict_types=1);

use App\Http\Controllers\Auth\GoogleLoginController;
use App\Http\Controllers\Auth\LoginController;
use App\Http\Controllers\UnmatchedController;
use App\Http\Middleware\AccountGate;
use App\Http\Middleware\AdminGate;
use App\Http\Middleware\AuthRateLimit;
use App\Http\Middleware\EnforceAuthAbsoluteLifetime;
use App\Http\Middleware\EnsureVisitor;
use App\Http\Middleware\ExactPath;
use App\Http\Middleware\HideGatewayReturnQuery;
use App\Http\Middleware\SecurityHeaders;
use App\Http\Middleware\SetLocale;
use App\Http\Middleware\ValidateVisitorSession;
use App\Http\Middleware\VisitorApiGate;
use App\Http\Responses\AdminResponses;
use App\Http\Responses\UnavailableResponse;
use App\Services\Auth\AccountLockedException;
use App\Services\Auth\AlreadyAuthenticatedException;
use App\Services\Auth\AuthException;
use App\Services\Auth\EmailTakenException;
use App\Services\Auth\GoogleOAuthClient;
use App\Services\Auth\InvalidCredentialsException;
use App\Services\Auth\ServiceUnavailableException;
use App\Services\Auth\ValidationException;
use App\Support\ExceptionSummary;
use Illuminate\Contracts\Auth\Middleware\AuthenticatesRequests;
use Illuminate\Encryption\MissingAppKeyException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Foundation\Http\Middleware\ConvertEmptyStringsToNull;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Foundation\Http\Middleware\TrimStrings;
use Illuminate\Http\Middleware\HandleCors;
use Illuminate\Http\Middleware\TrustProxies;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Routing\Router;
use Illuminate\Session\TokenMismatchException;
use Illuminate\Support\Facades\Route;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\HttpKernel\Exception\MethodNotAllowedHttpException;

$app = Application::configure(basePath: dirname(__DIR__))
    // Giữ provider của repo khi Laravel chọn thư mục bootstrap thay thế.
    // shortcut: khi có .laravel/, make:provider chỉ đăng ký vào .laravel/providers.php (nếu file đó tồn tại, không thì bỏ qua) nên app không nạp, xem lại khi repo hỗ trợ .laravel/.
    ->withProviders(require __DIR__ . '/providers.php', withBootstrapProviders: false)
    ->withRouting(
        // Tách chuỗi: ConfigPathTest chặn literal đường dẫn route cũ; đây là file route Laravel.
        web: __DIR__ . '/../routes/' . 'web.php',
        commands: __DIR__ . '/../routes/console.php',
        then: static function (): void {
            // API công khai không thuộc nhóm `web`.
            Route::middleware([])->group(base_path('routes/public.php'));

            // Quản trị và staff: CSRF do AdminGate kiểm theo thứ tự đăng nhập → quyền → token.
            foreach (['routes/admin.php', 'routes/staff.php'] as $guarded) {
                Route::middleware(['web', ExactPath::class, AdminGate::class])
                    ->withoutMiddleware(PreventRequestForgery::class)
                    ->group(base_path($guarded));
            }

            // Vé của tôi: AccountGate đưa người chưa đăng nhập về /login.
            Route::middleware(['web', ExactPath::class, AccountGate::class])
                ->withoutMiddleware(PreventRequestForgery::class)
                ->group(base_path('routes/account.php'));

            // Giữ ghế/đặt vé: VisitorApiGate kiểm phiên → CSRF → rate limit.
            Route::middleware(['web', ExactPath::class, VisitorApiGate::class])
                ->withoutMiddleware(PreventRequestForgery::class)
                ->group(base_path('routes/booking.php'));

            // Thanh toán: IPN ngoài nhóm `web`; route trình duyệt tự kiểm phiên và CSRF trong controller.
            Route::middleware([])->group(base_path('routes/payment-ipn.php'));
            Route::middleware(['web', ExactPath::class])
                ->withoutMiddleware(PreventRequestForgery::class)
                ->group(base_path('routes/payment.php'));

            // Nạp cuối cùng: mọi request không khớp route nào.
            Route::middleware([])->group(base_path('routes/fallback.php'));
        }
    )
    ->withMiddleware(static function (Middleware $middleware): void {
        $middleware->alias(['visitor' => EnsureVisitor::class, 'auth.throttle' => AuthRateLimit::class]);
        // Toàn cục, ngoài cùng: trang lỗi, 413/503 của middleware toàn cục khác, IPN và route ngoài nhóm `web`
        // cũng có header.
        $middleware->prepend(SecurityHeaders::class);
        // Toàn cục nên trang lỗi và route ngoài nhóm `web` cũng theo ngôn ngữ đã chọn; SecurityHeaders vẫn đứng đầu.
        $middleware->append(SetLocale::class);
        $middleware->encryptCookies(except: [SetLocale::COOKIE]);
        $middleware->appendToGroup('web', [EnforceAuthAbsoluteLifetime::class, ValidateVisitorSession::class]);
        // Đứng đầu nhóm: tham số cổng bị bỏ trước khi mở phiên hay middleware khác có thể ném lỗi.
        $middleware->prependToGroup('web', HideGatewayReturnQuery::class);
        $middleware->prependToPriorityList(AuthenticatesRequests::class, EnforceAuthAbsoluteLifetime::class);
        $middleware->prependToPriorityList(EnforceAuthAbsoluteLifetime::class, PreventRequestForgery::class);
        // Đăng ký sau hai dòng trên nên nằm ngay trước Authenticate: hết hạn tuyệt đối được xử lý trước visitor.
        $middleware->prependToPriorityList(AuthenticatesRequests::class, ValidateVisitorSession::class);
        $middleware->appendToPriorityList(SubstituteBindings::class, AuthRateLimit::class);
        $middleware->remove([
            TrimStrings::class,
            ConvertEmptyStringsToNull::class,
            HandleCors::class,
            TrustProxies::class,
        ]);
    })
    ->withExceptions(static function (Exceptions $exceptions): void {
        $exceptions->dontReport(MissingAppKeyException::class);
        $exceptions->render(static function (MissingAppKeyException $error, Request $request) {
            // Kernel::terminate() dựng lại middleware của route đã lỗi, kể cả EncryptCookies.
            $request->setRouteResolver(static fn () => null);

            $message = config('app.env') === 'production'
                ? 'Lỗi cấu hình ứng dụng.'
                : 'Ứng dụng chưa được cấu hình khóa mã hóa (APP_KEY).';

            return response($message, 500, ['Content-Type' => 'text/plain; charset=utf-8']);
        });

        // Fallback nhận mọi method router biết, nên chỉ method lạ (`PROPFIND`…) tới đây. Chưa qua guard nào:
        // không phát `Allow` như mặc định của framework.
        $exceptions->render(static fn (MethodNotAllowedHttpException $error, Request $request) => in_array(
            $request->getMethod(),
            Router::$verbs,
            true
        ) ? null : response('', 405));

        $isLaravelRoute = static fn (Request $request): bool => $request->route() !== null
            && $request->route()->getControllerClass() !== UnmatchedController::class;

        $exceptions->render(static function (HttpException $error, Request $request) use ($isLaravelRoute) {
            // Handler bọc TokenMismatchException vào HttpException trước khi gọi renderer.
            if ($error->getStatusCode() === 419 && $error->getPrevious() instanceof TokenMismatchException
                && $isLaravelRoute($request)
            ) {
                return response('CSRF token không hợp lệ.', 403);
            }
        });

        // QueryException kế thừa PDOException và có thể chứa SQL lẫn giá trị bind.
        $exceptions->report(static function (PDOException|ServiceUnavailableException $error): void {
            error_log('[http] storage failure: ' . ExceptionSummary::of($error));
        })->stop();
        // UnmatchedController tự bắt lỗi storage; lỗi tới đây là của middleware (StartSession, visitor) ở mọi route.
        $exceptions->render(static function (PDOException|ServiceUnavailableException $error, Request $request) {
            // API M7: lỗi lưu phiên xảy ra sau khi handler đã ghi, nên lệnh ghi phải báo chưa rõ kết quả.
            if (AdminGate::isStrictApi(ExactPath::rawPath($request))) {
                $code = $request->isMethod('POST') ? 'commit_unknown' : 'service_unavailable';

                return AdminResponses::jsonError(503, $code)->header('Cache-Control', 'no-store');
            }

            return response(UnavailableResponse::HTML, 503, [
                'Content-Type' => 'text/html; charset=utf-8',
                'Cache-Control' => 'no-store',
                'Referrer-Policy' => 'no-referrer',
            ]);
        });

        $exceptions->render(static function (AuthException $error, Request $request) {
            $view = match ($request->route()?->getName()) {
                'identity.login.submit' => 'auth.login',
                'identity.register.submit' => 'auth.register',
                default => null,
            };
            $message = match (true) {
                $error instanceof ValidationException => $error->getMessage(),
                $error instanceof EmailTakenException => 'Email đã được sử dụng.',
                $error instanceof InvalidCredentialsException => 'Email hoặc mật khẩu không đúng.',
                $error instanceof AccountLockedException => 'Tài khoản đã bị khoá.',
                $error instanceof AlreadyAuthenticatedException => 'Bạn đã đăng nhập.',
                default => null,
            };
            if ($view === null || $message === null) {
                return null;
            }

            // Ô bị lỗi để form đăng ký gắn thông báo vào đúng ô. Lỗi đăng nhập (thiếu dữ liệu, sai mật khẩu,
            // tài khoản khóa) là lỗi chung của form nên để null.
            $data = ['error' => __($message), 'error_field' => match (true) {
                $error instanceof ValidationException && $view === 'auth.register' => $error->field(),
                $error instanceof EmailTakenException => 'email',
                default => null,
            }];
            foreach (['email', 'full_name', 'phone'] as $field) {
                $value = $request->post($field);
                $data[$field] = is_scalar($value) ? (string) $value : '';
            }
            $data['return_to'] = LoginController::safeReturnPath($request->post('return_to')) ?? '';
            $data['google_url'] = GoogleLoginController::startUrl(
                app(GoogleOAuthClient::class),
                $view === 'auth.login' ? $data['return_to'] : '',
            );

            return response()->view($view, $data, $error->statusCode());
        });
    })
    ->create();

// Không nhận _method/X-HTTP-Method-Override: method thật quyết định route, guard và 405.
\Symfony\Component\HttpFoundation\Request::setAllowedHttpMethodOverride([]);

// Dùng tên file không tồn tại để Laravel chỉ nhận biến môi trường do Compose truyền vào.
return $app->loadEnvironmentFrom('.laravel-dotenv-disabled');
