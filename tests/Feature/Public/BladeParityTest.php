<?php

declare(strict_types=1);

namespace App\Tests\Feature\Public;

use App\Core\View;
use App\Models\User;
use App\Tests\TestCase;

/**
 * Phần view PHP còn dùng cho route cũ (trang lỗi, menu) phải ra cùng HTML với Blade (Q-P5-7).
 * Parity ba trang công khai đã bỏ cùng view cũ; markup của chúng ghim ở test HTTP. Xóa file này ở P11.
 */
final class BladeParityTest extends TestCase
{
    public function test_error_pages_parity(): void
    {
        foreach ([
            ['errors/404', 'errors.not-found', '404 — Không tìm thấy trang'],
            ['health/unavailable', 'health.unavailable', '503 — Service Unavailable'],
        ] as [$legacy, $blade, $title]) {
            $data = ['page_title' => $title];
            $this->assertSame(
                $this->normalize((new View())->setLayout('')->render($legacy, $data)),
                $this->normalize(view($blade, $data)->render()),
                $legacy
            );
        }
    }

    public function test_nav_parity_guest_and_authenticated(): void
    {
        $guest = $this->assertNavParity(false);
        $this->assertStringContainsString('href="/login"', $guest);

        $this->actingAs((new User())->forceFill(['id' => 1]));
        $member = $this->assertNavParity(true);
        $this->assertStringContainsString('href="/logout"', $member);
        $this->assertStringNotContainsString('href="/login"', $member);
    }

    /** Menu của layout cũ (còn dùng cho trang route cũ) phải giống layout Blade; trả menu Blade. */
    private function assertNavParity(bool $authenticated): string
    {
        $legacy = (new View())->setLayout('main')->render('errors/404', ['nav_authenticated' => $authenticated]);
        $blade = view('home.index', ['page_title' => 'Cinema Booking', 'movies' => []])->render();
        $this->assertSame($this->nav($legacy), $this->nav($blade));

        return $this->nav($blade);
    }

    private function nav(string $html): string
    {
        $this->assertSame(1, preg_match('#<nav class="navbar.*?</nav>#s', $html, $match));

        return $this->normalize($match[0]);
    }

    private function normalize(string $html): string
    {
        $collapsed = (string) preg_replace('/\s+/u', ' ', $html);

        return trim(str_replace('> <', '><', $collapsed));
    }
}
