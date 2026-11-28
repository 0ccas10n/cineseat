<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Services\Auth\Permissions;
use App\Http\Middleware\AdminExactPath;
use App\Http\Middleware\AdminGate;
use Closure;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;

/**
 * Route chỉ tồn tại trong test, đi qua đúng chuỗi middleware của route quản trị/staff thật
 * (bootstrap/app.php). `$probeRan` cho biết request có lọt qua guard hay không.
 */
trait GuardProbeRoute
{
    private bool $probeRan = false;

    /**
     * @param list<string> $methods rỗng = không đăng ký probe, chỉ đổi bảng quyền
     * @param array<string,mixed>|null $permissions thay `config/cinema/permissions.php` cho request này
     * @return Closure(Application):void
     */
    private function guardProbe(string $path, array $methods, ?array $permissions = null): Closure
    {
        $this->probeRan = false;

        return function (Application $app) use ($path, $methods, $permissions): void {
            if ($permissions !== null) {
                $app->instance(Permissions::class, new Permissions($permissions));
            }
            if ($methods === []) {
                return;
            }
            $app['router']->middleware(['web', AdminExactPath::class, AdminGate::class])
                ->withoutMiddleware(PreventRequestForgery::class)
                ->match($methods, $path, function () {
                    $this->probeRan = true;

                    return response('{"ok":true,"probe":true}', 200, [
                        'Content-Type' => 'application/json; charset=utf-8',
                    ]);
                });
        };
    }
}
