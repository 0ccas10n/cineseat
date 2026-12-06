<?php

declare(strict_types=1);

namespace App\Tests\Support;

use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use RuntimeException;

/**
 * Google OAuth giả gắn vào `Factory`: endpoint đổi code lấy token và endpoint userinfo. Không gọi mạng thật.
 * Ghi lại mọi request để test kiểm tham số gửi đi.
 */
final class GoogleOAuthFake
{
    public const TOKEN_URL = 'https://oauth2.googleapis.com/token';
    public const USERINFO_URL = 'https://openidconnect.googleapis.com/v1/userinfo';

    /** @var array<string,mixed> */
    public array $token = ['access_token' => 'at-1', 'token_type' => 'Bearer', 'expires_in' => 3599];
    public int $tokenStatus = 200;
    /** @var array<string,mixed> */
    public array $userinfo = ['sub' => 'g-1', 'email' => 'khach@gmail.com', 'email_verified' => true, 'name' => 'Khách Google'];
    public int $userinfoStatus = 200;
    /** Khác null: mọi request trả status này. */
    public ?int $failStatus = null;
    /** @var list<Request> */
    public array $requests = [];

    public static function attach(Factory $http): self
    {
        $fake = new self();
        $http->preventStrayRequests();
        $http->fake(function (Request $request) use ($fake, $http) {
            $fake->requests[] = $request;
            if ($fake->failStatus !== null) {
                return $http->response(['error' => 'server_error'], $fake->failStatus);
            }

            return match ($request->url()) {
                self::TOKEN_URL => $http->response($fake->token, $fake->tokenStatus),
                self::USERINFO_URL => $http->response($fake->userinfo, $fake->userinfoStatus),
                default => throw new RuntimeException('URL Google giả không biết: ' . $request->url()),
            };
        });

        return $fake;
    }
}
