<?php

declare(strict_types=1);

namespace App\Tests\Feature\Public;

use App\Core\View;
use App\Models\User;
use App\Services\Catalog\MoviePresenter;
use App\Services\Catalog\SeatMapPresenter;
use App\Tests\TestCase;

/**
 * Blade phải ra cùng HTML với view PHP cũ trên cùng dữ liệu (Q-P5-7).
 * So sau khi chuẩn hoá khoảng trắng vì Blade giữ newline sau `{{ }}`.
 */
final class BladeParityTest extends TestCase
{
    private const XSS = '<script>alert("x")</script> & \'y\'';

    public function test_home_parity(): void
    {
        $presenter = new MoviePresenter();
        $cases = [
            'rỗng' => [],
            'đủ trường' => [
                $presenter->card(['title' => 'Phim A', 'duration_minutes' => 100, 'age_rating' => 'T13',
                    'poster_path' => '/a.jpg', 'slug' => 'phim-a']),
                $presenter->card(['title' => 'Phim B', 'duration_minutes' => 90, 'slug' => 'Slug Rác']),
            ],
            'ký tự HTML' => [
                $presenter->card(['title' => self::XSS, 'duration_minutes' => 90, 'age_rating' => self::XSS,
                    'poster_path' => '/p.jpg" onerror="alert(1)', 'slug' => 'phim-c']),
            ],
        ];

        foreach ($cases as $name => $movies) {
            $html = $this->assertParity('home/index', [
                'page_title' => 'Cinema Booking',
                'page_description' => 'Đặt vé xem phim online — nhanh chóng và dễ dàng.',
                'movies' => $movies,
            ], $name);
            $this->assertStringNotContainsString('<script>alert', $html, $name);
        }
    }

    public function test_movie_detail_parity(): void
    {
        $presenter = new MoviePresenter();
        $full = [
            'slug' => 'phim-a', 'title' => self::XSS, 'original_title' => self::XSS, 'overview' => self::XSS,
            'duration_minutes' => 100, 'release_date' => '2026-01-15', 'age_rating' => 'T16',
            'poster_path' => 'https://cdn.example.com/a.jpg',
        ];
        $days = $presenter->showtimeDays([
            ['id' => 3, 'starts_at' => '2026-06-01 16:30:00.000000', 'cinema_name' => self::XSS,
                'room_code' => 'R1', 'format' => '2D', 'language' => 'vi'],
            ['id' => 0, 'starts_at' => '2026-06-02 02:00:00.000000'],
        ]);

        foreach ([[$full, $days], [['title' => 'Trống', 'duration_minutes' => 1], []]] as [$row, $showtimes]) {
            $this->assertParity('movies/detail', [
                'page_title' => $presenter->detailTitle($row),
                'page_description' => $presenter->detailDescription($row),
                'movie' => $presenter->detail($row),
                'showtime_days' => $showtimes,
            ], $row['title']);
        }
    }

    public function test_seat_map_parity(): void
    {
        $presenter = new SeatMapPresenter();
        $seats = [];
        foreach (['available', 'held', 'pending_payment', 'sold', 'blocked', 'Khác'] as $index => $status) {
            $seats[] = [
                'seat_id' => $index + 1, 'seat_code_snapshot' => $index === 0 ? self::XSS : 'A' . $index,
                'row_label_snapshot' => $index < 3 ? 'A' : self::XSS, 'col_index_snapshot' => $index + 1,
                'seat_type_snapshot' => self::XSS, 'price_vnd' => 75000, 'status' => $status,
            ];
        }
        $showtime = $presenter->showtime([
            'id' => 9, 'movie_title_snapshot' => self::XSS, 'starts_at' => '2026-06-01 17:00:00.000000',
            'cinema_name' => self::XSS, 'room_code' => 'R1', 'format' => '2D', 'language' => 'vi',
        ]);
        $bare = $presenter->showtime(['id' => 9, 'movie_title_snapshot' => 'Phim', 'starts_at' => 'x']);

        foreach ([[$showtime, $presenter->groups($seats, false)], [$bare, []]] as [$info, $groups]) {
            $html = $this->assertParity('showtimes/seats', [
                'page_title' => 'Chọn ghế — ' . $info['title'],
                'page_description' => 'Chọn ghế cho suất chiếu tại Cinema Booking.',
                'showtime' => $info,
                'seat_groups' => $groups,
            ], $info['title']);
        }
        $this->assertStringContainsString('Chưa có dữ liệu ghế cho suất này', $html);
    }

    public function test_error_pages_parity(): void
    {
        foreach ([
            ['errors/404', 'errors.not-found', '404 — Không tìm thấy trang'],
            ['health/unavailable', 'health.unavailable', '503 — Service Unavailable'],
        ] as [$legacy, $blade, $title]) {
            $data = ['page_title' => $title];
            $this->assertSame(
                $this->normalize((new View())->setLayout('')->render($legacy, $data)),
                $this->normalize(view($blade, $data)->render()),
                $legacy
            );
        }
    }

    public function test_nav_parity_guest_and_authenticated(): void
    {
        $data = ['page_title' => 'Cinema Booking', 'movies' => []];

        $guest = $this->assertParity('home/index', $data, 'khách', ['nav_authenticated' => false]);
        $this->assertStringContainsString('href="/login"', $guest);

        $this->actingAs((new User())->forceFill(['id' => 1]));
        $member = $this->assertParity('home/index', $data, 'đã đăng nhập', ['nav_authenticated' => true]);
        $this->assertStringContainsString('href="/logout"', $member);
        $this->assertStringNotContainsString('href="/login"', $member);
    }

    /** So view cũ (layout `main`) với view Blade cùng tên; trả HTML Blade để assert thêm. */
    private function assertParity(string $template, array $data, string $case, array $legacyOnly = []): string
    {
        $legacy = (new View())->setLayout('main')->render($template, $data + $legacyOnly);
        $blade = view(str_replace('/', '.', $template), $data)->render();

        $this->assertSame($this->normalize($legacy), $this->normalize($blade), $case);

        return $blade;
    }

    private function normalize(string $html): string
    {
        $collapsed = (string) preg_replace('/\s+/u', ' ', $html);

        return trim(str_replace('> <', '><', $collapsed));
    }
}
