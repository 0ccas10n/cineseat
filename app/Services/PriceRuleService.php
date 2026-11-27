<?php

declare(strict_types=1);

namespace App\Services;

use App\Services\Pricing\IndeterminatePriceException;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Database\Connection;
use InvalidArgumentException;
use Throwable;

/**
 * PriceRuleService — chốt MỘT giá VND cho (cinema, loại ghế, định dạng, thời điểm).
 *
 * Hợp đồng đã chốt (xem docs/database-design.md mục 4, dòng price_rules):
 *
 * 1. Mốc áp giá = `starts_at` của suất, KHÔNG phải thời điểm publish.
 * 2. Mọi mốc thời gian do CALLER truyền vào. Service KHÔNG đọc đồng hồ hệ thống
 *    và KHÔNG dùng timezone mặc định của server. `cinemaTimezone` là tham số
 *    tường minh — caller chịu trách nhiệm truyền đúng timezone của `cinemaId`.
 * 3. `valid_from`/`valid_until` trong DB là UTC (schema lưu DATETIME(6) UTC);
 *    service so sánh ở UTC, giữ độ chính xác microsecond. Khoảng hiệu lực là
 *    **nửa mở** `[valid_from, valid_until)`. Một cận NULL = không giới hạn. Khi cả
 *    hai cận có mặt, `valid_from` phải nhỏ hơn `valid_until` — bằng nhau là khoảng
 *    rỗng, lớn hơn là hỏng; cả hai đều là `BROKEN_RULE` (schema không có CHECK,
 *    service tự phòng vệ trước khi xét khớp thời gian).
 * 4. `weekday_mask`: NULL = mọi ngày; 0 = không ngày nào; bit 0 = Thứ Hai …
 *    bit 6 = Chủ Nhật; miền hợp lệ 0..127. Ngoài miền = cấu hình hỏng.
 * 5. Cặp giờ: hai đầu NULL = không lọc giờ; CHỈ MỘT đầu NULL = hỏng; hai đầu
 *    BẰNG NHAU = hỏng (vì vậy không thể dùng `00:00→00:00` để nói "cả ngày");
 *    `start < end` = `[start, end)`; `start > end` = giờ `>= start` HOẶC `< end`
 *    (khoảng qua nửa đêm).
 * 6. Weekday tính theo **ngày địa phương thực tế của `startsAt`**, kể cả khi
 *    khoảng giờ qua nửa đêm. Không suy ra ngày lặp lại ở phần sau nửa đêm.
 * 7. Priority: giá trị LỚN NHẤT thắng. Chỉ một rule ở mức cao nhất thì resolve
 *    được; từ hai rule ở mức cao nhất thì ném `TIE` — kể cả chúng có cùng giá.
 *    KHÔNG tie-break bằng `valid_from`/`id`. Rule đồng hạng ở mức THẤP hơn không
 *    làm mất hiệu lực của rule thắng duy nhất ở mức cao nhất.
 * 8. Cấu hình hỏng: sau khi lọc chiều cơ bản, MỌI candidate được kiểm tra cấu
 *    hình TRƯỚC khi xét khớp thời gian; candidate hỏng → ném `BROKEN_RULE` chứ
 *    KHÔNG bị âm thầm bỏ để rơi xuống giá khác. Rule `is_active = 0` hoặc khác
 *    chiều cơ bản không bao giờ chặn resolve.
 * 9. Tiền: trả `int` VND (BIGINT). `price_vnd = 0` từ rule hợp lệ là giá hợp lệ
 *    và KHÁC với "thiếu giá" (thiếu giá → ném `MISSING`, không trả 0). Dữ liệu
 *    tiền phải là số nguyên không âm trong miền `int` PHP — kiểm TRƯỚC khi cast
 *    để không cắt phần thập phân hay tràn im lặng.
 *
 * Transaction: service KHÔNG begin/commit/rollback của caller. Publisher tương
 * lai sở hữu transaction và tự rollback khi gặp exception giá ở đây.
 *
 * API batch (`resolveForSeatTypes()`): chốt giá cho NHIỀU loại ghế của cùng
 * một rạp bằng MỘT SELECT candidate. Thuật toán chọn giá được TÁCH ra helper
 * private `resolveFromCandidates()` để `resolve()` và API batch dùng CHUNG —
 * không nhân bản logic. Mức bảo đảm của batch: mọi loại ghế trong một lời
 * gọi dùng chung read view của MỘT statement đọc `price_rules`; KHÔNG phải
 * snapshot chung với seats/movie/cinema/rules khác; KHÔNG `FOR UPDATE`; KHÔNG
 * đổi isolation; KHÔNG sở hữu transaction của caller.
 */
