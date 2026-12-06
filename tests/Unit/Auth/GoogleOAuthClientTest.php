<?php

declare(strict_types=1);

namespace App\Tests\Unit\Auth;

use App\Services\Auth\GoogleIdentity;
use App\Services\Auth\GoogleOAuthClient;
use App\Services\Auth\GoogleOAuthException;
use App\Tests\Support\GoogleOAuthFake;
use Illuminate\Http\Client\Factory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Client OAuth Google (Q21): URL ủy quyền có PKCE, đổi code lấy danh tính. */
final class GoogleOAuthClientTest extends TestCase
{
    private const CONFIG = [
        'client_id' => 'cid.apps.googleusercontent.com',
        'client_secret' => 'secret-1',
        'redirect_uri' => 'http://localhost:8080/auth/google/callback',
    ];

    private Factory $http;
    private GoogleOAuthFake $google;

    protected function setUp(): void
    {
        $this->http = new Factory();
        $this->google = GoogleOAuthFake::attach($this->http);
    }

    public function test_authorization_url_has_pkce_state_and_scope(): void
    {
        $verifier = 'verifier-abc_123';
        $url = $this->client()->authorizationUrl('state-xyz', $verifier);

        self::assertStringStartsWith('https://accounts.google.com/o/oauth2/v2/auth?', $url);
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
        $challenge = rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');
        self::assertSame([
            'client_id' => self::CONFIG['client_id'],
            'redirect_uri' => self::CONFIG['redirect_uri'],
            'response_type' => 'code',
            'scope' => 'openid email profile',
            'state' => 'state-xyz',
            'code_challenge' => $challenge,
            'code_challenge_method' => 'S256',
            'prompt' => 'select_account',
        ], $query);
    }

    public function test_fetch_identity_exchanges_code_then_reads_userinfo(): void
    {
        $this->google->userinfo = ['sub' => '123', 'email' => ' A@Gmail.com ', 'email_verified' => true, 'name' => ' An '];

        $identity = $this->client()->fetchIdentity('code-1', 'verifier-1');

        self::assertEquals(new GoogleIdentity('123', 'a@gmail.com', true, 'An'), $identity);
        self::assertCount(2, $this->google->requests);
        [$token, $userinfo] = $this->google->requests;
        self::assertSame('POST', $token->method());
        self::assertTrue($token->isForm());
        self::assertSame([
            'grant_type' => 'authorization_code',
            'code' => 'code-1',
            'code_verifier' => 'verifier-1',
            'client_id' => self::CONFIG['client_id'],
            'client_secret' => self::CONFIG['client_secret'],
            'redirect_uri' => self::CONFIG['redirect_uri'],
        ], $token->data());
        self::assertSame('GET', $userinfo->method());
        self::assertSame(['Bearer at-1'], $userinfo->header('Authorization'));
    }

    /** @return array<string,array{0:callable(GoogleOAuthFake):void}> */
    public static function brokenResponses(): array
    {
        return [
            'token 400' => [static function (GoogleOAuthFake $g): void {
                $g->tokenStatus = 400;
                $g->token = ['error' => 'invalid_grant'];
            }],
            'token thiếu access_token' => [static function (GoogleOAuthFake $g): void {
                $g->token = ['token_type' => 'Bearer'];
            }],
            'userinfo 500' => [static function (GoogleOAuthFake $g): void {
                $g->userinfoStatus = 500;
            }],
            'userinfo thiếu sub' => [static function (GoogleOAuthFake $g): void {
                unset($g->userinfo['sub']);
            }],
            'userinfo thiếu email' => [static function (GoogleOAuthFake $g): void {
                unset($g->userinfo['email']);
            }],
            'sub quá dài' => [static function (GoogleOAuthFake $g): void {
                $g->userinfo['sub'] = str_repeat('1', 256);
            }],
            'email quá dài' => [static function (GoogleOAuthFake $g): void {
                $g->userinfo['email'] = str_repeat('a', 245) . '@gmail.com';
            }],
        ];
    }

    #[DataProvider('brokenResponses')]
    public function test_fetch_identity_throws_on_http_error_or_missing_fields(callable $break): void
    {
        $break($this->google);

        try {
            $this->client()->fetchIdentity('code-secret', 'verifier-1');
            self::fail('Phải ném GoogleOAuthException');
        } catch (GoogleOAuthException $error) {
            // Thông điệp không được mang code/secret/token để log an toàn.
            self::assertStringNotContainsString('code-secret', $error->getMessage());
            self::assertStringNotContainsString('secret-1', $error->getMessage());
            self::assertStringNotContainsString('at-1', $error->getMessage());
        }
    }

    public function test_network_error_becomes_oauth_exception(): void
    {
        $http = new Factory();
        $http->fake(static fn () => throw new \Illuminate\Http\Client\ConnectionException('cURL error 28 code-secret'));

        $this->expectException(GoogleOAuthException::class);
        (new GoogleOAuthClient($http, self::CONFIG))->fetchIdentity('code-secret', 'verifier-1');
    }

    /** @return array<string,array{0:mixed}> */
    public static function notVerifiedValues(): array
    {
        return ['chuỗi "true"' => ['true'], 'số 1' => [1], 'false' => [false]];
    }

    #[DataProvider('notVerifiedValues')]
    public function test_email_verified_only_when_boolean_true(mixed $value): void
    {
        $this->google->userinfo['email_verified'] = $value;

        self::assertFalse($this->client()->fetchIdentity('code-1', 'verifier-1')->emailVerified);
    }

    public function test_email_verified_false_when_missing(): void
    {
        unset($this->google->userinfo['email_verified']);

        self::assertFalse($this->client()->fetchIdentity('code-1', 'verifier-1')->emailVerified);
    }

    public function test_missing_name_is_empty_string(): void
    {
        unset($this->google->userinfo['name']);

        self::assertSame('', $this->client()->fetchIdentity('code-1', 'verifier-1')->name);
    }

    public function test_is_configured_only_with_id_and_secret(): void
    {
        self::assertTrue($this->client()->isConfigured());
        self::assertFalse((new GoogleOAuthClient($this->http, ['client_secret' => ''] + self::CONFIG))->isConfigured());
        self::assertFalse((new GoogleOAuthClient($this->http, ['client_id' => ''] + self::CONFIG))->isConfigured());
    }

    private function client(): GoogleOAuthClient
    {
        return new GoogleOAuthClient($this->http, self::CONFIG);
    }
}
