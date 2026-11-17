<?php

declare(strict_types=1);

namespace App\Services\Payment;

use App\Contracts\Payment\UnsupportedProvider;
use App\Contracts\PaymentGateway;
use RuntimeException;

/**
 * Factory duy nhất tạo adapter thanh toán.
 *
 * Production guard lớp 1 (Q7): production liệt kê `fake` ⇒ constructor ném ngay (boot
 * fail-closed, không lọc âm thầm); ngoài danh sách đã bật ⇒ `UnsupportedProvider`. Lớp 3
 * (allowlist trong `PaymentService::startAttempt`) chặn độc lập, không dựa vào lớp này.
 * VNPay/MoMo chưa có adapter (M3/M4) nên luôn `UnsupportedProvider` kể cả khi đã bật.
 */
final class PaymentGatewayRegistry
{
    /** @var list<string> */
    private readonly array $enabledProviders;

    /**
     * @param list<string> $enabledProviders
     * @param array{secret?:string,merchant_account_code?:string,protocol_version?:string} $fakeConfig
     * @param array<string,PaymentGateway> $testOverrides chỉ dùng trong test — thay adapter thật
     *        của một provider đã bật bằng test double (ví dụ kiểm gateway chạy ngoài transaction,
     *        giả lập outcome unknown/exception). Không bỏ qua guard `isEnabled`.
     */
    public function __construct(
        array $enabledProviders,
        private readonly string $appEnv,
        private readonly array $fakeConfig,
        private readonly array $testOverrides = []
    ) {
        $providers = array_values(array_unique(array_filter(
            array_map('trim', $enabledProviders),
            static fn (string $provider): bool => $provider !== ''
        )));
        if ($appEnv === 'production' && in_array('fake', $providers, true)) {
            throw new RuntimeException('Cấu hình production không được liệt kê provider fake.');
        }
        if (in_array('fake', $providers, true) && (string) ($fakeConfig['secret'] ?? '') === '') {
            throw new RuntimeException('Provider fake được bật nhưng thiếu payment.fake.secret.');
        }
        $this->enabledProviders = $providers;
    }

    /**
     * @param array{enabled_providers?:list<string>,fake?:array<string,string>} $paymentConfig
     * @param array<string,PaymentGateway> $testOverrides
     */
    public static function fromConfig(array $paymentConfig, string $appEnv, array $testOverrides = []): self
    {
        return new self($paymentConfig['enabled_providers'] ?? [], $appEnv, $paymentConfig['fake'] ?? [], $testOverrides);
    }

    /** @return list<string> */
    public function enabledProviders(): array
    {
        return $this->enabledProviders;
    }

    /** Danh sách cổng đã triển khai dùng cho giao diện thanh toán. */
    public function availableProviders(): array
    {
        return $this->isEnabled('fake')
            ? [['code' => 'fake', 'label' => 'Thanh toán giả lập (dev/test)']]
            : [];
    }

    /** Ký payload từ cấu hình tin cậy sau khi đã kiểm quyền đọc attempt. */
    public function fakeNotificationFields(string $merchantRef, int $amountVnd, string $result): array
    {
        if ($this->appEnv === 'production' || !$this->isEnabled('fake')) {
            throw UnsupportedProvider::of('fake');
        }
        return (new FakeGateway((string) $this->fakeConfig['secret']))->notificationFields($merchantRef, $amountVnd, $result);
    }

    public function isEnabled(string $provider): bool
    {
        return in_array($provider, $this->enabledProviders, true);
    }

    public function forProvider(string $provider): PaymentGateway
    {
        if (!$this->isEnabled($provider)) {
            throw UnsupportedProvider::of($provider);
        }
        if (isset($this->testOverrides[$provider])) {
            return $this->testOverrides[$provider];
        }

        return match ($provider) {
            'fake' => new FakeGateway(
                (string) $this->fakeConfig['secret'],
                (string) ($this->fakeConfig['merchant_account_code'] ?? 'FAKE'),
                (string) ($this->fakeConfig['protocol_version'] ?? 'fake-v1')
            ),
            default => throw UnsupportedProvider::of($provider),
        };
    }

    /**
     * Cùng guard allowlist; chữ ký luôn dùng config tin cậy, không dùng testOverrides.
     * @param array<string,mixed> $query
     * @return array{merchantRef:string,amountVnd:int}
     */
    public function verifyFakePaymentLink(array $query): array
    {
        if ($this->appEnv === 'production' || !$this->isEnabled('fake')) {
            throw UnsupportedProvider::of('fake');
        }
        return (new FakeGateway((string) $this->fakeConfig['secret']))->verifyPaymentLink($query);
    }
}
