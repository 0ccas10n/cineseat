<?php

declare(strict_types=1);

namespace App\Tests\Feature\Models;

use App\Models\Cinema;
use App\Models\Movie;
use App\Models\Room;
use App\Models\Seat;
use App\Models\SeatType;
use App\Models\Showtime;
use App\Models\ShowtimeSeat;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use LogicException;

// Hai dòng đối chứng phát hiện UPDATE hoặc SELECT thiếu một phần của khóa kép.
final class ShowtimeSeatKeyTest extends ModelTestCase
{
    public function test_save_updates_only_its_row(): void
    {
        [$s1, $s2, $a, $b] = $this->createInventory();
        $target = $this->loadSeat($s1, $a);
        $target->price_vnd = 140_000;

        self::assertTrue($target->save());
        self::assertSame([
            "$s1:$a" => 140_000,
            "$s1:$b" => 110_000,
            "$s2:$a" => 120_000,
        ], $this->rawPrices($s1, $s2, $a, $b));
    }

    public function test_save_uses_original_keys(): void
    {
        [$s1, $s2, $a, $b] = $this->createInventory();
        $expected = ["$s1:$a" => 100_000, "$s1:$b" => 110_000, "$s2:$a" => 120_000];

        foreach (['seat_id' => $b, 'showtime_id' => $s2] as $key => $otherId) {
            $target = $this->loadSeat($s1, $a);
            $target->{$key} = $otherId;
            $target->price_vnd = 140_000;

            try {
                $target->save();
                self::fail("Đổi $key phải đụng khóa chính hiện có.");
            } catch (QueryException $exception) {
                self::assertSame(1062, $exception->errorInfo[1] ?? null, $key);
            }

            self::assertSame($expected, $this->rawPrices($s1, $s2, $a, $b), $key);
        }
    }

    public function test_refresh_reloads_its_row(): void
    {
        [$s1, $s2, $a, $b] = $this->createInventory();
        $targets = [
            'seat_id' => $this->loadSeat($s1, $a),
            'showtime_id' => $this->loadSeat($s1, $a),
        ];

        foreach ([[$s1, $a, 140_000], [$s1, $b, 150_000], [$s2, $a, 160_000]] as [$showtime, $seat, $price]) {
            self::assertSame(1, DB::update(
                'UPDATE showtime_seats SET price_vnd = ? WHERE showtime_id = ? AND seat_id = ?',
                [$price, $showtime, $seat],
            ));
        }

        foreach (['seat_id' => $b, 'showtime_id' => $s2] as $key => $otherId) {
            $target = $targets[$key];
            $target->{$key} = $otherId;
            $this->connection->flushQueryLog();
            $this->connection->enableQueryLog();

            $target->refresh();

            self::assertSame(140_000, $target->price_vnd, $key);
            self::assertSame($s1, $target->showtime_id, $key);
            self::assertSame($a, $target->seat_id, $key);
            $log = $this->connection->getQueryLog();
            self::assertCount(1, $log, $key);
            self::assertMatchesRegularExpression(
                '/^select\b.*\bwhere\s+(?:[`"]?showtime_seats[`"]?\.)?[`"]?showtime_id[`"]?\s*=\s*\?'
                    . '\s+and\s+(?:[`"]?showtime_seats[`"]?\.)?[`"]?seat_id[`"]?\s*=\s*\?\s+limit\s+1\s*$/is',
                $log[0]['query'],
                $key,
            );
            self::assertSame([$s1, $a], $log[0]['bindings'], $key);
        }
    }

    public function test_delete_refused(): void
    {
        [$s1, $s2, $a, $b] = $this->createInventory();
        $target = $this->loadSeat($s1, $a);

        try {
            $target->delete();
            self::fail('Inventory không cho xóa qua model.');
        } catch (LogicException) {
            self::assertSame([
                "$s1:$a" => 100_000,
                "$s1:$b" => 110_000,
                "$s2:$a" => 120_000,
            ], $this->rawPrices($s1, $s2, $a, $b));
        }
    }

