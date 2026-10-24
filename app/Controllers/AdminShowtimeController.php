<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Request;
use App\Core\Response;
use App\Services\CreateShowtimeException;
use App\Services\ShowtimeCreator;
use DateTimeImmutable;
use InvalidArgumentException;
use PDOException;
use Throwable;

/**
 * Chuyển request quản trị thành lời gọi tạo draft; nghiệp vụ nằm ở Creator.
 */
final class AdminShowtimeController
{
    private const RFC3339_PATTERN = '/\A(?<date>[0-9]{4}-[0-9]{2}-[0-9]{2})'
        . 'T(?<time>[0-9]{2}:[0-9]{2}:[0-9]{2})'
        . '(?:\.(?<fraction>[0-9]{1,6}))?'
        . '(?<offset>Z|[+-][0-9]{2}:[0-9]{2})\z/D';
    private const RFC3339_BASE_FORMAT = 'Y-m-d\TH:i:s';

    public function __construct(private readonly ShowtimeCreator $creator)
    {
    }

    public function create(Request $request): Response
    {
        try {
            $showtimeId = $this->creator->createDraft(
                $this->integer($request, 'movie_id'),
                $this->integer($request, 'room_id'),
                $this->dateTime($request, 'starts_at'),
                $this->dateTime($request, 'sales_open_at'),
                $this->dateTime($request, 'sales_close_at'),
                $this->string($request, 'format'),
                $this->string($request, 'language'),
                $this->integer($request, 'cleanup_minutes')
            );
        } catch (InvalidArgumentException) {
            return $this->jsonError(422, 'invalid_request');
        } catch (CreateShowtimeException $e) {
            return $this->creatorError($e);
        } catch (PDOException $e) {
            error_log('[admin.showtimes.create] persistence failure: ' . $e->getMessage());
            return $this->jsonError(503, 'service_unavailable');
        } catch (Throwable $e) {
            error_log('[admin.showtimes.create] unexpected failure: ' . $e->getMessage());
            return $this->jsonError(503, 'service_unavailable');
        }

        return $this->json(201, [
            'ok' => true,
            'showtime_id' => $showtimeId,
            'status' => 'draft',
        ]);
    }

    private function creatorError(CreateShowtimeException $e): Response
    {
        return match ($e->reason()) {
            CreateShowtimeException::ROOM_BUSY => $this->jsonError(409, 'room_busy'),
            CreateShowtimeException::COMMIT_OUTCOME_UNKNOWN => $this->commitOutcomeUnknown($e),
            CreateShowtimeException::CALLER_TRANSACTION => $this->creatorUnavailable($e),
            default => $this->jsonError(422, 'invalid_showtime'),
        };
    }

    private function commitOutcomeUnknown(CreateShowtimeException $e): Response
    {
        error_log('[admin.showtimes.create] commit outcome unknown: ' . $e->getMessage());
        $payload = ['ok' => false, 'error' => 'commit_outcome_unknown'];
        $candidateId = $e->context()['showtime_id'] ?? null;
        if (is_int($candidateId) && $candidateId > 0) {
            $payload['showtime_id'] = $candidateId;
        }

        return $this->json(503, $payload);
    }

    private function creatorUnavailable(CreateShowtimeException $e): Response
    {
        error_log('[admin.showtimes.create] creator unavailable: ' . $e->getMessage());
        return $this->jsonError(503, 'service_unavailable');
    }

    private function integer(Request $request, string $field): int
    {
        $value = $request->getPost($field);
        if (is_int($value)) {
            return $value;
        }
        if (!is_string($value) || preg_match('/^-?(?:0|[1-9][0-9]*)$/', $value) !== 1) {
            throw new InvalidArgumentException("{$field} must be an integer.");
        }

        $parsed = filter_var($value, FILTER_VALIDATE_INT);
        if ($parsed === false) {
            throw new InvalidArgumentException("{$field} is outside the supported integer range.");
        }
        return $parsed;
    }

    private function string(Request $request, string $field): string
    {
        $value = $request->getPost($field);
        if (!is_string($value)) {
            throw new InvalidArgumentException("{$field} must be a string.");
        }
        return $value;
    }

    private function dateTime(Request $request, string $field): DateTimeImmutable
    {
        $value = $this->string($request, $field);
        $parts = [];
        if (preg_match(self::RFC3339_PATTERN, $value, $parts) !== 1) {
            throw new InvalidArgumentException("{$field} must be an RFC 3339 timestamp with an offset.");
        }

        [$year, $month, $day] = array_map('intval', explode('-', $parts['date']));
        [$hour, $minute, $second] = array_map('intval', explode(':', $parts['time']));
        $offsetHour = $parts['offset'] === 'Z' ? 0 : (int) substr($parts['offset'], 1, 2);
        $offsetMinute = $parts['offset'] === 'Z' ? 0 : (int) substr($parts['offset'], 4, 2);
        if (
            !checkdate($month, $day, $year)
            || $hour > 23
            || $minute > 59
            || $second > 59
            || $offsetHour > 23
            || $offsetMinute > 59
        ) {
            throw new InvalidArgumentException("{$field} must be an RFC 3339 timestamp with an offset.");
        }

        $fraction = $parts['fraction'] ?? '';
        $offset = $parts['offset'] === 'Z' ? '+00:00' : $parts['offset'];
        $format = self::RFC3339_BASE_FORMAT . ($fraction === '' ? '' : '.u') . 'P';
        $normalized = $parts['date'] . 'T' . $parts['time']
            . ($fraction === '' ? '' : '.' . str_pad($fraction, 6, '0'))
            . $offset;
        $dateTime = DateTimeImmutable::createFromFormat('!' . $format, $normalized);
        $errors = DateTimeImmutable::getLastErrors();
        if (
            $dateTime === false
            || ($errors !== false && ($errors['warning_count'] > 0 || $errors['error_count'] > 0))
            || $dateTime->format($format) !== $normalized
        ) {
            throw new InvalidArgumentException("{$field} must be an RFC 3339 timestamp with an offset.");
        }
        return $dateTime;
    }

    private function jsonError(int $status, string $error): Response
    {
        return $this->json($status, ['ok' => false, 'error' => $error]);
    }

    /** @param array<string,mixed> $payload */
    private function json(int $status, array $payload): Response
    {
        return new Response(
            $status,
            ['Content-Type' => 'application/json; charset=utf-8'],
            json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)
        );
    }
}
