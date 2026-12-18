<?php

declare(strict_types=1);

namespace App\Tests\Unit\Services\Auth;

use App\Services\Auth\Permissions;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * @group unit
 *
 * Bảng tra permission (F1b): kiểm bằng chính config/cinema/permissions.php thật để
 * cấu hình sai bị bắt trước khi tới request, và kiểm validation fail-closed.
 */
final class PermissionsTest extends TestCase
{
    private const ADMIN_PERMISSIONS = [
        'catalog.manage', 'bookings.view', 'payments.review', 'refunds.request',
        'refunds.approve', 'refunds.record', 'audit.view', 'outbox.resend',
        'checkin.perform', 'bookings.view_basic',
    ];

    private const ADMIN_ROUTES = [
        'GET /admin/showtimes', 'GET /admin/showtimes/detail', 'GET /admin/showtimes/create',
        'GET /admin/movies', 'GET /admin/rooms',
        'GET /api/admin/showtimes', 'POST /api/admin/showtimes', 'GET /api/admin/showtimes/detail',
        'GET /api/admin/showtimes/day', 'POST /api/admin/showtimes/publish', 'POST /api/admin/showtimes/update', 'POST /api/admin/showtimes/cancel',
        'GET /api/admin/movies', 'POST /api/admin/movies', 'GET /api/admin/movies/detail',
        'POST /api/admin/movies/update', 'POST /api/admin/movies/archive',
        'POST /api/admin/movies/restore',
        'GET /api/admin/rooms', 'POST /api/admin/rooms', 'GET /api/admin/rooms/detail',
        'GET /api/admin/rooms/seats', 'POST /api/admin/rooms/update', 'POST /api/admin/rooms/seats/update',
        'GET /api/admin/tmdb/search', 'GET /api/admin/tmdb/preview', 'GET /api/admin/tmdb/imported',
        'POST /api/admin/tmdb/import', 'GET /admin/movies/import',
    ];

    private const PAYMENT_ROUTES = [
        'GET /admin/payments' => 'payments.review',
        'GET /api/admin/payments' => 'payments.review',
        'GET /api/admin/payments/detail' => 'payments.review',
        'POST /api/admin/payments/requeue' => 'payments.review',
        'POST /api/admin/payments/dismiss' => 'payments.review',
        'POST /api/admin/payments/record-capture' => 'refunds.record',
        'POST /api/admin/payment-reviews/investigate' => 'payments.review',
        'POST /api/admin/payment-reviews/resolve' => 'payments.review',
        'POST /api/admin/refunds/request' => 'refunds.request',
        'POST /api/admin/refunds/approve' => 'refunds.approve',
        'POST /api/admin/refunds/cancel' => 'refunds.approve',
        'POST /api/admin/refunds/mark-processing' => 'refunds.record',
        'POST /api/admin/refunds/record-result' => 'refunds.record',
        'POST /api/admin/refunds/record-external' => 'refunds.record',
    ];

    /** Vận hành (M7 phase B): đơn, doanh thu, giá, bắp nước, audit, mail lỗi. */
    private const OPERATION_ROUTES = [
        'GET /admin' => 'bookings.view',
        'GET /api/admin/dashboard' => 'bookings.view',
        'GET /admin/bookings' => 'bookings.view',
        'GET /api/admin/bookings' => 'bookings.view',
        'GET /api/admin/bookings/detail' => 'bookings.view',
        'POST /api/admin/bookings/resend-mail' => 'outbox.resend',
        'GET /admin/price-rules' => 'catalog.manage',
        'GET /api/admin/price-rules' => 'catalog.manage',
        'POST /api/admin/price-rules' => 'catalog.manage',
        'POST /api/admin/price-rules/deactivate' => 'catalog.manage',
        'GET /admin/concessions' => 'catalog.manage',
        'GET /api/admin/concessions' => 'catalog.manage',
        'POST /api/admin/concessions' => 'catalog.manage',
        'POST /api/admin/concessions/update' => 'catalog.manage',
        'GET /admin/audit-logs' => 'audit.view',
        'GET /api/admin/audit-logs' => 'audit.view',
        'GET /admin/failed-mails' => 'outbox.resend',
        'GET /api/admin/failed-mails' => 'outbox.resend',
        'POST /api/admin/failed-mails/retry' => 'outbox.resend',
    ];

    private const STAFF_ROUTES = ['GET /staff/checkin', 'POST /api/staff/checkins'];

    private function realConfig(): array
    {
        return require dirname(__DIR__, 4) . '/config/cinema/permissions.php';
    }

    private function permissions(): Permissions
    {
        return new Permissions($this->realConfig());
    }

    public function testRealConfigMapsAdminCatalogAndStaffCheckinRoutes(): void
    {
        $config = $this->realConfig();
        $this->assertSame(
            [...self::ADMIN_ROUTES, ...array_keys(self::PAYMENT_ROUTES), ...array_keys(self::OPERATION_ROUTES),
                ...self::STAFF_ROUTES],
            array_keys($config['routes'])
        );

        $permissions = $this->permissions();
        foreach (self::ADMIN_ROUTES as $key) {
            [$method, $path] = explode(' ', $key, 2);
            $this->assertSame('catalog.manage', $permissions->permissionForRoute($method, $path), $key);
        }

        foreach (self::PAYMENT_ROUTES + self::OPERATION_ROUTES as $key => $permission) {
            [$method, $path] = explode(' ', $key, 2);
            $this->assertSame($permission, $permissions->permissionForRoute($method, $path), $key);
        }

        foreach (self::STAFF_ROUTES as $key) {
            [$method, $path] = explode(' ', $key, 2);
            $this->assertSame('checkin.perform', $permissions->permissionForRoute($method, $path), $key);
        }
    }

