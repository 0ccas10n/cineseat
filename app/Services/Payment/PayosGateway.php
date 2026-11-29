<?php

declare(strict_types=1);

namespace App\Services\Payment;

use App\Contracts\Payment\CreateResult;
use App\Contracts\Payment\GatewayAckResponse;
use App\Contracts\Payment\GeneratesMerchantRef;
use App\Contracts\Payment\InvalidSignature;
use App\Contracts\Payment\NotificationOutcome;
use App\Contracts\Payment\PaymentQuery;
use App\Contracts\Payment\PaymentRequest;
use App\Contracts\Payment\QueryFailed;
use App\Contracts\Payment\QueryResult;
use App\Contracts\Payment\RecordsCreateMetadata;
use App\Contracts\Payment\VerifiedNotification;
use App\Contracts\PaymentGateway;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Http\Client\Factory;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

/**
 * payOS (VietQR). Không có sandbox: mọi lời gọi là production và tiền thật, nên có trần số tiền mỗi lượt. Không DB.
 * Tài liệu: https://payos.vn/docs/api/
 */
final class PayosGateway implements PaymentGateway, RecordsCreateMetadata, GeneratesMerchantRef
{
    public const API_URL = 'https://api-merchant.payos.vn';
    public const CHECKOUT_PREFIX = 'https://pay.payos.vn/web/';

    private const MIN_ORDER_CODE = 1_000_000_000_000;
    /** payOS từ chối `orderCode` lớn hơn số nguyên an toàn của JavaScript. */
    private const MAX_ORDER_CODE = 9_007_199_254_740_991;

    private readonly Factory $http;

    public function __construct(
        private readonly string $clientId,
        private readonly string $apiKey,
        private readonly string $checksumKey,
        private readonly string $returnBaseUrl,
        private readonly int $maxAmountVnd,
        ?Factory $http = null
    ) {
        $this->http = $http ?? new Factory();
    }

    public function provider(): string
    {
        return 'payos';
    }

    /** Định danh kênh thanh toán lưu vào DB mà không lưu `client_id`. */
    public function merchantAccountCode(): string
    {
        return substr(hash('sha256', $this->clientId), 0, 32);
    }

    public function protocolVersion(): string
    {
        return 'v2';
    }

    public function newMerchantRef(): string
    {
        return (string) random_int(self::MIN_ORDER_CODE, self::MAX_ORDER_CODE);
    }

    public function createMetadata(string $createdAtUtc, string $expiresAtUtc): array
    {
        return [
            'providerCreatedAt' => $createdAtUtc,
            'providerCreatedAtRaw' => (string) $this->utc($createdAtUtc)->getTimestamp(),
            // `expiredAt` là Unix giây.
            'gatewayExpiresAt' => $this->utc($expiresAtUtc)->format('Y-m-d H:i:s') . '.000000',
        ];
    }

