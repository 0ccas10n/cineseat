<?php

declare(strict_types=1);

namespace App\Services\Demo;

use App\Jobs\SendBookingConfirmedMail;
use App\Services\BookingService;
use App\Services\Crypto\TokenVault;
use App\Services\HoldService;
use App\Services\Payment\ApplyOutcome;
use App\Services\Payment\PaymentGatewayRegistry;
use App\Services\Payment\PaymentService;
use Illuminate\Database\Connection;
use RuntimeException;
use Throwable;

/**
 * Kịch bản demo chạy qua service thật và cổng thanh toán giả (không ghi thẳng bảng đơn, thanh toán, vé):
 * 1. Khách A: đơn đã thanh toán, hai ghế và một combo, có vé và thư xác nhận.
 * 2. Khách B: đơn đã thanh toán ba ghế, mail xác nhận chuyển sang `failed_jobs` để thử lại ở trang admin.
 * 3. Khách A: hủy đơn đang chờ thanh toán rồi cổng báo thu tiền muộn → review và yêu cầu hoàn tiền.
 * Mỗi kịch bản gắn với một suất cố định; đã có đơn của khách đó ở suất ấy thì bỏ qua nên chạy lại không nhân đôi.
 */
final class DemoScenarioRunner
{
    public const PAID = 'paid';
    public const FAILED_MAIL = 'failed_mail';
    public const LATE_CAPTURE = 'late_capture';
    /** Tiền tố kết quả của kịch bản không hoàn tất được; lệnh trả mã lỗi. */
    public const INCOMPLETE = 'incomplete';

    public function __construct(
        private readonly Connection $db,
        private readonly TokenVault $vault,
        private readonly string $environment,
        /** @var array<string,mixed> */
        private readonly array $fakeConfig
    ) {
    }

    /**
     * @return array<string,string> kết quả theo kịch bản: created, skipped hoặc lý do không tạo được
     * @throws RuntimeException khi chưa có dữ liệu demo
     */
    public function run(): array
    {
        $showtimes = $this->db->table('showtimes')->join('rooms', 'rooms.id', '=', 'showtimes.room_id')
            ->join('cinemas', 'cinemas.id', '=', 'rooms.cinema_id')->where('cinemas.code', 'DEMO-Q1')
            ->where('rooms.code', 'P1')->where('showtimes.status', 'open')
            // Đang trong cửa sổ bán và còn đủ giờ cho hold, đơn và lượt thanh toán (cần tối thiểu 120 giây).
            ->where('showtimes.sales_open_at', '<=', $this->db->raw('UTC_TIMESTAMP(6)'))
            ->where('showtimes.sales_close_at', '>', $this->db->raw('UTC_TIMESTAMP(6) + INTERVAL 1 HOUR'))
            ->orderBy('showtimes.starts_at')->limit(3)->pluck('showtimes.id')->map(fn ($v) => (int) $v)->all();
        $users = $this->db->table('users')->whereIn('email', ['khach.a@demo.test', 'khach.b@demo.test'])
            ->pluck('id', 'email');
        $combo = $this->db->table('concessions')->where('sku', 'DEMO-COMBO')->value('id');
        if (count($showtimes) < 3 || count($users) < 2 || $combo === null) {
            throw new RuntimeException('Chưa có dữ liệu demo. Chạy cinema:demo-seed trước.');
        }
        $a = (int) $users['khach.a@demo.test'];
        $b = (int) $users['khach.b@demo.test'];

        return [
            self::PAID => $this->once($this->hasBooking($a, 'confirmed'), fn () => $this->paid($a, $showtimes[0], 2, (int) $combo)),
            self::FAILED_MAIL => $this->once($this->hasFailedMail($b), fn () => $this->failedMail($b, $showtimes[1])),
            self::LATE_CAPTURE => $this->once($this->hasBooking($a, 'cancelled', true), fn () => $this->lateCapture($a, $showtimes[2])),
        ];
    }

    /** Kịch bản đã xong khi kết quả cuối của nó đã có; đơn dở dang không được tính, để lần chạy sau làm tiếp. */
    private function once(bool $done, callable $scenario): string
    {
        return $done ? 'skipped' : $scenario();
    }

