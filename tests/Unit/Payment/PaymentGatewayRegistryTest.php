<?php

declare(strict_types=1);

namespace App\Tests\Unit\Payment;

use App\Contracts\Payment\UnsupportedProvider;
use App\Contracts\Payment\InvalidSignature;
use App\Services\Payment\FakeGateway;
use App\Services\Payment\PaymentGatewayRegistry;
use App\Services\Payment\PayosGateway;
use App\Services\Payment\VnpayGateway;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * Lớp chặn 1 (registry) + boot fail-closed của production guard (M2a, roadmap P09).
 */
final class PaymentGatewayRegistryTest extends TestCase
{
    private const FAKE_CONFIG = ['secret' => 'unit-secret', 'merchant_account_code' => 'FAKE', 'protocol_version' => 'fake-v1'];

    private const VNPAY_CONFIG = [
        'tmn_code' => 'TESTTMN1', 'hash_secret' => 'unit-vnpay-secret', 'return_base_url' => 'http://localhost:8080',
    ];

    public function testAvailableProvidersExcludesUnimplementedAndDisabledAdapters(): void
    {
        $actual = (new PaymentGatewayRegistry(['fake', 'momo'], 'test', self::FAKE_CONFIG))->availableProviders();
        $this->assertSame([['code' => 'fake', 'label' => 'Thanh toán giả lập (dev/test)']], $actual);
        $this->assertSame([], (new PaymentGatewayRegistry(['momo'], 'production', []))->availableProviders());
        $this->assertSame([], (new PaymentGatewayRegistry([], 'test', []))->availableProviders());
    }

    public function testEnabledVnpayIsOfferedWithItsRedirectPrefix(): void
    {
        $registry = PaymentGatewayRegistry::fromConfig(
            ['enabled_providers' => ['vnpay', 'fake'], 'fake' => self::FAKE_CONFIG, 'vnpay' => self::VNPAY_CONFIG],
            'development'
        );

        $this->assertSame([
            ['code' => 'fake', 'label' => 'Thanh toán giả lập (dev/test)'],
            ['code' => 'vnpay', 'label' => 'VNPay (sandbox)', 'redirect_prefix' => VnpayGateway::PAY_URL],
        ], $registry->availableProviders());
        $gateway = $registry->forProvider('vnpay');
        $this->assertInstanceOf(VnpayGateway::class, $gateway);
        $this->assertSame('TESTTMN1', $gateway->merchantAccountCode());
    }

    private const PAYOS_CONFIG = [
        'client_id' => 'unit-client', 'api_key' => 'unit-api-key', 'checksum_key' => 'unit-checksum-key',
        'return_base_url' => 'http://localhost:8080', 'max_amount_vnd' => '10000',
    ];

    public function testEnabledPayosBuildsItsAdapterAndQueryTarget(): void
    {
        $registry = PaymentGatewayRegistry::fromConfig(
            ['enabled_providers' => ['payos'], 'payos' => self::PAYOS_CONFIG],
            'development'
        );

        $gateway = $registry->forProvider('payos');
        $this->assertInstanceOf(PayosGateway::class, $gateway);
        $this->assertSame(
            [['provider' => 'payos', 'merchantAccountCode' => $gateway->merchantAccountCode(), 'protocolVersion' => 'v2']],
            $registry->queryTargets()
        );
    }

    /** Không có `redirect_prefix`: checkout đưa khách về trang chờ của web để tự hiện QR. */
    public function testPayosListedWithCapAndWithoutRedirectPrefix(): void
    {
        $registry = PaymentGatewayRegistry::fromConfig(
            ['enabled_providers' => ['payos'], 'payos' => ['max_amount_vnd' => '1500000'] + self::PAYOS_CONFIG],
            'development'
        );

        $this->assertSame([[
            'code' => 'payos',
            'label' => 'payOS VietQR (tiền thật, tối đa 1.500.000đ)',
        ]], $registry->availableProviders());
        $this->assertSame(['1.500.000', '1,500,000'], [$registry->payosMaxAmountDisplay('vi'), $registry->payosMaxAmountDisplay('en')]);
    }

