<?php

declare(strict_types=1);

namespace App\Tests\Unit\Tmdb;

use App\Services\Tmdb\TmdbClient;
use App\Services\Tmdb\TmdbException;
use App\Services\Tmdb\TmdbImageConfig;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Repository;
use Illuminate\Http\Client\Factory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** URL ảnh dựng từ `GET /configuration` (Q15). Host `img.example.test` là fixture. */
final class TmdbImageConfigTest extends TestCase
{
    private const BASE = 'https://img.example.test/p/';

    private Factory $http;
    private Repository $cache;

    protected function setUp(): void
    {
        $this->http = new Factory();
        $this->http->preventStrayRequests();
        $this->cache = new Repository(new ArrayStore());
    }

    public function test_builds_url_from_configuration(): void
    {
        $this->configuration(self::BASE, ['w92', 'w500', 'w780', 'original'], ['w300', 'w780', 'w1280', 'original']);
        $images = $this->images();

        $this->assertSame(self::BASE . 'w500/abc.jpg', $images->posterUrl('/abc.jpg'));
        $this->assertSame(self::BASE . 'w1280/x_Y-1.png', $images->backdropUrl('/x_Y-1.png'));
    }

    /** @return array<string,array{0:list<string>,1:string}> */
    public static function sizeLists(): array
    {
        return [
            'nhỏ nhất đạt mức tối thiểu' => [['w780', 'w600', 'w92'], 'w600'],
            'không size nào đạt' => [['w92', 'w342', 'original'], 'w342'],
            'chỉ có original' => [['h632', 'original'], 'original'],
            'size lạ bị bỏ' => [['../x', 'w500x', 'original'], 'original'],
        ];
    }

    /** @param list<string> $sizes */
    #[DataProvider('sizeLists')]
    public function test_picks_size_from_the_published_list(array $sizes, string $expected): void
    {
        $this->configuration(self::BASE, $sizes, $sizes);

        $this->assertSame(self::BASE . $expected . '/a.jpg', $this->images()->posterUrl('/a.jpg'));
    }

    public function test_configuration_is_cached(): void
    {
        $this->configuration(self::BASE, ['w500'], ['w1280']);

        $this->images()->posterUrl('/a.jpg');
        $this->images()->backdropUrl('/b.jpg');

        $this->http->assertSentCount(1);
    }

    /** @return array<string,array{0:string}> */
    public static function badConfigurations(): array
    {
        $images = static fn (mixed $base, mixed $sizes = ['w500']): string => (string) json_encode(
            ['images' => ['secure_base_url' => $base, 'poster_sizes' => $sizes, 'backdrop_sizes' => $sizes]]
        );

        return [
            'thiếu images' => ['{"change_keys":[]}'],
            'không https' => [$images('http://img.example.test/p/')],
            'có userinfo' => [$images('https://user@img.example.test/p/')],
            'có query' => [$images('https://img.example.test/p/?x=1')],
            'không kết thúc bằng /' => [$images('https://img.example.test/p')],
            'host không phải chuỗi' => [$images(['x'])],
            'không size hợp lệ' => [$images(self::BASE, ['big'])],
            'size không phải mảng' => [$images(self::BASE, 'w500')],
        ];
    }

    #[DataProvider('badConfigurations')]
    public function test_rejects_bad_configuration_and_does_not_cache(string $body): void
    {
        $this->http->fake(['*' => $this->http->response($body)]);

        for ($i = 0; $i < 2; $i++) {
            try {
                $this->images()->posterUrl('/a.jpg');
                $this->fail('Phải ném TmdbException.');
            } catch (TmdbException $e) {
                $this->assertSame('tmdb_unavailable', $e->reason());
            }
        }
        $this->http->assertSentCount(2);
    }

    /** @return array<string,array{0:mixed}> */
    public static function unsafePaths(): array
    {
        return [
            'null' => [null],
            'số' => [5],
            'protocol-relative' => ['//evil.example/x.jpg'],
            'scheme' => ['javascript:1'],
            'đi lên thư mục' => ['/../a.jpg'],
            'có query' => ['/a.jpg?x=1'],
            'đuôi lạ' => ['/a.php'],
            'xuống dòng' => ["/a.jpg\n"],
            'quá dài cho cột' => ['/' . str_repeat('a', 500) . '.jpg'],
        ];
    }

    #[DataProvider('unsafePaths')]
    public function test_rejects_unsafe_file_path(mixed $path): void
    {
        $this->configuration(self::BASE, ['w500'], ['w1280']);

        $this->assertNull($this->images()->posterUrl($path));
    }

    /**
     * @param list<string> $posters
     * @param list<string> $backdrops
     */
    private function configuration(string $base, array $posters, array $backdrops): void
    {
        $this->http->fake(['*/configuration' => $this->http->response(['images' => [
            'secure_base_url' => $base, 'poster_sizes' => $posters, 'backdrop_sizes' => $backdrops,
        ]])]);
    }

    private function images(): TmdbImageConfig
    {
        return new TmdbImageConfig(new TmdbClient('fixture-token', $this->http), $this->cache, 500, 1280);
    }
}