final class PriceRuleService
{
    /** Miền hợp lệ của weekday_mask (7 bit, bit 0 = Thứ Hai). */
    private const WEEKDAY_MASK_MAX = 127;

    public function __construct(private readonly Connection $connection)
    {
    }

    /**
     * Giá VND (int) cho một suất, theo hợp đồng ở đầu class.
     *
     * @param int                $cinemaId       ID rạp; caller tự lấy từ room của suất.
     * @param int                $seatTypeId     Loại ghế nguồn tại lúc chốt giá.
     * @param string             $format         Định dạng, khớp CHÍNH XÁC phân biệt hoa/thường.
     * @param DateTimeImmutable  $startsAt       Thời điểm bắt đầu suất (mọi timezone đều được).
     * @param string             $cinemaTimezone IANA timezone của rạp, vd 'Asia/Ho_Chi_Minh'.
     *
     * @throws IndeterminatePriceException Không xác định được duy nhất một giá.
     * @throws InvalidArgumentException   Tham số đầu vào không hợp lệ (ID, format, timezone).
     */
    public function resolve(
        int $cinemaId,
        int $seatTypeId,
        string $format,
        DateTimeImmutable $startsAt,
        string $cinemaTimezone
    ): int {
        if ($cinemaId <= 0) {
            throw new InvalidArgumentException('cinemaId phải là số nguyên dương.');
        }

        if ($seatTypeId <= 0) {
            throw new InvalidArgumentException('seatTypeId phải là số nguyên dương.');
        }

        if ($format === '') {
            throw new InvalidArgumentException('format không được rỗng.');
        }

        $timezone = $this->timezone($cinemaTimezone);

        // Mốc so sánh khoảng hiệu lực luôn ở UTC, giữ microsecond.
        $startsAtUtc = $startsAt->setTimezone(new DateTimeZone('UTC'));
        $startsAtLabel = $startsAtUtc->format('Y-m-d H:i:s.u T');

        // Ngày/giờ địa phương để xét weekday_mask và cặp giờ.
        $local = $startsAt->setTimezone($timezone);

        $candidates = $this->activeCandidates($cinemaId, [$seatTypeId]);

        return $this->resolveFromCandidates(
            $candidates,
            $cinemaId,
            $seatTypeId,
            $format,
            $startsAtUtc,
            $local,
            $startsAtLabel
        );
    }

    /**
     * Chốt giá cho NHIỀU loại ghế của cùng một rạp — MỘT SELECT candidate.
     *
     * Dùng khi publisher cần giá của mọi loại ghế trong một suất (vd ghế
     * thường + VIP): một lần đọc `price_rules`, rồi resolve từng loại ghế từ
     * tập candidate đã lấy.
     *
     * Hợp đồng (khác `resolve()` ở 2 điểm, còn lại GIỐNG HỆT):
     * - Output là map `seat_type_id => price_vnd` (int VND).
     * - Loại ghế KHÔNG có candidate vẫn có mặt trong map và ném `MISSING` —
     *   không bị âm thầm bỏ khỏi map.
     * - Bất kỳ loại ghế nào lỗi ⇒ TOÀN LỜI GỌI ném exception, KHÔNG trả kết
     *   quả một phần. Nhiều loại ghế cùng lỗi ⇒ xử lý theo ID tăng dần nên
     *   lỗi được báo là xác định.
     *
     * Mức bảo đảm: MỌI loại ghế trong lời gọi này dùng chung read view của
     * MỘT statement đọc `price_rules`. KHÔNG phải snapshot chung với seats /
     * movie / cinema / rules khác, KHÔNG `FOR UPDATE`, KHÔNG đổi isolation.
     *
     * @param list<int> $seatTypeIds Chỉ nhận ID dương; trùng bị loại, sắp tăng dần.
     *
     * @return array<int,int> Map `seat_type_id => price_vnd`.
     *
     * @throws IndeterminatePriceException Không xác định được duy nhất một giá.
     * @throws InvalidArgumentException   Tham số đầu vào không hợp lệ.
     */
    public function resolveForSeatTypes(
        int $cinemaId,
        array $seatTypeIds,
        string $format,
        DateTimeImmutable $startsAt,
        string $cinemaTimezone
    ): array {
        if ($cinemaId <= 0) {
            throw new InvalidArgumentException('cinemaId phải là số nguyên dương.');
        }

        if ($format === '') {
            throw new InvalidArgumentException('format không được rỗng.');
        }

        $timezone = $this->timezone($cinemaTimezone);

        // Validate TỪNG ID trước khi query: ID không hợp lệ phải bị chặn
        // TRƯỚC khi đọc DB, không phải sau.
        $ids = [];
        foreach ($seatTypeIds as $seatTypeId) {
            if (!is_int($seatTypeId)) {
                throw new InvalidArgumentException('seatTypeIds chỉ chứa số nguyên.');
            }

            if ($seatTypeId <= 0) {
                throw new InvalidArgumentException('seatTypeId phải là số nguyên dương.');
            }

            $ids[$seatTypeId] = $seatTypeId;
        }

        // Danh sách rỗng ⇒ trả map rỗng, KHÔNG query.
        if ($ids === []) {
            return [];
        }

        // ID tăng dần ⇒ thứ tự xử lý xác định khi nhiều loại ghế cùng lỗi.
        $ids = array_values($ids);
        sort($ids);

        $startsAtUtc = $startsAt->setTimezone(new DateTimeZone('UTC'));
        $startsAtLabel = $startsAtUtc->format('Y-m-d H:i:s.u T');
        $local = $startsAt->setTimezone($timezone);

        // MỘT SELECT cho toàn bộ loại ghế.
        $rows = $this->activeCandidates($cinemaId, $ids);

        // Chia nhóm trong service — không query lại theo từng loại ghế.
        $bySeatType = [];
        foreach ($rows as $row) {
            $bySeatType[(int) $row['seat_type_id']][] = $row;
        }

        $prices = [];
        foreach ($ids as $seatTypeId) {
            $prices[$seatTypeId] = $this->resolveFromCandidates(
                $bySeatType[$seatTypeId] ?? [],
                $cinemaId,
                $seatTypeId,
                $format,
                $startsAtUtc,
                $local,
                $startsAtLabel
            );
        }

        return $prices;
    }

