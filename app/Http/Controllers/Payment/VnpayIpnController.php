<?php

declare(strict_types=1);

namespace App\Http\Controllers\Payment;

use App\Contracts\Payment\InvalidSignature;
use App\Contracts\Payment\NotificationOutcome;
use App\Contracts\PaymentGateway;
use App\Http\Controllers\UnmatchedController;
use App\Http\Routing\AllowedMethods;
use App\Services\Payment\PaymentException;
use App\Support\ExceptionSummary;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Symfony\Component\HttpFoundation\Response as HttpResponse;
use Throwable;

/**
 * IPN của VNPay: GET từ máy chủ VNPay, ngoài nhóm `web` nên không đọc phiên và không kiểm CSRF; chữ ký là chốt
 * xác thực. Mọi kết quả xử lý trả HTTP 200 với `RspCode`; VNPay gọi lại khi mã khác `00`/`02`.
 */
final class VnpayIpnController
{
    use PaymentResponses;

    private const MAX_QUERY_BYTES = 8192;

    public function __invoke(Request $request, UnmatchedController $unmatched): HttpResponse
    {
        // Cổng tắt, hoặc HEAD (Laravel khớp HEAD vào route GET): trả như path không nhận request này.
        if (!AllowedMethods::vnpayEnabled() || $request->getRealMethod() === 'HEAD') {
            return $unmatched($request);
        }
        try {
            $gateway = $this->registry()->forProvider('vnpay');
        } catch (Throwable $e) {
            return $this->unavailable($e);
        }
        try {
            $raw = (string) $request->server('QUERY_STRING', '');
            if (strlen($raw) > self::MAX_QUERY_BYTES) {
                return $this->rejectedNotification($request, 'vnpay', fn (): Response => $this->acknowledge($gateway, false, 'invalid'));
            }
            $verified = $gateway->verifyNotification($request->query->all(), [], $raw);
            $result = $this->payments()->applyVerified('vnpay', $verified, $raw, 'ipn');

            // applyVerified chỉ trả về sau commit.
            return $this->acknowledge($gateway, true, $result->outcome);
        } catch (InvalidSignature) {
            return $this->rejectedNotification($request, 'vnpay', fn (): Response => $this->acknowledge($gateway, false, 'invalid'));
        } catch (PaymentException $e) {
            if ($e->reason() === PaymentException::NOTIFICATION_TRANSACTION_NOT_FOUND) {
                return $this->acknowledge($gateway, false, 'not_found');
            }

            return $this->failed($gateway, $e);
        } catch (Throwable $e) {
            return $this->failed($gateway, $e);
        }
    }

    private function failed(PaymentGateway $gateway, Throwable $e): Response
    {
        error_log('[payments] vnpay ipn failure: ' . ExceptionSummary::of($e));

        return $this->acknowledge($gateway, false, 'error');
    }

    private function acknowledge(PaymentGateway $gateway, bool $accepted, string $reason): Response
    {
        $ack = $gateway->acknowledge(new NotificationOutcome($accepted, $reason));

        return new Response($ack->body, $ack->statusCode, $ack->headers + ['Cache-Control' => 'no-store']);
    }
}
