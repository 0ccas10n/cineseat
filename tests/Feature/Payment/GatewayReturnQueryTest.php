<?php

declare(strict_types=1);

namespace App\Tests\Feature\Payment;

use App\Http\Middleware\HideGatewayReturnQuery;
use App\Tests\TestCase;
use Illuminate\Contracts\Http\Kernel;

/** Tham số cổng phải được bỏ trước mọi middleware khác của nhóm `web`, kể cả khi mở phiên lỗi. */
final class GatewayReturnQueryTest extends TestCase
{
    public function test_filter_runs_before_the_rest_of_the_web_group(): void
    {
        $groups = $this->app->make(Kernel::class)->getMiddlewareGroups();

        $this->assertSame(HideGatewayReturnQuery::class, $groups['web'][0]);
    }
}
