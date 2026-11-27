<?php

declare(strict_types=1);

namespace App\Tests\Support;

use PDO;
use PDOException;

/**
 * PDO tiêm lỗi cho test transaction helper của IdempotencyService (F1a S2) — KHÔNG phải code production.
 *
 * Inject vào code thật qua `new Database(null, $pdo)`; production không biết seam này.
 * Mọi statement tạo bằng `prepare()` là FaultInjectingStatement, nên `execute()` đi qua
 * `beforeExecute()`: ghi log câu lệnh và ném lỗi đã lên lịch TRƯỚC khi gửi tới server.
 */
final class FaultInjectingPdo extends PDO
{
    /** @var list<array{regex:string,remaining:int,driverCode:int,serverRollback:bool,message:string}> */
    private array $executeFaults = [];

    /** @var list<string> */
    private array $executedSql = [];

    private int $rollbackCalls = 0;

    /** @var list<mixed> binding của câu lệnh bị tiêm lỗi gần nhất */
    private array $injectedBindings = [];

    /** @var list<string> SQL đã execute/exec và mốc BEGIN/COMMIT/ROLLBACK, đúng thứ tự gọi. */
    private array $events = [];

    /** @var null|array{message:string,driverCode:int} */
    private ?array $beginFault = null;

    private bool $failNextRollback = false;

    private bool $rollbackReturnsFalse = false;

    /** @var null|array{mode:string,when:null|callable} */
    private ?array $commitFault = null;

    /** @var array<int,array{regex:string,callback:callable}> */
    private array $afterHooks = [];

    private ?PDOException $lastInjected = null;

    public function __construct(string $dsn, string $username, string $password)
    {
        parent::__construct($dsn, $username, $password, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);
        $this->setAttribute(PDO::ATTR_STATEMENT_CLASS, [FaultInjectingStatement::class, [$this]]);
    }

    /**
     * `$times` lần `execute()` kế tiếp có SQL khớp `$sqlRegex` ném PDOException mang driver code `$driverCode`.
     * `$serverRollback` = true: trước khi ném, rollback thật (mô phỏng InnoDB tự rollback cả tx khi deadlock),
     * nên sau đó `inTransaction()` = false; lần rollback này KHÔNG tính vào `rollbackCallCount()`.
     */
    public function failExecute(
        string $sqlRegex,
        int $times,
        int $driverCode,
        bool $serverRollback = false,
        string $message = 'injected by FaultInjectingPdo'
    ): void
    {
        $this->executeFaults[] = [
            'regex' => $sqlRegex,
            'remaining' => $times,
            'driverCode' => $driverCode,
            'serverRollback' => $serverRollback,
            'message' => $message,
        ];
    }

    /** Số lần `execute()` có SQL khớp regex (kể cả lần bị ném lỗi). */
    public function executeCount(string $sqlRegex): int
    {
        return count(array_filter($this->executedSql, static fn (string $sql): bool => preg_match($sqlRegex, $sql) === 1));
    }

    /** @return list<string> SQL (`prepare`+`execute` và `exec`) cùng mốc `BEGIN`/`COMMIT`/`ROLLBACK`, theo thứ tự. */
    public function events(): array
    {
        return $this->events;
    }

    /** Đúng đối tượng lỗi `execute()` gần nhất đã ném, để test so danh tính. */
    public function lastInjected(): ?PDOException
    {
        return $this->lastInjected;
    }

    /** @return list<mixed> giá trị đã bind vào câu lệnh bị tiêm lỗi gần nhất */
    public function injectedBindings(): array
    {
        return $this->injectedBindings;
    }

    /** Lần `beginTransaction()` kế tiếp ném PDOException mang `$message` (vd "server has gone away" để Laravel tự nối lại). */
    public function failNextBegin(string $message, int $driverCode): void
    {
        $this->beginFault = ['message' => $message, 'driverCode' => $driverCode];
    }

    #[\ReturnTypeWillChange]
    public function exec(string $statement): int|false
    {
        $this->events[] = $statement;
        return parent::exec($statement);
    }

    public function beginTransaction(): bool
    {
        $this->events[] = 'BEGIN';
        $fault = $this->beginFault;
        if ($fault !== null) {
            $this->beginFault = null;
            $exception = new PDOException("SQLSTATE[HY000]: {$fault['driverCode']} {$fault['message']}");
            $exception->errorInfo = ['HY000', $fault['driverCode'], $fault['message']];
            throw $exception;
        }
        return parent::beginTransaction();
    }

    /** Số lần code ứng dụng gọi `rollBack()` trên connection này. */
    public function rollbackCallCount(): int
    {
        return $this->rollbackCalls;
    }

