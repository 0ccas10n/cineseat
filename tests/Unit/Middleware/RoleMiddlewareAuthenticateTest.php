<?php

declare(strict_types=1);

namespace App\Tests\Unit\Middleware;

use App\Core\AppContext;
use App\Core\Database;
use App\Core\Request;
use App\Middleware\RoleMiddleware;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** @group unit */
final class RoleMiddlewareAuthenticateTest extends TestCase
{
    public function testMissingCookieIsUnauthenticated(): void
    {
        $context = new AppContext(['app_env' => 'test']);
        $request = Request::forTest('GET', '/account/bookings');

        $this->assertSame(RoleMiddleware::UNAUTHENTICATED, (new RoleMiddleware($context))->authenticate($request));
    }

    #[DataProvider('sessionCases')]
    public function testAuthenticateChecksActiveUser(?int $userId, string $status, ?string $expected): void
    {
        $pdo = $this->pdo();
        $pdo->prepare('INSERT INTO users (id, status) VALUES (1, ?)')->execute([$status]);
        $context = $this->context($pdo);
        $session = $context->sessionManager->createSession($userId, Request::forTest('GET', '/'));
        $request = Request::forTest('GET', '/account/bookings', cookies: ['cinema_session' => $session['secret']]);

        $this->assertSame($expected, (new RoleMiddleware($context))->authenticate($request));
        if ($expected === null) {
            $this->assertSame($userId, $context->currentSessionRow()['user_id']);
        }
    }

    public static function sessionCases(): array
    {
        return [
            'guest' => [null, 'active', RoleMiddleware::UNAUTHENTICATED],
            'active, không cần permission map' => [1, 'active', null],
            'disabled' => [1, 'disabled', RoleMiddleware::UNAUTHENTICATED],
            'user không tồn tại' => [2, 'active', RoleMiddleware::UNAUTHENTICATED],
        ];
    }

    public function testStorageFailureIsUnavailable(): void
    {
        $pdo = $this->pdo();
        $pdo->exec('DROP TABLE user_sessions');
        $request = Request::forTest('GET', '/account/bookings', cookies: ['cinema_session' => str_repeat('a', 64)]);

        $this->assertSame(
            RoleMiddleware::SERVICE_UNAVAILABLE,
            (new RoleMiddleware($this->context($pdo)))->authenticate($request)
        );
    }

    private function context(PDO $pdo): AppContext
    {
        return new AppContext(['app_env' => 'test'], new Database(null, $pdo));
    }

    private function pdo(): PDO
    {
        $pdo = new PDO('sqlite::memory:', options: [PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
        $pdo->exec('CREATE TABLE users (
            id INTEGER PRIMARY KEY, email TEXT, password_hash TEXT, full_name TEXT, phone TEXT,
            status TEXT, email_verified_at TEXT, created_at TEXT, updated_at TEXT
        )');
        $pdo->exec('CREATE TABLE user_sessions (
            id INTEGER PRIMARY KEY, sid_hash TEXT, user_id INTEGER, payload BLOB,
            expires_at TEXT, revoked_at TEXT, rotated_at TEXT, created_at TEXT, updated_at TEXT
        )');
        return $pdo;
    }
}
