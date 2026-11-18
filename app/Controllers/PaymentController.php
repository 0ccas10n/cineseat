<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\AppContext;
use App\Core\Request;
use App\Core\Response;
use App\Core\View;
use App\Core\ExceptionSummary;
use App\Contracts\Payment\InvalidSignature;
use App\Contracts\Payment\UnsupportedProvider;
use App\Contracts\Payment\NotificationOutcome;
use App\Services\IdempotencyService;
use App\Services\IdempotencyClaim;
use App\Services\StaleIdempotencyLease;
use App\Services\Payment\PaymentException;
use App\Services\Payment\PaymentGatewayRegistry;
use App\Services\Payment\PaymentReadService;

/** Điều phối HTTP thanh toán; quyền sở hữu và dữ liệu nằm trong service. */
final class PaymentController
{
    public function __construct(
        private readonly AppContext $context,
        private readonly PaymentReadService $reads,
        private readonly IdempotencyService $idempotency,
        private readonly PaymentGatewayRegistry $registry,
        private readonly View $view,
        private readonly \Closure $paymentServiceFactory
    ) {
    }

    public function pay(Request $request): Response
    {
        $claim = null;
        try {
            [$userId, $sessionId] = $this->owner();
            $csrf = $request->getPost($this->context->csrf->fieldName()) ?? $request->getHeader($this->context->csrf->headerName());
            if (!$this->context->csrf->validateToken($sessionId, is_string($csrf) ? $csrf : null)) {
                return $this->error(403, 'invalid_csrf');
            }
            $post = $request->getPostParams();
            if (array_diff(array_keys($post), ['booking_code', 'provider', $this->context->csrf->fieldName()]) !== []) {
                return $this->error(400, 'forbidden_field');
            }
            $provider = $request->getPost('provider');
            if (!is_string($provider) || !in_array($provider, array_column($this->reads->availableProviders(), 'code'), true)) {
                return $this->error(422, 'invalid_provider');
            }
            $code = $request->getPost('booking_code');
            if (!is_string($code) || preg_match('/\A[0-9a-f]{48}\z/D', $code) !== 1) {
                return $this->error(422, 'invalid_request');
            }
            $key = $request->getHeader('Idempotency-Key');
            if ($key !== null && preg_match(IdempotencyService::KEY_PATTERN, $key) !== 1) {
                return $this->error(422, 'invalid_idempotency_key');
            }
            // Thiếu khóa mã hóa phải thất bại trước claim, không để lại key processing.
            $payments = ($this->paymentServiceFactory)();
            if (!$this->context->refreshSession()) {
                return $this->error(401, 'no_session');
            }
            if ($key !== null) {
                $claim = $this->idempotency->claim(IdempotencyService::sessionScope($sessionId), 'POST /api/bookings/pay', $key,
                    IdempotencyService::hashPayload(['booking_code' => $code, 'provider' => $provider]));
                if ($claim->outcome === IdempotencyClaim::CONFLICT) {
                    return $this->error(409, 'idempotency_key_reused');
                }
                if ($claim->outcome === IdempotencyClaim::IN_PROGRESS) {
                    return $this->error(409, 'request_in_progress');
                }
                if ($claim->outcome === IdempotencyClaim::REPLAY) {
                    if ($claim->resourceType !== 'payment_transaction' || $claim->resourceId === null) {
                        throw new \LogicException('Resource idempotency không thuộc thanh toán.');
                    }
                    $payment = $payments->replayAttempt($userId, $sessionId, $claim->resourceId);
                    return $this->payResponse(200, $code, $payment)->withHeader('Idempotent-Replayed', 'true');
                }
            }
            return $this->payResponse(201, $code, $payments->startAttempt($code, $provider, $userId, $sessionId, $claim));
        } catch (\UnexpectedValueException) {
            return $this->error(401, 'no_session');
        } catch (StaleIdempotencyLease) {
            return $this->error(409, 'request_in_progress');
        } catch (PaymentException $e) {
            $response = match ($e->reason()) {
                PaymentException::BOOKING_NOT_FOUND => $this->error(404, 'booking_not_found'),
                PaymentException::PROVIDER_NOT_ALLOWED => $this->error(422, 'invalid_provider'),
                PaymentException::BOOKING_NOT_PENDING => $this->error(409, 'booking_not_pending'),
                PaymentException::ATTEMPT_IN_PROGRESS => $this->error(409, 'attempt_in_progress'),
                PaymentException::PAYMENT_WINDOW_TOO_SHORT => $this->error(409, 'payment_window_too_short'),
                default => $this->unavailable($e),
            };
            // Service chỉ trả lỗi client sau rollback xác nhận trước resource; 5xx/stale không nhả key.
            if ($e->isClientError() && $claim?->outcome === IdempotencyClaim::CLAIMED) {
                try {
                    $this->idempotency->fail((int) $claim->id, (string) $claim->leaseToken, $response->getStatus());
                } catch (\Throwable $failure) {
                    error_log('[payments] idempotency release failure: ' . ExceptionSummary::of($failure));
                }
            }
            return $response;
        } catch (\Throwable $e) {
            return $this->unavailable($e);
        }
    }

