<?php

declare(strict_types=1);

namespace App\Services\Payment;

use App\Contracts\Payment\CreateResult;
use App\Contracts\Payment\GatewayAckResponse;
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
use Closure;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Http\Client\Factory;
use InvalidArgumentException;
use Throwable;

/**
 * VNPay PAY 2.1.0, chỉ sandbox (Q2). Không DB; chỉ `query()` gọi HTTP và đọc đồng hồ.
 * Tài liệu: https://sandbox.vnpayment.vn/apis/docs/thanh-toan-pay/pay.html
 */
final class VnpayGateway implements PaymentGateway, RecordsCreateMetadata, PacesQueries
{
    public const PAY_URL = 'https://sandbox.vnpayment.vn/paymentv2/vpcpay.html';

    private const VERSION = '2.1.0';
    private const GMT7 = '+07:00';
    private const DB_TIME = 'Y-m-d H:i:s.u';

    /** `vnp_Amount` (VND × 100) tối đa 12 chữ số. */
    private const MAX_AMOUNT_VND = 9_999_999_999;

    /**
     * Field tùy chọn được lưu vào `safe_payload` cùng các field bắt buộc: chỉ giữ giá trị đúng mẫu để byte lạ
     * không làm hỏng JSON. Không chữ ký, không mã giao dịch ngân hàng.
     */
    private const OPTIONAL_SAFE_PATTERNS = [
        'vnp_BankCode' => '/\A[A-Za-z0-9_]{1,20}\z/D',
        'vnp_CardType' => '/\A[A-Za-z0-9_]{1,20}\z/D',
        'vnp_PayDate' => '/\A[0-9]{14}\z/D',
    ];

    private const REF_PATTERN = '/\A[A-Za-z0-9]{1,64}\z/D';

    private const REQUIRED_PATTERNS = [
        'vnp_TxnRef' => self::REF_PATTERN,
        'vnp_Amount' => '/\A[1-9][0-9]{2,11}\z/D',
        'vnp_ResponseCode' => '/\A[0-9]{2}\z/D',
        'vnp_TransactionStatus' => '/\A[0-9]{2}\z/D',
        'vnp_TransactionNo' => '/\A[0-9]{1,15}\z/D',
    ];

    private readonly Factory $http;
    /** @var Closure(): DateTimeImmutable */
    private readonly Closure $clock;

    /** @param ?Closure(): DateTimeImmutable $clock giờ hiện tại cho `vnp_CreateDate` của query */
    public function __construct(
        private readonly string $tmnCode,
        private readonly string $hashSecret,
        private readonly string $returnBaseUrl,
        ?Factory $http = null,
        ?Closure $clock = null
    ) {
        $this->http = $http ?? new Factory();
        $this->clock = $clock ?? static fn (): DateTimeImmutable => new DateTimeImmutable('now', new DateTimeZone('UTC'));
    }

    public function provider(): string
    {
        return 'vnpay';
    }

    public function merchantAccountCode(): string
    {
        return $this->tmnCode;
    }

    public function protocolVersion(): string
    {
        return self::VERSION;
    }

    /**
     * VNPay coi hỏi lại trong 5 phút là request trùng (mã 94). 180 giây rồi mỗi 300 giây để còn hai lần hỏi
     * trong cửa sổ thanh toán 600 giây.
     */
    public function firstQueryDelaySeconds(): int
    {
        return 180;
    }

    public function requeryDelaySeconds(): int
    {
        return 300;
    }

    public function createMetadata(string $createdAtUtc, string $expiresAtUtc): array
    {
        return [
            'providerCreatedAt' => $createdAtUtc,
            'providerCreatedAtRaw' => $this->gmt7($createdAtUtc),
            // `vnp_ExpireDate` chỉ tới giây.
            'gatewayExpiresAt' => $this->utc($expiresAtUtc)->format('Y-m-d H:i:s') . '.000000',
        ];
    }

