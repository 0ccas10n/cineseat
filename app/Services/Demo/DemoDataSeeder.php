<?php

declare(strict_types=1);

namespace App\Services\Demo;

use App\Models\Role;
use App\Models\User;
use App\Services\Admin\AdminConcessionService;
use App\Services\Admin\AdminPriceRuleService;
use App\Services\AdminMovieService;
use App\Services\AdminRoomService;
use App\Services\AuthService;
use App\Services\ShowtimeCreator;
use App\Services\ShowtimePublisher;
use Carbon\CarbonImmutable;
use Illuminate\Database\Connection;
use InvalidArgumentException;
use RuntimeException;

/**
 * Dữ liệu demo để nghiệm thu: phim, rạp, phòng, giá, combo, suất 7 ngày và tài khoản.
 * Mọi thay đổi đi qua service của ứng dụng (trừ bảng `cinemas`, chưa có service). Chỉ thêm, chạy lại không nhân đôi:
 * mỗi bản ghi được dò theo khóa tự nhiên trước khi tạo.
 */
final class DemoDataSeeder
{
    public const ALLOWED_ENVIRONMENTS = ['dev', 'development', 'test'];

    /** Tài khoản demo: [email, họ tên, vai trò thêm ngoài `customer`]. */
    public const ACCOUNTS = [
        ['admin@demo.test', 'Quản trị Demo', 'admin'],
        ['staff@demo.test', 'Nhân viên Demo', 'staff'],
        ['khach.a@demo.test', 'Khách Demo A', null],
        ['khach.b@demo.test', 'Khách Demo B', null],
    ];

    public const MOVIES = [
        ['Chuyến Tàu Đêm', 'Night Train', 112, '2026-11-20', 'T13'],
        ['Hạt Giống Mùa Hạ', 'Summer Seeds', 98, '2026-11-27', 'P'],
        ['Thành Phố Dưới Mưa', 'City Under Rain', 126, '2026-12-04', 'T16'],
        ['Hành Tinh Cuối Cùng', 'The Last Planet', 139, '2026-12-11', 'T13'],
    ];

    /** Mỗi rạp: [mã, tên, địa chỉ, giá ghế thường, giá VIP]. Mỗi rạp có hai phòng 8x10 và 6x8. */
    public const CINEMAS = [
        ['DEMO-Q1', 'Rạp Demo Quận 1', '1 Đường Demo, Quận 1, TP. Hồ Chí Minh', 90000, 120000],
        ['DEMO-Q7', 'Rạp Demo Quận 7', '7 Đường Demo, Quận 7, TP. Hồ Chí Minh', 80000, 110000],
    ];

    public const ROOMS = [['P1', 'Phòng 1', 8, 10], ['P2', 'Phòng 2', 6, 8]];

    public const CONCESSIONS = [
        ['DEMO-POP-M', 'Bắp rang bơ vừa', 45000],
        ['DEMO-POP-L', 'Bắp rang bơ lớn', 59000],
        ['DEMO-COKE', 'Nước ngọt 500ml', 25000],
        ['DEMO-COMBO', 'Combo bắp + 2 nước', 89000],
    ];

    /** Giờ chiếu theo giờ rạp. */
    public const SLOTS = ['10:00', '14:30', '19:00'];

    public const DAYS = 7;

    public function __construct(private readonly Connection $db)
    {
    }

    /**
     * Chốt an toàn trước khi ghi: môi trường cho phép và tên database truyền vào khớp kết nối đang ghi.
     *
     * @throws RuntimeException
     */
    public static function assertSafe(string $environment, string $declaredDatabase, string $actualDatabase): void
    {
        if (!in_array($environment, self::ALLOWED_ENVIRONMENTS, true)) {
            throw new RuntimeException("Không chạy dữ liệu demo ở môi trường '{$environment}'.");
        }
        if ($declaredDatabase === '' || $declaredDatabase !== $actualDatabase) {
            throw new RuntimeException('Tên database truyền vào không khớp database đang kết nối.');
        }
    }

