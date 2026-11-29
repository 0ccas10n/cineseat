<?php

declare(strict_types=1);

namespace App\Contracts\Payment;

/**
 * Cổng đòi `merchant_ref` theo định dạng riêng (payOS: `orderCode` số). Cổng không implement dùng chuỗi hex
 * ngẫu nhiên của `PaymentService`.
 */
interface GeneratesMerchantRef
{
    /** Ref ngẫu nhiên, không đoán được, tối đa 64 ký tự. */
    public function newMerchantRef(): string;
}