    public function testAppConfigLoadsSamePermissionConfig(): void
    {
        $app = require dirname(__DIR__, 4) . '/config/cinema/app.php';
        $this->assertSame($this->realConfig(), $app['permissions']);
    }

    public function testUnmappedRouteHasNoPermission(): void
    {
        $permissions = $this->permissions();
        $this->assertNull($permissions->permissionForRoute('GET', '/api/admin/nope'));
        $this->assertNull($permissions->permissionForRoute('POST', '/api/admin/rooms/detail'));
        $this->assertNull($permissions->permissionForRoute('GET', '/api/admin/movies/'));
        $this->assertNull($permissions->permissionForRoute('get', '/api/admin/movies'));
        $this->assertNull($permissions->permissionForRoute('HEAD', '/api/admin/rooms'));
    }

    public function testMethodsForPathListsEveryMappedMethod(): void
    {
        $permissions = $this->permissions();
        $this->assertSame(
            ['GET' => 'catalog.manage', 'POST' => 'catalog.manage'],
            $permissions->methodsForPath('/api/admin/movies')
        );
        $this->assertSame(['GET' => 'catalog.manage'], $permissions->methodsForPath('/api/admin/movies/detail'));
        $this->assertSame(['POST' => 'catalog.manage'], $permissions->methodsForPath('/api/admin/showtimes/publish'));
        $this->assertSame([], $permissions->methodsForPath('/api/admin/nope'));
        $this->assertSame([], $permissions->methodsForPath('/api/admin'));
    }

    public function testAdminHasAllTenPermissions(): void
    {
        $permissions = $this->permissions();
        foreach (self::ADMIN_PERMISSIONS as $permission) {
            $this->assertTrue($permissions->allows(['admin'], $permission), $permission);
        }
    }

    public function testStaffHasOnlyStaffPermissions(): void
    {
        $permissions = $this->permissions();
        foreach (self::ADMIN_PERMISSIONS as $permission) {
            $expected = in_array($permission, ['checkin.perform', 'bookings.view_basic'], true);
            $this->assertSame($expected, $permissions->allows(['staff'], $permission), $permission);
            $this->assertSame($expected, $permissions->allows(['staff', 'customer'], $permission), $permission);
        }
    }

    public function testCustomerUnknownEmptyAndMiscasedRolesGrantNothing(): void
    {
        $permissions = $this->permissions();
        foreach (self::ADMIN_PERMISSIONS as $permission) {
            $this->assertFalse($permissions->allows(['customer'], $permission), $permission);
            $this->assertFalse($permissions->allows([], $permission), $permission);
            $this->assertFalse($permissions->allows(['superuser'], $permission), $permission);
            $this->assertFalse($permissions->allows(['Admin'], $permission), $permission);
        }
    }

    public function testAllowsRejectsUnknownPermission(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->permissions()->allows(['admin'], 'unknown.perm');
    }

    public function testEmptyConfigDeniesEverything(): void
    {
        $permissions = new Permissions([]);
        $this->assertNull($permissions->permissionForRoute('GET', '/api/admin/movies'));
        $this->assertSame([], $permissions->methodsForPath('/api/admin/movies'));
    }

    /**
     * @return iterable<string, array{array<string,mixed>}>
     */
    public static function invalidConfigs(): iterable
    {
        $base = [
            'permissions' => ['catalog.manage'],
            'roles' => ['admin' => ['catalog.manage']],
            'routes' => ['GET /api/admin/movies' => 'catalog.manage'],
        ];

        yield 'permission name not dotted' => [array_replace($base, ['permissions' => ['catalog']])];
        yield 'permissions not a list' => [array_replace($base, ['permissions' => ['x' => 'catalog.manage']])];
        yield 'unknown permission in role' => [array_replace($base, ['roles' => ['admin' => ['catalog.delete']]])];
        yield 'role not a list' => [array_replace($base, ['roles' => ['admin' => 'catalog.manage']])];
        yield 'role permissions keyed' => [array_replace($base, ['roles' => ['admin' => ['a' => 'catalog.manage']]])];
        yield 'unknown permission in route' => [array_replace($base, ['routes' => ['GET /x' => 'catalog.delete']])];
        yield 'lowercase method' => [array_replace($base, ['routes' => ['get /x' => 'catalog.manage']])];
        yield 'path without slash' => [array_replace($base, ['routes' => ['GET x' => 'catalog.manage']])];
        yield 'OPTIONS method' => [array_replace($base, ['routes' => ['OPTIONS /x' => 'catalog.manage']])];
        yield 'HEAD method' => [array_replace($base, ['routes' => ['HEAD /x' => 'catalog.manage']])];
        yield 'routes not an array' => [array_replace($base, ['routes' => 'GET /x'])];
    }

    #[DataProvider('invalidConfigs')]
    public function testInvalidConfigIsRejected(array $config): void
    {
        $this->expectException(InvalidArgumentException::class);
        new Permissions($config);
    }
}
