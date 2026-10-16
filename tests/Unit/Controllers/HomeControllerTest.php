<?php

declare(strict_types=1);

namespace App\Tests\Unit\Controllers;

use App\Controllers\HomeController;
use App\Core\Request;
use App\Core\View;
use PHPUnit\Framework\TestCase;

/**
 * Kiểm thử seam App\Controllers\HomeController.
 *
 * Hành vi phải đúng:
 * - index() trả HTML có "Chào mừng" + "Cinema Booking".
 * - notFound() trả HTML có "404" + "Không tìm thấy trang".
 * - methodNotAllowed() trả HTML có "405" + method + allow list.
 */
final class HomeControllerTest extends TestCase
{
    public function testIndexRendersWelcomePage(): void
    {
        $controller = new HomeController(new View());
        $html = $controller->index(Request::forTest('GET', '/'));
        $this->assertStringContainsString('Cinema Booking', $html);
        $this->assertStringContainsString('Chào mừng', $html);
    }

    public function testNotFoundRenders404Page(): void
    {
        $controller = new HomeController(new View());
        $html = $controller->notFound(Request::forTest('GET', '/abc'));
        $this->assertStringContainsString('404', $html);
        $this->assertStringContainsString('Không tìm thấy trang', $html);
    }

    public function testMethodNotAllowedRenders405PageWithMethodAndAllowList(): void
    {
        $controller = new HomeController(new View());
        $html = $controller->methodNotAllowed(
            Request::forTest('POST', '/items'),
            ['GET']
        );
        $this->assertStringContainsString('405', $html);
        $this->assertStringContainsString('POST', $html);
        $this->assertStringContainsString('GET', $html);
    }
}
