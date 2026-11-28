<?php

declare(strict_types=1);

namespace App\Console\Commands\Concerns;

use Symfony\Component\Console\Output\OutputInterface;

/** Tham số số nguyên có giới hạn và dòng lỗi stderr của các lệnh định kỳ. */
trait BoundedOptions
{
    /** `null` khi giá trị không phải số nguyên 1..`$max` (không nhận số 0 đứng đầu). */
    private function boundedOption(string $name, int $max): ?int
    {
        $value = (string) $this->option($name);

        return preg_match('/\A[1-9][0-9]{0,3}\z/', $value) === 1 && (int) $value <= $max ? (int) $value : null;
    }

    /** Chỉ nhận chuỗi do lệnh tự dựng: không đưa thông điệp của exception vào đây. */
    private function errorLine(string $line): void
    {
        $this->getOutput()->getErrorStyle()->writeln($line, OutputInterface::OUTPUT_RAW);
    }
}
