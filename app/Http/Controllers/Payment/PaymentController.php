<?php

declare(strict_types=1);

namespace App\Http\Controllers\Payment;

use App\Support\ExceptionSummary;
use App\Http\Controllers\UnmatchedController;
use App\Http\Middleware\VisitorApiGate;
use App\Http\Requests\Admin\FormBody;
use App\Services\AttemptLimiter;
use App\Services\IdempotencyClaim;
use App\Services\IdempotencyService;
use App\Services\Payment\PaymentException;
use App\Services\StaleIdempotencyLease;
use App\Services\Ticket\TicketQrRenderer;
use App\Services\VisitorService;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use LogicException;
use Symfony\Component\HttpFoundation\Response as HttpResponse;
use Throwable;
use UnexpectedValueException;

/**
 * Tạo attempt thanh toán, đọc trạng thái và trang chờ kết quả; quyền sở hữu và dữ liệu nằm trong service.
 *
 * `pay` giữ thứ tự kiểm cũ: phiên → CSRF → field → cổng → mã đơn → key → khóa mã hóa → rate limit (M8a) →
 * gia hạn phiên → claim. CSRF của framework không dùng vì nó cho qua request `same-origin` không có token.
 */
final class PaymentController
{
    use PaymentResponses;

    private const IDEMPOTENCY_ROUTE = 'POST /api/bookings/pay';

    private const FIELDS = ['booking_code', 'provider', '_token'];

    /** Tên ngân hàng theo mã BIN Napas cho phần chuyển khoản tay; mã lạ thì hiện mã. */
    private const BANKS = [
        '970422' => 'MB Bank (Ngân hàng TMCP Quân đội)',
        '970436' => 'Vietcombank',
        '970407' => 'Techcombank',
        '970416' => 'ACB',
        '970418' => 'BIDV',
        '970415' => 'VietinBank',
        '970432' => 'VPBank',
        '970423' => 'TPBank',
    ];

    public function pay(
        Request $request,
        VisitorService $visitors,
        IdempotencyService $idempotency,
        AttemptLimiter $limiter
    ): Response {
        $claim = null;
        try {
            [$userId, $sessionId] = $this->owner();
            $post = FormBody::of($request);
            if (!$this->hasValidToken($request, $post)) {
                return $this->error(403, 'invalid_csrf');
            }
            if (array_diff(array_keys($post), self::FIELDS) !== []) {
                return $this->error(400, 'forbidden_field');
            }
            $provider = $post['provider'] ?? null;
            if (!is_string($provider) || !in_array($provider, array_column($this->reads()->availableProviders(), 'code'), true)) {
                return $this->error(422, 'invalid_provider');
            }
            $code = $post['booking_code'] ?? null;
            if (!is_string($code) || preg_match('/\A[0-9a-f]{48}\z/D', $code) !== 1) {
                return $this->error(422, 'invalid_request');
            }
            $key = $request->server('HTTP_IDEMPOTENCY_KEY');
            if ($key !== null && (!is_string($key) || preg_match(IdempotencyService::KEY_PATTERN, $key) !== 1)) {
                return $this->error(422, 'invalid_idempotency_key');
            }
            // Thiếu khóa mã hóa phải thất bại trước claim, không để lại key processing.
            $payments = $this->payments();
            // Request bị từ chối ở trên không gia hạn visitor ở đây.
            $visitor = $visitors->current();
            if ($visitor === null || !$visitors->isActive($visitor)) {
                return $this->error(401, 'no_session');
            }
            $limited = VisitorApiGate::limit($limiter, $request, (int) $visitor->id, 'payment_start');
            if ($limited !== null) {
                return $limited;
            }
            $visitors->touch($visitor);
            if ($key !== null) {
                $claim = $idempotency->claim(IdempotencyService::sessionScope($sessionId), self::IDEMPOTENCY_ROUTE, $key,
                    IdempotencyService::hashPayload(['booking_code' => $code, 'provider' => $provider]));
                if ($claim->outcome === IdempotencyClaim::CONFLICT) {
                    return $this->error(409, 'idempotency_key_reused');
                }
                if ($claim->outcome === IdempotencyClaim::IN_PROGRESS) {
                    return $this->error(409, 'request_in_progress');
                }
                if ($claim->outcome === IdempotencyClaim::REPLAY) {
                    if ($claim->resourceType !== 'payment_transaction' || $claim->resourceId === null) {
                        throw new LogicException('Resource idempotency không thuộc thanh toán.');
                    }
                    $payment = $payments->replayAttempt($userId, $sessionId, $claim->resourceId);
                    $response = $this->payResponse(200, $code, $payment);
                    $response->headers->set('Idempotent-Replayed', 'true');

                    return $response;
                }
            }

            return $this->payResponse(201, $code, $payments->startAttempt(
                $code,
                $provider,
                $userId,
                $sessionId,
                $claim,
                $request->ip()
            ));
        } catch (UnexpectedValueException) {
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
                    $idempotency->fail((int) $claim->id, (string) $claim->leaseToken, $response->getStatusCode());
                } catch (Throwable $failure) {
                    error_log('[payments] idempotency release failure: ' . ExceptionSummary::of($failure));
                }
            }

