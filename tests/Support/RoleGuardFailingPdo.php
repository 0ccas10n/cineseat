<?php

declare(strict_types=1);

namespace App\Tests\Support;

use PDO;
use PDOException;
use PDOStatement;

/**
 * PDO fault xác định cho ba bước storage của guard admin/staff (RoleMiddleware):
 * load session, refresh session, tra role. Dùng chung cho AdminRouteGuardTest và
 * StaffRouteGuardTest (tách từ AdminRouteGuardTest ở F1b, giữ nguyên điều kiện khớp SQL).
 */
final class RoleGuardFailingPdo extends PDO
{
    public const LOAD_SESSION = 'load_session';
    public const REFRESH_SESSION = 'refresh_session';
    public const ROLE_LOOKUP = 'role_lookup';
    public const SESSION_STORE = 'session_store';
    public const SESSION_SAVE = 'session_save';
    public const MESSAGE_MARKER = 'role-guard simulated storage fault';

    public int $triggerCount = 0;

    public function __construct(string $dsn, private readonly string $fault)
    {
        parent::__construct(
            $dsn,
            (string) getenv('CINEMA_DB_USER'),
            (string) getenv('CINEMA_DB_PASSWORD'),
            [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            ]
        );
    }

    #[\ReturnTypeWillChange]
    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        $sql = strtolower(preg_replace('/\s+/', ' ', trim($query)) ?? $query);
        $matches = match ($this->fault) {
            // Mẫu SQL Eloquent của VisitorService (P4): định danh có backtick.
            self::LOAD_SESSION => str_starts_with($sql, 'select')
                && str_contains($sql, 'from `user_sessions`'),
            self::REFRESH_SESSION => str_starts_with($sql, 'update `user_sessions`')
                && str_contains($sql, 'set `expires_at` ='),
            // Gate (P4 T4) tra role qua Eloquent: `from `roles``; giữ mẫu cũ cho SQL tay.
            self::ROLE_LOOKUP => str_starts_with($sql, 'select')
                && (str_contains($sql, 'from roles') || str_contains($sql, 'from `roles`')),
            self::SESSION_STORE => str_starts_with($sql, 'select') && str_contains($sql, 'from `sessions`'),
            self::SESSION_SAVE => str_starts_with($sql, 'update `sessions`'),
            default => false,
        };

        if ($matches) {
            $this->triggerCount++;
            throw new PDOException(self::MESSAGE_MARKER . ': ' . $this->fault);
        }

        return parent::prepare($query, $options);
    }
}
