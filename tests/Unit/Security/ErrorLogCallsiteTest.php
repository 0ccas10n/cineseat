<?php

declare(strict_types=1);

namespace App\Tests\Unit\Security;

use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/**
 * @group unit
 *
 * Rà error_log (F1c D11, R42): không callsite nào trong app/ + public/ ghi dữ liệu request
 * thô hoặc exception message/trace/context (có thể chứa token/PII). Exception phải log qua
 * App\Support\ExceptionSummary::of(). Scanner dựa trên token_get_all, có bắt alias đơn giản
 * `$x = …->getMessage();`.
 */
final class ErrorLogCallsiteTest extends TestCase
{
    private const FORBIDDEN_VARIABLES = [
        '$_GET', '$_POST', '$_SERVER', '$_COOKIE', '$_REQUEST', '$_FILES',
        '$request', '$body', '$payload', '$headers',
    ];
    private const FORBIDDEN_NAMES = [
        'getqueryparams', 'getpostparams', 'getquery', 'getpost', 'getheader', 'getcookie', 'getinput',
        'getrawbody', 'getmessage', 'gettraceasstring', 'gettrace', 'getcontext', '__tostring',
        'print_r', 'var_export', 'json_encode', 'serialize',
    ];

    public function testScannerFlagsKnownLeakPatterns(): void
    {
        $this->assertSame([1], $this->findLeakyCalls('<?php error_log("x" . $request->getRawBody());'));
        $this->assertSame([1], $this->findLeakyCalls('<?php error_log("[t] " . $e->getMessage());'));
        $this->assertSame([2], $this->findLeakyCalls("<?php \$m = \$e->getMessage();\nerror_log('[t] ' . \$m);"));
        $this->assertSame([1], $this->findLeakyCalls('<?php error_log("[t] " . (string) $e);'));
        $this->assertSame([1], $this->findLeakyCalls('<?php error_log("[t] " . json_encode($ctx));'));
    }

    public function testScannerAcceptsSafePatterns(): void
    {
        $this->assertSame([], $this->findLeakyCalls('<?php error_log("[t] " . ExceptionSummary::of($e));'));
        $this->assertSame([], $this->findLeakyCalls('<?php error_log("[boot] warning: " . $msg);'));
        $this->assertSame([], $this->findLeakyCalls('<?php error_log("[boot] app keys invalid: " . $e->safeReason());'));
    }

    public function testNoErrorLogCallLeaksInAppOrPublic(): void
    {
        $root = dirname(__DIR__, 3);
        $callsites = 0;
        $violations = [];
        foreach (['app', 'public'] as $dir) {
            $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root . '/' . $dir));
            foreach ($files as $file) {
                if (!$file->isFile() || $file->getExtension() !== 'php') {
                    continue;
                }
                $source = (string) file_get_contents($file->getPathname());
                $callsites += $this->countErrorLogCalls($source);
                foreach ($this->findLeakyCalls($source) as $line) {
                    $violations[] = substr($file->getPathname(), strlen($root) + 1) . ':' . $line;
                }
            }
        }

        $this->assertGreaterThan(0, $callsites, 'scanner không tìm thấy callsite nào');
        $this->assertSame([], $violations, count($violations) . " vi phạm:\n" . implode("\n", $violations));
    }

    /**
     * @return list<int> số dòng của từng error_log vi phạm
     */
    private function findLeakyCalls(string $source): array
    {
        $tokens = $this->significantTokens($source);
        $aliases = $this->messageAliases($tokens);
        $lines = [];
        foreach ($this->errorLogArguments($tokens) as [$line, $args]) {
            foreach ($args as $token) {
                [$id, $text] = $token;
                $leaky = ($id === T_VARIABLE && (in_array($text, self::FORBIDDEN_VARIABLES, true) || in_array($text, $aliases, true)))
                    || ($id === T_STRING && in_array(strtolower($text), self::FORBIDDEN_NAMES, true))
                    || $id === T_STRING_CAST;
                if ($leaky) {
                    $lines[] = $line;
                    break;
                }
            }
        }
        return $lines;
    }

    private function countErrorLogCalls(string $source): int
    {
        return count($this->errorLogArguments($this->significantTokens($source)));
    }

    /**
     * Token bỏ whitespace/comment, chuẩn hoá thành [id, text, line] (id = null cho token 1 ký tự).
     *
     * @return list<array{0: ?int, 1: string, 2: int}>
     */
    private function significantTokens(string $source): array
    {
        $result = [];
        $line = 1;
        foreach (token_get_all($source) as $token) {
            if (is_array($token)) {
                $line = $token[2];
                if (!in_array($token[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT, T_OPEN_TAG], true)) {
                    $result[] = [$token[0], $token[1], $token[2]];
                }
            } else {
                $result[] = [null, $token, $line];
            }
        }
        return $result;
    }

    /**
     * Biến được gán trực tiếp từ biểu thức chứa getMessage: `$x = …getMessage…;`.
     *
     * @param list<array{0: ?int, 1: string, 2: int}> $tokens
     * @return list<string>
     */
    private function messageAliases(array $tokens): array
    {
        $aliases = [];
        $count = count($tokens);
        for ($i = 0; $i < $count - 1; $i++) {
            if ($tokens[$i][0] !== T_VARIABLE || $tokens[$i + 1][1] !== '=') {
                continue;
            }
            for ($j = $i + 2; $j < $count && $tokens[$j][1] !== ';'; $j++) {
                if ($tokens[$j][0] === T_STRING && strtolower($tokens[$j][1]) === 'getmessage') {
                    $aliases[] = $tokens[$i][1];
                    break;
                }
            }
        }
        return $aliases;
    }

    /**
     * @param list<array{0: ?int, 1: string, 2: int}> $tokens
     * @return list<array{0: int, 1: list<array{0: ?int, 1: string, 2: int}>}>
     */
    private function errorLogArguments(array $tokens): array
    {
        $calls = [];
        $count = count($tokens);
        for ($i = 0; $i < $count - 1; $i++) {
            if ($tokens[$i][0] !== T_STRING || $tokens[$i][1] !== 'error_log' || $tokens[$i + 1][1] !== '(') {
                continue;
            }
            $previous = $tokens[$i - 1][0] ?? null;
            if (in_array($previous, [T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON, T_FUNCTION], true)) {
                continue;
            }
            $depth = 0;
            $args = [];
            for ($j = $i + 1; $j < $count; $j++) {
                $text = $tokens[$j][1];
                if ($text === '(') {
                    $depth++;
                } elseif ($text === ')') {
                    $depth--;
                    if ($depth === 0) {
                        break;
                    }
                }
                if ($j > $i + 1) {
                    $args[] = $tokens[$j];
                }
            }
            $calls[] = [$tokens[$i][2], $args];
        }
        return $calls;
    }
}
