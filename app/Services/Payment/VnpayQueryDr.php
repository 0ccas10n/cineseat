<?php

declare(strict_types=1);

namespace App\Services\Payment;

use App\Contracts\Payment\PaymentQuery;
use App\Contracts\Payment\QueryFailed;
use App\Contracts\Payment\QueryResult;
use DateTimeImmutable;
use DateTimeZone;

/**
 * VNPay QueryDR 2.1.0: dựng request, kiểm và phân loại response. Thuần: không HTTP, không đọc đồng hồ.
 * Tài liệu: https://sandbox.vnpayment.vn/apis/docs/truy-van-hoan-tien/querydr&refund.html
 *
 * shortcut: HMAC-SHA512, field vắng ký như chuỗi rỗng, `vnp_Amount` × 100 và nghĩa của `02` suy từ tài liệu,
 * chưa đối chiếu được với sandbox (29/11/2026 trả 99 cho mọi request). Vì vậy lệch tiền chỉ là nghi ngờ và `02`
 * chỉ đóng lượt sau khi link hết hạn; xem lại khi có một response thật.
 */
final class VnpayQueryDr
{
    public const API_URL = 'https://sandbox.vnpayment.vn/merchant_webapi/api/transaction';

    private const REQUEST_SIGNED = [
        'vnp_RequestId', 'vnp_Version', 'vnp_Command', 'vnp_TmnCode', 'vnp_TxnRef', 'vnp_TransactionDate',
        'vnp_CreateDate', 'vnp_IpAddr', 'vnp_OrderInfo',
    ];

    private const RESPONSE_SIGNED = [
        'vnp_ResponseId', 'vnp_Command', 'vnp_ResponseCode', 'vnp_Message', 'vnp_TmnCode', 'vnp_TxnRef', 'vnp_Amount',
        'vnp_BankCode', 'vnp_PayDate', 'vnp_TransactionNo', 'vnp_TransactionType', 'vnp_TransactionStatus',
        'vnp_OrderInfo', 'vnp_PromotionCode', 'vnp_PromotionAmount',
    ];

    public function __construct(private readonly string $tmnCode, private readonly string $hashSecret)
    {
    }

    /** @return array<string,string> body JSON, thứ tự field như bảng tài liệu */
    public function request(PaymentQuery $query, string $requestId, DateTimeImmutable $now): array
    {
        // `vnp_CreateDate` đã gửi lúc tạo giao dịch; không có thì không hỏi được.
        $createdAt = (string) $query->providerCreatedAtRaw;
        if (preg_match('/\A[0-9]{14}\z/D', $createdAt) !== 1) {
            throw new QueryFailed('metadata');
        }
        $body = [
            'vnp_RequestId' => $requestId,
            'vnp_Version' => '2.1.0',
            'vnp_Command' => 'querydr',
            'vnp_TmnCode' => $this->tmnCode,
            'vnp_TxnRef' => $query->merchantRef,
            'vnp_OrderInfo' => 'Truy van giao dich ' . $query->merchantRef,
            'vnp_TransactionDate' => $createdAt,
            'vnp_CreateDate' => $now->setTimezone(new DateTimeZone('+07:00'))->format('YmdHis'),
            // IP máy chủ gọi; ứng dụng chạy sau NAT nên không có địa chỉ công khai ổn định.
            'vnp_IpAddr' => '127.0.0.1',
        ];
        $body['vnp_SecureHash'] = $this->sign(self::REQUEST_SIGNED, $body);

        return $body;
    }