    /** Khách có đơn ở trạng thái đó trên suất của rạp demo (`withRefund`: và đã có yêu cầu hoàn tiền). */
    private function hasBooking(int $userId, string $status, bool $withRefund = false): bool
    {
        $query = $this->db->table('bookings as b')->join('showtimes as s', 's.id', '=', 'b.showtime_id')
            ->join('rooms as r', 'r.id', '=', 's.room_id')->join('cinemas as c', 'c.id', '=', 'r.cinema_id')
            ->where('c.code', 'like', 'DEMO-%')->where(['b.user_id' => $userId, 'b.status' => $status]);
        if ($withRefund) {
            $query->whereExists(fn ($q) => $q->selectRaw('1')->from('payment_transactions as p')
                ->join('refunds as f', 'f.transaction_id', '=', 'p.id')->whereColumn('p.booking_id', 'b.id'));
        }

        return $query->exists();
    }

    /** @return array{code:string,paymentCode:string,session:int} */
    private function pendingBooking(int $userId, int $showtimeId, int $seatCount, ?int $comboId, int $firstSeat): array
    {
        // Chỉ lấy ghế còn trống của suất, để lượt chạy lại sau một lần dở dang không đụng ghế đã bán. `firstSeat` chỉ
        // là điểm bắt đầu ưu tiên; thiếu ghế sau điểm đó thì lấy ghế trống đầu tiên.
        $available = $this->db->table('showtime_seats as ss')->join('seats', 'seats.id', '=', 'ss.seat_id')
            ->where(['ss.showtime_id' => $showtimeId, 'ss.status' => 'available'])
            ->orderBy('seats.row_index')->orderBy('seats.col_index')
            ->pluck('seats.id')->map(fn ($v) => (int) $v)->all();
        $seatIds = array_slice($available, min($firstSeat, max(0, count($available) - $seatCount)), $seatCount);
        if (count($seatIds) !== $seatCount) {
            throw new RuntimeException("Suất {$showtimeId} chỉ còn " . count($available) . " ghế trống, cần {$seatCount}.");
        }
        $sessionId = $this->inertSession($userId);
        $hold = (new HoldService($this->db))->create($sessionId, $showtimeId, $seatIds);
        $concessions = $comboId === null ? [] : [['concession_id' => $comboId, 'quantity' => 1]];
        $booking = (new BookingService($this->db))->createFromHold($sessionId, $userId, $hold['publicCode'], [], $concessions);
        $started = $this->payments()->startAttempt($booking['code'], 'fake', $userId, $sessionId);

        return ['code' => $booking['code'], 'paymentCode' => $started['paymentCode'], 'session' => $sessionId];
    }

    private function paid(int $userId, int $showtimeId, int $seatCount, ?int $comboId, int $firstSeat = 40): string
    {
        $pending = $this->pendingBooking($userId, $showtimeId, $seatCount, $comboId, $firstSeat);
        $outcome = $this->capture($pending['paymentCode']);
        if ($outcome->outcome !== ApplyOutcome::CONFIRMED) {
            throw new RuntimeException("Kịch bản paid: cổng giả không xác nhận được ({$outcome->outcome}).");
        }

        return 'created ' . $pending['code'];
    }

    private function failedMail(int $userId, int $showtimeId): string
    {
        $created = $this->paid($userId, $showtimeId, 3, null, 44);
        $code = substr($created, strlen('created '));
        $bookingId = (int) $this->db->table('bookings')->where('public_code', $code)->value('id');

        return $this->failMail($bookingId) ? $created : self::INCOMPLETE . " {$code}: worker đã gửi thư trước khi kịp chuyển"
            . ' sang failed_jobs; dừng worker rồi chạy lại lệnh';
    }

    /** Khách có đơn demo đã xác nhận mà thư xác nhận nằm trong `failed_jobs`. */
    private function hasFailedMail(int $userId): bool
    {
        $ids = $this->db->table('bookings as b')->join('showtimes as s', 's.id', '=', 'b.showtime_id')
            ->join('rooms as r', 'r.id', '=', 's.room_id')->join('cinemas as c', 'c.id', '=', 'r.cinema_id')
            ->where('c.code', 'like', 'DEMO-%')->where(['b.user_id' => $userId, 'b.status' => 'confirmed'])
            ->pluck('b.id')->map(fn ($v) => (int) $v)->all();
        foreach ($this->db->table('failed_jobs')->get(['payload']) as $row) {
            if (in_array($this->bookingIdOf((string) $row->payload), $ids, true)) {
                return true;
            }
        }

        return false;
    }

