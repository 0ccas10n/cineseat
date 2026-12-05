<?php

// Chuẩn hoá trạng thái, thứ tự và nhãn ghế cho trang sơ đồ ghế và API.

declare(strict_types=1);

namespace App\Services\Catalog;

use DateTimeImmutable;
use DateTimeZone;

/** Logic thuần, không chạm DB; HTML và JSON dùng chung để không lệch nhau. */
final class SeatMapPresenter
{
    /** `row_index_snapshot` là SMALLINT UNSIGNED; giữ đúng miền của cột. */
    private const MAX_ROW_INDEX = 65535;

    /** Trạng thái ghế người dùng được chọn. Chỉ `available`. */
    private const SELECTABLE_STATUS = 'available';

    /** Nhãn tiếng Việt hiển thị cho từng status (không đoán ownership). */
    public const STATUS_LABELS = [
        'available'     => 'Trống',
        'held'          => 'Tạm bận',
        'pending_payment' => 'Chờ thanh toán',
        'sold'          => 'Đã bán',
        'blocked'       => 'Bị chặn',
    ];

    /**
     * Trạng thái HIỆU LỰC để hiển thị: ghế `held`/`pending_payment` đã quá `expires_at`
     * tại `$asOf` được coi là `available` (`docs/database-design.md`, availability GET
     * không mutate). Chỉ đổi bản sao để hiển thị, KHÔNG ghi DB; việc thu hồi thật do
     * HoldService làm dưới khóa suất theo giờ DB. `sold`/`blocked` không bao giờ đổi.
     *
     * @param list<array<string,mixed>> $rows
     * @return list<array<string,mixed>>
     */
    public function withEffectiveStatus(array $rows, DateTimeImmutable $asOf): array
    {
        $now = $asOf->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s.u');

        return array_map(static function (array $row) use ($now): array {
            $expiresAt = $row['expires_at'] ?? null;
            if (
                in_array($row['status'] ?? null, ['held', 'pending_payment'], true)
                && is_string($expiresAt)
                && $expiresAt <= $now
            ) {
                $row['status'] = 'available';
            }
            return $row;
        }, $rows);
    }

    /**
     * Ghế đã chuẩn hoá + sắp theo hàng tự nhiên, cột, `seat_id`.
     *
     * @param list<array<string,mixed>> $rows
     * @return list<array<string,mixed>>
     */
    public function sorted(array $rows, bool $useRowIndex): array
    {
        $sorted = $rows;
        usort(
            $sorted,
            static fn(array $a, array $b): int => self::compareSeatPosition($a, $b, $useRowIndex)
        );

        return array_map(fn(array $row): array => $this->seat($row), $sorted);
    }

    /**
     * Cả suất có dùng `row_index_snapshot` để sắp hàng không?
     *
     * Hợp đồng (`docs/database-design.md` mục "Vị trí hàng vật lý"): chỉ dùng
     * khi snapshot ĐẦY ĐỦ, hỢP LỆ và NHẤT QUÁN — tức cả ba điều kiện:
     *   1. mọi ghế có `row_index_snapshot` và thuộc miền của cột (> 0);
     *   2. mỗi nhóm hàng (theo nhãn) chỉ có MỘT `row_index`;
     *   3. một `row_index` không đại diện cho NHIỀU nhóm hàng khác nhau.
     *
     * Mọi trường hợp còn lại — toàn NULL, trộn NULL/không-NULL, mâu thuẫn —
     * cả suất fallback về thứ tự nhãn. Cố ý KHÔNG so từng cặp ghế: một
     * comparator chuyển qua lại giữa index và nhãn sẽ vỡ thứ tự khi chỉ vài
     * ghế thiếu snapshot, và có thể chồng hai hàng lên nhau.
     *
     * @param list<array<string,mixed>> $rows
     */
    public function useSnapshotRowIndex(array $rows): bool
    {
        /** @var array<string, int> $indexByLabel label => row_index */
        $indexByLabel = [];

        foreach ($rows as $row) {
            $raw = self::snapshotRowIndex($row);

            // (1) đầy đủ + hợp lệ. NULL và ngoài miền (> 0) đều loại cả suất.
            if ($raw === null) {
                return false;
            }

            $label = (string) ($row['row_label_snapshot'] ?? '');

            // (2) một nhóm hàng chỉ có một row_index.
            if (isset($indexByLabel[$label])) {
                if ($indexByLabel[$label] !== $raw) {
                    return false;
                }
                continue;
            }

            $indexByLabel[$label] = $raw;
        }

        // (3) một row_index không đại diện cho nhiều nhóm hàng.
        return count(array_unique($indexByLabel)) === count($indexByLabel);
    }

