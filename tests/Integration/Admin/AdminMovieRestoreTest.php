<?php

declare(strict_types=1);

namespace App\Tests\Integration\Admin;

use PHPUnit\Framework\TestCase;

/** `POST /api/admin/movies/restore`: đưa phim đã lưu trữ về `draft`, qua route thật trên DB verify. */
final class AdminMovieRestoreTest extends TestCase
{
    use AdminMovieFixtureTrait;

    private const PATH = '/api/admin/movies/restore';
    private const TOKEN = '2030-01-02T03:04:05.654321Z';

    protected function setUp(): void
    {
        $this->movieFixtureSetUp();
    }

    protected function tearDown(): void
    {
        $this->movieFixtureTearDown('AdminMovieRestoreTest');
    }

    public function testGuestCustomerAndBadCsrfCannotRestore(): void
    {
        $movieId = $this->insertMovie(['status' => 'archived']);
        $customer = $this->authenticatedFixture('customer');
        $admin = $this->authenticatedFixture('admin');
        $payload = $this->payload($movieId);
        $before = $this->businessRows();

        $cases = [
            'guest' => [$this->post(self::PATH, $payload, null), 401, 'unauthenticated'],
            'customer' => [$this->post(self::PATH, $payload, $customer), 403, 'forbidden'],
            'missing csrf' => [$this->post(self::PATH, $payload, $admin, ''), 403, 'invalid_csrf'],
        ];
        foreach ($cases as $name => [$request, $status, $error]) {
            $this->assertJsonResponse($this->dispatch($request), $status, ['ok' => false, 'error' => $error]);
        }
        $this->assertSame($before, $this->businessRows());
    }

    public function testRestoreMovesArchivedMovieToDraftAndOnlyChangesStatus(): void
    {
        $movieId = $this->insertMovie(['status' => 'archived']);
        $movieBefore = $this->movieRow($movieId);
        $auth = $this->authenticatedFixture('admin');

        $response = $this->dispatch($this->post(self::PATH, $this->payload($movieId), $auth));

        $after = $this->movieRow($movieId);
        $this->assertJsonResponse($response, 200, [
            'ok' => true,
            'outcome' => 'restored',
            'movie_id' => $movieId,
            'status' => 'draft',
            'updated_at' => $this->apiToken($after['updated_at']),
        ]);
        $this->assertSame('draft', $after['status']);
        $this->assertGreaterThan($movieBefore['updated_at'], $after['updated_at']);
        $this->assertSame(
            array_diff_key($movieBefore, ['status' => true, 'updated_at' => true]),
            array_diff_key($after, ['status' => true, 'updated_at' => true]),
            'Khôi phục chỉ đổi status và updated_at.'
        );

        // Sau khôi phục, phim sửa được như phim nháp bình thường (token mới).
        $archiveAgain = $this->dispatch($this->post('/api/admin/movies/archive', [
            'movie_id' => (string) $movieId,
            'expected_updated_at' => $this->apiToken($after['updated_at']),
        ], $auth));
        $this->assertSame(200, $archiveAgain->getStatus(), $archiveAgain->getBody());
    }

    public function testLegacyArchivedMovieWithoutUpdatedAtCanBeRestored(): void
    {
        $movieId = $this->insertMovie(['status' => 'archived', 'updated_at' => null]);
        $auth = $this->authenticatedFixture('admin');

        $response = $this->dispatch($this->post(self::PATH, $this->payload($movieId, ''), $auth));

        $after = $this->movieRow($movieId);
        $this->assertSame(200, $response->getStatus(), $response->getBody());
        $this->assertSame('draft', $after['status']);
        $this->assertNotNull($after['updated_at']);
    }

    public function testMovieThatIsNotArchivedIsRejected(): void
    {
        $auth = $this->authenticatedFixture('admin');
        foreach (['draft', 'published'] as $status) {
            $movieId = $this->insertMovie(['status' => $status]);
            $before = $this->businessRows();

            $response = $this->dispatch($this->post(self::PATH, $this->payload($movieId), $auth));

            $this->assertJsonResponse($response, 409, ['ok' => false, 'error' => 'movie_not_archived']);
            $this->assertSame($before, $this->businessRows(), "Phim {$status} giữ nguyên.");
        }
    }

    public function testStaleTokenIsRejected(): void
    {
        $movieId = $this->insertMovie(['status' => 'archived']);
        $auth = $this->authenticatedFixture('admin');
        $before = $this->businessRows();

        $response = $this->dispatch($this->post(self::PATH, $this->payload($movieId, '2030-01-02T03:04:05.654322Z'), $auth));

        $this->assertJsonResponse($response, 409, ['ok' => false, 'error' => 'stale_movie']);
        $this->assertSame($before, $this->businessRows());
    }

    public function testUnknownMovieReturns404AndMalformedReturns400(): void
    {
        $auth = $this->authenticatedFixture('admin');

        $missing = $this->dispatch($this->post(self::PATH, $this->payload(PHP_INT_MAX), $auth));
        $this->assertJsonResponse($missing, 404, ['ok' => false, 'error' => 'movie_not_found']);

        $malformed = $this->dispatch($this->post(self::PATH, ['movie_id' => 'abc', 'expected_updated_at' => ''], $auth));
        $this->assertJsonResponse($malformed, 400, ['ok' => false, 'error' => 'invalid_request']);
    }

    /** @return array<string,string> */
    private function payload(int $movieId, string $token = self::TOKEN): array
    {
        return ['movie_id' => (string) $movieId, 'expected_updated_at' => $token];
    }
}
