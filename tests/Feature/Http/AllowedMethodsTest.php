<?php

declare(strict_types=1);

namespace App\Tests\Feature\Http;

use App\Http\Routing\AllowedMethods;
use App\Tests\TestCase;
use Illuminate\Support\Facades\Route;

/** Bảng `Allow` viết tay phải khớp route đã đăng ký, trừ route đăng nhập (cố ý trả 404 khi sai method). */
final class AllowedMethodsTest extends TestCase
{
    private const NOT_LISTED = ['/login', '/register', '/logout'];

    public function test_allowed_methods_match_registered_routes(): void
    {
        config(['cinema.app.app_env' => 'test', 'cinema.app.payment.enabled_providers' => ['fake', 'vnpay', 'payos']]);

        $registered = [];
        foreach (Route::getRoutes() as $route) {
            $path = '/' . ltrim($route->uri(), '/');
            if ($route->isFallback || in_array($path, self::NOT_LISTED, true)) {
                continue;
            }
            // Laravel tự thêm `HEAD` cho mọi route `GET`.
            $registered[$path] = [...($registered[$path] ?? []), ...array_diff($route->methods(), ['HEAD'])];
        }

        $this->assertGreaterThan(40, count($registered));
        foreach ($registered as $path => $methods) {
            $this->assertSame($methods, AllowedMethods::for($path), $path);
        }
        $table = (new \ReflectionClass(AllowedMethods::class))->getConstants();
        $listed = array_keys($table['ROUTES'] + $table['FAKE_GATEWAY_ROUTES'] + $table['VNPAY_ROUTES']);
        $this->assertSame([], array_values(array_diff($listed, array_keys($registered))), 'Bảng có path thừa.');
    }

    public function test_auth_routes_and_unknown_paths_are_not_listed(): void
    {
        foreach ([...self::NOT_LISTED, '/nope', '/health/'] as $path) {
            $this->assertSame([], AllowedMethods::for($path), $path);
        }
    }

    public function test_vnpay_ipn_path_needs_enabled_non_production(): void
    {
        foreach ([['test', ['vnpay'], true], ['test', ['fake'], false], ['production', ['vnpay'], false]] as [$env, $on, $listed]) {
            config(['cinema.app.app_env' => $env, 'cinema.app.payment.enabled_providers' => $on]);

            $this->assertSame($listed ? ['GET'] : [], AllowedMethods::for('/api/payments/vnpay/ipn'), "$env " . implode(',', $on));
        }
    }

    public function test_payos_webhook_path_needs_enabled_and_allowed(): void
    {
        $cases = [
            ['test', ['payos'], '', true], ['test', ['fake'], '', false], ['production', ['payos'], '', false],
            ['production', ['payos'], '1', true], ['production', [], '1', false],
        ];
        foreach ($cases as [$env, $on, $allow, $listed]) {
            config([
                'cinema.app.app_env' => $env,
                'cinema.app.payment.enabled_providers' => $on,
                'cinema.app.payment.payos.allow_production' => $allow,
            ]);

            $this->assertSame(
                $listed ? ['POST'] : [],
                AllowedMethods::for('/api/payments/payos/webhook'),
                "$env " . implode(',', $on) . " allow=$allow"
            );
        }
    }

    public function test_fake_gateway_paths_need_enabled_non_production(): void
    {
        $paths = ['/payments/fake/pay' => ['GET'], '/api/payments/fake/ipn' => ['POST']];
        foreach ([['test', ['fake'], true], ['test', [], false], ['production', ['fake'], false]] as [$env, $on, $listed]) {
            config(['cinema.app.app_env' => $env, 'cinema.app.payment.enabled_providers' => $on]);

            foreach ($paths as $path => $methods) {
                $this->assertSame($listed ? $methods : [], AllowedMethods::for($path), "$env $path");
            }
        }
    }
}
