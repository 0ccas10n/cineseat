<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Http\Responses\AdminResponses;
use App\Services\Admin\AdminWriteException;
use App\Services\Tmdb\TmdbException;
use App\Support\ExceptionSummary;
use Illuminate\Http\Response;
use Throwable;

/** Chạy một thao tác của API quản trị M7 và đổi lỗi thành mã cố định, `no-store`. */
trait RespondsToAdminAction
{
    /** @param callable():array{0:int,1:array<string,mixed>} $action status và phần thân khi thành công */
    private function run(string $label, callable $action): Response
    {
        try {
            [$status, $payload] = $action();
            $payload = ['ok' => true] + $payload;
        } catch (AdminWriteException $e) {
            if ($e->reason() === AdminWriteException::COMMIT_UNKNOWN) {
                error_log("[admin.{$label}] commit outcome unknown");
            }
            [$status, $payload] = [$e->status(), ['ok' => false, 'error' => $e->reason()]];
        } catch (TmdbException $e) {
            error_log("[admin.{$label}] " . $e->reason());
            [$status, $payload] = [$e->status(), ['ok' => false, 'error' => $e->reason()]];
        } catch (Throwable $e) {
            error_log("[admin.{$label}] failure: " . ExceptionSummary::of($e));
            [$status, $payload] = [503, ['ok' => false, 'error' => 'service_unavailable']];
        }

        return AdminResponses::json($status, $payload)->header('Cache-Control', 'no-store');
    }
}
