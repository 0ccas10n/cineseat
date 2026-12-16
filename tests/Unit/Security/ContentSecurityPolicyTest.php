<?php

declare(strict_types=1);

namespace App\Tests\Unit\Security;

use App\Http\Middleware\SecurityHeaders;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/**
 * CSP đã duyệt (M8a D2–D4) phải khớp với những gì view nạp: thêm CDN, script inline, thẻ `<style>` hay
 * thuộc tính `on*=` mà không sửa CSP thì trình duyệt sẽ chặn, nên test này đỏ trước.
 */
final class ContentSecurityPolicyTest extends TestCase
{
    private const BOOTSTRAP = 'https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/';
    private const ICONS = 'https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/';

    public function testDefaultPolicyIsTheApprovedOne(): void
    {
        $this->assertSame(
            [
                'default-src' => ["'self'"],
                'script-src' => ["'self'", self::BOOTSTRAP],
                'style-src' => ["'self'", self::BOOTSTRAP, self::ICONS, 'https://fonts.googleapis.com'],
                'style-src-attr' => ["'unsafe-inline'"],
                'font-src' => ["'self'", 'https://fonts.gstatic.com', self::ICONS],
                'img-src' => ["'self'", 'data:', 'https:'],
                'connect-src' => ["'self'"],
                'object-src' => ["'none'"],
                'base-uri' => ["'self'"],
                'form-action' => ["'self'"],
                'frame-ancestors' => ["'none'"],
            ],
            self::directives(SecurityHeaders::contentSecurityPolicy())
        );
    }

    public function testLocalScriptPolicyDiffersOnlyInScriptSources(): void
    {
        $default = self::directives(SecurityHeaders::contentSecurityPolicy());
        $local = self::directives(SecurityHeaders::contentSecurityPolicy(true));

        $this->assertSame(array_replace($default, ['script-src' => ["'self'"]]), $local);
    }

    public function testEveryScriptAndStylesheetInViewsIsAllowed(): void
    {
        $directives = self::directives(SecurityHeaders::contentSecurityPolicy());
        $external = 0;
        foreach (self::views() as $file => $source) {
            preg_match_all('/<script\b[^>]*?\bsrc="([^"]+)"/i', $source, $scripts);
            preg_match_all('/<link\b(?=[^>]*?\brel="stylesheet")[^>]*?\bhref="([^"]+)"/i', $source, $styles);
            foreach (['script-src' => $scripts[1], 'style-src' => $styles[1]] as $directive => $urls) {
                foreach ($urls as $url) {
                    $external += str_starts_with($url, 'https://') ? 1 : 0;
                    $this->assertTrue(self::allows($directives[$directive], $url), "$file: $directive chặn $url");
                }
            }
        }
        // Bootstrap CSS, icon, font, Bootstrap JS: regex không khớp gì thì ca trên vô nghĩa.
        $this->assertGreaterThanOrEqual(4, $external);
    }

    public function testViewsHaveNoInlineScriptStyleElementOrEventHandler(): void
    {
        $files = 0;
        foreach (self::views() as $file => $source) {
            $files++;
            // Bỏ chú thích Blade: chữ trong đó không tới trình duyệt.
            $source = (string) preg_replace('/\{\{--.*?--\}\}/s', '', $source);
            $this->assertDoesNotMatchRegularExpression('/<script\b(?![^>]*\bsrc=)/i', $source, "$file: script inline");
            $this->assertDoesNotMatchRegularExpression('/<style\b/i', $source, "$file: thẻ <style>");
            $this->assertDoesNotMatchRegularExpression('/\son[a-z]+\s*=\s*["\']/i', $source, "$file: thuộc tính on*=");
            $this->assertStringNotContainsStringIgnoringCase('javascript:', $source, "$file: URL javascript:");
        }
        $this->assertGreaterThan(20, $files);
    }

    /** @return array<string, list<string>> */
    private static function directives(string $policy): array
    {
        $result = [];
        foreach (explode(';', $policy) as $part) {
            $sources = preg_split('/\s+/', trim($part), -1, PREG_SPLIT_NO_EMPTY) ?: [];
            $name = (string) array_shift($sources);
            $result[$name] = $sources;
        }

        return $result;
    }

    /** @param list<string> $sources */
    private static function allows(array $sources, string $url): bool
    {
        if (str_starts_with($url, '/') && !str_starts_with($url, '//')) {
            return in_array("'self'", $sources, true);
        }
        foreach ($sources as $source) {
            if (!str_starts_with($source, 'https://')) {
                continue;
            }
            // Nguồn kết thúc bằng `/` là tiền tố đường dẫn; còn lại là cả host.
            $prefix = str_ends_with($source, '/') ? $source : $source . '/';
            if (str_starts_with($url, $prefix)) {
                return true;
            }
        }

        return false;
    }

    /** @return iterable<string, string> */
    private static function views(): iterable
    {
        $root = dirname(__DIR__, 3) . '/resources/views';
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root)) as $file) {
            if ($file->isFile() && str_ends_with($file->getFilename(), '.blade.php')) {
                yield substr($file->getPathname(), strlen($root) + 1) => (string) file_get_contents($file->getPathname());
            }
        }
    }
}
