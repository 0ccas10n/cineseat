<?php

declare(strict_types=1);

namespace App\Contracts\Payment;

/** Cổng cho phép đóng link còn chờ trả (M7 D10). Cổng không implement thì link sống tới hạn của cổng. */
interface CancelsPaymentLink
{
    /**
     * Yêu cầu cổng đóng link; không trả trạng thái: lượt chỉ đổi qua lượt query sau.
     *
     * @throws QueryFailed cổng không nhận yêu cầu (gồm link đã trả tiền)
     */
    public function cancelPayment(PaymentQuery $query): void;
}