    /**
     * Một SELECT lấy rule ứng viên. SQL CHỈ lọc rạp, loại ghế và `is_active`: mọi chiều còn lại (`format`,
     * khoảng hiệu lực, `weekday_mask`, cặp giờ, `priority`) do service quyết định để rule hỏng vẫn nổi lên.
     * `format` không đưa vào SQL vì collation không phân biệt hoa/thường. `ORDER BY id` chỉ để thứ tự đọc
     * tất định, không phải thứ tự ưu tiên giá.
     *
     * @param list<int> $seatTypeIds không rỗng, ID dương
     * @return list<array<string,mixed>>
     */
    private function activeCandidates(int $cinemaId, array $seatTypeIds): array
    {
        return array_values(array_map(
            static fn (object $row): array => (array) $row,
            $this->connection->table('price_rules')
                ->select([
                    'id', 'seat_type_id', 'format', 'valid_from', 'valid_until', 'weekday_mask',
                    'local_start_time', 'local_end_time', 'price_vnd', 'priority',
                ])
                ->where('cinema_id', $cinemaId)
                ->whereIn('seat_type_id', $seatTypeIds)
                ->where('is_active', 1)
                ->orderBy('id')
                ->get()
                ->all()
        ));
    }

    /**
     * Thuật toán chọn giá từ tập candidate — dùng CHUNG cho `resolve()` và
     * `resolveForSeatTypes()`.
     *
     * Thứ tự xử lý (GIỮ NGUYÊN so với `resolve()` trước khi tách):
     * 1. `format` khớp CHÍNH XÁC → bỏ qua nếu lệch.
     * 2. Kiểm cấu hình TRƯỚC khi xét thời gian → hỏng thì `BROKEN_RULE`.
     * 3. Lọc khoảng hiệu lực → weekday_mask → cặp giờ địa phương.
     * 4. Không còn ứng viên nào ⇒ `MISSING`.
     * 5. `priority` lớn nhất thắng; từ hai ứng viên ở đỉnh ⇒ `TIE`.
     * 6. Trả `price_vnd` (int VND).
     *
     * @param list<array<string,mixed>> $candidates
     *
     * @throws IndeterminatePriceException
     */
    private function resolveFromCandidates(
        array $candidates,
        int $cinemaId,
        int $seatTypeId,
        string $format,
        DateTimeImmutable $startsAtUtc,
        DateTimeImmutable $local,
        string $startsAtLabel
    ): int {
        $ids = array_map(static fn (array $r): int => (int) $r['id'], $candidates);

        $matching = [];
        foreach ($candidates as $row) {
            $ruleId = (int) $row['id'];

            // Chiều cơ bản còn lại: format khớp CHÍNH XÁC. Không trim/uppercase,
            // không dựa collation MySQL — nên '2d' hay ' 2D' không khớp '2D'.
            if (($row['format'] ?? null) !== $format) {
                continue;
            }

            // Kiểm cấu hình TRƯỚC khi xét khớp thời gian: rule hỏng phải nổi lên,
            // không được âm thầm rơi xuống rule khác.
            $problem = $this->configurationProblem($row);
            if ($problem !== null) {
                throw IndeterminatePriceException::brokenRule(
                    $ruleId,
                    $problem,
                    $cinemaId,
                    $seatTypeId,
                    $format,
                    $startsAtLabel,
                    $ids
                );
            }

            if (!$this->matchesWindow($row, $startsAtUtc)) {
                continue;
            }

            if (!$this->matchesWeekday($row, $local)) {
                continue;
            }

            if (!$this->matchesTimeOfDay($row, $local)) {
                continue;
            }

            $matching[] = $row;
        }

        if ($matching === []) {
            throw IndeterminatePriceException::missing(
                $cinemaId,
                $seatTypeId,
                $format,
                $startsAtLabel
            );
        }

        $topPriority = max(array_map(static fn (array $r): int => (int) $r['priority'], $matching));
        $top = array_values(array_filter(
            $matching,
            static fn (array $r): bool => (int) $r['priority'] === $topPriority
        ));

        // Đồng hạng ở đỉnh → không có cách chọn đúng một giá. KHÔNG tie-break.
        if (count($top) > 1) {
            throw IndeterminatePriceException::tie(
                $cinemaId,
                $seatTypeId,
                $format,
                $startsAtLabel,
                $topPriority,
                array_map(static fn (array $r): int => (int) $r['id'], $top)
            );
        }

        return $this->priceOf($top[0], $cinemaId, $seatTypeId, $format, $startsAtLabel);
    }