    private function lateCapture(int $userId, int $showtimeId): string
    {
        $pending = $this->pendingBooking($userId, $showtimeId, 1, null, 50);
        (new BookingService($this->db))->cancelPending($userId, $pending['session'], $pending['code']);
        $outcome = $this->capture($pending['paymentCode']);
        if ($outcome->outcome !== ApplyOutcome::LATE_CAPTURE || $outcome->reviewId === null || $outcome->refundId === null) {
            throw new RuntimeException("Kịch bản late_capture: kết quả không như dự kiến ({$outcome->outcome}).");
        }

        return 'created ' . $pending['code'];
    }

    /** Đi đúng đường của trang thanh toán giả: ký payload, xác minh chữ ký bằng gateway, rồi mới áp kết quả. */
    private function capture(string $paymentCode): ApplyOutcome
    {
        $attempt = $this->db->table('payment_transactions')->where('public_code', $paymentCode)
            ->first(['merchant_ref', 'amount_vnd']);
        $registry = $this->registry();
        $fields = $registry->fakeNotificationFields((string) $attempt->merchant_ref, (int) $attempt->amount_vnd, 'success');
        $raw = http_build_query($fields);
        $verified = $registry->forProvider('fake')->verifyNotification([], $fields, $raw);

        return $this->payments()->applyVerified('fake', $verified, $raw, 'ipn');
    }

    /** Chuyển job thư xác nhận của đơn từ `jobs` sang `failed_jobs`; false nếu worker đã lấy job trước. */
    private function failMail(int $bookingId): bool
    {
        return $this->db->transaction(function () use ($bookingId): bool {
            $rows = $this->db->table('jobs')->whereNull('reserved_at')->orderByDesc('id')->limit(50)
                ->lockForUpdate()->get(['id', 'queue', 'payload']);
            foreach ($rows as $row) {
                if ($this->bookingIdOf((string) $row->payload) !== $bookingId) {
                    continue;
                }
                $this->db->table('failed_jobs')->insert([
                    'uuid' => (string) json_decode((string) $row->payload, true)['uuid'],
                    'connection' => 'database',
                    'queue' => (string) $row->queue,
                    'payload' => (string) $row->payload,
                    'exception' => 'App\\Exceptions\\BookingMailFailed: smtp_unavailable (kịch bản demo)',
                ]);
                $this->db->table('jobs')->where('id', $row->id)->delete();

                return true;
            }

            return false;
        });
    }

    private function bookingIdOf(string $payload): ?int
    {
        $command = json_decode($payload, true)['data']['command'] ?? null;
        try {
            $job = is_string($command) ? @unserialize($command, ['allowed_classes' => [SendBookingConfirmedMail::class]]) : null;
        } catch (Throwable) {
            return null;
        }

        return $job instanceof SendBookingConfirmedMail ? ((array) $job)['bookingId'] ?? null : null;
    }

    private function registry(): PaymentGatewayRegistry
    {
        return PaymentGatewayRegistry::fromConfig(['enabled_providers' => ['fake'], 'fake' => $this->fakeConfig], $this->environment);
    }

    private function payments(): PaymentService
    {
        return new PaymentService($this->db, $this->registry(), $this->vault);
    }

    /**
     * Dịch vụ giữ ghế và đơn gắn quyền sở hữu với một dòng `user_sessions`. Dòng này bị thu hồi ngay nên không dùng
     * được làm phiên đăng nhập; đơn vẫn truy cập được qua `user_id` khi khách đăng nhập.
     */
    private function inertSession(int $userId): int
    {
        return (int) $this->db->table('user_sessions')->insertGetId([
            'sid_hash' => random_bytes(32),
            'user_id' => $userId,
            'expires_at' => $this->db->raw('UTC_TIMESTAMP(6) + INTERVAL 1 HOUR'),
            'revoked_at' => $this->db->raw('UTC_TIMESTAMP(6)'),
            'created_at' => $this->db->raw('UTC_TIMESTAMP(6)'),
            'updated_at' => $this->db->raw('UTC_TIMESTAMP(6)'),
        ]);
    }
}