            return $response;
        } catch (Throwable $e) {
            return $this->unavailable($e);
        }
    }

    public function status(Request $request, UnmatchedController $unmatched): HttpResponse
    {
        // Laravel khớp HEAD vào route GET; API này trả 405 (Q-P8-6).
        if ($request->getRealMethod() === 'HEAD') {
            return $unmatched($request);
        }

        return $this->read(function () use ($request): Response {
            [$userId, $sessionId] = $this->owner();
            $code = $request->query->all()['code'] ?? null;
            if (!is_string($code)) {
                return $this->error(422, 'invalid_request');
            }

            return $this->json(200, $this->reads()->status($userId, $sessionId, $code));
        });
    }

    public function returned(Request $request): Response
    {
        $response = $this->pageResponse($this->read(function () use ($request): Response {
            $provider = $request->query->all()['provider'] ?? null;
            if (!is_string($provider) || !in_array($provider, array_column($this->reads()->availableProviders(), 'code'), true)) {
                return $this->error(404, 'booking_not_found');
            }
            [$userId, $sessionId] = $this->owner();
            $query = $request->query->all();
            // payOS nối `code=00` vào URL quay về nên mã đơn của nó nằm ở `booking`; `code` là đường dự phòng của
            // checkout.js.
            $code = ($provider === 'payos' ? ($query['booking'] ?? null) : null) ?? $query['code'] ?? null;
            if (!is_string($code)) {
                return $this->error(422, 'invalid_request');
            }
            $status = $this->reads()->status($userId, $sessionId, $code);
            $transfer = $provider === 'payos' ? $this->transferView($userId, $sessionId, $code) : null;

            return $this->htmlPage('payments.return', [
                'status' => $status, 'provider' => $provider, 'message' => 'Đang tải…',
                'signed_in' => $userId === null ? '' : '1',
                // Nút hủy trên trang QR cần token CSRF của phiên và suất để đưa khách về trang chọn ghế.
                'showtime_id' => (string) $status['booking']['showtime_id'],
                'csrf_token' => (string) $request->session()->token(),
                'transfer' => $transfer === null ? '' : json_encode($transfer, JSON_THROW_ON_ERROR),
            ], 200);
        }));
        // URL quay về từ cổng mang chữ ký và mã giao dịch: không gửi sang trang khác, kể cả trang lỗi.
        $response->headers->set('Referrer-Policy', 'no-referrer');

        return $response;
    }

    /**
     * Token trong body (kể cả rỗng hay sai kiểu) thắng header; không nhận token ở query.
     *
     * @param array<array-key,mixed> $post
     */
    private function hasValidToken(Request $request, array $post): bool
    {
        $token = $post['_token'] ?? $request->server('HTTP_X_CSRF_TOKEN');
        $expected = $request->session()->token();

        return is_string($expected) && $expected !== '' && is_string($token) && hash_equals($expected, $token);
    }

    /**
     * QR và thông tin chuyển khoản payOS để khách trả ngay trên trang chờ. Không có thông tin chuyển khoản (lượt cũ)
     * thì chỉ còn link sang trang payOS.
     *
     * @return array<string,string>|null
     */
    private function transferView(?int $userId, int $sessionId, string $bookingCode): ?array
    {
        $link = $this->payments()->openPaymentLink($userId, $sessionId, $bookingCode);
        if ($link === null) {
            return null;
        }
        $transfer = $link['transfer'];
        if ($transfer === null) {
            return ['checkout_url' => $link['url']];
        }

        return [
            'checkout_url' => $link['url'],
            'qr' => (new TicketQrRenderer())->dataUri((string) $transfer['qrCode']),
            'bank' => self::BANKS[$transfer['bin']] ?? 'Mã ngân hàng ' . $transfer['bin'],
            'account_name' => (string) $transfer['accountName'],
            'account_number' => (string) $transfer['accountNumber'],
            'amount' => number_format((int) $transfer['amount'], 0, ',', '.') . ' đồng',
            'description' => (string) $transfer['description'],
        ];
    }

    /** @param array<string,mixed> $payment */
    private function payResponse(int $status, string $bookingCode, array $payment): Response
    {
        return $this->json($status, [
            'ok' => true, 'outcome' => $payment['outcome'], 'booking_code' => $bookingCode,
            'payment' => ['code' => $payment['paymentCode'], 'status' => $payment['status'], 'redirect_url' => $payment['redirectUrl']],
        ]);
    }
}
