<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\ExceptionSummary;
use App\Core\AppContext;
use App\Core\Request;
use App\Core\Response;
use App\Services\HoldException;
use App\Services\HoldService;
use App\Services\IdempotencyClaim;
use App\Services\IdempotencyService;
use App\Services\StaleIdempotencyLease;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use Throwable;

/**
 * API giữ ghế (Task 4.3, bước 6 integration plan) — JSON qua front controller.
 *
 * - `GET  /api/holds/current?showtime_id=N[&start=1]` — hold hiện tại + CSRF token.
 *   Không có session thì chỉ tạo guest khi `start=1` (khách bấm "Giữ ghế"), để người
 *   chỉ xem sơ đồ không sinh hàng `user_sessions`.
 * - `POST /api/holds` (`showtime_id`, `seat_ids[]`), `POST /api/holds/replace`
 *   (`code`, `seat_ids[]`), `POST /api/holds/release` (`code`).
 * - `POST /api/holds` nhận header tuỳ chọn `Idempotency-Key` (F1a): gửi lại cùng key + payload
 *   trả lại hold cũ (`Idempotent-Replayed: true`), khác payload/đang xử lý ⇒ 409.
 *
 * Session, CSRF và rate limit do before-hook `/api/holds` kiểm trước handler; owner
 * luôn là session server, không đọc từ body. Response không chứa id nội bộ.
 */
final class HoldController
{
    private const JSON = 'application/json; charset=utf-8';
    private const CANONICAL_ID = '/\A[1-9][0-9]{0,18}\z/D';
    private const IDEMPOTENCY_ROUTE = 'POST /api/holds';

    public function __construct(
        private readonly AppContext $context,
        private readonly HoldService $holds,
        private readonly IdempotencyService $idempotency
    ) {
    }

    public function current(Request $request): Response
    {
        try {
            $showtimeId = $this->id($request->getQuery('showtime_id'));
            $start = $request->getQuery('start');
            if ($start !== null && $start !== '1') {
                throw new InvalidArgumentException('start chỉ nhận 1.');
            }
        } catch (InvalidArgumentException) {
            return $this->error(422, 'invalid_request');
        }

        try {
            $sessionId = $this->sessionId();
            if ($sessionId === null && $start === '1') {
                $sessionId = (int) $this->context->createGuestSession($request)['id'];
            }
            if ($sessionId === null) {
                return $this->json(200, [
                    'ok' => true,
                    'csrf_token' => null,
                    'csrf_header' => $this->context->csrf->headerName(),
                    'hold' => null,
                    'server_now' => $this->rfc3339($this->holds->serverNow()),
                ]);
            }

            $hold = $this->holds->current($sessionId, $showtimeId);
            return $this->json(200, [
                'ok' => true,
                'csrf_token' => $this->context->csrf->getOrCreateToken($sessionId),
                // Tên header do server cấu hình, để JS không tự đoán.
                'csrf_header' => $this->context->csrf->headerName(),
                'hold' => $hold === null ? null : $this->holdJson($hold),
                'server_now' => $this->rfc3339($hold['serverNow'] ?? $this->holds->serverNow()),
            ]);
        } catch (Throwable $e) {
            return $this->unavailable('current', $e);
        }
    }

    public function create(Request $request): Response
    {
        try {
            $showtimeId = $this->id($request->getPost('showtime_id'));
            $seatIds = $this->seatIds($request->getPost('seat_ids'));
        } catch (InvalidArgumentException) {
            return $this->error(422, 'invalid_request');
        } catch (HoldException $e) {
            return $this->holdError('create', $e);
        }

        // D1: header tuỳ chọn; có mà sai dạng ⇒ 422 trước khi chạm DB idempotency.
        $idempotencyKey = $request->getHeader('Idempotency-Key');
        if ($idempotencyKey !== null && preg_match(IdempotencyService::KEY_PATTERN, $idempotencyKey) !== 1) {
            return $this->error(422, 'invalid_idempotency_key');
        }
        if ($idempotencyKey === null) {
            return $this->run('create', function () use ($showtimeId, $seatIds): Response {
                $view = $this->holds->create($this->requireSession(), $showtimeId, $seatIds);
                return $this->json($view['outcome'] === HoldService::CREATED ? 201 : 200, $this->viewPayload($view));
            });
        }

        return $this->createIdempotent($showtimeId, $seatIds, $idempotencyKey);
    }

    public function replace(Request $request): Response
    {
        try {
            $code = $this->code($request->getPost('code'));
            $seatIds = $this->seatIds($request->getPost('seat_ids'));
        } catch (InvalidArgumentException) {
            return $this->error(422, 'invalid_request');
        } catch (HoldException $e) {
            return $this->holdError('replace', $e);
        }

        return $this->run('replace', fn (): Response => $this->json(
            200,
            $this->viewPayload($this->holds->replace($this->requireSession(), $code, $seatIds))
        ));
    }

