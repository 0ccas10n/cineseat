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
        $this->assertSame(5, $page->query('//main//section/h2')->length);

        $english = (string) $this->withUnencryptedCookie('cb_locale', 'en')->get('/privacy')->assertOk()->getContent();
        $this->assertStringContainsString('<h1 class="h3">Privacy policy</h1>', $english);
        $this->assertStringContainsString('The site does not store card numbers or bank details.', $english);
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
