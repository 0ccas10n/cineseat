<?php

declare(strict_types=1);

namespace App\Tests\Unit\Core;

use App\Core\View;
use PHPUnit\Framework\TestCase;

/**
 * Kiểm thử seam của App\Core\View: escape HTML, layout, render chuỗi.
 *
 * Hành vi phải đúng:
 * - escape() trả về chuỗi đã htmlspecialchars(ENT_QUOTES, 'UTF-8'), null → rỗng.
 * - render() trả chuỗi (không echo) để controller tự quyết định.
 * - Layout '' (rỗng) bỏ qua layout, trả thẳng nội dung view.
 * - throw RuntimeException khi template/layout không tồn tại.
 */
final class ViewTest extends TestCase
{
    public function testEscapeEscapesHtmlSpecialChars(): void
    {
        $view = new View();
        $this->assertSame('&lt;script&gt;alert(1)&lt;/script&gt;', $view->escape('<script>alert(1)</script>'));
    }

    public function testEscapeEscapesQuotes(): void
    {
        $view = new View();
        $this->assertSame('a &amp; b &quot;c&quot;', $view->escape('a & b "c"'));
    }

    public function testEscapeNullBecomesEmptyString(): void
    {
        $view = new View();
        $this->assertSame('', $view->escape(null));
    }

    public function testRenderReturnsString(): void
    {
        $view = new View();
        $view->setLayout(''); // bỏ layout
        $html = $view->render('home/index');
        $this->assertIsString($html);
        $this->assertStringContainsString('Chào mừng đến Cinema Booking', $html);
    }

    public function testRenderThrowsWhenTemplateMissing(): void
    {
        $view = new View();
        $view->setLayout('');
        $this->expectException(\RuntimeException::class);
        $view->render('khong/co/o/au');
    }
}
