<?php

// Dữ liệu cho stack diễn tập, đi qua service và HTTP thật (cần `app` đang chạy và đã `db:seed`).
//
//   php scripts/drill/seed.php showtimes <n>   tạo và publish n suất ở phòng R1, in danh sách id (JSON)
//   php scripts/drill/seed.php data <id>       trên suất <id>: hold đang giữ, đơn chờ trả, đơn đã trả có vé,
//                                              đơn trả lỗi, đơn hủy, một job lỗi
//
// Dừng worker trước `data` để job thư còn nằm trong hàng đợi khi sao lưu.

declare(strict_types=1);

require __DIR__ . '/guard.php';
require __DIR__ . '/client.php';
require dirname(__DIR__, 2) . '/vendor/autoload.php';

use App\Services\ShowtimeCreator;
use App\Services\ShowtimePublisher;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;

$app = require dirname(__DIR__, 2) . '/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
$db = DB::connection();

$command = $argv[1] ?? '';
$number = (int) ($argv[2] ?? 0);
if ($number < 1 || !in_array($command, ['showtimes', 'data'], true)) {
    fwrite(STDERR, "Dùng: seed.php showtimes <n> | seed.php data <showtime_id>\n");
    exit(2);
}

if ($command === 'showtimes') {
    $room = $db->table('rooms')->where('code', 'R1')->first();
    $movieId = (int) $db->table('movies')->where('slug', 'fixture-loc-phuong-2026')->value('id');
    if ($room === null || $movieId === 0) {
        fwrite(STDERR, "Thiếu dữ liệu mẫu: chạy php artisan db:seed trước.\n");
        exit(1);
    }
    $now = new DateTimeImmutable('now', new DateTimeZone('UTC'));
    foreach (['standard' => 75000, 'vip' => 95000] as $code => $price) {
        $key = [
            'cinema_id' => $room->cinema_id,
            'seat_type_id' => $db->table('seat_types')->where('code', $code)->value('id'),
            'format' => '2D',
        ];
        if (!$db->table('price_rules')->where($key)->exists()) {
            $db->table('price_rules')->insert($key + [
                'valid_from' => $now->modify('-1 day')->format('Y-m-d H:i:s'),
                'price_vnd' => $price,
                'priority' => 0,
                'is_active' => 1,
            ]);
        }
    }
    // Xếp sau suất muộn nhất của phòng để chạy lại không trùng lịch.
    $latest = $db->table('showtimes')->where('room_id', $room->id)->max('starts_at');
    $first = max(
        $now->modify('+2 days'),
        $latest === null ? $now : (new DateTimeImmutable((string) $latest, new DateTimeZone('UTC')))->modify('+4 hours')
    );
    $ids = [];
    for ($i = 0; $i < $number; $i++) {
        $startsAt = $first->modify('+' . ($i * 4) . ' hours');
        $id = (new ShowtimeCreator($db))->createDraft(
            $movieId,
            (int) $room->id,
            $startsAt,
            $now->modify('-1 hour'),
            $startsAt->modify('-15 minutes'),
            '2D',
            'vi',
            15
        );
        (new ShowtimePublisher($db))->publish($id);
        $ids[] = $id;
    }
    echo json_encode($ids), PHP_EOL;
    exit(0);
}

$seats = $db->table('showtime_seats')->where('showtime_id', $number)->where('status', 'available')
    ->orderBy('seat_id')->limit(9)->pluck('seat_id')->map(static fn ($id): int => (int) $id)->all();
if (count($seats) < 9) {
    fwrite(STDERR, "Suất {$number} không đủ ghế trống.\n");
    exit(1);
}
$client = static fn (): DrillClient => new DrillClient('http://127.0.0.1');

$holder = $client();
$holder->start($number);
$holder->expect(201, '/api/holds', ['showtime_id' => $number, 'seat_ids' => [$seats[0]]]);

$pending = $client();
$pendingCode = $pending->book($number, [$seats[1]]);
$pending->startPayment($pendingCode);

$codes = ['pending' => $pendingCode];
foreach (['paid' => [[$seats[2], $seats[3]], 'success'], 'paid2' => [[$seats[4]], 'success'],
    'failed' => [[$seats[5], $seats[6]], 'fail']] as $name => [$chosen, $answer]) {
    $buyer = $client();
    $codes[$name] = $buyer->book($number, $chosen);
    $buyer->answerFakeGateway($buyer->startPayment($codes[$name]), $answer);
}

$canceller = $client();
$codes['cancelled'] = $canceller->book($number, [$seats[7], $seats[8]]);
$canceller->expect(200, '/api/bookings/cancel', ['code' => $codes['cancelled']]);

$db->table('failed_jobs')->insertOrIgnore([
    'uuid' => '00000000-0000-4000-8000-000000000001',
    'connection' => 'database',
    'queue' => 'default',
    'payload' => '{"drill":true}',
    'exception' => 'drill: job lỗi giả',
]);

echo json_encode([
    'showtime' => $number,
    'bookings' => $db->table('bookings')->whereIn('public_code', array_values($codes))
        ->orderBy('id')->pluck('status')->all(),
    'tickets' => $db->table('tickets')->count(),
    'jobs' => $db->table('jobs')->count(),
]), PHP_EOL;