    /** Q22: công tắc chỉ mở payOS; `fake` và `vnpay` vẫn bị chặn ở production. */
    public function testProductionSwitchOpensPayosOnly(): void
    {
        $payos = ['allow_production' => '1'] + self::PAYOS_CONFIG;
        $registry = PaymentGatewayRegistry::fromConfig(['enabled_providers' => ['payos'], 'payos' => $payos], 'production');
        $this->assertSame('payos', $registry->forProvider('payos')->provider());

        foreach (['fake', 'vnpay'] as $blocked) {
            try {
                PaymentGatewayRegistry::fromConfig([
                    'enabled_providers' => ['payos', $blocked], 'payos' => $payos,
                    'fake' => self::FAKE_CONFIG, 'vnpay' => self::VNPAY_CONFIG,
                ], 'production');
                $this->fail("Công tắc payOS không được mở {$blocked}.");
            } catch (RuntimeException $e) {
                $this->assertStringContainsString($blocked, $e->getMessage());
            }
        }
    }

    /** @return array<string,array{0:array<string,string>,1:string}> */
    public static function rejectedPayosConfigs(): array
    {
        return [
            'thiếu cả khối' => [[], 'test'],
            'thiếu client id' => [['client_id' => ''] + self::PAYOS_CONFIG, 'test'],
            'thiếu api key' => [['api_key' => ''] + self::PAYOS_CONFIG, 'test'],
            'thiếu checksum key' => [['checksum_key' => ''] + self::PAYOS_CONFIG, 'test'],
            'checksum key chỉ khoảng trắng' => [['checksum_key' => " 	"] + self::PAYOS_CONFIG, 'test'],
            'base sai' => [['return_base_url' => 'localhost'] + self::PAYOS_CONFIG, 'test'],
            'trần rỗng' => [['max_amount_vnd' => ''] + self::PAYOS_CONFIG, 'test'],
            'trần 0' => [['max_amount_vnd' => '0'] + self::PAYOS_CONFIG, 'test'],
            'trần âm' => [['max_amount_vnd' => '-1'] + self::PAYOS_CONFIG, 'test'],
            'trần chữ' => [['max_amount_vnd' => '10k'] + self::PAYOS_CONFIG, 'test'],
            'production' => [self::PAYOS_CONFIG, 'production'],
            'production công tắc 0' => [['allow_production' => '0'] + self::PAYOS_CONFIG, 'production'],
            'production công tắc true' => [['allow_production' => 'true'] + self::PAYOS_CONFIG, 'production'],
            'production bật nhưng thiếu khóa' => [['allow_production' => '1', 'api_key' => ''] + self::PAYOS_CONFIG, 'production'],
        ];
    }

