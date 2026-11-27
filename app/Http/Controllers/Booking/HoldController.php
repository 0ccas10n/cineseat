<?php

declare(strict_types=1);

namespace App\Http\Controllers\Booking;

use App\Core\Database;
use App\Core\ExceptionSummary;
use App\Http\Requests\Booking\HoldCreateRequest;
use App\Http\Requests\Booking\HoldCurrentRequest;
use App\Http\Requests\Booking\HoldReleaseRequest;
use App\Http\Requests\Booking\HoldReplaceRequest;
use App\Services\HoldException;
use App\Services\HoldService;
use App\Services\IdempotencyClaim;
use App\Services\IdempotencyService;
use App\Services\StaleIdempotencyLease;
use App\Services\VisitorService;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use LogicException;
use Throwable;

/**
 * API giữ ghế (JSON).
 *
 * - `GET  /api/holds/current?showtime_id=N[&start=1]` — hold hiện tại + CSRF token. Không có visitor
 *   thì chỉ tạo khi `start=1` (khách bấm "Giữ ghế"), để người chỉ xem sơ đồ không sinh `user_sessions`.
 * - `POST /api/holds` (`showtime_id`, `seat_ids[]`), `POST /api/holds/replace` (`code`, `seat_ids[]`),
 *   `POST /api/holds/release` (`code`).
 * - `POST /api/holds` nhận header tuỳ chọn `Idempotency-Key` (F1a): gửi lại cùng key + payload trả lại
 *   hold cũ (`Idempotent-Replayed: true`), khác payload/đang xử lý ⇒ 409.
 *
 * Phiên, CSRF và rate limit do VisitorApiGate kiểm trước; owner luôn là visitor của phiên server,
 * không đọc từ body. Response không chứa id nội bộ.
 */
final class HoldController
{
    use FormatsBookingResponses;

    private const IDEMPOTENCY_ROUTE = 'POST /api/holds';
    private const CSRF_HEADER = 'X-CSRF-Token';

    private readonly HoldService $holds;
    private readonly IdempotencyService $idempotency;

    public function __construct(Database $database, private readonly VisitorService $visitors)
    {
        // Cùng một Database để completion idempotency nằm trong transaction của hold.
        $this->holds = new HoldService($database);
        $this->idempotency = new IdempotencyService($database);
    }

    public function current(HoldCurrentRequest $request): Response
    {
        $showtimeId = $request->showtimeId();
        try {
            $sessionId = $this->visitorId();
            if ($sessionId === null && $request->startRequested()) {
                $sessionId = (int) $this->visitors->ensure()->id;
            }
            if ($sessionId === null) {
                return $this->json(200, [
                    'ok' => true,
                    'csrf_token' => null,
                    'csrf_header' => self::CSRF_HEADER,
                    'hold' => null,
                    'server_now' => $this->rfc3339($this->holds->serverNow()),
                ]);
            }

            $hold = $this->holds->current($sessionId, $showtimeId);

            return $this->json(200, [
                'ok' => true,
                'csrf_token' => (string) $request->session()->token(),
                // Tên header do server cấp, để JS không tự đoán.
                'csrf_header' => self::CSRF_HEADER,
                'hold' => $hold === null ? null : $this->holdJson($hold),
                'server_now' => $this->rfc3339($hold['serverNow'] ?? $this->holds->serverNow()),
            ]);
        } catch (Throwable $e) {
            return $this->unavailable('current', $e);
        }
    }

    public function create(HoldCreateRequest $request): Response
    {
        $showtimeId = $request->showtimeId();
        $seatIds = $request->seatIds();

        // D1: header tuỳ chọn; có mà sai dạng ⇒ 422 trước khi chạm DB idempotency.
        $key = $this->idempotencyKey($request);
        if ($key === false) {
            return $this->error(422, 'invalid_idempotency_key');
        }
        if ($key === null) {
            return $this->run('create', function () use ($showtimeId, $seatIds): Response {
                $view = $this->holds->create($this->requireVisitorId(), $showtimeId, $seatIds);

                return $this->json($view['outcome'] === HoldService::CREATED ? 201 : 200, $this->viewPayload($view));
            });
        }

        return $this->createIdempotent($showtimeId, $seatIds, $key);
    }

    public function replace(HoldReplaceRequest $request): Response
    {
        return $this->run('replace', fn (): Response => $this->json(200, $this->viewPayload(
            $this->holds->replace($this->requireVisitorId(), $request->holdCode(), $request->seatIds())
        )));
    }

    public function release(HoldReleaseRequest $request): Response
    {
        return $this->run('release', function () use ($request): Response {
            $result = $this->holds->release($this->requireVisitorId(), $request->holdCode());

            return $this->json(200, ['ok' => true, 'status' => $result['status'], 'code' => $result['publicCode']]);
        });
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
            $sessionId = $this->requireVisitorId();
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
                $this->releaseKey($claim, $response->getStatusCode());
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
                throw new LogicException("Key idempotency của hold trỏ tới resource '{$claim->resourceType}'.");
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

        return $response->header('Idempotent-Replayed', 'true');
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

    private function visitorId(): ?int
    {
        $visitor = $this->visitors->current();

        return $visitor === null ? null : (int) $visitor->id;
    }

    private function requireVisitorId(): int
    {
        // VisitorApiGate đã trả 401 cho POST không phiên; thiếu ở đây là route bị gọi ngoài guard.
        return $this->visitorId() ?? throw new LogicException('Thiếu phiên cho thao tác giữ ghế.');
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
}
