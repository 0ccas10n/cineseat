<?php

declare(strict_types=1);

namespace App\Services\Payment;

use App\Contracts\Payment\UnsupportedProvider;
use App\Contracts\PaymentGateway;
use Illuminate\Http\Client\Factory;
use RuntimeException;

/**
 * Factory duy nhất tạo adapter thanh toán.
 *
 * Production guard lớp 1 (Q7): production liệt kê `fake` ⇒ constructor ném ngay (boot
 * fail-closed, không lọc âm thầm); ngoài danh sách đã bật ⇒ `UnsupportedProvider`. Lớp 3
 * (allowlist trong `PaymentService::startAttempt`) chặn độc lập, không dựa vào lớp này.
 * `vnpay` chỉ sandbox: bật ở production hoặc thiếu cấu hình cũng ném ngay. `payos` (tiền thật,
 * chỉ để demo — Q17) cũng vậy, trừ khi production bật tay `allow_production` (Q22). Cổng chưa có adapter (MoMo) luôn `UnsupportedProvider` kể cả khi đã bật.
 */
final class PaymentGatewayRegistry
{
    /** Nhãn cổng payOS; `:amount` là hạn mức đã định dạng. Trang checkout dịch nhãn này theo ngôn ngữ người xem. */
    public const PAYOS_LABEL = 'payOS VietQR (tiền thật, tối đa :amountđ)';

    /** Cảnh báo khách thấy trước khi trả: web công khai nhưng không có rạp thật (Q22). */
    public const PAYOS_NOTICE = 'Đồ án sinh viên, không có rạp thật: chuyển khoản là tiền thật và vé không dùng để xem phim được. Chỉ thanh toán nếu bạn muốn thử nghiệm.';

    /** @var list<string> */
    private readonly array $enabledProviders;

    /**
     * @param list<string> $enabledProviders
     * @param array{secret?:string,merchant_account_code?:string,protocol_version?:string} $fakeConfig
     * @param array<string,PaymentGateway> $testOverrides chỉ dùng trong test — thay adapter thật
     *        của một provider đã bật bằng test double (ví dụ kiểm gateway chạy ngoài transaction,
     *        giả lập outcome unknown/exception). Không bỏ qua guard `isEnabled`.
     * @param array{tmn_code?:string,hash_secret?:string,return_base_url?:string} $vnpayConfig
     * @param array{client_id?:string,api_key?:string,checksum_key?:string,return_base_url?:string,
     *              max_amount_vnd?:string,allow_production?:string} $payosConfig
     */
    public function __construct(
        array $enabledProviders,
        private readonly string $appEnv,
        private readonly array $fakeConfig,
        private readonly array $testOverrides = [],
        private readonly array $vnpayConfig = [],
        private readonly ?Factory $http = null,
        private readonly array $payosConfig = []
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
        if (in_array('vnpay', $providers, true)) {
            if ($appEnv === 'production') {
                throw new RuntimeException('Provider vnpay chỉ chạy sandbox, không được bật ở production.');
            }
            // Gốc return URL tối đa 170 ký tự để `vnp_ReturnUrl` không vượt 255; thông báo không chứa giá trị.
            if (
                preg_match('/\A[A-Za-z0-9]{8}\z/D', (string) ($vnpayConfig['tmn_code'] ?? '')) !== 1
                || (string) ($vnpayConfig['hash_secret'] ?? '') === ''
                || !self::isReturnBaseUrl((string) ($vnpayConfig['return_base_url'] ?? ''))
            ) {
                throw new RuntimeException(
                    'Provider vnpay được bật nhưng payment.vnpay (tmn_code, hash_secret, return_base_url) không hợp lệ.'
                );
            }
        }
        if (in_array('payos', $providers, true)) {
            if (!self::payosAllowed($appEnv, $payosConfig)) {
                throw new RuntimeException('Provider payos ở production cần bật tay payment.payos.allow_production.');
            }
            // Thông báo không chứa giá trị cấu hình.
            if (
                trim((string) ($payosConfig['client_id'] ?? '')) === ''
                || trim((string) ($payosConfig['api_key'] ?? '')) === ''
                || trim((string) ($payosConfig['checksum_key'] ?? '')) === ''
                || !self::isReturnBaseUrl((string) ($payosConfig['return_base_url'] ?? ''))
                || preg_match('/\A[1-9][0-9]{0,11}\z/D', (string) ($payosConfig['max_amount_vnd'] ?? '')) !== 1
            ) {
                throw new RuntimeException(
                    'Provider payos được bật nhưng payment.payos (client_id, api_key, checksum_key, return_base_url, '
                    . 'max_amount_vnd) không hợp lệ.'
                );
            }
        }
        $this->enabledProviders = $providers;
    }

    /**
     * @param array{enabled_providers?:list<string>,fake?:array<string,string>,vnpay?:array<string,string>,
     *              payos?:array<string,string>} $paymentConfig
     * @param array<string,PaymentGateway> $testOverrides
     */
    public static function fromConfig(
        array $paymentConfig,
        string $appEnv,
        array $testOverrides = [],
        ?Factory $http = null
    ): self {
        return new self(
            $paymentConfig['enabled_providers'] ?? [],
            $appEnv,
            $paymentConfig['fake'] ?? [],
            $testOverrides,
            $paymentConfig['vnpay'] ?? [],
            $http,
            $paymentConfig['payos'] ?? []
        );
    }

