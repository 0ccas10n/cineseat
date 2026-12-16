<?php

declare(strict_types=1);

namespace App\Tests\Feature\Public;

use App\Tests\Feature\Models\ModelTestCase;

/**
 * Chọn ngôn ngữ trang khách bằng cookie `cb_locale` (SetLocale). Cookie do JavaScript ghi nên gửi dạng không mã hóa.
 * Phiên được rollback cùng `ModelTestCase`.
 */
final class LocaleTest extends ModelTestCase
{
    public function test_pages_default_to_vietnamese_and_offer_english(): void
    {
        $body = (string) $this->get('/login')->assertOk()->getContent();

        $this->assertStringContainsString('<html lang="vi"', $body);
        $this->assertStringContainsString('<label for="password" class="form-label">Mật khẩu</label>', $body);
        $this->assertStringContainsString('data-locale-switch="en"', $body);
        $this->assertStringContainsString('<script src="/assets/js/locale.js" defer></script>', $body);
    }

    public function test_english_cookie_renders_the_page_in_english(): void
    {
        $body = (string) $this->withUnencryptedCookie('cb_locale', 'en')->get('/login')->assertOk()->getContent();

        $this->assertStringContainsString('<html lang="en"', $body);
        $this->assertStringContainsString('<title>Sign in — CINEVERSE</title>', $body);
        $this->assertStringContainsString('<label for="password" class="form-label">Password</label>', $body);
        $this->assertStringContainsString('data-locale-switch="vi"', $body);
        $this->assertStringNotContainsString('Mật khẩu', $body);
    }

    public function test_english_applies_to_other_guest_pages(): void
    {
        $about = (string) $this->withUnencryptedCookie('cb_locale', 'en')->get('/about')->assertOk()->getContent();
        $this->assertStringContainsString('<h2 class="h5" id="credits-title">Credits</h2>', $about);

        $missing = (string) $this->withUnencryptedCookie('cb_locale', 'en')->get('/khong-co-trang-nay')->getContent();
        $this->assertStringContainsString('Page not found', $missing);
    }

    /** Trang dựng bằng JS nạp thêm từ điển `lang/en.js` (trước `locale.js`) chỉ khi ở tiếng Anh. */
    public function test_script_dictionary_is_loaded_only_in_english(): void
    {
        $english = (string) $this->withUnencryptedCookie('cb_locale', 'en')->get('/bookings/view')
            ->assertOk()->getContent();
        $this->assertStringContainsString('<h1 class="mb-3">Booking details</h1>', $english);
        $dictionary = strpos($english, '<script src="/assets/js/lang/en.js" defer></script>');
        $this->assertNotFalse($dictionary);
        $this->assertGreaterThan($dictionary, strpos($english, '<script src="/assets/js/locale.js" defer></script>'));

        // Cookie của test giữ qua các request: chọn lại tiếng Việt như khi bấm nút VI.
        $vietnamese = (string) $this->withUnencryptedCookie('cb_locale', 'vi')->get('/bookings/view')
            ->assertOk()->getContent();
        $this->assertStringContainsString('<h1 class="mb-3">Chi tiết đơn đặt vé</h1>', $vietnamese);
        $this->assertStringNotContainsString('/assets/js/lang/en.js', $vietnamese);
    }

    /** `?lang=` thắng cookie cho riêng request đó; giá trị lạ thì về cookie, không có cookie thì về tiếng Việt. */
    public function test_lang_query_overrides_the_cookie_for_one_request(): void
    {
        $english = $this->get('/privacy?lang=en')->assertOk();
        $this->assertStringContainsString('<html lang="en"', (string) $english->getContent());
        $english->assertCookieMissing('cb_locale');

        $vietnamese = (string) $this->withUnencryptedCookie('cb_locale', 'en')->get('/privacy?lang=vi')
            ->assertOk()->getContent();
        $this->assertStringContainsString('<html lang="vi"', $vietnamese);

        $cookie = (string) $this->withUnencryptedCookie('cb_locale', 'en')->get('/privacy?lang=fr')
            ->assertOk()->getContent();
        $this->assertStringContainsString('<html lang="en"', $cookie);
    }

    public function test_unknown_locale_falls_back_to_vietnamese(): void
    {
        $body = (string) $this->withUnencryptedCookie('cb_locale', 'fr')->get('/login')->assertOk()->getContent();

        $this->assertStringContainsString('<html lang="vi"', $body);
        $this->assertStringContainsString('Mật khẩu', $body);
    }
}