    /**
     * Chỉ trả `rejected` khi chắc chắn khách không có link để trả. Lỗi mạng ném ra (service coi là `unknown`);
     * response không tin được là `unknown`.
     */
    public function createPayment(PaymentRequest $request): CreateResult
    {
        $orderCode = (int) $request->merchantRef;
        if (
            preg_match('/\A[1-9][0-9]{0,15}\z/D', $request->merchantRef) !== 1 || $orderCode > self::MAX_ORDER_CODE
            || $request->amountVnd < 1 || ($request->bookingCode ?? '') === '' || $request->expiresAtUtc === null
        ) {
            throw new InvalidArgumentException('Thiếu hoặc sai dữ liệu tạo link payOS.');
        }
        if ($request->amountVnd > $this->maxAmountVnd) {
            return $this->failedCreate(CreateResult::REJECTED, ['reason' => 'amount_above_cap']);
        }
        // `booking` chứ không phải `code`: payOS tự nối `code=00` vào URL quay về.
        $returnUrl = rtrim($this->returnBaseUrl, '/') . '/payments/return?provider=payos&booking='
            . rawurlencode($request->bookingCode);
        $signed = [
            'orderCode' => $orderCode,
            'amount' => $request->amountVnd,
            // Tài khoản ngân hàng không liên kết qua payOS chỉ nhận tối đa 9 ký tự.
            'description' => 'VE' . substr(str_pad($request->merchantRef, 7, '0', STR_PAD_LEFT), -7),
            'cancelUrl' => $returnUrl,
            'returnUrl' => $returnUrl,
        ];
        $body = $signed + [
            'expiredAt' => $this->utc($request->expiresAtUtc)->getTimestamp(),
            'signature' => PayosSignature::forPaymentRequest($signed, $this->checksumKey),
        ];
        try {
            $response = $this->http->timeout(8)->connectTimeout(3)->withoutRedirecting()
                ->withUserAgent('cinema-booking')->acceptJson()->asJson()
                ->withHeaders(['x-client-id' => $this->clientId, 'x-api-key' => $this->apiKey])
                ->post(self::API_URL . '/v2/payment-requests', $body);
        } catch (Throwable) {
            // Không nối exception gốc: message của HTTP client có thể mang header và nội dung request.
            throw new RuntimeException('payOS create: lỗi kết nối.');
        }
        if ($response->status() !== 200) {
            return $this->failedCreate(CreateResult::UNKNOWN, ['reason' => 'http_' . $response->status()]);
        }
        $decoded = json_decode($response->body(), true, 8);
        $code = is_array($decoded) ? ($decoded['code'] ?? null) : null;
        if (!is_string($code) || preg_match('/\A[0-9]{1,4}\z/D', $code) !== 1) {
            return $this->failedCreate(CreateResult::UNKNOWN, ['reason' => 'format']);
        }
        $data = $decoded['data'] ?? null;
        if ($code !== '00') {
            // Lỗi của payOS không mang `data`; mã lỗi kèm dữ liệu là response mâu thuẫn, chưa chắc link không có.
            return $data === null
                ? $this->failedCreate(CreateResult::REJECTED, ['payos_code' => $code])
                : $this->failedCreate(CreateResult::UNKNOWN, ['reason' => 'format']);
        }
        if (!is_array($data) || !$this->isSigned($data, $decoded['signature'] ?? null)) {
            return $this->failedCreate(CreateResult::UNKNOWN, ['reason' => 'signature']);
        }
        $url = $data['checkoutUrl'] ?? null;
        $expiredAt = $data['expiredAt'] ?? null;
        if (
            ($data['orderCode'] ?? null) !== $orderCode || ($data['amount'] ?? null) !== $request->amountVnd
            // Link sống lâu hơn hạn đã gửi thì khách trả được sau khi ghế đã nhả.
            || !is_int($expiredAt) || $expiredAt > $body['expiredAt']
            || !is_string($url)
            || preg_match('~\A' . preg_quote(self::CHECKOUT_PREFIX, '~') . '[A-Za-z0-9]+\z~D', $url) !== 1
        ) {
            return $this->failedCreate(CreateResult::UNKNOWN, ['reason' => 'mismatch']);
        }

        // Không trả `paymentLinkId` làm mã giao dịch: cột đó dành cho mã giao dịch ngân hàng khi đã thu.
        return new CreateResult($url, null, ['payos_code' => $code, 'orderCode' => $orderCode], CreateResult::ACCEPTED);
    }

    public function verifyNotification(array $query, array $body, string $rawBody): VerifiedNotification
    {
        throw new InvalidSignature('Webhook payOS chưa được hỗ trợ.');
    }

    public function query(PaymentQuery $query): QueryResult
    {
        throw new QueryFailed('unsupported');
    }

    public function acknowledge(NotificationOutcome $outcome): GatewayAckResponse
    {
        return new GatewayAckResponse(
            500,
            json_encode(['success' => false], JSON_THROW_ON_ERROR),
            ['Content-Type' => 'application/json']
        );
    }

    /** @param array<array-key,mixed> $data */
    private function isSigned(array $data, mixed $signature): bool
    {
        if (!is_string($signature)) {
            return false;
        }
        try {
            return hash_equals(PayosSignature::forData($data, $this->checksumKey), strtolower($signature));
        } catch (InvalidSignature) {
            return false;
        }
    }

    /** @param array<string,string> $reason chỉ mã ngắn, an toàn để ghi log */
    private function failedCreate(string $outcome, array $reason): CreateResult
    {
        // Không có dòng này thì sai cấu hình (sai khóa, kênh tạm dừng) không để lại dấu vết nào.
        error_log('[payments] payos create ' . $outcome . ' ' . http_build_query($reason));

        return new CreateResult('', null, $reason, $outcome);
    }

    private function utc(string $value): DateTimeImmutable
    {
        return new DateTimeImmutable($value, new DateTimeZone('UTC'));
    }
}
