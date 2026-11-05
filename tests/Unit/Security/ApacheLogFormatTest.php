<?php

declare(strict_types=1);

namespace App\Tests\Unit\Security;

use PHPUnit\Framework\TestCase;

/**
 * @group unit
 *
 * Log hygiene Apache (F1c, plan D5/D12, R42): access log không ghi query, Referer,
 * User-Agent, IP đầy đủ; error log không ghi client address và referer. Kiểm tĩnh
 * docker/apache/000-default.conf. Mọi so khớp phân biệt hoa thường (%H/%U hợp lệ).
 */
final class ApacheLogFormatTest extends TestCase
{
    private const ACCESS_FORMAT_LINE = 'LogFormat "%{CINEMA_IP}e %t \"%m %U %H\" %>s %b" cinema_noquery';
    private const ERROR_FORMAT_LINE = 'ErrorLogFormat "[%t] [%-m:%l] [pid %P] %F: %E: %M"';
    private const SET_ENV_LINES = [
        'SetEnvIf Remote_Addr "." CINEMA_IP=-',
        'SetEnvIf Remote_Addr "^(\d{1,3}\.\d{1,3}\.\d{1,3})\.\d{1,3}$" CINEMA_IP=$1.0',
    ];

    public function testAccessLogFormatIsExact(): void
    {
        $this->assertSame([self::ACCESS_FORMAT_LINE], $this->linesStartingWith('LogFormat '));
    }

    public function testAccessLogFormatHasNoSensitiveDirectives(): void
    {
        $arg = $this->quotedArg('LogFormat ');

        foreach (['%h', '%l', '%u', '%r', '%q', '%a', '%{Referer}i', '%{User-Agent}i'] as $forbidden) {
            $this->assertStringNotContainsString($forbidden, $arg, "LogFormat chứa {$forbidden}");
        }
        $this->assertStringContainsString('%U', $arg);
        $this->assertStringContainsString('%{CINEMA_IP}e', $arg);
    }

    public function testErrorLogFormatIsExactAndHasNoClientOrReferer(): void
    {
        $this->assertSame([self::ERROR_FORMAT_LINE], $this->linesStartingWith('ErrorLogFormat '));

        // '%l' được phép ở đây: là severity, không phải remote logname.
        $arg = $this->quotedArg('ErrorLogFormat ');
        foreach (['%a', '%{c}a', '%{Referer}i'] as $forbidden) {
            $this->assertStringNotContainsString($forbidden, $arg, "ErrorLogFormat chứa {$forbidden}");
        }
        $this->assertFalse(stripos($arg, 'client'), 'ErrorLogFormat không được có client');
        $this->assertFalse(stripos($arg, 'referer'), 'ErrorLogFormat không được có referer');
    }

    public function testEveryCustomLogUsesNoQuery(): void
    {
        $customLogs = $this->linesStartingWith('CustomLog ');

        $this->assertGreaterThanOrEqual(2, count($customLogs));
        foreach ($customLogs as $line) {
            $this->assertStringEndsWith(' cinema_noquery', $line);
            $this->assertStringNotContainsString(' combined', $line);
            $this->assertStringNotContainsString(' common', $line);
        }
    }

    public function testClientIpIsTruncatedBySetEnvIf(): void
    {
        $lines = $this->lines();
        $setEnv = array_values(array_filter($lines, static fn(string $l): bool => str_starts_with($l, 'SetEnvIf ')));

        $this->assertSame(self::SET_ENV_LINES, $setEnv);
        $firstCustomLog = $this->indexOfFirst($lines, 'CustomLog ');
        foreach (self::SET_ENV_LINES as $expected) {
            $this->assertLessThan($firstCustomLog, array_search($expected, $lines, true));
        }
        foreach ($setEnv as $line) {
            $this->assertSame(1, preg_match('/^SetEnvIf Remote_Addr "([^"]*)"/', $line, $m));
            $this->assertStringNotContainsString(':', $m[1], 'không có nhánh IPv6');
        }
    }

    /**
     * D9 (kích hoạt ở S3 Step 10: AH10244 ghi URI kèm query vào error log): mọi ErrorLog
     * đi qua piped redactor xoá phần sau '?'. Access log không lộ nên CustomLog giữ nguyên.
     */
    public function testLeakingLogsArePipedThroughRedactor(): void
    {
        $redactor = 'ErrorLog "|$exec /bin/sed -u -E \'s/[?][^[:space:]]*/?[redacted]/g\'';
        $errorLogs = $this->linesStartingWith('ErrorLog ');

        $this->assertSame(
            [
                $redactor . ' >&2"',
                $redactor . ' >> ${APACHE_LOG_DIR}/cinema-capture-error.log"',
            ],
            $errorLogs
        );
        // Runtime correction: Apache bỏ backslash trong chuỗi ngoặc kép (configtest không chạy
        // piped logger) ⇒ lệnh piped không được chứa backslash.
        foreach ($errorLogs as $line) {
            $this->assertStringNotContainsString('\\', $line, 'piped ErrorLog không được chứa backslash');
        }
    }

    public function testCaptureBlockIsGuardedByDefine(): void
    {
        $lines = $this->lines();
        $open = array_search('<IfDefine CINEMA_LOG_CAPTURE>', $lines, true);
        $this->assertIsInt($open);
        $this->assertContains('<IfDefine !CINEMA_LOG_CAPTURE>', $lines);
        $close = null;
        foreach ($lines as $i => $line) {
            if ($i > $open && $line === '</IfDefine>') {
                $close = $i;
                break;
            }
        }
        $this->assertIsInt($close);

        $captureLines = 0;
        foreach ($lines as $i => $line) {
            if (str_contains($line, 'cinema-capture-')) {
                $captureLines++;
                $this->assertTrue($i > $open && $i < $close, "đường dẫn capture ngoài khối define: {$line}");
            }
        }
        $this->assertSame(2, $captureLines);
    }

    /**
     * Dòng không comment, đã trim.
     *
     * @return list<string>
     */
    private function lines(): array
    {
        $content = (string) file_get_contents(dirname(__DIR__, 3) . '/docker/apache/000-default.conf');
        $lines = [];
        foreach (preg_split('/\R/', $content) ?: [] as $line) {
            $line = trim($line);
            if ($line !== '' && !str_starts_with($line, '#')) {
                $lines[] = $line;
            }
        }
        return $lines;
    }

    /**
     * @return list<string>
     */
    private function linesStartingWith(string $prefix): array
    {
        return array_values(array_filter($this->lines(), static fn(string $l): bool => str_starts_with($l, $prefix)));
    }

    private function quotedArg(string $prefix): string
    {
        $found = $this->linesStartingWith($prefix);
        $this->assertCount(1, $found, "phải có đúng 1 dòng {$prefix}");
        $this->assertSame(1, preg_match('/^\S+\s+"((?:[^"\\\\]|\\\\.)*)"/', $found[0], $m), "không đọc được đối số {$prefix}");
        return $m[1];
    }

    /**
     * @param list<string> $lines
     */
    private function indexOfFirst(array $lines, string $prefix): int
    {
        foreach ($lines as $i => $line) {
            if (str_starts_with($line, $prefix)) {
                return $i;
            }
        }
        $this->fail("không có dòng {$prefix}");
    }
}