    public function test_increment_and_decrement_refused(): void
    {
        [$s1, $s2, $a, $b] = $this->createInventory();
        $expectedPrices = ["$s1:$a" => 100_000, "$s1:$b" => 110_000, "$s2:$a" => 120_000];
        $expectedTotal = $this->connection->table('showtime_seats')->sum('price_vnd');
        $draft = new ShowtimeSeat(['showtime_id' => $s1, 'seat_id' => $a]);
        $target = $this->loadSeat($s1, $a);

        $operationGroups = [
            'Chưa lưu' => [
                'increment' => static fn () => $draft->increment('price_vnd'),
                'decrement' => static fn () => $draft->decrement('price_vnd'),
                'incrementEach' => static fn () => $draft->incrementEach(['price_vnd' => 1]),
                'decrementEach' => static fn () => $draft->decrementEach(['price_vnd' => 1]),
            ],
            'Đã lưu' => [
                'increment' => static fn () => $target->increment('price_vnd', 1, ['seat_id' => $b]),
                'incrementEach' => static fn () => $target->incrementEach(['price_vnd' => 1], ['showtime_id' => $s2]),
            ],
        ];

        foreach ($operationGroups as $group => $operations) {
            foreach ($operations as $name => $operation) {
                $refused = false;
                try {
                    $operation();
                } catch (LogicException) {
                    $refused = true;
                }

                self::assertSame(
                    $expectedTotal,
                    $this->connection->table('showtime_seats')->sum('price_vnd'),
                    "$group - $name",
                );
                self::assertTrue($refused, "$group - $name phải ném LogicException.");
            }

            self::assertSame($expectedPrices, $this->rawPrices($s1, $s2, $a, $b), $group);
        }
    }

    private function loadSeat(int $showtimeId, int $seatId): ShowtimeSeat
    {
        return ShowtimeSeat::query()->where('showtime_id', $showtimeId)->where('seat_id', $seatId)->firstOrFail();
    }

    private function rawPrices(int $s1, int $s2, int $a, int $b): array
    {
        return $this->connection->table('showtime_seats')
            ->whereIn('showtime_id', [$s1, $s2])->whereIn('seat_id', [$a, $b])
            ->orderBy('showtime_id')->orderBy('seat_id')->get(['showtime_id', 'seat_id', 'price_vnd'])
            ->mapWithKeys(static fn ($row) => ["{$row->showtime_id}:{$row->seat_id}" => $row->price_vnd])
            ->all();
    }

    private function createInventory(): array
    {
        $suffix = bin2hex(random_bytes(5));
        $cinema = Cinema::create(['code' => "cinema-$suffix", 'name' => 'Rạp verify', 'address' => 'Verify']);
        $seatType = SeatType::create(['code' => "standard-$suffix", 'name' => 'Standard']);
        $room = Room::create([
            'cinema_id' => $cinema->id, 'code' => "room-$suffix", 'name' => 'Phòng verify',
            'row_count' => 2, 'col_count' => 2,
        ]);
        $seats = [];
        foreach ([1 => 'A', 2 => 'B'] as $position => $label) {
            $seats[] = Seat::create([
                'room_id' => $room->id, 'seat_type_id' => $seatType->id, 'code' => "$label-$suffix",
                'row_label' => $label, 'row_index' => $position, 'col_index' => $position,
            ]);
        }
        [$a, $b] = $seats;

        $movie = Movie::create(['slug' => "movie-$suffix", 'title' => 'Phim verify', 'duration_minutes' => 90]);
        $showtimes = [];
        foreach ([[10, 11, 12], [13, 14, 15]] as [$start, $end, $occupied]) {
            $showtimes[] = Showtime::create([
                'movie_id' => $movie->id, 'room_id' => $room->id, 'status' => 'open',
                'starts_at' => "2026-11-25 $start:00:00.123456",
                'ends_at' => "2026-11-25 $end:30:00.123456",
                'occupied_until' => "2026-11-25 $occupied:00:00.123456",
                'movie_title_snapshot' => $movie->title, 'duration_minutes_snapshot' => 90,
            ]);
        }
        [$s1, $s2] = $showtimes;

        foreach ([[$s1, $a, 100_000], [$s1, $b, 110_000], [$s2, $a, 120_000]] as [$showtime, $seat, $price]) {
            ShowtimeSeat::create([
                'showtime_id' => $showtime->id, 'seat_id' => $seat->id, 'room_id' => $room->id,
                'seat_type_id' => $seatType->id, 'seat_code_snapshot' => $seat->code,
                'row_label_snapshot' => $seat->row_label, 'row_index_snapshot' => $seat->row_index,
                'col_index_snapshot' => $seat->col_index, 'seat_type_snapshot' => $seatType->name,
                'price_vnd' => $price, 'status' => 'available',
                'hold_id' => null, 'booking_id' => null, 'expires_at' => null,
            ]);
        }

        return [$s1->id, $s2->id, $a->id, $b->id];
    }
}
