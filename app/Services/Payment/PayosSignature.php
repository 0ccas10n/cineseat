<?php

declare(strict_types=1);

namespace App\Services\Payment;

use App\Contracts\Payment\InvalidSignature;

/**
 * Chữ ký HMAC-SHA256 của payOS; thuần. Quy tắc theo tài liệu "Kiểm tra dữ liệu với signature" và SDK chính thức
 * (đọc 29/11/2026), đã đối chiếu với response thật khi chưa có giao dịch.
 *
 * Chuỗi ký nối `key=value` không escape, nên dữ liệu có thể giả được ranh giới cặp bị từ chối trước khi ký.
 */
final class PayosSignature
{
    private const KEY_PATTERN = '/\A[A-Za-z0-9_]+\z/D';

    /** @param array{amount:int,cancelUrl:string,description:string,orderCode:int,returnUrl:string} $fields */
    public static function forPaymentRequest(array $fields, string $key): string
    {
        return hash_hmac('sha256', sprintf(
            'amount=%d&cancelUrl=%s&description=%s&orderCode=%d&returnUrl=%s',
            $fields['amount'],
            $fields['cancelUrl'],
            $fields['description'],
            $fields['orderCode'],
            $fields['returnUrl']
        ), $key);
    }

    /**
     * Chữ ký của khối `data` (webhook và response).
     *
     * @param array<array-key,mixed> $data
     * @throws InvalidSignature cấu trúc không ký được một cách không nhập nhằng
     */
    public static function forData(array $data, string $key): string
    {
        ksort($data, SORT_STRING);
        $pairs = [];
        foreach ($data as $name => $value) {
            self::assertKey((string) $name);
            $pairs[] = $name . '=' . (is_array($value) ? self::list($value) : self::scalar($value));
        }

        return hash_hmac('sha256', implode('&', $pairs), $key);
    }

    /**
     * Mảng chỉ được là danh sách giá trị đơn hoặc object phẳng; ký bằng JSON với key đã sắp.
     *
     * @param array<array-key,mixed> $items
     */
    private static function list(array $items): string
    {
        if (!array_is_list($items)) {
            throw new InvalidSignature('payOS: object lồng trong dữ liệu ký.');
        }
        foreach ($items as $index => $item) {
            if (!is_array($item)) {
                self::scalar($item);
                continue;
            }
            foreach ($item as $name => $value) {
                self::assertKey((string) $name);
                self::scalar($value);
            }
            ksort($item, SORT_STRING);
            $items[$index] = $item;
        }
        $json = json_encode($items, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($json === false) {
            throw new InvalidSignature('payOS: dữ liệu ký không mã hóa được.');
        }

        return $json;
    }

    private static function scalar(mixed $value): string
    {
        if ($value === null || $value === 'null' || $value === 'undefined') {
            return '';
        }
        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }
        if (is_int($value)) {
            return (string) $value;
        }
        if (!is_string($value) || preg_match('/&[A-Za-z0-9_]+=/', $value) === 1) {
            throw new InvalidSignature('payOS: giá trị không ký được.');
        }

        return $value;
    }

    private static function assertKey(string $name): void
    {
        if (preg_match(self::KEY_PATTERN, $name) !== 1) {
            throw new InvalidSignature('payOS: tên field không hợp lệ.');
        }
    }
}