    /**
     * Đọc `row_index_snapshot` về `int` chuẩn hoá, hoặc `null` khi vắng/quá miền.
     *
     * PDO có thể trả về `int` (SQLite, native prepare MySQL) HOẶC chuỗi số
     * (emulated prepare, `PDO::ATTR_STRINGIFY_FETCHES`). Chuẩn hoá tại MỘT chỗ
     * để hai môi trường không ra khác quyết định. Giá trị trả về CHỈ dùng cho
     * so sánh — payload trả ra ngoài giữ `null` thay vì `-1`/`0` để phân biệt
     * "không có snapshot" với "hàng đầu tiên".
     *
     * @param array<string,mixed> $row
     */
    private static function snapshotRowIndex(array $row): ?int
    {
        $raw = $row['row_index_snapshot'] ?? null;

        if ($raw === null) {
            return null;
        }

        if (!is_int($raw) && !(is_string($raw) && preg_match('/^[0-9]+$/', $raw) === 1)) {
            return null;
        }

        $value = (int) $raw;

        return ($value >= 1 && $value <= self::MAX_ROW_INDEX) ? $value : null;
    }

    /**
     * Gom ghế theo hàng. Thứ tự hàng do `$useRowIndex` quyết định:
     * - `true`  → theo `row_index_snapshot` (snapshot đầy đủ, hợp lệ, nhất quán)
     * - `false` → theo THỨ TỰ TỰ NHIÊN của nhãn
     *
     * Vì sao không để SQL lo: `ORDER BY row_label_snapshot` là so sánh CHUỖI,
     * nên `10` đứng trước `11` và trước `2`. Người dùng thấy hàng `2` bị đẩy
     * xuống dưới hàng `10`. Sửa ở consumer bằng `strnatcasecmp` — KHÔNG cần
     * JOIN bảng layout hiện tại.
     *
     * Hàng luôn được NHẬN DIỆN bằng `row_label_snapshot` (đó là nhãn hiển thị);
     * `row_index_snapshot` chỉ quyết định thứ tự, KHÔNG quyết định cách gom.
     * Nhờ vậy không bao giờ gộp hai nhãn khác nhau chỉ vì trùng `row_index`,
     * và không tách một nhãn thành nhiều hàng vì thiếu snapshot ở vài ghế.
     *
     * Tie-break xác định (cùng nhãn hoặc nhãn chữ/số trùng khi so tự nhiên):
     * `col_index` rồi `seat_id`. Nhờ vậy thứ tự lặp lại cho **cùng một** dữ
     * liệu ở HTML lẫn JSON, và qua nhiều lần tải lại vẫn y hệt.
     *
     * Batch này CHỈ cải thiện thứ tự hàng: không dựng hàng trống cho hành
     * lang, không lấy `rooms.row_count/col_count` hiện tại để tái dựng kích
     * thước layout lịch sử. Khoảng trống CỘT vẫn do `col_index_snapshot` dựng
     * lỗ hổng đúng chỗ (view đặt `grid-column`).
     *
     * @param list<array<string,mixed>> $rows
     * @return list<array{row_label:string,seats:list<array<string,mixed>>}>
     */
    public function groups(array $rows, bool $useRowIndex): array
    {
        $sorted = $rows;
        usort(
            $sorted,
            static fn(array $a, array $b): int => self::compareSeatPosition($a, $b, $useRowIndex)
        );

        $groups = [];
        foreach ($sorted as $row) {
            $label = (string) ($row['row_label_snapshot'] ?? '');
            $groups[$label]['row_label'] = $label;
            $groups[$label]['seats'][] = $this->seat($row);
        }

        return array_values($groups);
    }

