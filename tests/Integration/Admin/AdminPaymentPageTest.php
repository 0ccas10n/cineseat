<?php

declare(strict_types=1);

namespace App\Tests\Integration\Admin;

use App\Tests\Support\TestRequest as Request;
use DOMDocument;
use DOMXPath;
use PHPUnit\Framework\TestCase;

/** Trang `GET /admin/payments` (khung HTML + JS) qua route thật: quyền, token CSRF, link menu. */
final class AdminPaymentPageTest extends TestCase
{
    use AdminRoomFixtureTrait;

    private const PATH = '/admin/payments';

    protected function setUp(): void
    {
        $this->roomFixtureSetUp();
    }

    protected function tearDown(): void
    {
        $this->roomFixtureTearDown('AdminPaymentPageTest');
    }

    public function testGuestRedirectedCustomerAndStaffForbidden(): void
    {
        $guest = $this->dispatch($this->get(self::PATH, [], null));
        $this->assertSame([302, '/login'], [$guest->getStatus(), $guest->getHeaders()['Location'] ?? null]);

        foreach (['customer', 'staff'] as $role) {
            $response = $this->dispatch($this->get(self::PATH, [], $this->authenticatedFixture($role)));
            $this->assertSame(403, $response->getStatus(), $role);
            $this->assertStringNotContainsString('admin-payments.js', $response->getBody());
            $this->assertStringNotContainsString('href="/admin/payments"', $response->getBody());
        }
    }

    public function testAdminGetsShellWithCsrfAndNavLink(): void
    {
        $auth = $this->authenticatedFixture('admin');
        $before = $this->businessRows();

        $response = $this->dispatch($this->get(self::PATH, [], $auth));

        $this->assertSame(200, $response->getStatus(), $response->getBody());
        $this->assertSame('no-store', $response->getHeaders()['Cache-Control'] ?? null);
        $this->assertSame($before, $this->businessRows(), 'Trang không ghi dữ liệu nghiệp vụ.');
        $document = new DOMDocument();
        $document->loadHTML('<?xml encoding="UTF-8">' . $response->getBody(), LIBXML_NOERROR | LIBXML_NOWARNING);
        $xpath = new DOMXPath($document);
        $root = $xpath->query('//*[@id="admin-payments"]')->item(0);
        $this->assertNotNull($root);
        $this->assertSame('/api/admin/payments', $root->getAttribute('data-list-api'));
        $this->assertSame('/api/admin/payments/detail', $root->getAttribute('data-detail-api'));
        $this->assertSame('/api/admin/', $root->getAttribute('data-action-api'));
        $this->assertSame('X-CSRF-Token', $root->getAttribute('data-csrf-header'));
        $this->assertNotSame('', $root->getAttribute('data-csrf-token'));
        $this->assertSame(1, $xpath->query('//script[@src="/assets/js/admin-payments.js"]')->length);
        $this->assertSame(1, $xpath->query('//nav//a[@href="/admin/payments"]')->length);
    }
}
