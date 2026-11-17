<?php

declare(strict_types=1);

namespace App\Services\Payment;

use App\Contracts\Payment\CreateResult;
use App\Contracts\Payment\GatewayAckResponse;
use App\Contracts\Payment\InvalidSignature;
use App\Contracts\Payment\NotificationOutcome;
use App\Contracts\Payment\PaymentQuery;
use App\Contracts\Payment\PaymentRequest;
use App\Contracts\Payment\QueryResult;
use App\Contracts\Payment\VerifiedNotification;
use App\Contracts\PaymentGateway;

/**
 * Cổng giả chỉ cho dev/test/demo (Q7) — ký HMAC-SHA256 trong tiến trình, không nhận tiền.
 * Production không bao giờ tạo instance này (PaymentGatewayRegistry + PaymentService chặn).
 *
 * Trang `/payments/fake/pay` mà `redirectUrl` trỏ tới chưa có route ở M2a (thêm cùng IPN ở
 * batch sau); URL vẫn là hợp đồng ổn định để PaymentService lưu ciphertext.
 */
final class FakeGateway implements PaymentGateway
{
    private const RESULTS = ['success' => VerifiedNotification::CAPTURED, 'fail' => VerifiedNotification::FAILED];

    public function __construct(
        private readonly string $secret,
        private readonly string $merchantAccountCode = 'FAKE',
        private readonly string $protocolVersion = 'fake-v1'
    ) {
    }

    public function provider(): string
    {
        return 'fake';
    }

    public function merchantAccountCode(): string
    {
        return $this->merchantAccountCode;
    }

    public function protocolVersion(): string
    {
        return $this->protocolVersion;
    }

    public function createPayment(PaymentRequest $request): CreateResult
    {
        $signature = hash_hmac('sha256', "{$request->merchantRef}|{$request->amountVnd}", $this->secret);
        $url = '/payments/fake/pay?' . http_build_query(
            ['code' => $request->merchantRef, 'amount' => $request->amountVnd, 'sig' => $signature],
            '',
            '&',
            PHP_QUERY_RFC3986
        );

        return new CreateResult(
            $url,
            null,
            ['merchant_ref' => $request->merchantRef, 'amount_vnd' => $request->amountVnd],
            CreateResult::ACCEPTED
        );
    }

    /**
     * Xác minh link giả lập mà không trả signature/secret ra caller.
     * @param array<string,mixed> $query
     * @return array{merchantRef:string,amountVnd:int}
     */
    public function verifyPaymentLink(array $query): array
    {
        $ref = $query['code'] ?? null;
        $amount = $query['amount'] ?? null;
        $signature = $query['sig'] ?? null;
        if (
            count($query) !== 3 || !is_string($ref) || $ref === '' || !is_string($amount) || !is_string($signature)
            || !hash_equals(hash_hmac('sha256', $ref . '|' . $amount, $this->secret), $signature)
            || preg_match('/\A[1-9][0-9]{0,15}\z/D', $amount) !== 1
        ) {
            throw new InvalidSignature('Link thanh toán fake không hợp lệ.');
        }
        return ['merchantRef' => $ref, 'amountVnd' => (int) $amount];
    }

    /** Payload giả lập do server ký, không nhận secret từ trình duyệt. */
    public function notificationFields(string $merchantRef, int $amountVnd, string $result): array
    {
        if ($merchantRef === '' || $amountVnd < 1 || $amountVnd > 9999999999999999 || !isset(self::RESULTS[$result])) {
            throw new \InvalidArgumentException('Payload fake không hợp lệ.');
        }
        return [
            'merchant_ref' => $merchantRef,
            'amount_vnd' => (string) $amountVnd,
            'result' => $result,
            'sig' => hash_hmac('sha256', "{$merchantRef}|{$amountVnd}|{$result}", $this->secret),
        ];
    }

    public function verifyNotification(array $query, array $body, string $rawBody): VerifiedNotification
    {
        $ref = $body['merchant_ref'] ?? null;
        $amount = $body['amount_vnd'] ?? null;
        $result = $body['result'] ?? null;
        $signature = $body['sig'] ?? null;
        if (!is_string($ref) || $ref === '' || !is_string($amount) || !is_string($result) || !is_string($signature)) {
            throw new InvalidSignature('Thông báo fake thiếu field bắt buộc.');
        }
        // So chữ ký TRƯỚC khi diễn giải amount/result để payload giả không ảnh hưởng gì.
        $expected = hash_hmac('sha256', "{$ref}|{$amount}|{$result}", $this->secret);
        if (!hash_equals($expected, $signature)) {
            throw new InvalidSignature('Chữ ký fake không khớp.');
        }
        if (!isset(self::RESULTS[$result]) || preg_match('/\A[1-9][0-9]{0,15}\z/D', $amount) !== 1) {
            throw new InvalidSignature('Thông báo fake có result/amount không hợp lệ.');
        }

        return new VerifiedNotification(
            $ref,
            "{$ref}-fake-tx",
            (int) $amount,
            self::RESULTS[$result],
            hash('sha256', "{$ref}|{$result}|{$amount}", true),
            null,
            ['merchant_ref' => $ref, 'amount_vnd' => (int) $amount, 'result' => $result]
        );
    }

    /** Fake không có sổ cái ngoài để hỏi lại — luôn `not_found` (có chủ đích, plan M2a D4). */
    public function query(PaymentQuery $query): QueryResult
    {
        return new QueryResult('not_found', null, []);
    }

    public function acknowledge(NotificationOutcome $outcome): GatewayAckResponse
    {
        return new GatewayAckResponse(
            200,
            json_encode(['ok' => $outcome->accepted], JSON_THROW_ON_ERROR),
            ['Content-Type' => 'application/json']
        );
    }
}