    /** Timezone không hợp lệ → lỗi tường minh, KHÔNG fallback về server timezone. */
    private function timezone(string $cinemaTimezone): DateTimeZone
    {
        if ($cinemaTimezone === '') {
            throw new InvalidArgumentException('cinemaTimezone không được rỗng.');
        }

        try {
            return new DateTimeZone($cinemaTimezone);
        } catch (Throwable $e) {
            throw new InvalidArgumentException(
                "cinemaTimezone không hợp lệ: '{$cinemaTimezone}'.",
                0,
                $e
            );
        }
    }

    /**
     * Cấu hình rule có hỏng không? Trả mô tả lỗi, hoặc null khi sạch.
     *
     * Gọi SAU khi đã khớp chiều cơ bản + format, TRƯỚC khi xét thời gian.
     */
    private function configurationProblem(array $row): ?string
    {
        $window = $this->windowProblem($row);
        if ($window !== null) {
            return $window;
        }

        $mask = $row['weekday_mask'] ?? null;
        if ($mask !== null) {
            $mask = (int) $mask;
            if ($mask < 0 || $mask > self::WEEKDAY_MASK_MAX) {
                return "weekday_mask={$mask} ngoài miền 0..127";
            }
        }

        $startBound = $this->timeBound($row['local_start_time'] ?? null);
        $endBound = $this->timeBound($row['local_end_time'] ?? null);

        if ($startBound['invalid']) {
            return 'local_start_time không phải giờ trong ngày hợp lệ (vd 838:59:59)';
        }

        if ($endBound['invalid']) {
            return 'local_end_time không phải giờ trong ngày hợp lệ (vd 838:59:59)';
        }

        $start = $startBound['seconds'];
        $end = $endBound['seconds'];

        if ($start === null && $end === null) {
            // Hai đầu NULL = không lọc giờ — cấu hình hợp lệ.
            return null;
        }

        if ($start === null || $end === null) {
            $only = $start === null ? 'local_start_time' : 'local_end_time';
            return "chỉ một đầu giờ NULL ({$only} NULL, đầu kia có giá trị)";
        }

        if ($start === $end) {
            return sprintf(
                'local_start_time = local_end_time (%s)',
                $this->formatClock($start)
            );
        }

        return null;
    }

