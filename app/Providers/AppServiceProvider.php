<?php

declare(strict_types=1);

namespace App\Providers;

use App\Console\Commands\GuardedDumpCommand;
use App\Console\Commands\GuardedMigrateCommand;
use App\Database\AppendLegacyMigrationRows;
use App\Database\UtcMySqlConnection;
use App\Queue\DurableDatabaseConnector;
use App\Services\Auth\GoogleOAuthClient;
use App\Services\Crypto\TokenVault;
use App\Services\Mail\MailSettings;
use App\Services\Mail\MailWorker;
use App\Services\Outbox\BookingConfirmedEmail;
use App\Services\Payment\PaymentGatewayRegistry;
use App\Services\Tmdb\TmdbClient;
use App\Services\Tmdb\TmdbImageConfig;
use App\Services\Tmdb\TmdbMovieReader;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Database\Connection;
use Illuminate\Database\Console\DumpCommand;
use Illuminate\Database\Console\Migrations\MigrateCommand;
use Illuminate\Database\Events\SchemaDumped;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Queue\Events\Looping;
use Illuminate\Queue\Events\WorkerStarting;
use Illuminate\Queue\QueueManager;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\ServiceProvider;
use Symfony\Component\Mailer\Transport\TransportInterface;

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

        // Test thanh toán thay registry (cổng giả) bằng instance trong container.
        $this->app->bind(PaymentGatewayRegistry::class, static fn ($app) => PaymentGatewayRegistry::fromConfig(
            (array) config('cinema.app.payment'),
            (string) config('cinema.app.app_env', 'development'),
            [],
            $app->make(HttpFactory::class)
        ));

        // Đăng nhập Google; test thay `HttpFactory` bằng bản giả như TMDB.
        $this->app->bind(GoogleOAuthClient::class, static fn ($app) => new GoogleOAuthClient(
            $app->make(HttpFactory::class),
            (array) config('cinema.google')
        ));

        // Test nhập phim thay `HttpFactory` bằng bản giả trong container.
        $this->app->bind(TmdbClient::class, static fn ($app) => new TmdbClient(
            (string) config('cinema.tmdb.read_token'),
            $app->make(HttpFactory::class)
        ));
        $this->app->bind(TmdbImageConfig::class, static fn ($app) => new TmdbImageConfig(
            $app->make(TmdbClient::class),
            $app['cache']->store(),
            (int) config('cinema.tmdb.poster_min_width'),
            (int) config('cinema.tmdb.backdrop_min_width')
        ));
        $this->app->bind(TmdbMovieReader::class, static fn ($app) => new TmdbMovieReader(
            $app->make(TmdbClient::class),
            $app->make(TmdbImageConfig::class),
            $app['cache']->store(),
            (string) config('cinema.tmdb.language'),
            (string) config('cinema.tmdb.fallback_language')
        ));

        // Đọc khóa lúc dựng, để cấu hình sai chỉ làm hỏng chỗ thật sự cần giải mã.
        $this->app->bind(TokenVault::class, static fn () => TokenVault::fromKeySpec((string) config('cinema.app.app_keys')));
        $this->app->bind(BookingConfirmedEmail::class, static fn ($app) => new BookingConfirmedEmail(
            $app['db']->connection(),
            (string) config('cinema.app.app_url'),
            (string) config('cinema.app.app_name'),
            (string) config('cinema.app.timezone')
        ));

        // Driver `database` của worker: không làm mất job khi giữ job hoặc ghi `failed_jobs` lỗi.
        $this->callAfterResolving('queue', function (QueueManager $queue): void {
            $queue->addConnector('database', fn () => new DurableDatabaseConnector($this->app['db']));
        });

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

        // `queue:work` (service worker): kiểm cấu hình trước khi lấy job và ghi heartbeat cho healthcheck.
        Event::listen(WorkerStarting::class, [MailWorker::class, 'starting']);
        Event::listen(Looping::class, [MailWorker::class, 'looping']);

        // Mailer duy nhất (config/mail.php): transport SMTP qua cổng kiểm cấu hình.
        Mail::extend('cinema', static fn (): TransportInterface => MailSettings::transport(
            (array) config('cinema.mail'),
            (string) config('cinema.app.app_env')
        ));

        DB::prohibitDestructiveCommands(
            !(getenv('CINEMA_VERIFY_STACK') === '1' && getenv('CINEMA_DESTRUCTIVE_DB_OK') === '1'),
        );
    }
}
