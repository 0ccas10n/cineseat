<?php

declare(strict_types=1);

namespace App\Http\Controllers\Payment;

use App\Contracts\Payment\InvalidSignature;
use App\Contracts\Payment\NotificationOutcome;
use App\Contracts\Payment\UnsupportedProvider;
use App\Services\Payment\PaymentException;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use PDOException;
use Throwable;

/**
 * Cổng giả lập (dev/test): trang chọn kết quả và IPN. Route chỉ tới được controller ngoài production khi cổng
 * `fake` được bật (`RequireFakeGateway`). IPN nằm ngoài nhóm `web` nên không đọc phiên và không kiểm CSRF; chữ ký là chốt xác thực.
 */
final class FakePaymentController
{
    use PaymentResponses;

    private const MAX_IPN_BYTES = 8192;

    public function page(Request $request): Response
    {
        $response = $this->pageResponse($this->read(function () use ($request): Response {
            [$userId, $sessionId] = $this->owner();
            $registry = $this->registry();
            $link = $registry->verifyFakePaymentLink($request->query->all());
            $payment = $this->reads()->fakePayment($userId, $sessionId, $link['merchantRef']);
            if ($payment['amountVnd'] !== $link['amountVnd']) {
                return $this->error(404, 'booking_not_found');
            }
            $fields = [];
            foreach (['success', 'fail'] as $result) {
                $fields[$result] = $registry->fakeNotificationFields($payment['merchantRef'], $payment['amountVnd'], $result);
            }

            return $this->htmlPage('payments.fake', [
                'payment' => $payment,
                'fields' => $fields,
                'returnUrl' => '/payments/return?' . http_build_query(['provider' => 'fake', 'code' => $payment['bookingCode']]),
            ], 200);
        }));
        // Link thanh toán mang chữ ký: không gửi sang trang khác, kể cả trang lỗi.
        $response->headers->set('Referrer-Policy', 'no-referrer');

        return $response;
    }

    public function ipn(Request $request): Response
    {
        try {
            $contentType = (string) $request->server('CONTENT_TYPE', '');
            if (strtolower(trim(explode(';', $contentType, 2)[0])) !== 'application/x-www-form-urlencoded') {
                return $this->rejectedNotification($request, 'fake', fn (): Response => $this->error(415, 'unsupported_media_type'));
            }
            $raw = (string) $request->getContent();
            if (strlen($raw) > self::MAX_IPN_BYTES) {
                return $this->rejectedNotification($request, 'fake', fn (): Response => $this->error(413, 'payload_too_large'));
            }
            $body = $request->request->all();
            foreach ($body as $value) {
                if (!is_string($value)) {
                    return $this->rejectedNotification($request, 'fake', fn (): Response => $this->error(400, 'invalid_request'));
                }
            }
            $gateway = $this->registry()->forProvider('fake');
            $verified = $gateway->verifyNotification($request->query->all(), $body, $raw);
            $result = $this->payments()->applyVerified('fake', $verified, $raw, 'ipn');
            // applyVerified chỉ return sau commit; mọi exception phía trên không được ACK accepted.
            $ack = $gateway->acknowledge(new NotificationOutcome(true, $result->outcome));

            return new Response($ack->body, $ack->statusCode, $ack->headers + ['Cache-Control' => 'no-store']);
        } catch (InvalidSignature) {
            return $this->rejectedNotification($request, 'fake', fn (): Response => $this->error(400, 'invalid_signature'));
        } catch (UnsupportedProvider) {
            return $this->error(404, 'booking_not_found');
        } catch (PaymentException $e) {
            if ($e->reason() === PaymentException::NOTIFICATION_TRANSACTION_NOT_FOUND) {
                return $this->error(404, 'booking_not_found');
            }

            return $this->unavailable($e);
        } catch (PDOException $e) {
            $response = $this->unavailable($e);
            if (in_array((int) ($e->errorInfo[1] ?? 0), [1213, 1205], true)) {
                $response->headers->set('Retry-After', '1');
            }

            return $response;
        } catch (Throwable $e) {
            return $this->unavailable($e);
        }
    }
}