    private function payResponse(int $status, string $bookingCode, array $payment): Response
    {
        return $this->json($status, [
            'ok' => true, 'outcome' => $payment['outcome'], 'booking_code' => $bookingCode,
            'payment' => ['code' => $payment['paymentCode'], 'status' => $payment['status'], 'redirect_url' => $payment['redirectUrl']],
        ]);
    }
    public function status(Request $request): Response
    {
        return $this->read(function () use ($request): Response {
            [$userId, $sessionId] = $this->owner();
            $code = $request->getQuery('code');
            if (!is_string($code)) {
                return $this->error(422, 'invalid_request');
            }
            return $this->json(200, $this->reads->status($userId, $sessionId, $code));
        });
    }

    public function returned(Request $request): Response
    {
        return $this->pageResponse($this->read(function () use ($request): Response {
            $provider = $request->getQuery('provider');
            if (!is_string($provider) || !in_array($provider, array_column($this->reads->availableProviders(), 'code'), true)) {
                return $this->error(404, 'booking_not_found');
            }
            [$userId, $sessionId] = $this->owner();
            $code = $request->getQuery('code');
            if (!is_string($code)) {
                return $this->error(422, 'invalid_request');
            }
            $status = $this->reads->status($userId, $sessionId, $code);
            return new Response(200, ['Content-Type' => 'text/html; charset=utf-8', 'Cache-Control' => 'no-store'],
                $this->view->render('payment/return', ['status' => $status, 'provider' => $provider, 'message' => 'Đang tải…']));
        }));
    }

    public function fakePay(Request $request): Response
    {
        return $this->pageResponse($this->read(function () use ($request): Response {
            [$userId, $sessionId] = $this->owner();
            $link = $this->registry->verifyFakePaymentLink($request->getQueryParams());
            $payment = $this->reads->fakePayment($userId, $sessionId, $link['merchantRef']);
            if ($payment['amountVnd'] !== $link['amountVnd']) {
                return $this->error(404, 'booking_not_found');
            }
            $fields = [];
            foreach (['success', 'fail'] as $result) {
                $fields[$result] = $this->registry->fakeNotificationFields($payment['merchantRef'], $payment['amountVnd'], $result);
            }
            return new Response(200, [
                'Content-Type' => 'text/html; charset=utf-8', 'Cache-Control' => 'no-store', 'Referrer-Policy' => 'no-referrer',
            ], $this->view->render('payment/fake', ['payment' => $payment, 'fields' => $fields]));
        }))->withHeader('Referrer-Policy', 'no-referrer');
    }

