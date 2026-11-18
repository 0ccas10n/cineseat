<?php

declare(strict_types=1);

namespace App\Tests\Support;

use RuntimeException;

final class MailpitClient
{
    private readonly string $baseUrl;

    public function __construct()
    {
        $this->baseUrl = rtrim(getenv('CINEMA_TEST_MAILPIT_URL') ?: 'http://mailpit:8025', '/');
    }

    /** @return list<array<string, mixed>> */
    public function search(string $recipient): array
    {
        return array_map(
            fn (string $id): array => $this->json('/api/v1/message/' . rawurlencode($id)),
            $this->recipientIds($recipient)
        );
    }

    public function deleteByRecipient(string $recipient): void
    {
        $ids = $this->recipientIds($recipient);
        if ($ids !== []) {
            // Mailpit coi danh sách ID rỗng là xóa toàn bộ hộp thư.
            $this->request('/api/v1/messages', json_encode(['IDs' => $ids], JSON_THROW_ON_ERROR));
        }
    }

    /** @return list<string> */
    private function recipientIds(string $recipient): array
    {
        $query = rawurlencode('to:"' . $recipient . '"');
        $response = $this->json('/api/v1/search?query=' . $query);
        $messages = $response['messages'] ?? null;
        if (!is_array($messages) || ($response['messages_count'] ?? null) !== count($messages)) {
            throw new RuntimeException('Mailpit trả kết quả tìm kiếm không đầy đủ.');
        }

        $ids = [];
        foreach ($messages as $message) {
            $id = $message['ID'] ?? null;
            $to = $message['To'] ?? null;
            if (!is_string($id) || $id === '' || !is_array($to)) {
                throw new RuntimeException('Mailpit trả bản ghi thư không hợp lệ.');
            }
            if (in_array($recipient, array_column($to, 'Address'), true)) {
                $ids[] = $id;
            }
        }

        return $ids;
    }

    /** @return array<string, mixed> */
    private function json(string $path): array
    {
        $data = json_decode($this->request($path), true, 512, JSON_THROW_ON_ERROR);
        if (!is_array($data)) {
            throw new RuntimeException('Mailpit trả JSON không hợp lệ.');
        }

        return $data;
    }

    private function request(string $path, ?string $deleteBody = null): string
    {
        $curl = curl_init($this->baseUrl . $path);
        curl_setopt_array($curl, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 2,
            CURLOPT_TIMEOUT => 5,
        ]);
        if ($deleteBody !== null) {
            curl_setopt_array($curl, [
                CURLOPT_CUSTOMREQUEST => 'DELETE',
                CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
                CURLOPT_POSTFIELDS => $deleteBody,
            ]);
        }

        $body = curl_exec($curl);
        if (!is_string($body)) {
            throw new RuntimeException('Mailpit verify không tới được; chạy --profile mail');
        }
        $status = curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        if ($status !== 200) {
            throw new RuntimeException('Mailpit API trả HTTP ' . $status);
        }

        return $body;
    }
}
