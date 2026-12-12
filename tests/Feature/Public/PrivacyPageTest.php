<?php

declare(strict_types=1);

namespace App\Tests\Feature\Public;

use App\Tests\Feature\Models\ModelTestCase;
use DOMDocument;
use DOMXPath;

/** Trang `/privacy` (link chính sách cho Google OAuth) và link ở footer. Phiên được rollback cùng `ModelTestCase`. */
final class PrivacyPageTest extends ModelTestCase
{
    public function test_guest_sees_the_policy_in_vietnamese_and_english(): void
    {
        $response = $this->get('/privacy')->assertOk()->assertHeader('Content-Type', 'text/html; charset=utf-8');
        $page = $this->page((string) $response->getContent());
        $this->assertSame('Chính sách quyền riêng tư', trim($page->query('//main//h1')->item(0)->textContent));
        $this->assertSame(8, $page->query('//main//section/h2')->length);
        $this->assertSame(1, $page->query('//main//a[@href="mailto:support@cine-verse.app"]')->length);
        $this->assertSame(
            1,
            $page->query('//main//a[@href="https://developers.google.com/terms/api-services-user-data-policy"]')->length
        );

        // Người duyệt Google không có cookie ngôn ngữ: link `?lang=en` phải ra bản tiếng Anh.
        $english = (string) $this->get('/privacy?lang=en')->assertOk()->getContent();
        $this->assertStringContainsString('<h1 class="h3">Privacy policy</h1>', $english);
        $this->assertStringContainsString('Data from your Google account', $english);
        $this->assertStringContainsString('does not use it to train AI models.', $english);
        $this->assertStringContainsString('How we protect your data', $english);
        $this->assertStringContainsString('The database is not reachable from the Internet.', $english);
        $this->assertStringNotContainsString('Chính sách quyền riêng tư</h1>', $english);
    }

    /** Trang chủ nói rõ web làm gì và trỏ tới chính sách, kể cả khi chưa có phim (yêu cầu duyệt Google OAuth). */
    public function test_home_page_states_its_purpose_and_links_the_policy(): void
    {
        $page = $this->page((string) $this->get('/?lang=en')->assertOk()->getContent());

        $about = $page->query('//main//section[@aria-labelledby="home-about"]');
        $this->assertSame(1, $about->length);
        $this->assertStringContainsString('online movie ticket booking site', $about->item(0)->textContent);
        $this->assertStringContainsString('without signing in', $about->item(0)->textContent);
        // Đứng trên banner phim: người duyệt thấy tên app và mục đích ngay khi mở trang.
        $this->assertSame(0, $page->query('//section[@aria-labelledby="home-about"]/preceding-sibling::section')->length);
        // Đứng trước lưới phim, nên trang chủ trống phim vẫn mở đầu bằng tên app và mục đích.
        $this->assertSame(
            1,
            $page->query('//section[@aria-labelledby="home-about"]/following-sibling::div[@class="tab-content"]')->length
        );
        // Google đòi link chính sách trên trang chủ trùng link khai ở consent screen (`/privacy?lang=en`).
        $this->assertSame(2, $page->query('//a[@href="/privacy?lang=en"]')->length);
        $this->assertSame(0, $page->query('//a[@href="/privacy"]')->length);

        $invalid = $this->page((string) $this->get('/?lang=fr')->assertOk()->getContent());
        $this->assertSame(2, $invalid->query('//a[@href="/privacy"]')->length);
    }

    public function test_footer_links_to_privacy_on_public_and_token_pages(): void
    {
        foreach (['/', '/privacy', '/bookings/view'] as $path) {
            $page = $this->page((string) $this->get($path)->assertOk()->getContent());

            $this->assertSame(1, $page->query('//footer//a[@href="/privacy"]')->length, $path);
        }
    }

    public function test_other_methods_are_rejected(): void
    {
        $this->post('/privacy')->assertStatus(405)->assertHeader('Allow', 'GET');
    }

    private function page(string $html): DOMXPath
    {
        $document = new DOMDocument();
        $previous = libxml_use_internal_errors(true);
        $document->loadHTML('<?xml encoding="UTF-8">' . $html);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        return new DOMXPath($document);
    }
}