    public function createPayment(PaymentRequest $request): CreateResult
    {
        if (
            ($request->bookingCode ?? '') === '' || $request->createdAtUtc === null || $request->expiresAtUtc === null
            || preg_match(self::REF_PATTERN, $request->merchantRef) !== 1
            || $request->amountVnd < 1 || $request->amountVnd > self::MAX_AMOUNT_VND
        ) {
            throw new InvalidArgumentException('Thiếu hoặc sai dữ liệu tạo giao dịch VNPay.');
        }
        $returnUrl = rtrim($this->returnBaseUrl, '/') . '/payments/return?provider=vnpay&code='
            . rawurlencode($request->bookingCode);
        if (strlen($returnUrl) > 255) {
            throw new InvalidArgumentException('vnp_ReturnUrl vượt 255 ký tự.');
        }
        $ip = (string) $request->clientIp;
        if (filter_var($ip, FILTER_VALIDATE_IP) === false || strlen($ip) < 7 || strlen($ip) > 45) {
            $ip = '127.0.0.1';
        }
        $fields = [
            'vnp_Version' => self::VERSION,
            'vnp_Command' => 'pay',
            'vnp_TmnCode' => $this->tmnCode,
            'vnp_Amount' => (string) ($request->amountVnd * 100),
            'vnp_CreateDate' => $this->gmt7($request->createdAtUtc),
            'vnp_ExpireDate' => $this->gmt7($request->expiresAtUtc),
            'vnp_CurrCode' => 'VND',
            'vnp_IpAddr' => $ip,
            'vnp_Locale' => 'vn',
            // Tài liệu đòi tiếng Việt không dấu, không ký tự đặc biệt: bỏ qua `description`.
            'vnp_OrderInfo' => 'Thanh toan don ' . $request->merchantRef,
            'vnp_OrderType' => 'other',
            'vnp_ReturnUrl' => $returnUrl,
            'vnp_TxnRef' => $request->merchantRef,
        ];
        $query = self::canonical($fields);

        return new CreateResult(
            self::PAY_URL . '?' . $query . '&vnp_SecureHash=' . $this->sign($query),
            null,
            array_intersect_key($fields, array_flip(['vnp_TxnRef', 'vnp_Amount'])),
            CreateResult::ACCEPTED
        );
    }

    /**
     * Chuỗi được ký: mọi field `vnp_*` trừ đúng `vnp_SecureHash`, sắp theo tên, `urlencode` từng cặp, nối `&`.
     * @param array<array-key,mixed> $fields giá trị `vnp_*` phải là string
     */
    public static function canonical(array $fields): string
    {
        unset($fields['vnp_SecureHash']);
        ksort($fields, SORT_STRING);
        $pairs = [];
        foreach ($fields as $key => $value) {
            if (str_starts_with((string) $key, 'vnp_')) {
                $pairs[] = urlencode((string) $key) . '=' . urlencode($value);
            }
        }

        return implode('&', $pairs);
    }

    public function verifyNotification(array $query, array $body, string $rawBody): VerifiedNotification
    {
        foreach ($query as $key => $value) {
            if (str_starts_with((string) $key, 'vnp_') && !is_string($value)) {
                throw new InvalidSignature('Thông báo VNPay có field không phải chuỗi.');
            }
        }
        $signature = $query['vnp_SecureHash'] ?? null;
        // Kiểm chữ ký TRƯỚC khi diễn giải bất kỳ field nào.
        if (!is_string($signature) || !hash_equals($this->sign(self::canonical($query)), strtolower($signature))) {
            throw new InvalidSignature('Chữ ký VNPay không khớp.');
        }
        if (($query['vnp_TmnCode'] ?? null) !== $this->tmnCode) {
            throw new InvalidSignature('Thông báo VNPay sai mã merchant.');
        }
        foreach (self::REQUIRED_PATTERNS as $field => $pattern) {
            if (preg_match($pattern, $query[$field] ?? '') !== 1) {
                throw new InvalidSignature('Thông báo VNPay thiếu hoặc sai field ' . $field . '.');
            }
        }
        $scaled = (int) $query['vnp_Amount'];
        if ($scaled % 100 !== 0) {
            throw new InvalidSignature('vnp_Amount không chia hết cho 100.');
        }
        $ref = $query['vnp_TxnRef'];
        $number = $query['vnp_TransactionNo'];
        $responseCode = $query['vnp_ResponseCode'];
        $status = $query['vnp_TransactionStatus'];

        $safe = array_intersect_key($query, self::REQUIRED_PATTERNS);
        foreach (self::OPTIONAL_SAFE_PATTERNS as $field => $pattern) {
            if (preg_match($pattern, $query[$field] ?? '') === 1) {
                $safe[$field] = $query[$field];
            }
        }

        return new VerifiedNotification(
            $ref,
            // Giao dịch không phát sinh (khách hủy) mang số 0: không lưu để khỏi đụng UQ giữa các attempt.
            ltrim($number, '0') === '' ? null : $number,
            intdiv($scaled, 100),
            $this->classify($responseCode, $status),
            hash('sha256', "vnpay|{$ref}|{$number}|{$responseCode}|{$status}|{$query['vnp_Amount']}", true),
            self::paidAtUtc($query['vnp_PayDate'] ?? ''),
            $safe
        );
    }

