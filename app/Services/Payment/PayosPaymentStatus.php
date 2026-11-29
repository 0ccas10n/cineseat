<?php

declare(strict_types=1);

namespace App\Services\Payment;

use App\Contracts\Payment\InvalidSignature;
use App\Contracts\Payment\PaymentQuery;
use App\Contracts\Payment\QueryFailed;
use App\Contracts\Payment\QueryResult;
use DateTimeImmutable;
use DateTimeZone;

/**
 * Phân loại response `GET /v2/payment-requests/{orderCode}` của payOS (đo thật ngày 29/11/2026); thuần.
 *
 * `code` là kết quả gọi API, không phải kết quả thanh toán. Chỉ khoản trả đủ đúng số phải thu mới là đã thu; chỉ
 * link đã đóng mà chưa nhận đồng nào mới là thất bại; mọi tổ hợp khác chờ người đối soát.
 */
final class PayosPaymentStatus
{
    private const SUCCESS = '00';
    private const NOT_FOUND = '101';

    /** @param array<array-key,mixed> $response */
    public static function interpret(array $response, PaymentQuery $query, string $checksumKey): QueryResult
    {
        $code = $response['code'] ?? null;
        if (!is_string($code) || preg_match('/\A[0-9]{1,4}\z/D', $code) !== 1) {
            throw new QueryFailed('format');
        }
        $data = $response['data'] ?? null;
        if ($code !== self::SUCCESS) {
            // "Không tìm thấy" không mang dữ liệu nên không có chữ ký; không đổi được tiền.
            if ($code === self::NOT_FOUND && $data === null) {
                return new QueryResult('not_found', null, ['payos_code' => $code]);
            }
            throw new QueryFailed('api_' . $code);
        }
        // Kiểm chữ ký trước khi diễn giải bất kỳ field nào.
        if (!is_array($data) || !self::isSigned($data, $response['signature'] ?? null, $checksumKey)) {
            throw new QueryFailed('signature');
        }
        $amount = $data['amount'] ?? null;
        $paid = $data['amountPaid'] ?? null;
        $status = $data['status'] ?? null;
        $transactions = $data['transactions'] ?? null;
        if (
            ($data['orderCode'] ?? null) !== (int) $query->merchantRef
            || !is_int($amount) || $amount < 1 || !is_int($paid) || $paid < 0
            || !is_string($status) || preg_match('/\A[A-Z_]{1,20}\z/D', $status) !== 1
            || !is_array($transactions)
        ) {
            throw new QueryFailed('format');
        }
        $safe = ['payos_code' => $code, 'payos_status' => $status];
        // Nhiều giao dịch thì không giao dịch nào đại diện được cho cả khoản.
        $single = count($transactions) === 1 && is_array($transactions[0] ?? null) ? $transactions[0] : [];
        $reference = $single['reference'] ?? null;
        $reference = is_string($reference) && preg_match(PayosGateway::REFERENCE_PATTERN, $reference) === 1
            ? $reference
            : null;

        if ($amount !== $query->amountVnd) {
            return self::suspect($safe, $reference, $paid > 0 ? $paid : $amount);
        }
        if ($status === 'PAID' && $paid === $amount) {
            $time = $single['transactionDateTime'] ?? null;

            return new QueryResult('captured', $paid, $safe, $reference, is_string($time) ? self::paidAtUtc($time) : null);
        }
        if ($paid === 0 && in_array($status, ['PENDING', 'PROCESSING'], true)) {
            return new QueryResult('pending', null, $safe);
        }
        if ($paid === 0 && in_array($status, ['CANCELLED', 'EXPIRED', 'FAILED'], true)) {
            return new QueryResult('failed', null, $safe);
        }

        return self::suspect($safe, $reference, $paid > 0 ? $paid : null);
    }

    /** @param array<string,string> $safe */
    private static function suspect(array $safe, ?string $reference, ?int $observed): QueryResult
    {
        return new QueryResult('suspect', null, $safe, $reference, null, $observed);
    }

    /** @param array<array-key,mixed> $data */
    private static function isSigned(array $data, mixed $signature, string $checksumKey): bool
    {
        if (!is_string($signature)) {
            return false;
        }
        try {
            return hash_equals(PayosSignature::forData($data, $checksumKey), strtolower($signature));
        } catch (InvalidSignature) {
            return false;
        }
    }

    /** Giờ giao dịch dạng ISO 8601 có múi giờ; sai định dạng thì bỏ qua. */
    private static function paidAtUtc(string $value): ?string
    {
        // Kiểm dạng trước: byte NUL làm `createFromFormat` ném.
        $parsed = preg_match('/\A\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d[+-]\d\d:\d\d\z/D', $value) === 1
            ? DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:sP', $value)
            : false;
        if ($parsed === false || $parsed->format('Y-m-d\TH:i:sP') !== $value || (int) $parsed->format('Y') < 1001) {
            return null;
        }

        return $parsed->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s.u');
    }
}
