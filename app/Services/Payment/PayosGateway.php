<?php

declare(strict_types=1);

namespace App\Services\Payment;

use App\Contracts\Payment\CancelsPaymentLink;
use App\Contracts\Payment\CreateResult;
use App\Contracts\Payment\GatewayAckResponse;
use App\Contracts\Payment\GeneratesMerchantRef;
use App\Contracts\Payment\InvalidSignature;
use App\Contracts\Payment\NotificationOutcome;
use App\Contracts\Payment\PacesQueries;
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
final class PayosGateway implements
    PaymentGateway,
    RecordsCreateMetadata,
    GeneratesMerchantRef,
    PacesQueries,
    CancelsPaymentLink
{
    public const API_URL = 'https://api-merchant.payos.vn';
    public const CHECKOUT_PREFIX = 'https://pay.payos.vn/web/';

    /**
     * Field của webhook được lưu vào `safe_payload`: không tên, số tài khoản người chuyển hay nội dung chuyển khoản.
     * Giá trị không đúng mẫu bị bỏ.
     */
    private const SAFE_FIELDS = [
        'orderCode' => '/\A[0-9]{1,16}\z/D',
        'amount' => '/\A[0-9]{1,16}\z/D',
        'code' => '/\A[A-Za-z0-9]{1,10}\z/D',
        'currency' => '/\A[A-Z]{3}\z/D',
        'reference' => self::REFERENCE_PATTERN,
        'paymentLinkId' => '/\A[A-Za-z0-9-]{1,64}\z/D',
        'transactionDateTime' => '/\A[0-9]{4}-[0-9]{2}-[0-9]{2} [0-9]{2}:[0-9]{2}:[0-9]{2}\z/D',
    ];

    /** Mã giao dịch ngân hàng: 1–64 ký tự ASCII in được, không khoảng trắng. */
    public const REFERENCE_PATTERN = '/\A[\x21-\x7e]{1,64}\z/D';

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

    /**
     * Không có tunnel thì tra cứu là đường xác nhận duy nhất, nên hỏi dày. payOS không công bố hạn mức; header đo
     * được là 5 request mỗi cửa sổ ngắn, đối soát hỏi tối đa vài lượt mỗi lần chạy.
     */
    public function firstQueryDelaySeconds(): int
    {
        return 30;
    }

    public function requeryDelaySeconds(): int
    {
        return 30;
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
        return new CreateResult(
            $url,
            null,
            ['payos_code' => $code, 'orderCode' => $orderCode],
            CreateResult::ACCEPTED,
            self::transfer($data, $request->amountVnd)
        );
    }

    /**
     * Thông tin chuyển khoản trong response đã ký, để web tự hiện QR thay vì chuyển khách sang trang payOS. Field nào
     * không đúng mẫu thì bỏ cả khối: khách vẫn còn link payOS.
     *
     * @param array<array-key,mixed> $data
     * @return array{bin:string,accountNumber:string,accountName:string,amount:int,description:string,qrCode:string}|null
     */
    private static function transfer(array $data, int $amountVnd): ?array
    {
        $patterns = [
            'bin' => '/\A[0-9]{6}\z/D',
            'accountNumber' => '/\A[A-Za-z0-9]{1,32}\z/D',
            'accountName' => '/\A[\p{L}0-9 .\-]{1,100}\z/Du',
            'description' => '/\A[A-Za-z0-9 ]{1,50}\z/D',
            // Chuỗi EMVCo của VietQR chỉ gồm ASCII in được.
            'qrCode' => '/\A[\x20-\x7e]{1,512}\z/D',
        ];
        $transfer = [];
        foreach ($patterns as $field => $pattern) {
            $value = $data[$field] ?? null;
            if (!is_string($value) || preg_match($pattern, $value) !== 1) {
                return null;
            }
            $transfer[$field] = $value;
        }

        return $transfer + ['amount' => $amountVnd];
    }

    /**
     * Webhook: chữ ký chỉ phủ `data`, nên `code`, `success` ngoài cùng không được dùng. `data.code=00` bằng VND là
     * đã thu; mã khác là chưa thanh toán, không đổi gì.
     */
    public function verifyNotification(array $query, array $body, string $rawBody): VerifiedNotification
    {
        $data = $body['data'] ?? null;
        if (!is_array($data) || !$this->isSigned($data, $body['signature'] ?? null)) {
            throw new InvalidSignature('Chữ ký webhook payOS không khớp.');
        }
        foreach ($data as $value) {
            // `data` của webhook phẳng; như SDK chính thức, chuỗi chứa `=` bị từ chối.
            if ($value !== null && !is_int($value) && (!is_string($value) || str_contains($value, '='))) {
                throw new InvalidSignature('Webhook payOS có giá trị không hợp lệ.');
            }
        }
        $orderCode = $data['orderCode'] ?? null;
        $amount = $data['amount'] ?? null;
        $code = $data['code'] ?? null;
        $currency = $data['currency'] ?? null;
        if (
            !is_int($orderCode) || $orderCode < 1 || $orderCode > self::MAX_ORDER_CODE
            || !is_int($amount) || $amount < 1 || $amount > self::MAX_ORDER_CODE
            || !is_string($code) || !is_string($currency)
        ) {
            throw new InvalidSignature('Webhook payOS thiếu hoặc sai field.');
        }
        $reference = $data['reference'] ?? null;
        $reference = is_string($reference) && preg_match(self::REFERENCE_PATTERN, $reference) === 1 ? $reference : null;
        $safe = [];
        foreach (self::SAFE_FIELDS as $field => $pattern) {
            $value = $data[$field] ?? null;
            if ((is_string($value) || is_int($value)) && preg_match($pattern, (string) $value) === 1) {
                $safe[$field] = $value;
            }
        }

        return new VerifiedNotification(
            (string) $orderCode,
            $reference,
            $amount,
            $code === '00' && $currency === 'VND' ? VerifiedNotification::CAPTURED : VerifiedNotification::IGNORED,
            hash('sha256', 'payos|' . $orderCode . '|' . ($data['reference'] ?? '') . '|' . $amount . '|' . $code, true),
            self::paidAtUtc($safe['transactionDateTime'] ?? ''),
            $safe
        );
    }

    public function query(PaymentQuery $query): QueryResult
    {
        return PayosPaymentStatus::interpret($this->ask($query, 'get'), $query, $this->checksumKey);
    }

    /**
     * `POST …/cancel` (đo thật ngày 30/11/2026): thành công và hủy lại link đã hủy đều `00`, mã lạ `101`. Không đọc
     * trạng thái trong response: lượt chỉ đổi qua query có kiểm chữ ký.
     */
    public function cancelPayment(PaymentQuery $query): void
    {
        $code = $this->ask($query, 'post', '/cancel', ['cancellationReason' => 'Booking closed'])['code'] ?? null;
        if (!is_string($code) || preg_match('/\A[0-9]{1,4}\z/D', $code) !== 1) {
            throw new QueryFailed('format');
        }
        if ($code !== '00') {
            throw new QueryFailed('api_' . $code);
        }
    }

    /**
     * payOS coi 2XX là đã nhận. Không tìm thấy lượt cũng phải 2XX: đăng ký URL webhook gửi dữ liệu mẫu với mã đơn
     * không có thật.
     */
    public function acknowledge(NotificationOutcome $outcome): GatewayAckResponse
    {
        $success = $outcome->accepted || $outcome->reason === 'not_found';

        return new GatewayAckResponse(
            $success ? 200 : ($outcome->reason === 'invalid' ? 400 : 500),
            json_encode(['success' => $success], JSON_THROW_ON_ERROR),
            ['Content-Type' => 'application/json']
        );
    }

    /**
     * Một request về link của lượt. Tổng thời gian dưới 5 giây mà reconciler cho phép; không retry, lượt sau hỏi lại.
     *
     * @param array<string,string> $body
     * @return array<array-key,mixed>
     * @throws QueryFailed
     */
    private function ask(PaymentQuery $query, string $method, string $suffix = '', array $body = []): array
    {
        // Ref đi vào path của URL.
        if (preg_match('/\A[1-9][0-9]{0,15}\z/D', $query->merchantRef) !== 1) {
            throw new QueryFailed('format');
        }
        $url = self::API_URL . '/v2/payment-requests/' . $query->merchantRef . $suffix;
        try {
            $pending = $this->http->timeout(4)->connectTimeout(2)->withoutRedirecting()
                ->withUserAgent('cinema-booking')->acceptJson()
                ->withHeaders(['x-client-id' => $this->clientId, 'x-api-key' => $this->apiKey]);
            $response = $method === 'post' ? $pending->post($url, $body) : $pending->get($url);
        } catch (Throwable) {
            // Không nối exception gốc: message của HTTP client có thể mang header của request.
            throw new QueryFailed('transport');
        }
        if ($response->status() !== 200) {
            throw new QueryFailed('http_' . $response->status());
        }
        $decoded = json_decode($response->body(), true, 8);
        if (!is_array($decoded)) {
            throw new QueryFailed('format');
        }

        return $decoded;
    }

    /** Giờ giao dịch của payOS là giờ Việt Nam; sai định dạng thì bỏ qua, không từ chối giao dịch đã ký đúng. */
    private static function paidAtUtc(string $value): ?string
    {
        $parsed = $value === ''
            ? false
            : DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $value, new DateTimeZone('+07:00'));
        if ($parsed === false || $parsed->format('Y-m-d H:i:s') !== $value || (int) $parsed->format('Y') < 1001) {
            return null;
        }

        return $parsed->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s.u');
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