    /** Chỉ hai trang HTML đổi cách hiển thị lỗi; API tiếp tục giữ JSON. */
    private function pageResponse(Response $response): Response
    {
        if ($response->getStatus() < 400) {
            return $response;
        }
        $status = $response->getStatus();
        if ($status === 401) {
            $html = $this->view->render('payment/return', [
                'page_title' => '401 — Hết phiên làm việc',
                'status' => ['booking' => ['code' => '']], 'provider' => '',
                'message' => 'Bạn đã hết phiên làm việc. Vui lòng đăng nhập lại hoặc về trang chủ.',
            ]);
        } else {
            // Input/link lỗi dùng cùng một trang 404, không phân biệt đơn có tồn tại.
            $status = $status >= 500 ? 503 : 404;
            if ($status === 503) {
                $this->view->setLayout('');
            }
            $html = $this->view->render($status === 503 ? 'health/unavailable' : 'errors/404', [
                'page_title' => $status === 503 ? '503 — Service Unavailable' : '404 — Không tìm thấy trang',
            ]);
        }
        return new Response($status, ['Content-Type' => 'text/html; charset=utf-8', 'Cache-Control' => 'no-store'], $html);
    }
    public function fakeIpn(Request $request): Response
    {
        try {
            $contentType = $request->getAttribute('__contentType') ?? $request->getHeader('Content-Type') ?? '';
            if (!is_string($contentType) || strtolower(trim(explode(';', $contentType, 2)[0])) !== 'application/x-www-form-urlencoded') {
                return $this->error(415, 'unsupported_media_type');
            }
            $raw = $request->getRawBody() ?? '';
            if (strlen($raw) > 8192) {
                return $this->error(413, 'payload_too_large');
            }
            $body = $request->getPostParams();
            foreach ($body as $value) {
                if (!is_string($value)) {
                    return $this->error(400, 'invalid_request');
                }
            }
            $gateway = $this->registry->forProvider('fake');
            $verified = $gateway->verifyNotification($request->getQueryParams(), $body, $raw);
            $payments = ($this->paymentServiceFactory)();
            $result = $payments->applyVerified('fake', $verified, $raw, 'ipn');
            // applyVerified chỉ return sau commit; mọi exception phía trên không được ACK accepted.
            $ack = $gateway->acknowledge(new NotificationOutcome(true, $result->outcome));
            return new Response($ack->statusCode, $ack->headers + ['Cache-Control' => 'no-store'], $ack->body);
        } catch (InvalidSignature) {
            return $this->error(400, 'invalid_signature');
        } catch (UnsupportedProvider) {
            return $this->error(404, 'booking_not_found');
        } catch (PaymentException $e) {
            if ($e->reason() === PaymentException::NOTIFICATION_TRANSACTION_NOT_FOUND) {
                return $this->error(404, 'booking_not_found');
            }
            return $this->unavailable($e);
        } catch (\PDOException $e) {
            $response = $this->unavailable($e);
            return in_array((int) ($e->errorInfo[1] ?? 0), [1213, 1205], true)
                ? $response->withHeader('Retry-After', '1') : $response;
        } catch (\Throwable $e) {
            return $this->unavailable($e);
        }
    }

    private function owner(): array
    {
        $session = $this->context->currentSessionRow();
        if ($session === null) {
            throw new \UnexpectedValueException('no_session');
        }
        return [$session['user_id'] === null ? null : (int) $session['user_id'], (int) $session['id']];
    }

    private function read(callable $work): Response
    {
        try {
            return $work();
        } catch (\UnexpectedValueException) {
            return $this->error(401, 'no_session');
        } catch (\InvalidArgumentException) {
            return $this->error(422, 'invalid_request');
        } catch (InvalidSignature) {
            return $this->error(400, 'invalid_signature');
        } catch (UnsupportedProvider) {
            return $this->error(404, 'booking_not_found');
        } catch (PaymentException $e) {
            if ($e->reason() === PaymentException::BOOKING_NOT_FOUND) {
                return $this->error(404, 'booking_not_found');
            }
            return $this->unavailable($e);
        } catch (\Throwable $e) {
            return $this->unavailable($e);
        }
    }

    private function unavailable(\Throwable $e): Response
    {
        error_log('[payments] unavailable: ' . ExceptionSummary::of($e));
        return $this->error(503, 'service_unavailable');
    }

    private function error(int $status, string $error): Response
    {
        return $this->json($status, ['ok' => false, 'error' => $error]);
    }

    private function json(int $status, array $body): Response
    {
        return new Response($status, ['Content-Type' => 'application/json; charset=utf-8', 'Cache-Control' => 'no-store'],
            json_encode($body, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
    }
}
