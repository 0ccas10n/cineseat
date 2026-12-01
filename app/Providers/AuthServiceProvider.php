<?php

declare(strict_types=1);

namespace App\Providers;

use App\Services\Auth\Permissions;
use App\Models\User;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;

// RBAC qua Gate: mỗi permission trong config/cinema/permissions.php là một Gate cùng tên.
class AuthServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(
            Permissions::class,
            static fn ($app): Permissions => new Permissions((array) $app['config']->get('cinema.permissions')),
        );
    }

    public function boot(): void
    {
        // Dựng ngay khi boot: config sai ném InvalidArgumentException, không thành "cho qua".
        $this->app->make(Permissions::class);

        foreach ((array) config('cinema.permissions.permissions') as $permission) {
            // Tham số User không nullable ⇒ guest bị từ chối. Role tra mỗi lần hỏi, không cache.
            Gate::define(
                $permission,
                fn (User $user): bool => $this->app->make(Permissions::class)->allows(
                    $user->roles()->pluck('code')->all(),
                    $permission,
                ),
            );
        }
    }
}