    public function release(Request $request): Response
    {
        try {
            $code = $this->code($request->getPost('code'));
        } catch (InvalidArgumentException) {
            return $this->error(422, 'invalid_request');
        }

        return $this->run('release', function () use ($code): Response {
            $result = $this->holds->release($this->requireSession(), $code);
            return $this->json(200, ['ok' => true, 'status' => $result['status'], 'code' => $result['publicCode']]);
        });
    }

    /** Phản hồi lỗi JSON dùng chung cho before-hook `/api/holds`. */
    public function error(int $status, string $error, array $extra = []): Response
    {
        return $this->json($status, ['ok' => false, 'error' => $error] + $extra);
    }

    /**
     * Luồng `POST /api/holds` có Idempotency-Key (F1a): claim (tx ngắn riêng) → replay/409, hoặc
     * business tx với completion cùng commit. Chỉ lỗi 4xx xác định mới `fail()` để nhả key;
     * commit không xác định / lỗi khác để lease tự hết hạn.
     *
     * @param list<int> $seatIds
     */
    private function createIdempotent(int $showtimeId, array $seatIds, string $key): Response
    {
        // D8: payload canonical = tập ghế đã sắp (không khử trùng), nên đảo thứ tự vẫn cùng hash.
        $canonicalSeats = $seatIds;
        sort($canonicalSeats);
        try {
            $sessionId = $this->requireSession();
            $claim = $this->idempotency->claim(
                IdempotencyService::sessionScope($sessionId),
                self::IDEMPOTENCY_ROUTE,
                $key,
                IdempotencyService::hashPayload(['showtime_id' => $showtimeId, 'seat_ids' => $canonicalSeats])
            );
        } catch (Throwable $e) {
            return $this->unavailable('create.claim', $e);
        }

        return match ($claim->outcome) {
            IdempotencyClaim::CONFLICT => $this->error(409, 'idempotency_key_reused'),
            IdempotencyClaim::IN_PROGRESS => $this->error(409, 'request_in_progress'),
            IdempotencyClaim::REPLAY => $this->replayed($sessionId, $claim),
            default => $this->createClaimed($sessionId, $showtimeId, $seatIds, $claim),
        };
    }

    /** @param list<int> $seatIds */
    private function createClaimed(int $sessionId, int $showtimeId, array $seatIds, IdempotencyClaim $claim): Response
    {
        try {
            $view = $this->holds->create($sessionId, $showtimeId, $seatIds, $claim);
            return $this->json($view['outcome'] === HoldService::CREATED ? 201 : 200, $this->viewPayload($view));
        } catch (StaleIdempotencyLease) {
            // D6: request khác đã tiếp quản key; không fail (key không còn của mình).
            return $this->error(409, 'request_in_progress');
        } catch (HoldException $e) {
            $response = $this->holdError('create', $e);
            if ($e->isClientError()) {
                $this->releaseKey($claim, $response->getStatus());
            }
            return $response;
        } catch (Throwable $e) {
            return $this->unavailable('create', $e);
        }
    }

    /** Nhả key sau 4xx xác định; lỗi ở đây chỉ log — client vẫn nhận 4xx gốc, key tự hết lease. */
    private function releaseKey(IdempotencyClaim $claim, int $status): void
    {
        try {
            $this->idempotency->fail((int) $claim->id, (string) $claim->leaseToken, $status);
        } catch (Throwable $e) {
            error_log('[holds.create] idempotency fail() lỗi: ' . ExceptionSummary::of($e));
        }
    }

    /** D5: dựng response replay từ trạng thái hiện tại của hold; luôn kèm `Idempotent-Replayed`. */
    private function replayed(int $sessionId, IdempotencyClaim $claim): Response
    {
        try {
            if ($claim->resourceType !== 'seat_hold') {
                throw new \LogicException("Key idempotency của hold trỏ tới resource '{$claim->resourceType}'.");
            }
            $view = $this->holds->replay($sessionId, (int) $claim->resourceId, (int) $claim->httpStatus);
        } catch (Throwable $e) {
            return $this->unavailable('create.replay', $e);
        }

        $response = match ($view['status']) {
            'expired' => $this->error(410, 'hold_expired'),
            // Hold còn sống ⇒ status đã lưu; released/consumed không phải lỗi của request gốc ⇒ 200.
            'active' => $this->json((int) $claim->httpStatus, $this->viewPayload($view)),
            default => $this->json(200, $this->viewPayload($view)),
        };
        return $response->withHeader('Idempotent-Replayed', 'true');
    }

