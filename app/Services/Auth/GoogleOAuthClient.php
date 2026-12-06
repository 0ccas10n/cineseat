<?php

declare(strict_types=1);

namespace App\Services\Auth;

use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Response;
use Throwable;

/**
 * Đăng nhập Google (Q21, D1): OAuth 2.0 authorization code + PKCE, gọi thẳng endpoint của Google bằng HTTP client của
 * Laravel. Danh tính đọc từ `userinfo` bằng access token vừa nhận qua TLS nên không cần tự kiểm chữ ký ID token.
 */
final class GoogleOAuthClient
{
    private const AUTHORIZE_URL = 'https://accounts.google.com/o/oauth2/v2/auth';
    private const TOKEN_URL = 'https://oauth2.googleapis.com/token';
    private const USERINFO_URL = 'https://openidconnect.googleapis.com/v1/userinfo';
    private const TIMEOUT_SECONDS = 10;
    private const MAX_SUB_LENGTH = 255;
    private const MAX_EMAIL_LENGTH = 254;

    private readonly string $clientId;
    private readonly string $clientSecret;
    private readonly string $redirectUri;

    /** @param array{client_id?:string,client_secret?:string,redirect_uri?:string} $config */
    public function __construct(private readonly Factory $http, array $config)
    {
        $this->clientId = (string) ($config['client_id'] ?? '');
        $this->clientSecret = (string) ($config['client_secret'] ?? '');
        $this->redirectUri = (string) ($config['redirect_uri'] ?? '');
    }

    public function isConfigured(): bool
    {
        return $this->clientId !== '' && $this->clientSecret !== '';
    }

    public function authorizationUrl(string $state, string $codeVerifier): string
    {
        return self::AUTHORIZE_URL . '?' . http_build_query([
            'client_id' => $this->clientId,
            'redirect_uri' => $this->redirectUri,
            'response_type' => 'code',
            'scope' => 'openid email profile',
            'state' => $state,
            'code_challenge' => rtrim(strtr(base64_encode(hash('sha256', $codeVerifier, true)), '+/', '-_'), '='),
            'code_challenge_method' => 'S256',
            'prompt' => 'select_account',
        ], '', '&', PHP_QUERY_RFC3986);
    }

    /** @throws GoogleOAuthException */
    public function fetchIdentity(string $code, #[\SensitiveParameter] string $codeVerifier): GoogleIdentity
    {
        $token = $this->send(fn () => $this->request()->asForm()->post(self::TOKEN_URL, [
            'grant_type' => 'authorization_code',
            'code' => $code,
            'code_verifier' => $codeVerifier,
            'client_id' => $this->clientId,
            'client_secret' => $this->clientSecret,
            'redirect_uri' => $this->redirectUri,
        ]), 'token_failed');
        $accessToken = $token['access_token'] ?? null;
        if (!is_string($accessToken) || $accessToken === '') {
            throw new GoogleOAuthException('token_invalid');
        }

        $info = $this->send(
            fn () => $this->request()->withToken($accessToken)->get(self::USERINFO_URL),
            'userinfo_failed'
        );
        $sub = $info['sub'] ?? null;
        $email = is_string($info['email'] ?? null) ? strtolower(trim($info['email'])) : '';
        if (!is_string($sub) || $sub === '' || strlen($sub) > self::MAX_SUB_LENGTH
            || $email === '' || strlen($email) > self::MAX_EMAIL_LENGTH) {
            throw new GoogleOAuthException('userinfo_invalid');
        }

        return new GoogleIdentity(
            $sub,
            $email,
            ($info['email_verified'] ?? null) === true,
            is_string($info['name'] ?? null) ? trim($info['name']) : '',
        );
    }

    private function request(): \Illuminate\Http\Client\PendingRequest
    {
        return $this->http->timeout(self::TIMEOUT_SECONDS)->connectTimeout(5)->withoutRedirecting()->acceptJson();
    }

    /**
     * @param callable():Response $call
     * @return array<array-key,mixed>
     */
    private function send(callable $call, string $reason): array
    {
        try {
            $response = $call();
        } catch (Throwable) {
            throw new GoogleOAuthException($reason);
        }
        $body = $response->successful() ? $response->json() : null;
        if (!is_array($body)) {
            throw new GoogleOAuthException($reason);
        }

        return $body;
    }
}
