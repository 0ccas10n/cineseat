<?php

declare(strict_types=1);

namespace App\Contracts\Payment;

use InvalidArgumentException;

/** Kết quả tạo giao dịch; `rawSafe` chỉ chứa field an toàn để log (không chữ ký/secret). */
final readonly class CreateResult
{
    public const ACCEPTED = 'accepted';
    public const REJECTED = 'rejected';
    public const UNKNOWN = 'unknown';

    /**
     * @param array<string,mixed> $rawSafe
     * @param array{bin:string,accountNumber:string,accountName:string,amount:int,description:string,qrCode:string}|null $transfer
     *        thông tin chuyển khoản để web tự hiện QR; null khi cổng không có hoặc dữ liệu không đúng mẫu
     */
    public function __construct(
        public string $redirectUrl,
        public ?string $gatewayTransactionId,
        public array $rawSafe,
        public string $outcome,
        public ?array $transfer = null
    ) {
        if (!in_array($outcome, [self::ACCEPTED, self::REJECTED, self::UNKNOWN], true)) {
            throw new InvalidArgumentException("outcome không hợp lệ: {$outcome}");
        }
    }
}
