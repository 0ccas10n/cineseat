<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\AppContext;
use App\Core\ExceptionSummary;
use App\Core\Request;
use App\Core\Response;
use App\Services\BookingException;
use App\Services\BookingService;
use App\Services\IdempotencyClaim;
use App\Services\IdempotencyService;
use App\Services\StaleIdempotencyLease;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use LogicException;
use Throwable;

/**
 * Owner và giá chỉ lấy từ session server và service; JSON không lộ id nội bộ.
 *
 * `POST /api/bookings` nhận header tuỳ chọn `Idempotency-Key` (F1a khuôn `HoldController`):
 * gửi lại cùng key + payload trả lại đơn cũ (`Idempotent-Replayed: true`), khác payload/đang
 * xử lý ⇒ 409. Guest (session không có `user_id`) phải gửi `contact[name]`/`contact[email]`.
 */
final class BookingController
{
    private const JSON = 'application/json; charset=utf-8';
    private const IDEMPOTENCY_ROUTE = 'POST /api/bookings';
    private const CANONICAL_ID = '/\A[1-9][0-9]{0,18}\z/D';
    private const FORBIDDEN_FIELDS = [
        'price_vnd',
        'unit_price_vnd',
        'total_vnd',
        'subtotal_vnd',
        'discount_vnd',
        'seat_ids',
        'quantity',
        'user_id',
        'session_id',
        'status',
        'expires_at',
    ];

    public function __construct(
        private readonly AppContext $context,
        private readonly BookingService $bookings,
        private readonly IdempotencyService $idempotency
    ) {
    }

    public function create(Request $request): Response
    {
        $post = $request->getPostParams();
        foreach (self::FORBIDDEN_FIELDS as $field) {
            if (array_key_exists($field, $post)) {
                return $this->error(400, 'forbidden_field', ['field' => $field]);
            }
        }
        $holdCode = $request->getPost('hold_code');
        if (!is_string($holdCode)) {
            return $this->error(422, 'invalid_request');
        }
        try {
            $contact = $this->contact($request->getPost('contact'));
            $concessions = $this->concessionLines($request->getPost('concessions'));
        } catch (InvalidArgumentException) {
            return $this->error(422, 'invalid_request');
        }
        $session = $this->context->currentSessionRow();
        if ($session === null) {
            return $this->error(401, 'no_session');
        }
        $userId = $session['user_id'] !== null ? (int) $session['user_id'] : null;
        $sessionId = (int) $session['id'];

        $idempotencyKey = $request->getHeader('Idempotency-Key');
        if ($idempotencyKey !== null && preg_match(IdempotencyService::KEY_PATTERN, $idempotencyKey) !== 1) {
            return $this->error(422, 'invalid_idempotency_key');
        }
        if ($idempotencyKey === null) {
            return $this->run('create', function () use ($sessionId, $userId, $holdCode, $contact, $concessions): Response {
                $view = $this->bookings->createFromHold($sessionId, $userId, $holdCode, $contact, $concessions);
                return $this->json($view['outcome'] === BookingService::CREATED ? 201 : 200, [
                    'ok' => true,
                    'outcome' => $view['outcome'],
                    'booking' => $this->bookingJson($view),
                    'server_now' => $this->rfc3339($view['serverNow']),
                ]);
            });
        }

        return $this->createIdempotent($sessionId, $userId, $holdCode, $contact, $concessions, $idempotencyKey);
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
            $view = $this->bookings->createFromHold($sessionId, $userId, $holdCode, $contact, $concessions, $claim);
            return $this->json($view['outcome'] === BookingService::CREATED ? 201 : 200, [
                'ok' => true,
                'outcome' => $view['outcome'],
                'booking' => $this->bookingJson($view),
                'server_now' => $this->rfc3339($view['serverNow']),
            ]);
        } catch (StaleIdempotencyLease) {
            // Request khác đã tiếp quản key; không fail (key không còn của mình).
            return $this->error(409, 'request_in_progress');
        } catch (BookingException $e) {
            $response = $this->bookingError('create', $e);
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
        $response = $this->json(200, [
            'ok' => true,
            'outcome' => $view['outcome'],
            'booking' => $this->bookingJson($view),
            'server_now' => $this->rfc3339($view['serverNow']),
        ]);
        return $response->withHeader('Idempotent-Replayed', 'true');
    }

    /** @return array<string,mixed> */
    private function contact(mixed $value): array
    {
        if ($value === null) {
            return [];
        }
        if (!is_array($value)) {
            throw new InvalidArgumentException('contact phải là mảng.');
        }
        return $value;
    }

    /** @return list<array{concession_id:int,quantity:int}> */
    private function concessionLines(mixed $value): array
    {
        if ($value === null) {
            return [];
        }
        if (!is_array($value) || !array_is_list($value)) {
            throw new InvalidArgumentException('concessions phải là mảng.');
        }
        return array_map(function (mixed $line): array {
            if (!is_array($line) || !array_key_exists('concession_id', $line) || !array_key_exists('quantity', $line)) {
                throw new InvalidArgumentException('Dòng đồ ăn không hợp lệ.');
            }
            return [
                'concession_id' => $this->id($line['concession_id']),
                'quantity' => $this->intField($line['quantity']),
            ];
        }, $value);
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

    /** Không ép miền 1..20 ở đây — để service trả lỗi field=quantity đúng theo nghiệp vụ. */
    private function intField(mixed $value): int
    {
        if (!is_string($value) && !is_int($value)) {
            throw new InvalidArgumentException('quantity phải là số nguyên.');
        }
        $parsed = filter_var($value, FILTER_VALIDATE_INT);
        if ($parsed === false) {
            throw new InvalidArgumentException('quantity phải là số nguyên.');
        }
        return $parsed;
    }

    public function current(Request $request): Response
    {
        $code = $request->getQuery('code');
        if (!is_string($code)) {
            return $this->error(422, 'invalid_request');
        }
        $session = $this->context->currentSessionRow();
        if ($session === null) {
            return $this->error(401, 'no_session');
        }
        $userId = $session['user_id'] !== null ? (int) $session['user_id'] : null;
        $sessionId = (int) $session['id'];

        return $this->run('current', function () use ($userId, $sessionId, $code): Response {
            $view = $this->bookings->current($userId, $sessionId, $code);
            return $this->json(200, [
                'ok' => true,
                'booking' => $this->bookingJson($view),
                'server_now' => $this->rfc3339($view['serverNow']),
            ]);
        });
    }

    public function cancel(Request $request): Response
    {
        $code = $request->getPost('code');
        if (!is_string($code)) {
            return $this->error(422, 'invalid_request');
        }
        $session = $this->context->currentSessionRow();
        if ($session === null) {
            return $this->error(401, 'no_session');
        }
        $userId = $session['user_id'] !== null ? (int) $session['user_id'] : null;
        $sessionId = (int) $session['id'];

        return $this->run('cancel', function () use ($userId, $sessionId, $code): Response {
            $result = $this->bookings->cancelPending($userId, $sessionId, $code);
            return $this->json(200, [
                'ok' => true,
                'outcome' => $result['outcome'],
                'booking' => ['code' => $result['code'], 'status' => $result['status']],
            ]);
        });
    }

    /** @param array<string,mixed> $extra */
    public function error(int $status, string $error, array $extra = []): Response
    {
        return $this->json($status, ['ok' => false, 'error' => $error] + $extra);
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

    /** Đồng hồ DB luôn UTC; chỉ đổi biểu diễn, giữ đủ sáu chữ số microsecond. */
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