    /**
     * @return array<string,int> số bản ghi mới tạo theo loại
     * @throws RuntimeException khi thiếu mật khẩu hoặc thiếu vai trò
     */
    public function seed(#[\SensitiveParameter] string $password): array
    {
        if (strlen($password) < 8) {
            throw new InvalidArgumentException('CINEMA_DEMO_PASSWORD phải có ít nhất 8 ký tự.');
        }
        $created = ['users' => 0, 'movies' => 0, 'cinemas' => 0, 'rooms' => 0, 'price_rules' => 0,
            'concessions' => 0, 'showtimes' => 0];

        $created['users'] = $this->seedUsers($password);
        $this->ensureSeatTypes();
        $created['movies'] = $this->seedMovies();
        $created['concessions'] = $this->seedConcessions();
        foreach (self::CINEMAS as [$code, $name, $address, $standardPrice, $vipPrice]) {
            [$cinemaId, $isNew] = $this->ensureCinema($code, $name, $address);
            $created['cinemas'] += (int) $isNew;
            $created['price_rules'] += $this->seedPriceRules($cinemaId, $standardPrice, $vipPrice);
            foreach (self::ROOMS as [$roomCode, $roomName, $rows, $columns]) {
                [$roomId, $roomIsNew] = $this->ensureRoom($cinemaId, $roomCode, $roomName, $rows, $columns);
                $created['rooms'] += (int) $roomIsNew;
            }
        }
        $created['showtimes'] = $this->seedShowtimes();

        return $created;
    }

    private function seedUsers(#[\SensitiveParameter] string $password): int
    {
        $auth = app(AuthService::class);
        $count = 0;
        foreach (self::ACCOUNTS as [$email, $fullName, $extraRole]) {
            $user = User::query()->where('email', $email)->first();
            if ($user === null) {
                $user = $auth->register($email, $password, $fullName, null);
                $count++;
            }
            if ($extraRole !== null) {
                $role = Role::query()->where('code', $extraRole)->first();
                if ($role === null) {
                    throw new RuntimeException("Thiếu vai trò '{$extraRole}'. Chạy: php artisan db:seed");
                }
                if (!$user->roles()->where('roles.id', $role->id)->exists()) {
                    $user->roles()->attach($role->id, ['created_at' => CarbonImmutable::now('UTC')]);
                }
            }
        }

        return $count;
    }

    private function ensureSeatTypes(): void
    {
        foreach (['standard' => 'Ghế thường', 'vip' => 'Ghế VIP'] as $code => $name) {
            if (!$this->db->table('seat_types')->where('code', $code)->exists()) {
                $now = $this->db->raw('UTC_TIMESTAMP(6)');
                $this->db->table('seat_types')->insert(['code' => $code, 'name' => $name, 'is_active' => 1,
                    'created_at' => $now, 'updated_at' => $now]);
            }
        }
    }

    private function seedMovies(): int
    {
        $service = new AdminMovieService($this->db);
        $count = 0;
        foreach (self::MOVIES as [$title, $original, $minutes, $release, $rating]) {
            if ($this->db->table('movies')->where('title', $title)->exists()) {
                continue;
            }
            $service->create([
                'title' => $title,
                'original_title' => $original,
                'overview' => "Phim demo \"{$title}\" dùng cho buổi nghiệm thu.",
                'duration_minutes' => (string) $minutes,
                'release_date' => $release,
                'age_rating' => $rating,
                'poster_path' => '',
                'status' => 'published',
            ]);
            $count++;
        }

        return $count;
    }

    private function seedConcessions(): int
    {
        $service = new AdminConcessionService($this->db);
        $count = 0;
        foreach (self::CONCESSIONS as [$sku, $name, $price]) {
            if (!$this->db->table('concessions')->where('sku', $sku)->exists()) {
                $service->create($sku, $name, $price);
                $count++;
            }
        }

        return $count;
    }

    /** @return array{int,bool} [id, mới tạo] */
    private function ensureCinema(string $code, string $name, string $address): array
    {
        $id = $this->db->table('cinemas')->where('code', $code)->value('id');
        if ($id !== null) {
            return [(int) $id, false];
        }
        $now = $this->db->raw('UTC_TIMESTAMP(6)');
        $id = $this->db->table('cinemas')->insertGetId(['code' => $code, 'name' => $name, 'address' => $address,
            'timezone' => 'Asia/Ho_Chi_Minh', 'is_active' => 1, 'created_at' => $now, 'updated_at' => $now]);

        return [(int) $id, true];
    }

    private function seedPriceRules(int $cinemaId, int $standardPrice, int $vipPrice): int
    {
        $service = new AdminPriceRuleService($this->db);
        $count = 0;
        foreach (['standard' => $standardPrice, 'vip' => $vipPrice] as $seatTypeCode => $price) {
            $seatTypeId = (int) $this->db->table('seat_types')->where('code', $seatTypeCode)->value('id');
            $exists = $this->db->table('price_rules')->where(['cinema_id' => $cinemaId, 'seat_type_id' => $seatTypeId,
                'format' => '2D', 'is_active' => 1])->exists();
            if ($exists) {
                continue;
            }
            $service->create(['cinema_id' => $cinemaId, 'seat_type_id' => $seatTypeId, 'format' => '2D',
                'price_vnd' => $price, 'priority' => 10, 'weekday_mask' => null, 'valid_from' => null,
                'valid_until' => null, 'local_start_time' => null, 'local_end_time' => null]);
            $count++;
        }

        return $count;
    }

    /** @return array{int,bool} [id, mới tạo] */
    private function ensureRoom(int $cinemaId, string $code, string $name, int $rows, int $columns): array
    {
        $id = $this->db->table('rooms')->where(['cinema_id' => $cinemaId, 'code' => $code])->value('id');
        if ($id !== null) {
            return [(int) $id, false];
        }
        $service = new AdminRoomService($this->db);
        $created = $service->create(['cinema_id' => (string) $cinemaId, 'code' => $code, 'name' => $name,
            'row_count' => (string) $rows, 'col_count' => (string) $columns]);
        $roomId = $created['roomId'];

        // Hàng cuối là ghế VIP; một ghế ở giữa hàng đầu bị khóa để sơ đồ có đủ ba trạng thái.
        $vipIds = $this->db->table('seats')->where(['room_id' => $roomId, 'row_index' => $rows])->orderBy('col_index')
            ->pluck('id')->map(fn ($v) => (int) $v)->all();
        $typed = $service->updateSeats($roomId, $created['updatedAt'], 'set_type', $vipIds, 'vip');
        $blockedId = (int) $this->db->table('seats')->where(['room_id' => $roomId, 'row_index' => 1,
            'col_index' => intdiv($columns, 2)])->value('id');
        $service->updateSeats($roomId, $typed['updatedAt'], 'deactivate', [$blockedId], null);

        return [$roomId, true];
    }

    private function seedShowtimes(): int
    {
        $creator = new ShowtimeCreator($this->db);
        $publisher = new ShowtimePublisher($this->db);
        $movies = $this->db->table('movies')->whereIn('title', array_column(self::MOVIES, 0))->orderBy('id')
            ->get(['id', 'duration_minutes'])->all();
        if ($movies === []) {
            return 0;
        }
        $rooms = $this->db->table('rooms')->join('cinemas', 'cinemas.id', '=', 'rooms.cinema_id')
            ->whereIn('cinemas.code', array_column(self::CINEMAS, 0))->orderBy('rooms.id')
            ->get(['rooms.id', 'cinemas.timezone'])->all();

        $created = 0;
        $pick = 0;
        $today = CarbonImmutable::now('UTC');
        foreach ($rooms as $room) {
            $zone = (string) $room->timezone;
            for ($day = 1; $day <= self::DAYS; $day++) {
                foreach (self::SLOTS as $slot) {
                    $start = CarbonImmutable::parse($today->setTimezone($zone)->addDays($day)->format('Y-m-d') . ' ' . $slot, $zone);
                    $startUtc = $start->setTimezone('UTC');
                    $movie = $movies[$pick++ % count($movies)];
                    $existing = $this->db->table('showtimes')->where('room_id', $room->id)
                        ->where('starts_at', $startUtc->format('Y-m-d H:i:s.u'))->first(['id', 'status']);
                    if ($existing !== null) {
                        if ($existing->status === 'draft') {
                            $publisher->publish((int) $existing->id);
                        }
                        continue;
                    }
                    $id = $creator->createDraft((int) $movie->id, (int) $room->id, $startUtc->toDateTimeImmutable(),
                        $today->subHour()->toDateTimeImmutable(), $startUtc->subMinutes(15)->toDateTimeImmutable(),
                        '2D', 'vi', 30);
                    $publisher->publish($id);
                    $created++;
                }
            }
        }

        return $created;
    }
}
