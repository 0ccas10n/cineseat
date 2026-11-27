<?php

declare(strict_types=1);

namespace App\Services\Mail;

use App\Services\Crypto\TokenVault;
use Throwable;

/** Móc vào vòng đời `queue:work` cho hàng đợi email: kiểm cấu hình lúc khởi động và ghi heartbeat. */
final class MailWorker
{
    /** Cấu hình sai thì thoát 2 trước khi lấy job, để job không mất lượt thử. */
    public function starting(): void
    {
        try {
            app(TokenVault::class);
            MailSettings::transport((array) config('cinema.mail'), (string) config('cinema.app.app_env'));
        } catch (Throwable) {
            // Thông báo chung: lỗi gốc có thể chứa DSN hoặc khóa.
            fwrite(STDERR, "[worker] cấu hình mail/keys không hợp lệ\n");
            exit(2);
        }
    }

    /**
     * Chạy trước mỗi lần lấy job. Không trả giá trị: `false` sẽ làm worker tạm dừng. Ghi heartbeat lỗi thì thoát
     * 1 để restart policy dựng lại, như worker outbox cũ.
     */
    public function looping(): void
    {
        $path = getenv('CINEMA_WORKER_HEARTBEAT');
        if (!is_string($path) || $path === '') {
            return;
        }
        // `touch` một thư mục vẫn thành công nhưng healthcheck cần file thường.
        if ((file_exists($path) && !is_file($path)) || !@touch($path)) {
            fwrite(STDERR, "[worker] không ghi được heartbeat
");
            exit(1);
        }
    }
}
