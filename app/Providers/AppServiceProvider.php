<?php

declare(strict_types=1);

namespace App\Providers;

use App\Core\Database;
use App\Console\Commands\GuardedDumpCommand;
use App\Console\Commands\GuardedMigrateCommand;
use App\Database\AppendLegacyMigrationRows;
use App\Database\UtcMySqlConnection;
use App\Services\Payment\PaymentGatewayRegistry;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Database\Connection;
use Illuminate\Database\Console\DumpCommand;
use Illuminate\Database\Console\Migrations\MigrateCommand;
use Illuminate\Database\Events\SchemaDumped;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;

// Nơi đăng ký dịch vụ riêng của ứng dụng khi chuyển sang Laravel.
class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // Laravel không đổi múi giờ khi định dạng binding ngày giờ cho MySQL.
        Connection::resolverFor(
            'mysql',
            static fn ($pdo, $database, $prefix, $config) => new UtcMySqlConnection($pdo, $database, $prefix, $config),
        );

        // Route cũ lấy Database qua container để test chuyển đổi bind PDO của mình.
        $this->app->bind(Database::class, static fn () => new Database());

        // Test thanh toán thay registry (cổng giả) bằng instance trong container.
        $this->app->bind(PaymentGatewayRegistry::class, static fn () => PaymentGatewayRegistry::fromConfig(
            (array) config('cinema.app.payment'),
            (string) config('cinema.app.app_env', 'development')
        ));

        $this->app->extend(
            MigrateCommand::class,
            static fn ($command, $app) => new GuardedMigrateCommand($app['migrator'], $app[Dispatcher::class]),
        );
        $this->app->extend(DumpCommand::class, static fn () => new GuardedDumpCommand());

        // Discovery và provider của Laravel cùng dùng một instance cho mỗi tên lệnh.
        $this->app->alias(MigrateCommand::class, GuardedMigrateCommand::class);
        $this->app->alias(DumpCommand::class, GuardedDumpCommand::class);
    }

    public function boot(): void
    {
        Event::listen(SchemaDumped::class, [AppendLegacyMigrationRows::class, 'handle']);

        DB::prohibitDestructiveCommands(
            !(getenv('CINEMA_VERIFY_STACK') === '1' && getenv('CINEMA_DESTRUCTIVE_DB_OK') === '1'),
        );
    }
}
