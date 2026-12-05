<?php

declare(strict_types=1);

namespace App\Tests\Unit\Support;

use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/**
 * Mọi chuỗi `__('…')` viết sẵn trong view phải có bản tiếng Anh ở lang/en.json, nếu không trang tiếng Anh lẫn
 * tiếng Việt mà không ai thấy. Khóa động (`__($page_title)`) không kiểm được ở đây.
 */
final class TranslationCoverageTest extends TestCase
{
    public function test_every_literal_view_key_has_an_english_translation(): void
    {
        $root = dirname(__DIR__, 3);
        $english = json_decode((string) file_get_contents($root . '/lang/en.json'), true, flags: JSON_THROW_ON_ERROR);

        $files = [$root . '/bootstrap/app.php'];
        $views = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root . '/resources/views'));
        foreach ($views as $file) {
            if (str_ends_with($file->getFilename(), '.blade.php')) {
                $files[] = $file->getPathname();
            }
        }

        $missing = [];
        foreach ($files as $path) {
            preg_match_all("/__\\('((?:[^'\\\\]|\\\\.)*)'/u", (string) file_get_contents($path), $matches);
            foreach ($matches[1] as $key) {
                $key = str_replace("\\'", "'", $key);
                if (!isset($english[$key]) || !is_string($english[$key]) || $english[$key] === '') {
                    $missing[] = basename($path) . ': ' . $key;
                }
            }
        }

        $this->assertSame([], $missing);
    }

    /** Chuỗi `t('…')` trong JS trang khách phải có ở `public/assets/js/lang/en.js`. */
    public function test_every_literal_script_key_has_an_english_translation(): void
    {
        $root = dirname(__DIR__, 3) . '/public/assets/js/';
        $source = (string) file_get_contents($root . 'lang/en.js');
        $prefix = 'window.CB_LANG =';
        $json = rtrim(trim(substr($source, (int) strrpos($source, $prefix) + strlen($prefix))), ';');
        $english = json_decode($json, true, flags: JSON_THROW_ON_ERROR);

        $missing = [];
        $scripts = ['seat-map.js', 'checkout.js', 'booking-view.js', 'payment-status.js', 'fake-payment.js'];
        foreach ($scripts as $script) {
            preg_match_all("/\\bt\\('((?:[^'\\\\]|\\\\.)*)'/u", (string) file_get_contents($root . $script), $matches);
            $this->assertNotSame([], $matches[1], $script . ' không còn gọi t()');
            foreach ($matches[1] as $key) {
                $key = str_replace("\\'", "'", $key);
                if (!isset($english[$key]) || !is_string($english[$key]) || $english[$key] === '') {
                    $missing[] = $script . ': ' . $key;
                }
            }
        }

        $this->assertSame([], $missing);
    }
}
