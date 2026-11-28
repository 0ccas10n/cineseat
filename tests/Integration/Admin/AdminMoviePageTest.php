<?php

declare(strict_types=1);

namespace App\Tests\Integration\Admin;

use App\Tests\Support\TestRequest as Request;
use DOMDocument;
use DOMXPath;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Trang `GET /admin/movies` (khung HTML + JS) qua route thật trên DB verify. */
final class AdminMoviePageTest extends TestCase
{
    use AdminMovieFixtureTrait;

    private const PATH = '/admin/movies';

    protected function setUp(): void
    {
        $this->movieFixtureSetUp();
    }

    protected function tearDown(): void
    {
        $this->movieFixtureTearDown('AdminMoviePageTest');
    }

    public function testGuestIsRedirectedToLogin(): void
    {
        $response = $this->dispatch($this->get(self::PATH, [], null));

        $this->assertSame(302, $response->getStatus());
        $this->assertSame('/login', $response->getHeaders()['Location'] ?? null);
        $this->assertSame('no-store', $response->getHeaders()['Cache-Control'] ?? null);
    }

    public function testCustomerGets403WithoutAdminNavigation(): void
    {
        $auth = $this->authenticatedFixture('customer');

        $response = $this->dispatch($this->get(self::PATH, [], $auth));

        $this->assertSame(403, $response->getStatus());
        $this->assertStringNotContainsString('admin-movies.js', $response->getBody());
        $this->assertStringNotContainsString('href="/admin/movies"', $response->getBody());
    }

    public function testAdminGetsShellWithCsrfAndNoMovieData(): void
    {
        $movieId = $this->insertMovie(['title' => '<script>alert("phim")</script> Tiêu đề fixture']);
        $slug = (string) $this->movieRow($movieId)['slug'];
        $auth = $this->authenticatedFixture('admin');
        $before = $this->businessRows();

        $response = $this->dispatch($this->get(self::PATH, [], $auth));

        $this->assertSame(200, $response->getStatus());
        $this->assertSame('no-store', $response->getHeaders()['Cache-Control'] ?? null);
        $this->assertSame($before, $this->businessRows(), 'Trang không được ghi dữ liệu nghiệp vụ.');
        $html = $response->getBody();
        $this->assertStringNotContainsString($slug, $html, 'Khung không chứa dữ liệu phim; JS tải qua API.');
        $this->assertStringNotContainsString('Tiêu đề fixture', $html);

        $xpath = $this->xpath($html);
        $root = $xpath->query('//*[@id="admin-movies"]')->item(0);
        $this->assertNotNull($root);
        $this->assertSame('1', $root->getAttribute('data-page'));
        $this->assertSame($auth['token'], $root->getAttribute('data-csrf-token'));
        $this->assertSame('X-CSRF-Token', $root->getAttribute('data-csrf-header'));
        foreach ([
            'data-list-api' => '/api/admin/movies',
            'data-detail-api' => '/api/admin/movies/detail',
            'data-create-api' => '/api/admin/movies',
            'data-update-api' => '/api/admin/movies/update',
            'data-archive-api' => '/api/admin/movies/archive',
        ] as $attribute => $value) {
            $this->assertSame($value, $root->getAttribute($attribute), $attribute);
        }
        $this->assertSame(1, $xpath->query('//script[@src="/assets/js/admin-movies.js"]')->length);
        $this->assertSame(1, $xpath->query('//nav//a[@href="/admin/movies"]')->length, 'Layout có link Quản lý phim.');
        $this->assertSame(1, $xpath->query('//nav//a[@href="/admin/showtimes"]')->length);

        // Form có đủ 8 trường MVP; không có input cho slug hay cột ngoài form.
        $names = [];
        foreach ($xpath->query('//form[@id="admin-movie-form"]//*[@name]') as $node) {
            $names[] = $node->getAttribute('name');
        }
        sort($names);
        $this->assertSame(
            ['age_rating', 'duration_minutes', 'original_title', 'overview', 'poster_path', 'release_date', 'status', 'title'],
            $names
        );
        $statusOptions = [];
        foreach ($xpath->query('//select[@name="status"]/option') as $option) {
            $statusOptions[] = $option->getAttribute('value');
        }
        $this->assertSame(['draft', 'published'], $statusOptions, 'archived chỉ đi qua luồng lưu trữ.');
    }

    public function testHiddenTogglesDoNotCarryBootstrapDisplayUtilities(): void
    {
        $auth = $this->authenticatedFixture('admin');

        $xpath = $this->xpath($this->dispatch($this->get(self::PATH, [], $auth))->getBody());

        $hidden = $xpath->query('//*[@hidden]');
        $this->assertGreaterThan(5, $hidden->length);
        foreach ($hidden as $node) {
            $this->assertDoesNotMatchRegularExpression(
                '/(?:^|\s)d-(?:sm-|md-|lg-|xl-|xxl-)?(?:flex|block|inline|inline-block|grid|table)(?:\s|$)/',
                $node->getAttribute('class'),
                'Phần tử #' . $node->getAttribute('id') . ' có hidden cùng utility display !important.'
            );
        }
    }

    public function testPageParameterIsCanonical(): void
    {
        $auth = $this->authenticatedFixture('admin');

        $page2 = $this->dispatch($this->get(self::PATH, ['page' => '2'], $auth));
        $this->assertSame(200, $page2->getStatus());
        $this->assertSame('2', $this->xpath($page2->getBody())->query('//*[@id="admin-movies"]')->item(0)->getAttribute('data-page'));
    }

    /** @param array<string,mixed> $query */
    #[DataProvider('invalidPageProvider')]
    public function testInvalidPageReturns404(array $query): void
    {
        $auth = $this->authenticatedFixture('admin');

        $response = $this->dispatch($this->get(self::PATH, $query, $auth));

        $this->assertSame(404, $response->getStatus());
        $this->assertStringNotContainsString('admin-movies.js', $response->getBody());
    }

    /** @return array<string,array{array<string,mixed>}> */
    public static function invalidPageProvider(): array
    {
        return [
            'zero' => [['page' => '0']],
            'leading zero' => [['page' => '01']],
            'letters' => [['page' => 'x']],
            'array' => [['page' => ['1']]],
            'above safe integer' => [['page' => '9007199254740992']],
        ];
    }

    public function testShowtimeAdminPagesLinkToMoviesButPublicPagesDoNot(): void
    {
        $auth = $this->authenticatedFixture('admin');

        $showtimes = $this->dispatch($this->get('/admin/showtimes', [], $auth));
        $this->assertSame(200, $showtimes->getStatus());
        $this->assertSame(1, $this->xpath($showtimes->getBody())->query('//nav//a[@href="/admin/movies"]')->length);

        $home = $this->dispatch(Request::forTest('GET', '/'));
        $this->assertSame(200, $home->getStatus());
        $this->assertStringNotContainsString('/admin/movies', $home->getBody());
    }

    public function testScriptNeverWritesHtmlStrings(): void
    {
        $source = (string) file_get_contents(dirname(__DIR__, 3) . '/public/assets/js/admin-movies.js');

        foreach (['innerHTML', 'outerHTML', 'insertAdjacentHTML', 'document.write', 'eval(', 'new Function'] as $sink) {
            $this->assertStringNotContainsString($sink, $source, "admin-movies.js không được dùng {$sink}.");
        }
    }

    private function xpath(string $html): DOMXPath
    {
        $document = new DOMDocument();
        $previous = libxml_use_internal_errors(true);
        $document->loadHTML('<?xml encoding="UTF-8">' . $html);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
        return new DOMXPath($document);
    }
}
