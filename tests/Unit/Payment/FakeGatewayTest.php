<?php

declare(strict_types=1);

namespace App\Tests\Unit\Payment;

use App\Contracts\Payment\InvalidSignature;
use App\Contracts\Payment\NotificationOutcome;
use App\Contracts\Payment\PaymentQuery;
use App\Contracts\Payment\PaymentRequest;
use App\Contracts\PaymentGateway;
use App\Services\Payment\FakeGateway;
use PHPUnit\Framework\TestCase;

/**
 * FakeGateway (M2a): HMAC-SHA256 trong tiến trình, không DB/HTTP. Chữ ký kiểm độc lập bằng
 * công thức viết lại trong test (không gọi helper của chính class để tránh tự kiểm chính nó).
 */
final class FakeGatewayTest extends TestCase
{
    private const SECRET = 'unit-test-secret';

    public function testNotificationFieldsRoundTripAndRejectInvalidResult(): void
    {
        $gateway = new FakeGateway(self::SECRET);
        foreach (['success' => 'captured', 'fail' => 'failed'] as $result => $outcome) {
            $fields = $gateway->notificationFields('round-trip', 75000, $result);
            $this->assertIsArray($fields);
            $this->assertSame(hash_hmac('sha256', 'round-trip|75000|' . $result, self::SECRET), $fields['sig']);
            $this->assertSame($outcome, $gateway->verifyNotification([], $fields, http_build_query($fields))->outcome);
        }
        $this->expectException(\InvalidArgumentException::class);
        $gateway->notificationFields('round-trip', 75000, 'unknown');
    }

    public function testImplementsContractAndReportsProvider(): void
    {
        $gateway = new FakeGateway(self::SECRET);

        $this->assertInstanceOf(PaymentGateway::class, $gateway);
        $this->assertSame('fake', $gateway->provider());
        $this->assertSame('FAKE', $gateway->merchantAccountCode());
        $this->assertSame('fake-v1', $gateway->protocolVersion());
    }

    public function testCreatePaymentReturnsSignedRedirectUrl(): void
    {
        $result = (new FakeGateway(self::SECRET))->createPayment(
            new PaymentRequest(7, 'ref-abc', 150000, 'Đơn 7')
        );

        $this->assertSame('accepted', $result->outcome);
        $this->assertNull($result->gatewayTransactionId);
        $parts = parse_url($result->redirectUrl);
        $this->assertSame('/payments/fake/pay', $parts['path']);
        parse_str($parts['query'], $query);
        $this->assertSame('ref-abc', $query['code']);
        $this->assertSame('150000', $query['amount']);
        $this->assertSame(hash_hmac('sha256', 'ref-abc|150000', self::SECRET), $query['sig']);
        $this->assertSame(['merchant_ref' => 'ref-abc', 'amount_vnd' => 150000], $result->rawSafe);
    }

    public function testCreatePaymentEncodesMerchantRef(): void
    {
        $result = (new FakeGateway(self::SECRET))->createPayment(new PaymentRequest(1, 'a b&c', 1000, 'x'));

        parse_str((string) parse_url($result->redirectUrl, PHP_URL_QUERY), $query);
        $this->assertSame('a b&c', $query['code']);
    }

    public function testPaymentLinkBindsRefAmountAndSignature(): void
    {
        $gateway = new FakeGateway(self::SECRET);
        $query = ['code' => 'ref-1', 'amount' => '75000', 'sig' => hash_hmac('sha256', 'ref-1|75000', self::SECRET)];
        $this->assertSame(['merchantRef' => 'ref-1', 'amountVnd' => 75000], $gateway->verifyPaymentLink($query));
        $query['amount'] = '75001';
        $this->expectException(InvalidSignature::class);
        $gateway->verifyPaymentLink($query);
    }

