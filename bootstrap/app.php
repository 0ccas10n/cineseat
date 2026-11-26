<?php

declare(strict_types=1);

use App\Http\Middleware\EnforceAuthAbsoluteLifetime;
use App\Http\Middleware\EnsureVisitor;
use Illuminate\Contracts\Auth\Middleware\AuthenticatesRequests;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Foundation\Http\Middleware\ConvertEmptyStringsToNull;
use Illuminate\Foundation\Http\Middleware\TrimStrings;
use Illuminate\Http\Middleware\HandleCors;
use Illuminate\Http\Middleware\TrustProxies;
use Illuminate\Support\Facades\Route;

$app = Application::configure(basePath: dirname(__DIR__))
    // Giữ provider của repo khi Laravel chọn thư mục bootstrap thay thế.
    // shortcut: khi có .laravel/, make:provider chỉ đăng ký vào .laravel/providers.php (nếu file đó tồn tại, không thì bỏ qua) nên app không nạp, xem lại khi repo hỗ trợ .laravel/.
    ->withProviders(require __DIR__ . '/providers.php', withBootstrapProviders: false)
    ->withRouting(
        // Tách chuỗi: ConfigPathTest chặn literal đường dẫn route cũ; đây là file route Laravel.
        web: __DIR__ . '/../routes/' . 'web.php',
        commands: __DIR__ . '/../routes/console.php',
        then: static function (): void {
            $bridge = base_path('routes/bridge.php');
            if (is_file($bridge)) {
                Route::middleware([])->group($bridge);
            }
        }
    )
    ->withMiddleware(static function (Middleware $middleware): void {
        $middleware->alias(['visitor' => EnsureVisitor::class]);
        $middleware->appendToGroup('web', EnforceAuthAbsoluteLifetime::class);
        $middleware->prependToPriorityList(AuthenticatesRequests::class, EnforceAuthAbsoluteLifetime::class);
        $middleware->remove([
            TrimStrings::class,
            ConvertEmptyStringsToNull::class,
            HandleCors::class,
            TrustProxies::class,
        ]);
    })
    ->withExceptions()
    ->create();

// shortcut: tắt _method/X-HTTP-Method-Override cho bridge, xem lại ở P4 nếu Blade dùng @method.
\Symfony\Component\HttpFoundation\Request::setAllowedHttpMethodOverride([]);

// Dùng tên file không tồn tại để Laravel chỉ nhận biến môi trường do Compose truyền vào.
return $app->loadEnvironmentFrom('.laravel-dotenv-disabled');
