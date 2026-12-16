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
 * Webhook payOS: POST JSON từ máy chủ payOS, ngoài nhóm `web` nên không đọc phiên và không kiểm CSRF; chữ ký trên
 * `data` là chốt xác thực. Body chứa tên và số tài khoản người chuyển nên không bao giờ ghi log.
 */
final class PayosWebhookController
{
    use PaymentResponses;

    private const MAX_BODY_BYTES = 16384;

    public function __invoke(Request $request, UnmatchedController $unmatched): HttpResponse
    {
        if (!AllowedMethods::payosEnabled()) {
            return $unmatched($request);
        }
        try {
            $gateway = $this->registry()->forProvider('payos');
        } catch (Throwable $e) {
            return $this->unavailable($e);
        }
        try {
            $raw = (string) $request->getContent();
            $body = strlen($raw) > self::MAX_BODY_BYTES ? null : json_decode($raw, true, 8);
            if (!is_array($body)) {
                return $this->rejectedNotification($request, 'payos', fn (): Response => $this->acknowledge($gateway, false, 'invalid'));
            }
            $verified = $gateway->verifyNotification([], $body, $raw);
            $result = $this->payments()->applyVerified('payos', $verified, $raw, 'ipn');

            // applyVerified chỉ trả về sau commit.
            return $this->acknowledge($gateway, true, $result->outcome);
        } catch (InvalidSignature) {
            return $this->rejectedNotification($request, 'payos', fn (): Response => $this->acknowledge($gateway, false, 'invalid'));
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
        error_log('[payments] payos webhook failure: ' . ExceptionSummary::of($e));

        return $this->acknowledge($gateway, false, 'error');
    }

    private function acknowledge(PaymentGateway $gateway, bool $accepted, string $reason): Response
    {
        $ack = $gateway->acknowledge(new NotificationOutcome($accepted, $reason));

        return new Response($ack->body, $ack->statusCode, $ack->headers + ['Cache-Control' => 'no-store']);
    }
}
