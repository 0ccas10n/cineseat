<?php

declare(strict_types=1);

namespace App\Contracts;

use App\Contracts\Payment\CreateResult;
use App\Contracts\Payment\GatewayAckResponse;
use App\Contracts\Payment\InvalidSignature;
use App\Contracts\Payment\NotificationOutcome;
use App\Contracts\Payment\PaymentQuery;
use App\Contracts\Payment\PaymentRequest;
use App\Contracts\Payment\QueryResult;
use App\Contracts\Payment\VerifiedNotification;

/**
 * Hợp đồng chung cho mọi cổng thanh toán (fake ở M2a, VNPay/MoMo ở M3/M4).
 *
 * Adapter KHÔNG đọc/ghi DB và không mở transaction: chỉ dựng request, kiểm chữ ký, nói
 * chuyện với provider. Mọi trạng thái `payment_transactions` do `PaymentService` sở hữu;
 * mọi lời gọi adapter phải nằm NGOÀI transaction DB.
 */
interface PaymentGateway
{
    public function provider(): string;

    /** Mã merchant ghi vào `payment_transactions.merchant_account_code` trước khi gọi tạo. */
    public function merchantAccountCode(): string;

    /** Phiên bản giao thức ghi vào `payment_transactions.protocol_version`. */
    public function protocolVersion(): string;

    public function createPayment(PaymentRequest $request): CreateResult;

    /**
     * @param array<string,mixed> $query
     * @param array<string,mixed> $body
     * @throws InvalidSignature trước khi tin bất kỳ field nào nếu chữ ký sai/thiếu
     */
    public function verifyNotification(array $query, array $body, string $rawBody): VerifiedNotification;

    public function query(PaymentQuery $query): QueryResult;

    public function acknowledge(NotificationOutcome $outcome): GatewayAckResponse;
}