    /**
     * payOS là tiền thật nên production phải bật tay bằng đúng giá trị `1`; giá trị khác coi như tắt.
     *
     * @param array<string,mixed> $payosConfig
     */
    public static function payosAllowed(string $appEnv, array $payosConfig): bool
    {
        return $appEnv !== 'production' || ($payosConfig['allow_production'] ?? '') === '1';
    }

    /** `http(s)://host[:port][/path]`: không tài khoản, query hay fragment; tối đa 170 byte. */
    private static function isReturnBaseUrl(string $url): bool
    {
        $pattern = '~\Ahttps?://(?:\[(?<ipv6>[^\]]*)\]|(?<host>[A-Za-z0-9.-]+))(?::(?<port>[0-9]{1,5}))?(?:/[^\s?#]*)?\z~D';
        if (strlen($url) > 170 || preg_match($pattern, $url, $match, PREG_UNMATCHED_AS_NULL) !== 1) {
            return false;
        }
        $host = $match['host'];
        $validHost = match (true) {
            $host === null => filter_var($match['ipv6'], FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false,
            // Toàn số và chấm thì phải là IPv4 đúng, không được lọt qua luật tên miền.
            preg_match('/\A[0-9.]+\z/D', $host) === 1 => filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false,
            // Kiểm từng nhãn DNS (không rỗng, không bắt đầu/kết thúc bằng `-`, tối đa 63 ký tự).
            default => filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) !== false,
        };
        $port = $match['port'];

        return $validHost && ($port === null || ((int) $port >= 1 && (int) $port <= 65535));
    }

    /** @return list<string> */
    public function enabledProviders(): array
    {
        return $this->enabledProviders;
    }

    /** Danh sách cổng đã triển khai dùng cho giao diện thanh toán. */
    public function availableProviders(): array
    {
        $providers = [];
        if ($this->isEnabled('fake')) {
            $providers[] = ['code' => 'fake', 'label' => 'Thanh toán giả lập (dev/test)'];
        }
        if ($this->isEnabled('vnpay')) {
            // Trình duyệt chỉ chuyển tới URL bắt đầu bằng đúng tiền tố này.
            $providers[] = ['code' => 'vnpay', 'label' => 'VNPay (sandbox)', 'redirect_prefix' => VnpayGateway::PAY_URL];
        }
        if ($this->isEnabled('payos')) {
            // Không khai báo `redirect_prefix`: checkout đưa khách tới trang chờ của web, nơi tự hiện QR chuyển khoản.
            $providers[] = ['code' => 'payos', 'label' => strtr(self::PAYOS_LABEL, [':amount' => $this->payosMaxAmountDisplay()])];
        }

        return $providers;
    }

    /** Hạn mức payOS cho nhãn cổng: `1.500.000` (tiếng Việt), `1,500,000` (`en`, tránh đọc nhầm thành 1,5). */
    public function payosMaxAmountDisplay(string $locale = 'vi'): string
    {
        $thousands = $locale === 'en' ? ',' : '.';

        return number_format((int) ($this->payosConfig['max_amount_vnd'] ?? 0), 0, '', $thousands);
    }

    /** Ký payload từ cấu hình tin cậy sau khi đã kiểm quyền đọc attempt. */
    public function fakeNotificationFields(string $merchantRef, int $amountVnd, string $result): array
    {
        if ($this->appEnv === 'production' || !$this->isEnabled('fake')) {
            throw UnsupportedProvider::of('fake');
        }
        return (new FakeGateway((string) $this->fakeConfig['secret']))->notificationFields($merchantRef, $amountVnd, $result);
    }

    /**
     * Bộ (cổng, mã merchant, phiên bản) mà đối soát hỏi được lúc này: cổng đang bật và đã có adapter.
     *
     * @return list<array{provider:string,merchantAccountCode:string,protocolVersion:string}>
     */
    public function queryTargets(): array
    {
        $targets = [];
        foreach ($this->enabledProviders as $provider) {
            try {
                $gateway = $this->forProvider($provider);
            } catch (UnsupportedProvider) {
                continue;
            }
            $targets[] = [
                'provider' => $provider,
                'merchantAccountCode' => $gateway->merchantAccountCode(),
                'protocolVersion' => $gateway->protocolVersion(),
            ];
        }

        return $targets;
    }

    /**
     * Cổng đang bật đúng kênh và phiên bản đã tạo lượt; khác đi thì đối soát bỏ qua lượt đó.
     *
     * @param array<string,mixed> $attempt hàng `payment_transactions`
     */
    public function serves(array $attempt): bool
    {
        return in_array([
            'provider' => $attempt['provider'],
            'merchantAccountCode' => $attempt['merchant_account_code'],
            'protocolVersion' => $attempt['protocol_version'],
        ], $this->queryTargets(), true);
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
            'vnpay' => new VnpayGateway(
                (string) $this->vnpayConfig['tmn_code'],
                (string) $this->vnpayConfig['hash_secret'],
                (string) $this->vnpayConfig['return_base_url'],
                $this->http
            ),
            'payos' => new PayosGateway(
                (string) $this->payosConfig['client_id'],
                (string) $this->payosConfig['api_key'],
                (string) $this->payosConfig['checksum_key'],
                (string) $this->payosConfig['return_base_url'],
                (int) $this->payosConfig['max_amount_vnd'],
                $this->http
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