    /** @param callable():Response $work */
    private function run(string $operation, callable $work): Response
    {
        try {
            return $work();
        } catch (HoldException $e) {
            return $this->holdError($operation, $e);
        } catch (Throwable $e) {
            return $this->unavailable($operation, $e);
        }
    }

    private function holdError(string $operation, HoldException $e): Response
    {
        $context = $e->context();
        $seatIds = isset($context['seat_ids']) ? ['seat_ids' => $context['seat_ids']] : [];

        return match ($e->reason()) {
            HoldException::INVALID_SEATS => $this->error(422, 'invalid_seats', $seatIds),
            HoldException::SHOWTIME_NOT_ON_SALE => $this->error(409, 'showtime_not_on_sale'),
            HoldException::SEATS_UNAVAILABLE => $this->error(409, 'seats_unavailable', $seatIds),
            HoldException::ACTIVE_HOLD_EXISTS => $this->error(409, 'active_hold_exists', ['code' => $context['public_code'] ?? null] + $seatIds),
            HoldException::HOLD_NOT_FOUND => $this->error(404, 'hold_not_found'),
            HoldException::HOLD_EXPIRED => $this->error(410, 'hold_expired'),
            HoldException::HOLD_NOT_ACTIVE => $this->error(409, 'hold_not_active'),
            HoldException::COMMIT_OUTCOME_UNKNOWN => $this->commitUnknown($operation, $e),
            default => $this->unavailable($operation, $e),
        };
    }

    private function commitUnknown(string $operation, HoldException $e): Response
    {
        error_log("[holds.{$operation}] commit outcome unknown: " . ExceptionSummary::of($e));
        return $this->error(503, 'commit_outcome_unknown');
    }

    private function unavailable(string $operation, Throwable $e): Response
    {
        error_log("[holds.{$operation}] unavailable: " . ExceptionSummary::of($e));
        return $this->error(503, 'service_unavailable');
    }

    private function sessionId(): ?int
    {
        $session = $this->context->currentSessionRow();
        return $session === null ? null : (int) $session['id'];
    }

    private function requireSession(): int
    {
        // Before-hook đã trả 401 cho POST không session; thiếu ở đây là route bị gọi ngoài hook.
        return $this->sessionId() ?? throw new \LogicException('Thiếu session cho thao tác giữ ghế.');
    }

    private function id(mixed $value): int
    {
        if (!is_string($value) || preg_match(self::CANONICAL_ID, $value) !== 1) {
            throw new InvalidArgumentException('id phải là số nguyên dương.');
        }
        $parsed = filter_var($value, FILTER_VALIDATE_INT);
        if ($parsed === false) {
            throw new InvalidArgumentException('id vượt miền số nguyên.');
        }
        return $parsed;
    }

    /**
     * `seat_ids[]` là mảng chuỗi id. Quá MAX_SEATS phần tử bị chặn ở đây (không chuyển
     * mảng lớn xuống service); số lượng/trùng còn lại do service kiểm.
     *
     * @return list<int>
     */
    private function seatIds(mixed $value): array
    {
        if (!is_array($value) || !array_is_list($value)) {
            throw new InvalidArgumentException('seat_ids phải là mảng.');
        }
        if (count($value) > HoldService::MAX_SEATS) {
            throw HoldException::of(HoldException::INVALID_SEATS, 'Quá số ghế tối đa.', ['count' => count($value)]);
        }
        return array_map(fn (mixed $id): int => $this->id($id), $value);
    }

    private function code(mixed $value): string
    {
        if (!is_string($value)) {
            throw new InvalidArgumentException('code phải là chuỗi.');
        }
        return $value;
    }

    /** @param array<string,mixed> $view */
    private function viewPayload(array $view): array
    {
        return [
            'ok' => true,
            'outcome' => $view['outcome'],
            'hold' => $this->holdJson($view),
            'server_now' => $this->rfc3339($view['serverNow']),
        ];
    }

    /** @param array<string,mixed> $view */
    private function holdJson(array $view): array
    {
        return [
            'code' => $view['publicCode'],
            'showtime_id' => $view['showtimeId'],
            'seat_ids' => $view['seatIds'],
            'status' => $view['status'],
            'expires_at' => $this->rfc3339($view['expiresAt']),
            'hard_expires_at' => $this->rfc3339($view['hardExpiresAt']),
        ];
    }

    /** `Y-m-d H:i:s[.u]` UTC từ DB → RFC 3339 microsecond `…Z` như API admin. */
    private function rfc3339(string $value): string
    {
        return (new DateTimeImmutable($value, new DateTimeZone('UTC')))->format('Y-m-d\TH:i:s.u\Z');
    }

    /** @param array<string,mixed> $payload */
    private function json(int $status, array $payload): Response
    {
        return new Response($status, ['Content-Type' => self::JSON], json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
    }
}
