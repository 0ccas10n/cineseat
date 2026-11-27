<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Contracts\Payment\CreateResult;
use App\Contracts\Payment\GatewayAckResponse;
use App\Contracts\Payment\NotificationOutcome;
use App\Contracts\Payment\PaymentQuery;
use App\Contracts\Payment\PaymentRequest;
use App\Contracts\Payment\QueryResult;
use App\Contracts\Payment\VerifiedNotification;
use App\Contracts\PaymentGateway;
use App\Services\Payment\FakeGateway;

/** Cổng giả ghi một dòng cho mỗi lần `createPayment()`, để đếm lời gọi qua nhiều process. */
final class CountingGateway implements PaymentGateway
{
    private readonly FakeGateway $fake;

    public function __construct(private readonly string $logFile, string $secret)
    {
        $this->fake = new FakeGateway($secret);
    }

    public function provider(): string
    {
        return $this->fake->provider();
    }

    public function merchantAccountCode(): string
    {
        return $this->fake->merchantAccountCode();
    }

    public function protocolVersion(): string
    {
        return $this->fake->protocolVersion();
    }

    public function createPayment(PaymentRequest $request): CreateResult
    {
        file_put_contents($this->logFile, $request->merchantRef . "\n", FILE_APPEND | LOCK_EX);

        return $this->fake->createPayment($request);
    }

    public function verifyNotification(array $query, array $body, string $raw): VerifiedNotification
    {
        return $this->fake->verifyNotification($query, $body, $raw);
    }

    public function query(PaymentQuery $query): QueryResult
    {
        return $this->fake->query($query);
    }

    public function acknowledge(NotificationOutcome $outcome): GatewayAckResponse
    {
        return $this->fake->acknowledge($outcome);
    }
}