    /**
     * Lần `rollBack()` kế tiếp của application: rollback thật (DB không còn transaction) rồi ném
     * PDOException như mất ACK — application không xác nhận được rollback. Chỉ kích hoạt một lần.
     * `$returnFalse` = true: rollback thật rồi trả false thay vì ném.
     */
    public function failNextRollback(bool $returnFalse = false): void
    {
        $this->failNextRollback = true;
        $this->rollbackReturnsFalse = $returnFalse;
    }

    /**
     * Một lần: lần `commit()` kế tiếp mà `$when($this)` trả true (mặc định: lần kế tiếp) lỗi theo `$mode`:
     * - `rollback_then_throw`: rollback thật rồi ném — commit chưa ghi;
     * - `commit_then_throw`: commit thật rồi ném — mất ACK, dữ liệu đã ghi;
     * - `rollback_then_false`: rollback thật rồi trả false;
     * - `throw_keep_open`: ném ngay, transaction vẫn mở trên PDO (lỗi phía client trước khi gửi COMMIT).
     * `$when` chạy trong transaction đang mở (dùng `query()`), để chọn đúng commit cần lỗi.
     *
     * @param null|callable(PDO):bool $when
     */
    public function failNextCommit(string $mode, ?callable $when = null): void
    {
        if (!in_array($mode, ['rollback_then_throw', 'commit_then_throw', 'rollback_then_false', 'throw_keep_open'], true)) {
            throw new \InvalidArgumentException("mode commit không hợp lệ: {$mode}");
        }
        $this->commitFault = ['mode' => $mode, 'when' => $when];
    }

    public function commit(): bool
    {
        $this->events[] = 'COMMIT';
        $fault = $this->commitFault;
        if ($fault === null || ($fault['when'] !== null && ($fault['when'])($this) !== true)) {
            return parent::commit();
        }
        $this->commitFault = null;
        if ($fault['mode'] === 'commit_then_throw') {
            parent::commit();
        } elseif ($fault['mode'] !== 'throw_keep_open') {
            parent::rollBack();
        }
        if ($fault['mode'] === 'rollback_then_false') {
            return false;
        }
        $exception = new PDOException('SQLSTATE[HY000]: 2013 injected commit failure by FaultInjectingPdo');
        $exception->errorInfo = ['HY000', 2013, 'injected commit failure by FaultInjectingPdo'];
        throw $exception;
    }

    public function rollBack(): bool
    {
        $this->rollbackCalls++;
        $this->events[] = 'ROLLBACK';
        if ($this->failNextRollback) {
            $this->failNextRollback = false;
            parent::rollBack();
            if ($this->rollbackReturnsFalse) {
                return false;
            }
            $exception = new PDOException('SQLSTATE[HY000]: 2013 injected rollback failure by FaultInjectingPdo');
            $exception->errorInfo = ['HY000', 2013, 'injected rollback failure by FaultInjectingPdo'];
            throw $exception;
        }
        return parent::rollBack();
    }

    /**
     * Một lần: ngay SAU `execute()` đầu tiên có SQL khớp `$sqlRegex`, chạy `$callback` (vd commit thay đổi
     * từ connection khác) — dùng để chen một commit đồng thời vào giữa các statement của code ứng dụng.
     * `$callback` không được dùng chính connection này.
     */
    public function afterExecute(string $sqlRegex, callable $callback): void
    {
        $this->afterHooks[] = ['regex' => $sqlRegex, 'callback' => $callback];
    }

    /** @internal Chỉ FaultInjectingStatement gọi, ngay sau `parent::execute()` thành công. */
    public function afterExecuted(string $sql): void
    {
        foreach ($this->afterHooks as $index => $hook) {
            if (preg_match($hook['regex'], $sql) === 1) {
                unset($this->afterHooks[$index]);
                ($hook['callback'])();
            }
        }
    }

    /**
     * @internal Chỉ FaultInjectingStatement gọi, ngay trước `parent::execute()`.
     *
     * @param list<mixed> $bindings
     */
    public function beforeExecute(string $sql, array $bindings = []): void
    {
        $this->executedSql[] = $sql;
        $this->events[] = $sql;
        foreach ($this->executeFaults as $index => $fault) {
            if ($fault['remaining'] > 0 && preg_match($fault['regex'], $sql) === 1) {
                $this->executeFaults[$index]['remaining']--;
                if ($fault['serverRollback'] && $this->inTransaction()) {
                    parent::rollBack();
                }
                $this->injectedBindings = $bindings;
                $this->lastInjected = $this->injected($fault['driverCode'], $fault['message']);
                throw $this->lastInjected;
            }
        }
    }

    private function injected(int $driverCode, string $message): PDOException
    {
        $sqlState = match ($driverCode) {
            1213 => '40001',
            default => 'HY000',
        };
        $exception = new PDOException("SQLSTATE[{$sqlState}]: {$driverCode} {$message}");
        $exception->errorInfo = [$sqlState, $driverCode, $message];
        return $exception;
    }
}
