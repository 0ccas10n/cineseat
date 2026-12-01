<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Jobs\SendBookingConfirmedMail;
use App\Services\Crypto\TokenVault;
use PDO;

/** Đọc và dọn job email xác nhận trong `jobs`/`failed_jobs` cho test — KHÔNG phải code production. */
final class BookingMailJobs
{
    /** @return list<array{row:array<string,mixed>,job:SendBookingConfirmedMail}> theo id tăng dần */
    public static function of(PDO $pdo, int $bookingId, string $table = 'jobs'): array
    {
        $found = [];
        foreach ($pdo->query("SELECT * FROM {$table} ORDER BY id")->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $job = self::command((string) $row['payload']);
            if ($job !== null && $job->bookingId === $bookingId) {
                $found[] = ['row' => $row, 'job' => $job];
            }
        }

        return $found;
    }

    public static function command(string $payload): ?SendBookingConfirmedMail
    {
        $command = json_decode($payload, true)['data']['command'] ?? null;
        if (!is_string($command)) {
            return null;
        }
        $job = unserialize($command, ['allowed_classes' => [SendBookingConfirmedMail::class]]);

        return $job instanceof SendBookingConfirmedMail ? $job : null;
    }

    /** @return array<string,mixed> nội dung đã giải mã của job */
    public static function data(TokenVault $vault, SendBookingConfirmedMail $job): array
    {
        return json_decode(
            $vault->decrypt((string) base64_decode($job->payload, true), $job->keyId),
            true,
            512,
            JSON_THROW_ON_ERROR
        );
    }

    /** @param list<int> $bookingIds chỉ xóa job của đúng các đơn test sở hữu */
    public static function delete(PDO $pdo, array $bookingIds): void
    {
        foreach ($bookingIds as $bookingId) {
            foreach (self::of($pdo, $bookingId) as $found) {
                $pdo->prepare('DELETE FROM jobs WHERE id = ?')->execute([$found['row']['id']]);
            }
            foreach (self::of($pdo, $bookingId, 'failed_jobs') as $found) {
                $pdo->prepare('DELETE FROM failed_jobs WHERE uuid = ?')->execute([$found['row']['uuid']]);
            }
        }
    }
}