    /**
     * So sánh vị trí ghế: hàng → cột → `seat_id`.
     *
     * `$useRowIndex` chọn cách so HÀNG cho **toàn bộ** lần sắp:
     * - `true`  → `row_index_snapshot` (chỉ khi `useSnapshotRowIndex()` trả true)
     * - `false` → `strnatcasecmp` trên nhãn (hành vi trước batch này)
     *
     * Hàm tĩnh (không dùng `$this`) để truyền cho `usort()` qua closure.
     *
     * @param array<string,mixed> $a
     * @param array<string,mixed> $b
     */
    private static function compareSeatPosition(array $a, array $b, bool $useRowIndex): int
    {
        $labelA = (string) ($a['row_label_snapshot'] ?? '');
        $labelB = (string) ($b['row_label_snapshot'] ?? '');

        if ($useRowIndex) {
            // Đã bảo đảm mọi dòng có giá trị hợp lệ trước khi chọn chế độ này.
            $byRow = (self::snapshotRowIndex($a) ?? 0) <=> (self::snapshotRowIndex($b) ?? 0);

            if ($byRow !== 0) {
                return $byRow;
            }

            // Cùng `row_index` KHÔNG được gộp: vẫn phân định bằng nhãn trước
            // khi xuống tới cột, để hai nhóm hàng khác nhau không trộn lẫn.
        }

        // `strnatcasecmp` cho `2` < `10` < `11`; so sánh chuỗi thuần sẽ phá vỡ khi
        // nhãn chỉ khác hoa/thường (`A` vs `a`) mà tự nhiên coi là bằng.
        $byLabel = strnatcasecmp($labelA, $labelB) ?: strcmp($labelA, $labelB);

        return $byLabel
            ?: ((int) ($a['col_index_snapshot'] ?? 0) <=> (int) ($b['col_index_snapshot'] ?? 0))
            ?: ((int) ($a['seat_id'] ?? 0) <=> (int) ($b['seat_id'] ?? 0));
    }

    /**
     * Một ghế đã ép về kiểu đã biết + nhãn trạng thái bằng chữ.
     *
     * KHÔNG đưa `hold_id`/`booking_id` ra ngoài: client không được biết ghế
     * đang thuộc về ai. `seat_id` là số nguyên để JS so khớp, không phải bí mật.
     *
     * @param array<string,mixed> $row
     * @return array<string,mixed>
     */
    private function seat(array $row): array
    {
        $status = (string) ($row['status'] ?? '');

        return [
            'seat_id' => (int) ($row['seat_id'] ?? 0),
            'code' => (string) ($row['seat_code_snapshot'] ?? ''),
            'row_label' => (string) ($row['row_label_snapshot'] ?? ''),
            'col_index' => (int) ($row['col_index_snapshot'] ?? 0),
            // `int|null`, KHÔNG phải `-1`/`0`: client phân biệt được "ghế này
            // không có snapshot vị trí" với "hàng đầu tiên". Consumer KHÔNG dùng
            // trường này để dựng DOM (DOM do server render và JS không rebuild).
            'row_index' => self::snapshotRowIndex($row),
            'seat_type' => (string) ($row['seat_type_snapshot'] ?? ''),
            'price_vnd' => (int) ($row['price_vnd'] ?? 0),
            'status' => $status,
            'status_label' => self::STATUS_LABELS[$status] ?? 'Không rõ',
            'selectable' => ($status === self::SELECTABLE_STATUS),
        ];
    }

    /**
     * @param array<string,mixed> $showtime
     * @return array<string,mixed>
     */
    public function showtime(array $showtime): array
    {
        return [
            'id' => (int) ($showtime['id'] ?? 0),
            'title' => (string) ($showtime['movie_title_snapshot'] ?? ''),
            'starts_at_display' => $this->displayTime((string) ($showtime['starts_at'] ?? '')),
            'duration_minutes' => (int) ($showtime['duration_minutes_snapshot'] ?? 0),
            'cinema_name' => (string) ($showtime['cinema_name'] ?? ''),
            'room_code' => (string) ($showtime['room_code'] ?? ''),
            'format' => (string) ($showtime['format'] ?? ''),
            'language' => (string) ($showtime['language'] ?? ''),
        ];
    }

    /**
     * `starts_at` trong DB là UTC; parse tường minh dưới UTC rồi mới chuyển sang
     * timezone hiển thị (không để PHP tự đoán múi giờ chuỗi nào).
     */
    private function displayTime(string $value): string
    {
        $parsed = DateTimeImmutable::createFromFormat(
            'Y-m-d H:i:s.u',
            $value,
            new DateTimeZone('UTC')
        );

        return ($parsed === false)
            ? ''
            : $parsed->setTimezone(new DateTimeZone(date_default_timezone_get()))->format('H:i d/m/Y');
    }

    /**
     * @param array<string,mixed> $showtime
     * @param string $label chữ "Chọn ghế" theo ngôn ngữ trang (presenter không phụ thuộc bộ dịch của Laravel)
     */
    public function pageTitle(array $showtime, string $label = 'Chọn ghế'): string
    {
        $title = trim((string) ($showtime['movie_title_snapshot'] ?? ''));

        return ($title === '') ? "{$label} — CINEVERSE" : "{$label} — {$title}";
    }
}