    /**
     * `TIME` → số giây kể từ nửa đêm.
     *
     * Phân biệt 3 trạng thái vì chúng khác hậu quả hoàn toàn:
     * - `null`  : cột SQL NULL → không có ràng buộc giờ.
     * - `invalid: true` : có giá trị nhưng KHÔNG phải giờ trong ngày hợp lệ.
     *   MySQL `TIME` cho phép giá trị ngoài 24h (`838:59:59`) và giá trị âm, còn
     *   PHP chỉ nhận `HH:MM:SS` — nên KHÔNG đưa TIME thô vào DateTimeImmutable và
     *   KHÔNG coi là NULL (làm vậy sẽ âm thầm bỏ lọc giờ).
     * - `invalid: false`: giờ trong ngày hợp lệ.
     *
     * @return array{seconds: int|null, invalid: bool}
     */
    private function timeBound(mixed $raw): array
    {
        if ($raw === null || $raw === '') {
            return ['seconds' => null, 'invalid' => false];
        }

        if (!is_string($raw)) {
            return ['seconds' => null, 'invalid' => true];
        }

        if (preg_match('/^(?:([01][0-9]|2[0-3]):([0-5][0-9]):([0-5][0-9])(?:\.[0-9]{1,6})?)$/', trim($raw), $m) !== 1) {
            return ['seconds' => null, 'invalid' => true];
        }

        return [
            'seconds' => ((int) $m[1]) * 3600 + ((int) $m[2]) * 60 + (int) $m[3],
            'invalid' => false,
        ];
    }

    /** Định dạng lại số giây thành HH:MM:SS để thông báo lỗi đọc được. */
    private function formatClock(int $seconds): string
    {
        return sprintf(
            '%02d:%02d:%02d',
            intdiv($seconds, 3600),
            intdiv($seconds % 3600, 60),
            $seconds % 60
        );
    }

    /**
     * Khoảng hiệu lực `[valid_from, valid_until)` ở UTC.
     * Cận NULL = không giới hạn về phía đó.
     */
    private function matchesWindow(array $row, DateTimeImmutable $startsAtUtc): bool
    {
        $from = $row['valid_from'] ?? null;
        if ($from !== null && $this->toUtc($from) > $startsAtUtc) {
            return false;
        }

        $until = $row['valid_until'] ?? null;
        if ($until !== null && $startsAtUtc >= $this->toUtc($until)) {
            return false;
        }

        return true;
    }

    /**
 * * Hai cận hiệu lực có trật thứ tự không?
     *
     * Hợp đồng: khi cả hai cận có mặt thì `valid_from` phải NHỎ HƠN `valid_until`.
     * Schema không có CHECK cho điều này nên service phải tự phòng vệ. Đặc biệt
     * trường hợp hai cận BẰNG NHAU: vì khoảng hiệu lực là nửa mở `[from, until)`
     * thì khoảng đó rỗng, không bao giờ khớp được gì — âm thầm bỏ qua sẽ khiến
     * rule hỏng biến mất và giá rơi xuống rule khác.
     *
     * So sánh ở UTC, giữ microsecond (DATETIME(6)).
     */
    private function windowProblem(array $row): ?string
    {
        $from = $row['valid_from'] ?? null;
        $until = $row['valid_until'] ?? null;

        if ($from === null || $until === null) {
            return null;
        }

        $fromUtc = $this->toUtc($from);
        $untilUtc = $this->toUtc($until);

        if ($fromUtc > $untilUtc) {
            return sprintf(
                'valid_from (%s) > valid_until (%s)',
                $from,
                $until
            );
        }

        if ($fromUtc == $untilUtc) {
            return sprintf(
                'valid_from = valid_until (%s) — khoảng rỗng, không khớp được mốc nào',
                $from
            );
        }

        return null;
    }

    /** NULL = mọi ngày; 0 = không ngày nào; bit 0 = Thứ Hai … bit 6 = Chủ Nhật. */
    private function matchesWeekday(array $row, DateTimeImmutable $local): bool
    {
        $mask = $row['weekday_mask'] ?? null;
        if ($mask === null) {
            return true;
        }

        $mask = (int) $mask;

        // (int) date('N'): 1 = Thứ Hai … 7 = Chủ Nhật → trừ 1 cho bit 0 = Thứ Hai.
        return ($mask & (1 << ((int) $local->format('N') - 1))) !== 0;
    }

