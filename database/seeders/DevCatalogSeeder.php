<?php

declare(strict_types=1);

namespace Database\Seeders;

use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

final class DevCatalogSeeder extends Seeder
{
    public function run(): void
    {
        $db = DB::connection();
        // Kiểm tra cả khi Artisan gọi trực tiếp bằng --class.
        SeedGuard::assert($db, getenv('CINEMA_APP_ENV') ?: '');

        $db->transaction(function () use ($db): void {
            $this->seedCinemaLayout($db);
            $this->seedMoviesAndGenres($db);
        });
    }

    private function seedCinemaLayout(ConnectionInterface $db): void
    {
        // Rạp theo seedCinema trong seed_runner.php.
        $cinemaCode = 'FIXTURE-CINEMA';
        $this->insertIfMissing($db, 'cinemas', ['code' => $cinemaCode], [
            'name' => 'Rạp chiếu phim Mẫu',
            'address' => 'Số 1 Đường Mẫu, Phường Mẫu, TP. Hồ Chí Minh',
            'timezone' => 'Asia/Ho_Chi_Minh',
            'is_active' => 1,
        ]);
        $cinemaId = $db->table('cinemas')->useWritePdo()->where('code', $cinemaCode)->value('id');

        // Loại ghế theo seedSeatTypes trong seed_runner.php.
        $seatTypeIds = [];
        foreach (['standard' => 'Ghế thường', 'vip' => 'Ghế VIP'] as $code => $name) {
            $this->insertIfMissing($db, 'seat_types', ['code' => $code], ['name' => $name, 'is_active' => 1]);
            $seatTypeIds[$code] = $db->table('seat_types')->useWritePdo()->where('code', $code)->value('id');
        }

        // Phòng theo seedRoom trong seed_runner.php.
        foreach ([['R1', 'Phòng 1', 8, 10], ['R2', 'Phòng 2', 6, 8]] as [$code, $name, $rowCount, $colCount]) {
            $roomKey = ['cinema_id' => $cinemaId, 'code' => $code];
            $this->insertIfMissing($db, 'rooms', $roomKey, [
                'name' => $name,
                'row_count' => $rowCount,
                'col_count' => $colCount,
                'layout_version' => 1,
                'is_active' => 1,
            ]);
            $roomId = $db->table('rooms')->useWritePdo()->where($roomKey)->value('id');

            // Ghế theo seedSeatsR1 và seedSeatsR2 trong seed_runner.php, dò theo tọa độ.
            for ($row = 1; $row <= $rowCount; $row++) {
                // Hàng F của R2 chỉ có sáu ghế dù phòng rộng tám cột.
                $lastColumn = ($code === 'R2' && $row === 6) ? 6 : $colCount;
                for ($column = 1; $column <= $lastColumn; $column++) {
                    $isVip = $code === 'R2' && $row === 5 && $column === 8;
                    $isBlocked = $code === 'R2' && $row === 6 && $column === 3;
                    $this->insertIfMissing($db, 'seats', [
                        'room_id' => $roomId,
                        'row_index' => $row,
                        'col_index' => $column,
                    ], [
                        'code' => sprintf('%s-%d-%d', $code, $row, $column),
                        'seat_type_id' => $seatTypeIds[$isVip ? 'vip' : 'standard'],
                        'row_label' => chr(ord('A') + $row - 1),
                        'is_active' => (int) !$isBlocked,
                    ]);
                }
            }
        }
    }

    private function seedMoviesAndGenres(ConnectionInterface $db): void
    {
        // Phim và thể loại theo seedMoviesAndGenres trong seed_runner.php.
        $genreIds = [];
        // shortcut: genres.name chưa có UNIQUE, cần ràng buộc khi hỗ trợ seed đồng thời.
        foreach (['action', 'drama', 'history'] as $genre) {
            $name = 'fixture-genre-' . $genre;
            $this->insertIfMissing($db, 'genres', ['name' => $name], ['tmdb_id' => null]);
            $genreIds[$genre] = $db->table('genres')->useWritePdo()->where('name', $name)->value('id');
        }

        $movies = [
            ['fixture-loc-phuong-2026', 'Lốc Phương 2026', 120, ['action']],
            ['fixture-ve-sau-cuoc-chien', 'Về Sau Cuộc Chiến', 110, ['drama', 'history']],
            ['fixture-mat-vuong-hau', 'Mật Vương Hầu', 95, ['drama']],
        ];
        foreach ($movies as [$slug, $title, $duration, $genres]) {
            $this->insertIfMissing($db, 'movies', ['slug' => $slug], [
                'tmdb_id' => null,
                'title' => $title,
                'duration_minutes' => $duration,
                'status' => 'published',
            ]);
            $movieId = $db->table('movies')->useWritePdo()->where('slug', $slug)->value('id');

            // Liên kết phim và thể loại theo seedMovieGenres trong seed_runner.php.
            foreach ($genres as $genre) {
                $this->insertIfMissing($db, 'movie_genres', ['movie_id' => $movieId, 'genre_id' => $genreIds[$genre]]);
            }
        }
    }

    private function insertIfMissing(ConnectionInterface $db, string $table, array $key, array $values = []): void
    {
        if ($db->table($table)->useWritePdo()->where($key)->exists()) {
            return;
        }

        $now = $db->raw('UTC_TIMESTAMP(6)');
        $timestamps = ['created_at' => $now];
        if ($table !== 'movie_genres') {
            $timestamps['updated_at'] = $now;
        }

        $db->table($table)->insert($key + $values + $timestamps);
    }
}