    public function testVerifyNotificationAcceptsValidSuccess(): void
    {
        $notification = (new FakeGateway(self::SECRET))->verifyNotification([], $this->body('ref-1', 90000, 'success'), '');

        $this->assertSame('ref-1', $notification->merchantRef);
        $this->assertSame(90000, $notification->amountVnd);
        $this->assertSame('captured', $notification->outcome);
        $this->assertSame('ref-1-fake-tx', $notification->gatewayTransactionId);
        $this->assertSame(hash('sha256', 'ref-1|success|90000', true), $notification->eventKey);
        $this->assertSame(32, strlen($notification->eventKey));
        $this->assertArrayNotHasKey('sig', $notification->rawSafe);
    }

    public function testVerifyNotificationMapsFailResult(): void
    {
        $notification = (new FakeGateway(self::SECRET))->verifyNotification([], $this->body('ref-2', 90000, 'fail'), '');

        $this->assertSame('failed', $notification->outcome);
        $this->assertNotSame(hash('sha256', 'ref-2|success|90000', true), $notification->eventKey);
    }

    public function testVerifyNotificationRejectsTamperedAmount(): void
    {
        $body = $this->body('ref-3', 90000, 'success');
        $body['amount_vnd'] = '1';

        $this->expectException(InvalidSignature::class);
        (new FakeGateway(self::SECRET))->verifyNotification([], $body, '');
    }

    public function testVerifyNotificationRejectsWrongSecret(): void
    {
        $this->expectException(InvalidSignature::class);
        (new FakeGateway('other-secret'))->verifyNotification([], $this->body('ref-4', 90000, 'success'), '');
    }

    /** @dataProvider malformedBodies */
    public function testVerifyNotificationRejectsMalformedBody(array $body): void
    {
        $this->expectException(InvalidSignature::class);
        (new FakeGateway(self::SECRET))->verifyNotification([], $body, '');
    }

    /** @return array<string,array{0:array<string,mixed>}> */
    public static function malformedBodies(): array
    {
        $valid = [
            'merchant_ref' => 'ref-5',
            'amount_vnd' => '90000',
            'result' => 'success',
            'sig' => hash_hmac('sha256', 'ref-5|90000|success', self::SECRET),
        ];
        return [
            'thiếu sig' => [array_diff_key($valid, ['sig' => true])],
            'thiếu merchant_ref' => [array_diff_key($valid, ['merchant_ref' => true])],
            'result lạ' => [['result' => 'maybe', 'sig' => hash_hmac('sha256', 'ref-5|90000|maybe', self::SECRET)] + $valid],
            'amount không phải số nguyên dương' => [['amount_vnd' => '9.5', 'sig' => hash_hmac('sha256', 'ref-5|9.5|success', self::SECRET)] + $valid],
            'sig là mảng' => [['sig' => ['x']] + $valid],
            'body rỗng' => [[]],
        ];
    }

    public function testQueryAlwaysReturnsNotFound(): void
    {
        $result = (new FakeGateway(self::SECRET))->query(new PaymentQuery('ref-6', 'fake', 'FAKE', null));

        $this->assertSame('not_found', $result->status);
        $this->assertNull($result->capturedAmountVnd);
    }

    public function testAcknowledgeEncodesOutcome(): void
    {
        $gateway = new FakeGateway(self::SECRET);

        $accepted = $gateway->acknowledge(new NotificationOutcome(true, null));
        $this->assertSame(200, $accepted->statusCode);
        $this->assertSame('{"ok":true}', $accepted->body);
        $this->assertSame('application/json', $accepted->headers['Content-Type']);
        $this->assertSame('{"ok":false}', $gateway->acknowledge(new NotificationOutcome(false, 'amount_mismatch'))->body);
    }

    /** @return array<string,string> */
    private function body(string $ref, int $amount, string $result): array
    {
        return [
            'merchant_ref' => $ref,
            'amount_vnd' => (string) $amount,
            'result' => $result,
            'sig' => hash_hmac('sha256', "{$ref}|{$amount}|{$result}", self::SECRET),
        ];
    }
}
