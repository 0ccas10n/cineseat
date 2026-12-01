<?php

declare(strict_types=1);

namespace App\Support;

use PDOException;
use Throwable;

/**
 * Tóm tắt exception an toàn để ghi log (F1c D11).
 *
 * Message của exception có thể chứa PII/token (vd. PDO "Duplicate entry 'email@…'",
 * message nghiệp vụ ghép "[gốc: …]") nên KHÔNG BAO GIỜ được đọc. Chỉ trả:
 * class, code an toàn, SQLSTATE + mã driver của PDOException, class của exception trước đó.
 */
final class ExceptionSummary
{
    private const SQLSTATE_PATTERN = '/^[0-9A-Z]{5}$/';

    public static function of(Throwable $e): string
    {
        $code = $e->getCode();
        if (is_int($code)) {
            $codeText = (string) $code;
        } elseif (is_string($code) && preg_match(self::SQLSTATE_PATTERN, $code) === 1) {
            $codeText = $code;
        } else {
            $codeText = '?';
        }

        $summary = 'class=' . $e::class . ' code=' . $codeText;

        if ($e instanceof PDOException && is_array($e->errorInfo)) {
            $state = $e->errorInfo[0] ?? null;
            if (is_string($state) && preg_match(self::SQLSTATE_PATTERN, $state) === 1) {
                $summary .= ' sqlstate=' . $state;
            }
            $driver = $e->errorInfo[1] ?? null;
            if (is_int($driver)) {
                $summary .= ' driver=' . $driver;
            }
        }

        $previous = $e->getPrevious();
        if ($previous !== null) {
            $summary .= ' prev=' . $previous::class;
        }

        return $summary;
    }
}
