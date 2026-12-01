<?php

declare(strict_types=1);

namespace App\Tests\Support;

use PDO;
use RuntimeException;

/**
 * H07 (M8a): giết lệnh artisan thật bằng SIGKILL khi nó đang đứng giữa transaction đã ghi.
 *
 * Trigger tạm `BEFORE UPDATE` gọi `SLEEP()` ở câu ghi cuối của lệnh, nên lúc bị giết các câu ghi trước đó
 * đã chạy nhưng chưa commit. Test chờ tới khi MySQL đóng connection của tiến trình chết (transaction bị
 * rollback) rồi mới kiểm. Lớp dùng trait cần `$this->pdo` là connection fixture và đã dùng ArtisanProcessTrait.
 */
trait KilledArtisanTrait
{
    private const KILL_SLEEP_SECONDS = 3;

    private ?string $sleepTrigger = null;

    /** Tạo trigger ngủ khi `UPDATE $table` chuyển dòng `$id` sang `$status`. */
    private function createSleepTrigger(string $table, int $id, string $status): void
    {
        $this->assertNull($this->sleepTrigger, 'Mỗi ca chỉ một trigger ngủ.');
        $name = 'trg_m8a_h07_' . bin2hex(random_bytes(6));
        // Ghi tên trước CREATE: mất câu trả lời sau khi server đã tạo thì vẫn gỡ được.
        $this->sleepTrigger = $name;
        // Tên trigger nằm trong câu SLEEP để PROCESSLIST chỉ ra đúng connection đang đứng trong trigger này.
        $this->pdo->exec(
            "CREATE TRIGGER `{$name}` BEFORE UPDATE ON `{$table}` FOR EACH ROW
             BEGIN
                 IF NEW.id = {$id} AND NEW.status = " . $this->pdo->quote($status) . ' THEN
                     DO SLEEP(' . self::KILL_SLEEP_SECONDS . " + 0 * LENGTH('{$name}'));
                 END IF;
             END"
        );
    }

    /** Chờ metadata lock của transaction bị giết được nhả nên có thể chậm tối đa KILL_SLEEP_SECONDS. */
    private function dropSleepTrigger(): void
    {
        if ($this->sleepTrigger !== null) {
            // Mặc định chờ metadata lock một năm: transaction còn treo thì báo lỗi thay vì treo suite.
            $this->pdo->exec('SET SESSION lock_wait_timeout = 30');
            $this->pdo->exec("DROP TRIGGER IF EXISTS `{$this->sleepTrigger}`");
            $this->sleepTrigger = null;
        }
    }

    /**
     * Chạy lệnh artisan nền, đợi nó ngủ trong trigger, SIGKILL rồi đợi MySQL đóng connection.
     *
     * @param list<string> $arguments
     */
    private function killArtisanInsideTransaction(array $arguments): void
    {
        self::$artisanEnvironment ??= QueueWorkerEnvironment::with([]);
        $log = tempnam(sys_get_temp_dir(), 'cinema-h07-');
        $proc = proc_open(
            [PHP_BINARY, 'artisan', ...$arguments],
            [0 => ['file', '/dev/null', 'r'], 1 => ['file', $log, 'a'], 2 => ['file', $log, 'a']],
            $pipes,
            dirname(__DIR__, 2),
            self::$artisanEnvironment
        );
        $this->assertIsResource($proc);

        try {
            $sleeping = $this->pdo->prepare(
                "SELECT ID FROM information_schema.PROCESSLIST
                 WHERE ID <> CONNECTION_ID() AND DB = DATABASE() AND STATE = 'User sleep' AND LOCATE(?, INFO) > 0"
            );
            $connectionId = null;
            $deadline = microtime(true) + 60.0;
            while ($connectionId === null) {
                $sleeping->execute([$this->sleepTrigger]);
                $found = $sleeping->fetchColumn();
                if ($found !== false) {
                    $connectionId = (int) $found;
                    break;
                }
                if (!proc_get_status($proc)['running'] || microtime(true) > $deadline) {
                    $this->fail('Lệnh không dừng trong trigger: ' . (string) file_get_contents($log));
                }
                usleep(20000);
            }

            $this->assertTrue(proc_terminate($proc, 9));
            $deadline = microtime(true) + 10.0;
            while (($status = proc_get_status($proc))['running'] && microtime(true) < $deadline) {
                usleep(20000);
            }
            $this->assertSame([true, 9], [$status['signaled'], $status['termsig']], 'Tiến trình phải chết vì SIGKILL.');
            $gone = $this->pdo->prepare('SELECT COUNT(*) FROM information_schema.PROCESSLIST WHERE ID = ?');
            $deadline = microtime(true) + 30.0;
            do {
                $gone->execute([$connectionId]);
                if ((int) $gone->fetchColumn() === 0) {
                    return;
                }
                usleep(50000);
            } while (microtime(true) < $deadline);
            throw new RuntimeException("Connection {$connectionId} của tiến trình bị giết vẫn còn.");
        } finally {
            if (proc_get_status($proc)['running']) {
                proc_terminate($proc, 9);
            }
            proc_close($proc);
            @unlink($log);
        }
    }
}
