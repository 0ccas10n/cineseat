<?php

declare(strict_types=1);

namespace App\Tests\Feature\Public;

use App\Tests\Feature\Models\ModelTestCase;
use DOMDocument;
use DOMXPath;

/** Trang `/about` ghi công TMDB (Q15, M6 D7–D8) và link ở footer. Phiên được rollback cùng `ModelTestCase`. */
final class AboutPageTest extends ModelTestCase
{
    private const LOGO = '/assets/img/tmdb/tmdb-primary-short-blue.svg';
    /** Nguyên văn đã duyệt (Q15). */
    private const NOTICE = 'This product uses the TMDB API but is not endorsed or certified by TMDB.';
    /** Nguyên văn mục 3 Điều khoản API TMDB, điền "application". */
    private const TERMS_NOTICE = 'This application uses TMDB and the TMDB APIs but is not endorsed, certified, or '
        . 'otherwise approved by TMDB.';

    public function test_guest_sees_both_notices_and_the_approved_logo(): void
    {
        $response = $this->get('/about')->assertOk()->assertHeader('Content-Type', 'text/html; charset=utf-8');

        $page = $this->page((string) $response->getContent());
        $paragraphs = [];
        foreach ($page->query('//main//p') as $paragraph) {
            $paragraphs[] = trim((string) preg_replace('/\s+/', ' ', $paragraph->textContent));
        }
        $this->assertContains(self::NOTICE, $paragraphs);
        $this->assertContains(self::TERMS_NOTICE, $paragraphs);
        $logo = $page->query('//main//img[@alt="The Movie Database (TMDB)"]');
        $this->assertSame(1, $logo->length);
        $this->assertSame(self::LOGO, $logo->item(0)->getAttribute('src'));
        $this->assertSame(1, $page->query('//main//a[@href="https://www.themoviedb.org/"]')->length);
    }

    /** Logo giữ đúng byte đã tải từ trang logo chính thức (THIRD-PARTY-NOTICES). */
    public function test_logo_file_is_the_unmodified_download(): void
    {
        $this->assertSame(
            '5bdc75aaebeb75dc7ae79426ddd9be3b2be1e342510f8202baf6bffa71d7f5c4',
            hash_file('sha256', public_path(ltrim(self::LOGO, '/')))
        );
    }

    public function test_footer_links_to_credits_on_public_and_token_pages(): void
    {
        foreach (['/', '/about', '/bookings/view'] as $path) {
            $page = $this->page((string) $this->get($path)->assertOk()->getContent());

            $this->assertSame(1, $page->query('//footer//a[@href="/about"]')->length, $path);
        }
    }

    public function test_other_methods_are_rejected(): void
    {
        $this->post('/about')->assertStatus(405)->assertHeader('Allow', 'GET');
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