    /**
     * Cặp giờ địa phương.
     *
     * `start > end` là khoảng qua nửa đêm: khớp khi `>= start` HOẶC `< end`.
     */
    private function matchesTimeOfDay(array $row, DateTimeImmutable $local): bool
    {
        $start = $this->timeBound($row['local_start_time'] ?? null)['seconds'];
        $end = $this->timeBound($row['local_end_time'] ?? null)['seconds'];

        if ($start === null && $end === null) {
            return true;
        }

        $now = ((int) $local->format('H')) * 3600
            + ((int) $local->format('i')) * 60
            + (int) $local->format('s');

        // Đã loại trường hợp lệch NULL / bằng nhau trong configurationProblem().
        if ($start < $end) {
            return $now >= $start && $now < $end;
        }

        return $now >= $start || $now < $end;
    }

    /**
     * `price_vnd` → int VND.
     *
     * Kiểm dữ liệu nguyên, không âm, trong miền `int` TRƯỚC khi cast — không để
     * `(int)` cắt phần thập phân hay tràn im lặng. Giá trị ngoài miền là dữ liệu
     * hỏng, KHÔNG phải "không có giá".
     *
     * @throws IndeterminatePriceException
     */
    private function priceOf(
        array $row,
        int $cinemaId,
        int $seatTypeId,
        string $format,
        string $startsAtLabel
    ): int {
        $ruleId = (int) $row['id'];
        $raw = $row['price_vnd'] ?? null;

        if (is_int($raw)) {
            return $this->assertIntPrice($raw, $ruleId, $cinemaId, $seatTypeId, $format, $startsAtLabel);
        }

        // Tối đa 20 chữa số: đủ cho BIGINT có dấu (19) và đủ để nhận ra giá trị
        // tràn miền (20+) — phần tràn sẽ bị chặn bởi fitsInt64(), không phải
        // bị gọi nhầm là "không phải số".
        if (!is_string($raw) || preg_match('/^-?[0-9]{1,20}$/', $raw) !== 1) {
            throw IndeterminatePriceException::brokenRule(
                $ruleId,
                'price_vnd không phải số nguyên',
                $cinemaId,
                $seatTypeId,
                $format,
                $startsAtLabel
            );
        }

        if ($raw !== '' && $raw[0] === '-') {
            throw IndeterminatePriceException::brokenRule(
                $ruleId,
                "price_vnd âm ({$raw})",
                $cinemaId,
                $seatTypeId,
                $format,
                $startsAtLabel
            );
        }

        // Kiểm theo ĐỘ DÀI + THỨ TỰ TỪ ĐIỂN của chuỗi chữa số trước khi cast:
        // `(int)` bão hoà về PHP_INT_MAX khi tràn, nên kiểm sau cast sẽ không bao
        // giờ bắt được tràn. Việc này CHỈ chứng minh giá trị vừa miền — dữ liệu
        // sai (thập phân, chữ, âm) đã bị loại ở các nhánh trên.
        if (!$this->fitsInt64($raw)) {
            throw IndeterminatePriceException::brokenRule(
                $ruleId,
                "price_vnd vượt miền int PHP ({$raw})",
                $cinemaId,
                $seatTypeId,
                $format,
                $startsAtLabel
            );
        }

        return $this->assertIntPrice(
            (int) $raw,
            $ruleId,
            $cinemaId,
            $seatTypeId,
            $format,
            $startsAtLabel
        );
    }

    /** Chuỗi chữa số không dấu có vừa trong miền `int` PHP không? */
    private function fitsInt64(string $digits): bool
    {
        $max = (string) PHP_INT_MAX;
        $trimmed = ltrim($digits, '0');
        if ($trimmed === '') {
            $trimmed = '0';
        }

        return strlen($trimmed) < strlen($max)
            || (strlen($trimmed) === strlen($max) && strcmp($trimmed, $max) <= 0);
    }

    private function assertIntPrice(
        int $value,
        int $ruleId,
        int $cinemaId,
        int $seatTypeId,
        string $format,
        string $startsAtLabel
    ): int {
        if ($value < 0) {
            throw IndeterminatePriceException::brokenRule(
                $ruleId,
                "price_vnd âm ({$value})",
                $cinemaId,
                $seatTypeId,
                $format,
                $startsAtLabel
            );
        }

        if ($value > PHP_INT_MAX) {
            throw IndeterminatePriceException::brokenRule(
                $ruleId,
                'price_vnd vượt miền int PHP',
                $cinemaId,
                $seatTypeId,
                $format,
                $startsAtLabel
            );
        }

        return $value;
    }

    /** Chuẩn hoá chuỗi DATETIME(6) của DB (UTC) thành DateTimeImmutable UTC. */
    private function toUtc(string $value): DateTimeImmutable
    {
        return new DateTimeImmutable($value, new DateTimeZone('UTC'));
    }
}