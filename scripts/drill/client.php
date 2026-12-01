<?php

// Một khách vãng lai gọi API qua HTTP như trình duyệt: cookie phiên giữ trong bộ nhớ của handle, CSRF lấy từ
// `GET /api/holds/current?start=1`. Dùng cho seed (gọi tuần tự) và đo tải (chạy handle bằng curl_multi).

declare(strict_types=1);

final class DrillClient
{
    private \CurlHandle $handle;

    private string $csrf = '';

    public function __construct(private readonly string $baseUrl)
    {
        $this->handle = curl_init();
        curl_setopt_array($this->handle, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_COOKIEFILE => '',
            CURLOPT_TIMEOUT => 30,
        ]);
    }

    /**
     * Chuẩn bị handle cho một request; `$form` khác null thì POST dạng form kèm CSRF.
     *
     * @param array<string,mixed>|null $form
     * @param list<string>             $headers
     */
    public function prepare(string $path, ?array $form = null, array $headers = []): \CurlHandle
    {
        curl_setopt($this->handle, CURLOPT_URL, $this->baseUrl . $path);
        if ($form === null) {
            curl_setopt($this->handle, CURLOPT_HTTPGET, true);
        } else {
            curl_setopt($this->handle, CURLOPT_POSTFIELDS, http_build_query($form));
            if ($this->csrf !== '') {
                $headers[] = 'X-CSRF-Token: ' . $this->csrf;
            }
        }
        curl_setopt($this->handle, CURLOPT_HTTPHEADER, [...$headers, 'Accept: application/json']);

        return $this->handle;
    }

    /**
     * @param array<string,mixed>|null $form
     * @param list<string>             $headers
     * @return array{status:int, body:string, json:array<string,mixed>}
     */
    public function send(string $path, ?array $form = null, array $headers = []): array
    {
        $handle = $this->prepare($path, $form, $headers);
        $body = curl_exec($handle);
        if (!is_string($body)) {
            throw new RuntimeException("{$path}: " . curl_error($handle));
        }
        $json = json_decode($body, true);

        return [
            'status' => (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE),
            'body' => $body,
            'json' => is_array($json) ? $json : [],
        ];
    }

    /** Như `send()` nhưng dừng ngay khi mã trạng thái không đúng kỳ vọng. */
    public function expect(int $status, string $path, ?array $form = null, array $headers = []): array
    {
        $response = $this->send($path, $form, $headers);
        if ($response['status'] !== $status) {
            // Chỉ in mã lỗi của API, không in body (có thể chứa token).
            $error = (string) ($response['json']['error'] ?? '');
            throw new RuntimeException(strtok($path, '?') . " trả {$response['status']} {$error}, cần {$status}.");
        }

        return $response;
    }

    /** Mở phiên khách cho một suất và nhớ CSRF token. */
    public function start(int $showtimeId): void
    {
        $response = $this->expect(200, "/api/holds/current?showtime_id={$showtimeId}&start=1");
        $this->csrf = (string) ($response['json']['csrf_token'] ?? '');
        if ($this->csrf === '') {
            throw new RuntimeException('Không nhận được CSRF token.');
        }
    }

    /**
     * Giữ ghế rồi tạo đơn; trả mã đơn.
     *
     * @param list<int> $seatIds
     */
    public function book(int $showtimeId, array $seatIds): string
    {
        $this->start($showtimeId);
        $hold = $this->expect(201, '/api/holds', ['showtime_id' => $showtimeId, 'seat_ids' => $seatIds]);
        $booking = $this->expect(201, '/api/bookings', [
            'hold_code' => $hold['json']['hold']['code'],
            'contact' => ['name' => 'Khách diễn tập', 'email' => 'drill@example.com'],
        ]);

        return (string) $booking['json']['booking']['code'];
    }

    /** Bắt đầu thanh toán giả lập; trả đường dẫn (không gồm host) của trang cổng giả. */
    public function startPayment(string $bookingCode): string
    {
        $payment = $this->expect(
            201,
            '/api/bookings/pay',
            ['booking_code' => $bookingCode, 'provider' => 'fake'],
            ['Idempotency-Key: ' . bin2hex(random_bytes(16))]
        );
        $url = parse_url((string) ($payment['json']['payment']['redirect_url'] ?? ''));
        if (!isset($url['path'], $url['query'])) {
            throw new RuntimeException('Thanh toán không trả redirect_url.');
        }

        return $url['path'] . '?' . $url['query'];
    }

    /** Gửi form `success` hoặc `fail` của trang cổng giả, như người bấm nút. */
    public function answerFakeGateway(string $pagePath, string $result): void
    {
        $page = $this->expect(200, $pagePath);
        $document = new DOMDocument();
        @$document->loadHTML($page['body']);
        foreach ($document->getElementsByTagName('form') as $form) {
            $fields = [];
            foreach ($form->getElementsByTagName('input') as $input) {
                $fields[$input->getAttribute('name')] = $input->getAttribute('value');
            }
            if (($fields['result'] ?? null) === $result) {
                $this->expect(200, $form->getAttribute('action'), $fields);

                return;
            }
        }
        throw new RuntimeException("Trang cổng giả không có form {$result}.");
    }
}