    /**
     * `vnp_ResponseCode` là kết quả gọi API, không phải kết quả thanh toán. Chỉ response `00` đúng chữ ký,
     * đúng merchant và đúng giao dịch mới mang được bằng chứng tiền; `91`, `94` không đổi được tiền nên không
     * đòi chữ ký.
     *
     * @param array<array-key,mixed> $response
     * @param DateTimeImmutable $askedAt lúc gửi query
     */
    public function interpret(array $response, PaymentQuery $query, DateTimeImmutable $askedAt): QueryResult
    {
        $code = $response['vnp_ResponseCode'] ?? null;
        if (!is_string($code) || preg_match('/\A[0-9]{2}\z/D', $code) !== 1) {
            throw new QueryFailed('format');
        }
        if ($code === '91' || $code === '94') {
            return new QueryResult($code === '91' ? 'not_found' : 'unknown', null, ['vnp_ResponseCode' => $code]);
        }
        if ($code !== '00') {
            throw new QueryFailed('api_' . $code);
        }
        $fields = $this->strings($response);
        $signature = $response['vnp_SecureHash'] ?? null;
        // Kiểm chữ ký TRƯỚC khi diễn giải field nào khác.
        if (!is_string($signature) || !hash_equals($this->sign(self::RESPONSE_SIGNED, $fields), strtolower($signature))) {
            throw new QueryFailed('signature');
        }
        if ($fields['vnp_TmnCode'] !== $this->tmnCode || $fields['vnp_TxnRef'] !== $query->merchantRef
            // Tài liệu cho phép bỏ field này; đã có mặt thì phải đúng.
            || (array_key_exists('vnp_Command', $response) && $response['vnp_Command'] !== 'querydr')) {
            throw new QueryFailed('mismatch');
        }
        if (preg_match('/\A[1-9][0-9]{2,11}\z/D', $fields['vnp_Amount']) !== 1 || (int) $fields['vnp_Amount'] % 100 !== 0) {
            throw new QueryFailed('amount');
        }
        $type = $fields['vnp_TransactionType'];
        $status = $fields['vnp_TransactionStatus'];
        $number = $fields['vnp_TransactionNo'];
        if (preg_match('/\A[0-9]{2}\z/D', $type) !== 1 || preg_match('/\A[0-9]{2}\z/D', $status) !== 1
            || preg_match('/\A[0-9]{1,15}\z/D', $number) !== 1) {
            throw new QueryFailed('format');
        }

        $amount = intdiv((int) $fields['vnp_Amount'], 100);
        $transaction = ltrim($number, '0') === '' ? null : $number;
        $evidence = [
            'vnp_ResponseCode' => $code,
            'vnp_TransactionStatus' => $status,
            'vnp_TransactionType' => $type,
            'vnp_TransactionNo' => $number,
        ];
        // Khác luật IPN (D2): response query không có mã phản hồi thanh toán, `01` là đang chờ. Giao dịch hoàn
        // tiền hay mã lạ thì chờ người đối soát.
        $outcome = $type !== '01' ? 'suspect' : match ($status) {
            '00' => 'captured',
            '01' => 'pending',
            '02' => 'failed',
            default => 'suspect',
        };

        // Lệch số phải thu: giữ cho người đối soát, không ghi thu, không hủy đơn hay yêu cầu hoàn.
        if ($outcome === 'captured' && $amount !== $query->amountVnd) {
            $outcome = 'suspect';
        }
        // Link còn trả được thì `02` chưa phải kết luận cuối: đóng lượt sớm sẽ cho khách trả thêm lần nữa.
        if ($outcome === 'failed' && !$this->linkExpired($query->gatewayExpiresAt, $askedAt)) {
            $outcome = 'pending';
        }

        return $outcome === 'captured'
            ? new QueryResult($outcome, $amount, $evidence, $transaction, VnpayGateway::paidAtUtc($fields['vnp_PayDate']))
            : new QueryResult($outcome, null, $evidence, $transaction, null, $amount);
    }

    /** Không đọc được hạn thì coi như còn hạn. */
    private function linkExpired(?string $expiresAtUtc, DateTimeImmutable $now): bool
    {
        $expires = preg_match('/\A\d{4}-\d\d-\d\d \d\d:\d\d:\d\d\.\d{6}\z/D', (string) $expiresAtUtc) === 1
            ? DateTimeImmutable::createFromFormat('!Y-m-d H:i:s.u', (string) $expiresAtUtc, new DateTimeZone('UTC'))
            : false;

        return $expires !== false && $expires < $now;
    }

    /**
     * Mọi field được ký dưới dạng chuỗi, field vắng hoặc `null` là chuỗi rỗng.
     *
     * @param array<array-key,mixed> $response
     * @return array<string,string>
     */
    private function strings(array $response): array
    {
        $fields = [];
        foreach (self::RESPONSE_SIGNED as $name) {
            $value = $response[$name] ?? '';
            // `|` là dấu nối của chuỗi ký: giá trị chứa nó làm ranh giới field không còn chắc chắn.
            if ((!is_string($value) && !is_int($value)) || str_contains((string) $value, '|')) {
                throw new QueryFailed('format');
            }
            $fields[$name] = (string) $value;
        }

        return $fields;
    }

    /**
     * @param list<string> $order
     * @param array<string,string> $fields
     */
    private function sign(array $order, array $fields): string
    {
        return hash_hmac(
            'sha512',
            implode('|', array_map(static fn (string $name): string => $fields[$name], $order)),
            $this->hashSecret
        );
    }
}
