<?php

declare(strict_types=1);

namespace App\Http\Controllers\Booking;

use App\Core\Database;
use App\Core\ExceptionSummary;
use App\Http\Requests\Booking\BookingCancelRequest;
use App\Http\Requests\Booking\BookingCreateRequest;
use App\Http\Requests\Booking\BookingCurrentRequest;
use App\Services\BookingException;
use App\Services\BookingService;
use App\Services\IdempotencyClaim;
use App\Services\IdempotencyService;
use App\Services\StaleIdempotencyLease;
use App\Services\VisitorService;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Auth;
use LogicException;
use Throwable;

/**
 * API đặt vé (JSON). Chủ sở hữu và giá chỉ lấy từ phiên server và service; JSON không lộ id nội bộ.
 *
 * `POST /api/bookings` nhận header tuỳ chọn `Idempotency-Key` (F1a, như HoldController): gửi lại cùng
 * key + payload trả lại đơn cũ (`Idempotent-Replayed: true`), khác payload/đang xử lý ⇒ 409. Khách
 * chưa đăng nhập phải gửi `contact[name]`/`contact[email]`.
 */
final class BookingController
{
    use FormatsBookingResponses;

    private const IDEMPOTENCY_ROUTE = 'POST /api/bookings';

    private readonly BookingService $bookings;
    private readonly IdempotencyService $idempotency;

    public function __construct(Database $database, private readonly VisitorService $visitors)
    {
        // Cùng một Database để completion idempotency nằm trong transaction của đơn.
        $this->bookings = new BookingService($database);
        $this->idempotency = new IdempotencyService($database);
    }

    public function create(BookingCreateRequest $request): Response
    {
        $sessionId = $this->visitorId();
        if ($sessionId === null) {
            return $this->error(401, 'no_session');
        }
        $userId = $this->userId();
        $holdCode = $request->holdCode();
        $contact = $request->contact();
        $concessions = $request->concessions();

        $key = $this->idempotencyKey($request);
        if ($key === false) {
            return $this->error(422, 'invalid_idempotency_key');
        }
        if ($key === null) {
            return $this->run('create', function () use ($sessionId, $userId, $holdCode, $contact, $concessions): Response {
                $view = $this->bookings->createFromHold($sessionId, $userId, $holdCode, $contact, $concessions);

                return $this->created($view);
            });
        }

        return $this->createIdempotent($sessionId, $userId, $holdCode, $contact, $concessions, $key);
    }

    public function current(BookingCurrentRequest $request): Response
    {
        $sessionId = $this->visitorId();
        if ($sessionId === null) {
            return $this->error(401, 'no_session');
        }
        $userId = $this->userId();

        return $this->run('current', function () use ($userId, $sessionId, $request): Response {
            $view = $this->bookings->current($userId, $sessionId, $request->bookingCode());

            return $this->json(200, [
                'ok' => true,
                'booking' => $this->bookingJson($view),
                'server_now' => $this->rfc3339($view['serverNow']),
            ]);
        });
    }

    public function cancel(BookingCancelRequest $request): Response
    {
        $sessionId = $this->visitorId();
        if ($sessionId === null) {
            return $this->error(401, 'no_session');
        }
        $userId = $this->userId();

        return $this->run('cancel', function () use ($userId, $sessionId, $request): Response {
            $result = $this->bookings->cancelPending($userId, $sessionId, $request->bookingCode());

            return $this->json(200, [
                'ok' => true,
                'outcome' => $result['outcome'],
                'booking' => ['code' => $result['code'], 'status' => $result['status']],
            ]);
        });
    }

    /**
     * @param array<string,mixed> $contact
     * @param list<array{concession_id:int,quantity:int}> $concessions
     */
    private function createIdempotent(
        int $sessionId,
        ?int $userId,
        string $holdCode,
        array $contact,
        array $concessions,
        string $key
    ): Response {
        // Canonical hash dùng giá trị thô từ request (không resolve mặc định từ `users`), để không
        // phải đọc DB trước khi claim; chỉ chiếu đúng 3 field contact (D5) — khóa lạ/thứ tự khóa
        // khác trong mảng gốc không làm đổi hash; concessions sort theo concession_id (đảo thứ tự
        // vẫn cùng hash).
        $canonicalContact = [
            'name' => $contact['name'] ?? null,
            'email' => $contact['email'] ?? null,
            'phone' => $contact['phone'] ?? null,
        ];
        $canonicalConcessions = $concessions;
        usort($canonicalConcessions, static fn (array $a, array $b): int => $a['concession_id'] <=> $b['concession_id']);
        try {
            $claim = $this->idempotency->claim(
                IdempotencyService::sessionScope($sessionId),
                self::IDEMPOTENCY_ROUTE,
                $key,
                IdempotencyService::hashPayload([
                    'hold_code' => $holdCode,
                    'contact' => $canonicalContact,
                    'concessions' => $canonicalConcessions,
                ])
            );
        } catch (Throwable $e) {
            return $this->unavailable('create.claim', $e);
        }

        return match ($claim->outcome) {
            IdempotencyClaim::CONFLICT => $this->error(409, 'idempotency_key_reused'),
            IdempotencyClaim::IN_PROGRESS => $this->error(409, 'request_in_progress'),
            IdempotencyClaim::REPLAY => $this->replayed($userId, $sessionId, $claim),
            default => $this->createClaimed($sessionId, $userId, $holdCode, $contact, $concessions, $claim),
        };
    }