    /**
     * QueryDR. Tổng thời gian dưới 5 giây mà reconciler cho phép; không retry vì hỏi lại trong 5 phút bị coi
     * là request trùng. Sandbox chặn request không có `User-Agent`.
     */
    public function query(PaymentQuery $query): QueryResult
    {
        $queryDr = new VnpayQueryDr($this->tmnCode, $this->hashSecret);
        // Câu trả lời mô tả lúc cổng được hỏi: hạn của link xét theo giờ gửi, không theo giờ nhận.
        $askedAt = ($this->clock)();
        $body = $queryDr->request($query, bin2hex(random_bytes(16)), $askedAt);
        try {
            $response = $this->http->timeout(4)->connectTimeout(2)->withoutRedirecting()
                ->withUserAgent('cinema-booking')->acceptJson()->asJson()
                ->post(VnpayQueryDr::API_URL, $body);
        } catch (Throwable) {
            // Không nối exception gốc: message của HTTP client có thể mang URL và nội dung request.
            throw new QueryFailed('transport');
        }
        if ($response->status() !== 200) {
            throw new QueryFailed('http_' . $response->status());
        }
        $decoded = json_decode($response->body(), true, 8);
        if (!is_array($decoded)) {
            throw new QueryFailed('format');
        }

        return $queryDr->interpret($decoded, $query, $askedAt);
    }

    public function acknowledge(NotificationOutcome $outcome): GatewayAckResponse
    {
        [$code, $message] = $outcome->accepted
            ? match ($outcome->reason) {
                ApplyOutcome::REPLAYED => ['02', 'Order already confirmed'],
                ApplyOutcome::AMOUNT_MISMATCH => ['04', 'Invalid amount'],
                default => ['00', 'Confirm Success'],
            }
            : match ($outcome->reason) {
                'invalid' => ['97', 'Invalid signature'],
                'not_found' => ['01', 'Order not found'],
                default => ['99', 'Unknown error'],
            };

        return new GatewayAckResponse(
            200,
            json_encode(['RspCode' => $code, 'Message' => $message], JSON_THROW_ON_ERROR),
            ['Content-Type' => 'application/json']
        );
    }

    /**
     * Thành công khi CẢ hai mã là `00` (mẫu PHP của VNPay dùng "hoặc"). Chỉ `vnp_TransactionStatus=02` (giao dịch
     * lỗi) với mã phản hồi khác `00`, `07` mới là thất bại chắc chắn. Mọi tổ hợp còn lại, kể cả `01` (chưa hoàn
     * tất) và mã lạ, có thể đã hoặc sẽ trừ tiền ⇒ nghi ngờ, không cho thu lượt khác.
     */
    private function classify(string $responseCode, string $status): string
    {
        if ($responseCode === '00' && $status === '00') {
            return VerifiedNotification::CAPTURED;
        }
        return $status === '02' && !in_array($responseCode, ['00', '07'], true)
            ? VerifiedNotification::FAILED
            : VerifiedNotification::SUSPECT;
    }

    private function sign(string $data): string
    {
        return hash_hmac('sha512', $data, $this->hashSecret);
    }

    private function utc(string $value): DateTimeImmutable
    {
        // Kiểm dạng trước: byte NUL làm `createFromFormat` ném; so lại chuỗi để loại ngày PHP tự chuẩn hóa.
        $parsed = preg_match('/\A\d{4}-\d\d-\d\d \d\d:\d\d:\d\d\.\d{6}\z/D', $value) === 1
            ? DateTimeImmutable::createFromFormat('!' . self::DB_TIME, $value, new DateTimeZone('UTC'))
            : false;
        if ($parsed === false || $parsed->format(self::DB_TIME) !== $value) {
            throw new InvalidArgumentException('Giờ UTC không đúng định dạng.');
        }

        return $parsed;
    }

    private function gmt7(string $utc): string
    {
        return $this->utc($utc)->setTimezone(new DateTimeZone(self::GMT7))->format('YmdHis');
    }

    /** `vnp_PayDate` tùy chọn: sai định dạng thì bỏ qua, không từ chối giao dịch đã ký đúng. */
    public static function paidAtUtc(string $value): ?string
    {
        // Kiểm dạng trước: byte NUL làm `createFromFormat` ném.
        $parsed = preg_match('/\A[0-9]{14}\z/D', $value) === 1
            ? DateTimeImmutable::createFromFormat('!YmdHis', $value, new DateTimeZone(self::GMT7))
            : false;
        if ($parsed === false || $parsed->format('YmdHis') !== $value) {
            return null;
        }

        $utc = $parsed->setTimezone(new DateTimeZone('UTC'));

        // `DATETIME` của MySQL bắt đầu từ năm 1000.
        return (int) $utc->format('Y') < 1000 ? null : $utc->format(self::DB_TIME);
    }
}
