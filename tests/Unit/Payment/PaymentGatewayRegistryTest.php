<?php

declare(strict_types=1);

namespace App\Tests\Unit\Payment;

use App\Contracts\Payment\UnsupportedProvider;
use App\Contracts\Payment\InvalidSignature;
use App\Services\Payment\FakeGateway;
use App\Services\Payment\PaymentGatewayRegistry;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * Lớp chặn 1 (registry) + boot fail-closed của production guard (M2a, roadmap P09).
 */
final class PaymentGatewayRegistryTest extends TestCase
{
    private const FAKE_CONFIG = ['secret' => 'unit-secret', 'merchant_account_code' => 'FAKE', 'protocol_version' => 'fake-v1'];

    public function testForProviderFakeReturnsFakeGatewayOutsideProduction(): void
    {
        foreach (['development', 'test', 'dev'] as $env) {
            $gateway = (new PaymentGatewayRegistry(['fake'], $env, self::FAKE_CONFIG))->forProvider('fake');
            $this->assertInstanceOf(FakeGateway::class, $gateway, $env);
            $this->assertSame('fake', $gateway->provider());
        }
    }

    public function testFakeGatewayUsesConfiguredMerchantAndProtocol(): void
    {
        $gateway = (new PaymentGatewayRegistry(
            ['fake'],
            'development',
            ['secret' => 's', 'merchant_account_code' => 'FAKE-2', 'protocol_version' => 'fake-v9']
        ))->forProvider('fake');

        $this->assertSame('FAKE-2', $gateway->merchantAccountCode());
        $this->assertSame('fake-v9', $gateway->protocolVersion());
    }

    public function testForProviderThrowsWhenNotEnabled(): void
    {
        $this->expectException(UnsupportedProvider::class);
        (new PaymentGatewayRegistry([], 'development', self::FAKE_CONFIG))->forProvider('fake');
    }

    public function testIsEnabledReflectsList(): void
    {
        $registry = new PaymentGatewayRegistry(['fake'], 'development', self::FAKE_CONFIG);

        $this->assertTrue($registry->isEnabled('fake'));
        $this->assertFalse($registry->isEnabled('momo'));
        $this->assertFalse($registry->isEnabled('FAKE'));
    }

    public function testRegistryRefusesFakeInProduction(): void
    {
        $registry = new PaymentGatewayRegistry(['momo', 'vnpay'], 'production', self::FAKE_CONFIG);

        $this->assertFalse($registry->isEnabled('fake'));
        $this->expectException(UnsupportedProvider::class);
        $registry->forProvider('fake');
    }

    public function testBootFailsWhenProductionConfigListsFake(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('production');
        new PaymentGatewayRegistry(['vnpay', 'fake'], 'production', self::FAKE_CONFIG);
    }

    public function testBootFailsWhenFakeEnabledWithoutSecret(): void
    {
        $this->expectException(RuntimeException::class);
        new PaymentGatewayRegistry(['fake'], 'development', ['secret' => ''] + self::FAKE_CONFIG);
    }

    public function testUnimplementedProviderThrowsUnsupportedProvider(): void
    {
        $registry = new PaymentGatewayRegistry(['momo', 'vnpay', 'fake'], 'development', self::FAKE_CONFIG);

        foreach (['momo', 'vnpay', 'stripe'] as $provider) {
            try {
                $registry->forProvider($provider);
                $this->fail("{$provider} phải bị từ chối (chưa có adapter).");
            } catch (UnsupportedProvider) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testOverrideStillGatedByEnabledList(): void
    {
        $double = new FakeGateway('override-secret');
        $registry = new PaymentGatewayRegistry([], 'development', self::FAKE_CONFIG, ['fake' => $double]);

        $this->expectException(UnsupportedProvider::class);
        $registry->forProvider('fake');
    }

    public function testOverrideReturnedWhenEnabled(): void
    {
        $double = new FakeGateway('override-secret');
        $registry = new PaymentGatewayRegistry(['fake'], 'development', self::FAKE_CONFIG, ['fake' => $double]);

        $this->assertSame($double, $registry->forProvider('fake'));
    }

    /** Link phải dùng secret cấu hình, không dùng secret của adapter override. */
    public function testVerifyFakeLinkIgnoresOverrideAndReturnsNoSecret(): void
    {
        $override = new FakeGateway('override-secret');
        $registry = new PaymentGatewayRegistry(['fake'], 'test', self::FAKE_CONFIG, ['fake' => $override]);
        $query = ['code' => 'ref', 'amount' => '75000', 'sig' => hash_hmac('sha256', 'ref|75000', 'unit-secret')];
        $this->assertSame(['merchantRef' => 'ref', 'amountVnd' => 75000], $registry->verifyFakePaymentLink($query));
        $this->assertSame($override, $registry->forProvider('fake'));
        $this->assertSame(['fake'], $registry->enabledProviders());
        $query['sig'] = hash_hmac('sha256', 'ref|75000', 'override-secret');
        $this->expectException(InvalidSignature::class);
        $registry->verifyFakePaymentLink($query);
    }

    /** @dataProvider fakeLinkGuardCases */
    public function testVerifyFakeLinkRespectsRegistryGuard(string $env): void
    {
        $registry = new PaymentGatewayRegistry([], $env, self::FAKE_CONFIG, ['fake' => new FakeGateway('override')]);
        $this->expectException(UnsupportedProvider::class);
        $registry->verifyFakePaymentLink([]);
    }

    public static function fakeLinkGuardCases(): array
    {
        return ['disabled' => ['test'], 'production' => ['production']];
    }

    public function testFromConfigFiltersBlankEntries(): void
    {
        $registry = PaymentGatewayRegistry::fromConfig(
            ['enabled_providers' => ['fake', '', ' '], 'fake' => self::FAKE_CONFIG],
            'test'
        );

        $this->assertTrue($registry->isEnabled('fake'));
        $this->assertSame(['fake'], $registry->enabledProviders());
    }

    public function testAppConfigExposesPaymentSection(): void
    {
        $payment = (require dirname(__DIR__, 3) . '/config/app.php')['payment'];

        $this->assertIsArray($payment['enabled_providers']);
        $this->assertSame('FAKE', $payment['fake']['merchant_account_code']);
        $this->assertSame('fake-v1', $payment['fake']['protocol_version']);
        $this->assertNotSame('', $payment['fake']['secret']);
    }
}