    /**
     * @param array<string,mixed> $contact
     * @param list<array{concession_id:int,quantity:int}> $concessions
     */
    private function createClaimed(
        int $sessionId,
        ?int $userId,
        string $holdCode,
        array $contact,
        array $concessions,
        IdempotencyClaim $claim
    ): Response {
        try {
            return $this->created(
                $this->bookings->createFromHold($sessionId, $userId, $holdCode, $contact, $concessions, $claim)
            );
        } catch (StaleIdempotencyLease) {
            // Request khác đã tiếp quản key; không fail (key không còn của mình).
            return $this->error(409, 'request_in_progress');
        } catch (BookingException $e) {
            $response = $this->bookingError('create', $e);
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
            error_log('[bookings.create] idempotency fail() lỗi: ' . ExceptionSummary::of($e));
        }
    }

    /** Dựng response replay từ trạng thái HIỆN TẠI của booking; luôn kèm `Idempotent-Replayed`. */
    private function replayed(?int $userId, int $sessionId, IdempotencyClaim $claim): Response
    {
        try {
            if ($claim->resourceType !== 'booking') {
                throw new LogicException("Key idempotency của booking trỏ tới resource '{$claim->resourceType}'.");
            }
            $view = $this->bookings->replay($userId, $sessionId, (int) $claim->resourceId, (int) $claim->httpStatus);
        } catch (Throwable $e) {
            return $this->unavailable('create.replay', $e);
        }

        // Replay luôn 200: request gốc đã tạo xong (hoặc đã là existing); lần gửi lại không tạo gì mới.
        return $this->json(200, [
            'ok' => true,
            'outcome' => $view['outcome'],
            'booking' => $this->bookingJson($view),
            'server_now' => $this->rfc3339($view['serverNow']),
        ])->header('Idempotent-Replayed', 'true');
    }

    /** @param array<string,mixed> $view */
    private function created(array $view): Response
    {
        return $this->json($view['outcome'] === BookingService::CREATED ? 201 : 200, [
            'ok' => true,
            'outcome' => $view['outcome'],
            'booking' => $this->bookingJson($view),
            'server_now' => $this->rfc3339($view['serverNow']),
        ]);
    }

    /** @param callable():Response $work */
    private function run(string $operation, callable $work): Response
    {
        try {
            return $work();
        } catch (BookingException $e) {
            return $this->bookingError($operation, $e);
        } catch (Throwable $e) {
            return $this->unavailable($operation, $e);
        }
    }

    private function bookingError(string $operation, BookingException $e): Response
    {
        return match ($e->reason()) {
            BookingException::HOLD_NOT_FOUND => $this->error(404, 'hold_not_found'),
            BookingException::BOOKING_NOT_FOUND => $this->error(404, 'booking_not_found'),
            BookingException::HOLD_EXPIRED => $this->error(410, 'hold_expired'),
            BookingException::BOOKING_EXPIRED => $this->error(410, 'booking_expired'),
            BookingException::HOLD_NOT_ACTIVE => $this->error(409, 'hold_not_active'),
            BookingException::SHOWTIME_NOT_ON_SALE => $this->error(409, 'showtime_not_on_sale'),
            BookingException::BOOKING_NOT_CANCELLABLE => $this->error(409, 'booking_not_cancellable'),
            BookingException::LOGIN_REQUIRED => $this->error(401, 'login_required'),
            BookingException::INVALID_BOOKING => $this->error(422, 'invalid_booking', ['field' => $e->context()['field'] ?? null]),
            BookingException::COMMIT_OUTCOME_UNKNOWN => $this->commitUnknown($operation, $e),
            default => $this->unavailable($operation, $e),
        };
    }

    private function commitUnknown(string $operation, BookingException $e): Response
    {
        error_log("[bookings.{$operation}] commit outcome unknown: " . ExceptionSummary::of($e));

        return $this->error(503, 'commit_outcome_unknown');
    }

    private function unavailable(string $operation, Throwable $e): Response
    {
        error_log("[bookings.{$operation}] unavailable: " . ExceptionSummary::of($e));

        return $this->error(503, 'service_unavailable');
    }

    private function visitorId(): ?int
    {
        $visitor = $this->visitors->current();

        return $visitor === null ? null : (int) $visitor->id;
    }

    private function userId(): ?int
    {
        $id = Auth::id();

        return $id === null ? null : (int) $id;
    }

    /** @param array<string,mixed> $view */
    private function bookingJson(array $view): array
    {
        return [
            'code' => $view['code'],
            'status' => $view['status'],
            'expires_at' => $this->rfc3339($view['expiresAt']),
            'subtotal_vnd' => $view['subtotalVnd'],
            'discount_vnd' => $view['discountVnd'],
            'total_vnd' => $view['totalVnd'],
            'items' => array_map(static fn (array $item): array => [
                'seat_code' => $item['seatCode'],
                'seat_type' => $item['seatType'],
                'price_vnd' => $item['priceVnd'],
            ], $view['items']),
            'concessions' => array_map(static fn (array $row): array => [
                'name' => $row['name'],
                'quantity' => $row['quantity'],
                'unit_price_vnd' => $row['unitPriceVnd'],
                'line_total_vnd' => $row['lineTotalVnd'],
            ], $view['concessions']),
        ];
    }
}