    /** @param array<string,string> $config */
    #[DataProvider('rejectedPayosConfigs')]
    public function testPayosGuards(array $config, string $env): void
    {
        try {
            PaymentGatewayRegistry::fromConfig(['enabled_providers' => ['payos'], 'payos' => $config], $env);
            $this->fail('Cấu hình payOS sai phải làm boot thất bại.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('payos', $e->getMessage());
            foreach (['unit-client', 'unit-api-key', 'unit-checksum-key'] as $secret) {
                $this->assertStringNotContainsString($secret, $e->getMessage());
            }
        }
    }

    public function testDisabledVnpayNeedsNoConfigAndIsUnsupported(): void
    {
        $registry = new PaymentGatewayRegistry(['fake'], 'test', self::FAKE_CONFIG);

        $this->expectException(UnsupportedProvider::class);
        $registry->forProvider('vnpay');
    }

    /** @return array<string,array{0:array<string,string>,1:string}> */
    public static function rejectedVnpayConfigs(): array
    {
        return [
            'thiếu cả khối' => [[], 'test'],
            'tmn rỗng' => [['tmn_code' => ''] + self::VNPAY_CONFIG, 'test'],
            'tmn 7 ký tự' => [['tmn_code' => 'TESTTMN'] + self::VNPAY_CONFIG, 'test'],
            'tmn ký tự lạ' => [['tmn_code' => 'TEST-MN1'] + self::VNPAY_CONFIG, 'test'],
            'tmn xuống dòng' => [['tmn_code' => "TESTTMN1\n"] + self::VNPAY_CONFIG, 'test'],
            'thiếu secret' => [['hash_secret' => ''] + self::VNPAY_CONFIG, 'test'],
            'base rỗng' => [['return_base_url' => ''] + self::VNPAY_CONFIG, 'test'],
            'base không scheme' => [['return_base_url' => 'localhost:8080'] + self::VNPAY_CONFIG, 'test'],
            'base có query' => [['return_base_url' => 'http://localhost?a=1'] + self::VNPAY_CONFIG, 'test'],
            'base quá dài' => [['return_base_url' => 'https://a.test/' . str_repeat('a', 170)] + self::VNPAY_CONFIG, 'test'],
            'base không host' => [['return_base_url' => 'http:///duong-dan'] + self::VNPAY_CONFIG, 'test'],
            'base chỉ scheme' => [['return_base_url' => 'http:///'] + self::VNPAY_CONFIG, 'test'],
            'base cổng chữ' => [['return_base_url' => 'http://localhost:bad'] + self::VNPAY_CONFIG, 'test'],
            'base cổng 0' => [['return_base_url' => 'http://localhost:0'] + self::VNPAY_CONFIG, 'test'],
            'base cổng quá lớn' => [['return_base_url' => 'http://localhost:65536'] + self::VNPAY_CONFIG, 'test'],
            'base cổng rỗng' => [['return_base_url' => 'http://localhost:'] + self::VNPAY_CONFIG, 'test'],
            'base có tài khoản' => [['return_base_url' => 'https://user:pass@a.test'] + self::VNPAY_CONFIG, 'test'],
            'base có fragment' => [['return_base_url' => 'https://a.test/#x'] + self::VNPAY_CONFIG, 'test'],
            'base có khoảng trắng' => [['return_base_url' => 'https://a test'] + self::VNPAY_CONFIG, 'test'],
            'base scheme khác' => [['return_base_url' => 'ftp://a.test'] + self::VNPAY_CONFIG, 'test'],
            'base xuống dòng' => [['return_base_url' => "https://a.test\n"] + self::VNPAY_CONFIG, 'test'],
            'base ipv6 sai' => [['return_base_url' => 'http://[ab]:8080'] + self::VNPAY_CONFIG, 'test'],
            'base ipv4 trong ngoặc' => [['return_base_url' => 'http://[127.0.0.1]'] + self::VNPAY_CONFIG, 'test'],
            'base nhãn rỗng' => [['return_base_url' => 'https://a..test'] + self::VNPAY_CONFIG, 'test'],
            'base nhãn bắt đầu gạch' => [['return_base_url' => 'https://a.-b.test'] + self::VNPAY_CONFIG, 'test'],
            'base nhãn quá dài' => [['return_base_url' => 'https://' . str_repeat('a', 64) . '.test'] + self::VNPAY_CONFIG, 'test'],
            'base là số 0' => [['return_base_url' => '0'] + self::VNPAY_CONFIG, 'test'],
            'base ipv4 quá miền' => [['return_base_url' => 'http://127.0.0.256'] + self::VNPAY_CONFIG, 'test'],
            'base ipv4 thiếu nhóm' => [['return_base_url' => 'http://127.0.1'] + self::VNPAY_CONFIG, 'test'],
            'production' => [self::VNPAY_CONFIG, 'production'],
        ];
    }

    /** @param array<string,string> $config */
    #[DataProvider('rejectedVnpayConfigs')]
    public function testEnabledVnpayFailsClosed(array $config, string $env): void
    {
        // Không gọi `fail()` trong `try`: lỗi assertion của PHPUnit cũng là RuntimeException.
        $rejection = null;
        try {
            new PaymentGatewayRegistry(['vnpay'], $env, [], [], $config);
        } catch (RuntimeException $e) {
            $rejection = $e;
        }
        $this->assertNotNull($rejection, 'Cấu hình vnpay phải bị từ chối.');
        $this->assertStringContainsString('vnpay', $rejection->getMessage());
        $this->assertStringNotContainsString('unit-vnpay-secret', $rejection->getMessage());
    }

    public function testValidReturnBaseUrlsAreAccepted(): void
    {
        foreach ([
            'http://localhost:8080', 'http://127.0.0.1', 'https://a-b.trycloudflare.com',
            'https://demo.example.test:65535/app/', 'http://[::1]:8080',
        ] as $base) {
            $registry = new PaymentGatewayRegistry(['vnpay'], 'test', [], [], ['return_base_url' => $base] + self::VNPAY_CONFIG);
            $this->assertTrue($registry->isEnabled('vnpay'), $base);
        }
    }

    public function testVnpayConfigReadsEnvironment(): void
    {
        $names = ['CINEMA_VNPAY_TMN_CODE', 'CINEMA_VNPAY_HASH_SECRET', 'CINEMA_APP_URL'];
        $previous = array_combine($names, array_map('getenv', $names));
        try {
            foreach ($names as $name) {
                putenv($name);
            }
            $file = dirname(__DIR__, 3) . '/config/cinema/payment.php';
            $this->assertSame(
                ['tmn_code' => '', 'hash_secret' => '', 'return_base_url' => 'http://localhost:8080'],
                (require $file)['vnpay']
            );
            // Giá trị sai phải tới được bộ kiểm tra, không âm thầm đổi thành mặc định.
            putenv('CINEMA_APP_URL=0');
            $this->assertSame('0', (require $file)['vnpay']['return_base_url']);
            putenv('CINEMA_APP_URL=');
            $this->assertSame('http://localhost:8080', (require $file)['vnpay']['return_base_url']);
            putenv('CINEMA_VNPAY_TMN_CODE=ENVTMN01');
            putenv('CINEMA_VNPAY_HASH_SECRET=env-secret');
            putenv('CINEMA_APP_URL=https://demo.example.test');
            $this->assertSame(
                ['tmn_code' => 'ENVTMN01', 'hash_secret' => 'env-secret', 'return_base_url' => 'https://demo.example.test'],
                (require $file)['vnpay']
            );
        } finally {
            foreach ($previous as $name => $value) {
                putenv($value === false ? $name : $name . '=' . $value);
            }
        }
    }

    public function testFakeNotificationFieldsUseTrustedConfigAndGuard(): void
    {
        $registry = new PaymentGatewayRegistry(['fake'], 'test', self::FAKE_CONFIG, ['fake' => new FakeGateway('wrong')]);
        $fields = $registry->fakeNotificationFields('ref', 75000, 'success');
        $this->assertIsArray($fields);
        $this->assertSame(hash_hmac('sha256', 'ref|75000|success', 'unit-secret'), $fields['sig']);
        foreach (['test', 'production'] as $env) {
            try {
                (new PaymentGatewayRegistry([], $env, []))->fakeNotificationFields('ref', 1, 'success');
                $this->fail('Cổng bị tắt không được ký payload.');
            } catch (UnsupportedProvider) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testPaymentConfigDefaultsDistinguishUnsetAndEmpty(): void
    {
        $oldEnv = getenv('CINEMA_APP_ENV');
        $oldProviders = getenv('CINEMA_PAYMENT_PROVIDERS');
        try {
            foreach ([['production', false, []], ['test', false, ['fake']], ['test', '', []], ['production', '', []]] as [$env, $providers, $expected]) {
                putenv('CINEMA_APP_ENV=' . $env);
                putenv($providers === false ? 'CINEMA_PAYMENT_PROVIDERS' : 'CINEMA_PAYMENT_PROVIDERS=' . $providers);
                $this->assertSame($expected, (require dirname(__DIR__, 3) . '/config/cinema/payment.php')['enabled_providers']);
            }
        } finally {
            putenv($oldEnv === false ? 'CINEMA_APP_ENV' : 'CINEMA_APP_ENV=' . $oldEnv);
            putenv($oldProviders === false ? 'CINEMA_PAYMENT_PROVIDERS' : 'CINEMA_PAYMENT_PROVIDERS=' . $oldProviders);
        }
    }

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
        $registry = new PaymentGatewayRegistry(['momo'], 'production', self::FAKE_CONFIG);

        $this->assertFalse($registry->isEnabled('fake'));
        $this->expectException(UnsupportedProvider::class);
        $registry->forProvider('fake');
    }

    public function testBootFailsWhenProductionConfigListsFake(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('production');
        new PaymentGatewayRegistry(['momo', 'fake'], 'production', self::FAKE_CONFIG);
    }

    public function testBootFailsWhenFakeEnabledWithoutSecret(): void
    {
        $this->expectException(RuntimeException::class);
        new PaymentGatewayRegistry(['fake'], 'development', ['secret' => ''] + self::FAKE_CONFIG);
    }

    public function testUnimplementedProviderThrowsUnsupportedProvider(): void
    {
        $registry = new PaymentGatewayRegistry(['momo', 'fake'], 'development', self::FAKE_CONFIG);

        foreach (['momo', 'payos', 'stripe'] as $provider) {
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
        $payment = (require dirname(__DIR__, 3) . '/config/cinema/app.php')['payment'];

        $this->assertIsArray($payment['enabled_providers']);
        $this->assertSame('FAKE', $payment['fake']['merchant_account_code']);
        $this->assertSame('fake-v1', $payment['fake']['protocol_version']);
        $this->assertNotSame('', $payment['fake']['secret']);
    }
}
