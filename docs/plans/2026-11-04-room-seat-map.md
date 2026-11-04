# Sơ đồ ghế phòng (Task 5.3 batch 2) Implementation Plan

> **Cho agent thực thi:** làm theo **vertical slice TDD** (skill `tdd`): một test đỏ → code tối thiểu cho xanh → slice kế. Không viết hàng loạt test trước. Mỗi lần chạy Docker/PHPUnit/DB/test JS cần người dùng duyệt đúng lệnh trong lượt (AGENTS.md 6.2); test đỏ thì không đổi lệnh/retry, báo output thật rồi chẩn đoán. PHPUnit chạy trong container `app` của verify stack (`compose.verify.yaml`), kèm `-e CINEMA_VERIFY_SERVER_UUID=<uuid>` và `MSYS_NO_PATHCONV=1` từ Git Bash; xem `.agents/skills/run-tests/SKILL.md`. Không stage/commit/merge/push khi chưa được yêu cầu.
>
> **Điều kiện bắt đầu (đã đạt 04/11/2026):** batch 1 commit `807f02f1fbcf665ee38865f465a6fd6f4a283ac7`, Codex source-review APPROVED. Làm tiếp trên branch `feature/admin-rooms`. Không sửa code batch 1 trừ thay đổi shared contract mà batch 2 thật sự cần (đã duyệt: `postForm()` gửi mảng, `insertSeatRow()` thêm tham số tùy chọn).

**Goal:** Admin xem lưới ghế của một phòng và, theo lô, đổi loại ghế `standard`↔`vip` hoặc khóa/mở ghế (`seats.is_active`), mọi thay đổi trong một transaction có kiểm stale theo `rooms.updated_at`.

**Architecture:** Thêm một GET đọc sơ đồ và một POST ghi theo lô vào `AdminRoomController`; nghiệp vụ ghi là method mới `AdminRoomService::updateSeats()` để dùng lại helper transaction/token sẵn có. Thứ tự khóa room `FOR UPDATE` → seat_types `FOR SHARE` → seats `FOR UPDATE` (id ASC) — cùng khóa đầu với `ShowtimePublisher`, nên sửa ghế và publish suất cùng phòng tuần tự hoá. `showtime_seats` không bị chạm: suất đã publish giữ snapshot, chỉ các lần publish sau thấy sơ đồ mới.

**Tech Stack:** PHP 8.4 thuần MVC, PDO MySQL 8.4 InnoDB, PHPUnit 10.5 (verify stack), Bootstrap 5 + vanilla JS, jsdom harness (host).

**Spec:** `HANDOFF.md` Phiên 51 (phạm vi batch 2 chốt 04/11/2026); quyết định người dùng duyệt 04/11/2026 (mục dưới); `docs/requirements.md` 4.4 (hợp đồng lỗi/token batch 1); `docs/database-design.md` mục rooms/seats ("khi room đã có showtime công bố, không sửa/xóa tọa độ ghế").

## Global Constraints

- Chỉ đổi `seats.seat_type_id` và `seats.is_active`. **Không** đổi tọa độ/mã/kích thước, **không** đổi `rooms.is_active`, `rooms.layout_version`, rạp, mã/tên phòng.
- Loại ghế gán được: allowlist đúng `['standard', 'vip']`, phải `seat_types.is_active = 1` (khóa `FOR SHARE`); inactive ⇒ 409 `seat_type_unavailable`.
- Stale token = `rooms.updated_at` dạng `YYYY-MM-DDTHH:MM:SS.uuuuuuZ`, gửi qua `expected_updated_at` (chuỗi rỗng ⇔ `null`), cùng parser của `update`. Sai ⇒ 409 `stale_room`. Có ghi ⇒ `rooms.updated_at` tăng bằng `NEXT_UPDATED_AT`; không ghi gì ⇒ `unchanged`, token giữ nguyên.
- Một transaction READ COMMITTED; lỗi giữa chừng ⇒ rollback, không ghế nào đổi. Commit không xác nhận ⇒ 503 `commit_outcome_unknown` kèm `room_id`, không retry.
- `showtime_seats` không có trong bất kỳ câu ghi nào.
- `seat_ids[]` tối đa `AdminRoomService::MAX_ROWS * MAX_COLS` = **780** phần tử (chặn ở controller ⇒ 400).
- Lỗi nghiệp vụ dùng lại mã batch 1: 422 `invalid_room` + `field`, 404 `room_not_found`, 409 `stale_room` / `seat_type_unavailable` / `inconsistent_room_state`, 503 `service_unavailable`.
- Seam test: HTTP API qua `routes/web.php` thật (PHPUnit integration); **mở rộng 04/11/2026** thêm render trang (`AdminRoomPageTest`) và jsdom (`AdminRoomsPageTest.mjs`) cho phần UI.
- Comment tiếng Việt, tên tiếng Anh, PSR-12; không thêm dependency.

## Quyết định đã duyệt (04/11/2026)

1. **Không tăng `rooms.layout_version`** khi đổi loại/trạng thái ghế; `rooms.updated_at` là stale token. shortcut: version không phản ánh đổi loại/khóa ghế, cần nâng cấp khi có quy trình đổi layout (tọa độ) riêng.
2. **Đổi sang `vip` không yêu cầu price rule.** Chỉ là metadata/khả năng admin; giá VIP và bán vé VIP vẫn ngoài MVP.
3. **Mỗi request đúng một action:** `set_type` | `deactivate` | `activate`.
4. **Cho phép khóa ghế khi phòng có suất `open`**: không sửa `showtime_seats` đã publish; thay đổi chỉ ảnh hưởng các lần publish sau. UI và `docs/requirements.md` phải ghi rõ semantics này.
5. **UI phương án (a):** chỉ tải sơ đồ khi admin bấm "Xem sơ đồ ghế"; không tự fetch sau `renderDetail`; luồng detail batch 1 giữ nguyên.
6. **Mở rộng test UI:** `tests/JavaScript/AdminRoomsPageTest.mjs` và `tests/Integration/Admin/AdminRoomPageTest.php` (phạm vi ở Task 4).
7. **Branch:** tiếp tục `feature/admin-rooms`.

## Manifest được duyệt

`app/Models/Seat.php`, `app/Models/Room.php`, `app/Services/AdminRoomService.php`, `app/Controllers/AdminRoomController.php`, `routes/web.php`, `app/Views/admin/rooms/index.php`, `public/assets/js/admin-rooms.js`, `tests/Integration/Admin/AdminRoomFixtureTrait.php`, `tests/Integration/Admin/AdminRoomSeatMapTest.php` (mới), `tests/Integration/Admin/AdminRoomSeatUpdateTest.php` (mới), `tests/Integration/Admin/AdminRoomPageTest.php`, `tests/JavaScript/AdminRoomsPageTest.mjs`, `docs/requirements.md`, file plan này. Cần file khác hoặc đổi contract đã duyệt ⇒ dừng và hỏi. `TASKS.md`/`HANDOFF.md` chỉ sửa khi được cho phép.

## Review Focus

1. **Hai admin / tab cũ** — tab B lưu sau khi tab A đã sửa ⇒ 409 `stale_room`, không ghế nào của B được ghi. Test: `testStaleTokenRejectsWithoutChangingSeats` (S6).
2. **Ghế của phòng khác lọt vào lô** ⇒ 422 `field=seat_ids`, không đổi gì, không lộ ghế phòng kia tồn tại hay không. Test: `testSeatFromAnotherRoomRejectsWholeBatch` (S7).
3. **Lô có ghế đã ở trạng thái đích** — chỉ ghế thực sự đổi được đếm; tất cả đã đúng ⇒ `unchanged`, token không đổi. Test: `testMixedBatchCountsOnlyChangedSeats` (S16), `testAllSeatsAlreadyInTargetIsUnchanged` (S17).
4. **Suất đang bán** — khóa/đổi loại ghế không chạm `showtime_seats` của suất `open`. Test: `testPublishedInventoryIsNotTouched` (S18).
5. **UI báo thành công giả** — stale/lỗi mạng/`commit_outcome_unknown` không được hiện "đã lưu"; `unchanged` báo "không có thay đổi". Test jsdom S24.

---

## Thứ tự slice

Mỗi slice: (1) viết **một** test, (2) chạy, xác nhận đỏ đúng lý do (dán output thật), (3) code tối thiểu, (4) chạy lại xanh, (5) slice kế. Test xanh ngay khi viết (vì hành vi đã có từ code dùng chung, ví dụ guard) ⇒ ghi rõ "xanh ngay, bảo vệ bởi <cơ chế>", không giả "watch it fail". Hết mỗi Task chạy regression của Task đó.

Lệnh mẫu PHPUnit một test:
`docker compose -f compose.verify.yaml -p <project> exec -T -e CINEMA_VERIFY_SERVER_UUID=<uuid> app vendor/bin/phpunit --display-skipped --display-warnings --display-deprecations --display-incomplete --filter '<testName>' tests/Integration/Admin/<File>.php`

Lệnh mẫu jsdom: `NODE_PATH=storage/logs/jsdom/node_modules node tests/JavaScript/AdminRoomsPageTest.mjs`

### Task 1: API đọc sơ đồ ghế — `GET /api/admin/rooms/seats?room_id=N`

**Interfaces (Produces):**
- `Seat::findMapByRoom(int $roomId): list<array{id:int,code:string,row_label:string,row_index:int,col_index:int,seat_type_code:string,is_active:int}>` — JOIN `seat_types`, `ORDER BY row_index, col_index, id`, ép kiểu như `findByRoom()`.
- `Seat::listSeatTypesByCodes(list<string> $codes): list<array{code:string,name:string}>` — chỉ `is_active = 1`, theo thứ tự `$codes`.
- `AdminRoomService::ASSIGNABLE_SEAT_TYPE_CODES = ['standard', 'vip']`.
- `AdminRoomController::seatMap(Request $request): Response`; route GET cạnh `/api/admin/rooms/detail`.
- JSON 200: `{ok:true, room:{id,code,name,row_count,col_count,layout_version,updated_at}, seat_types:[{code,name}], seats:[{id,code,row_label,row_index,col_index,seat_type_code,is_active:bool}]}`; `updated_at` cùng định dạng detail (null khi legacy).
- Fixture: `insertSeatRow(int $roomId, string $code, int $rowIndex, int $colIndex, bool $active = true, ?int $seatTypeId = null)`; `vipSeatTypeId(): int` (fail `BLOCKED` khi DB verify không có `vip` active).

**Slices (`AdminRoomSeatMapTest`):**
- **S1** `testUnknownRoomIsNotFound` — id không tồn tại ⇒ 404 `{ok:false,error:'room_not_found'}`. Đỏ mong đợi: route chưa có (404 trang HTML, không phải JSON). Code: route + `seatMap()` dùng `findAdminById`.
- **S2** `testReturnsGridOrderedWithTypesAndInactiveSeats` — phòng 2×3, chèn B1, A2 (vip), A1 (inactive) lộn thứ tự ⇒ `array_column($seats,'code') === ['A1','A2','B1']`; A1 `is_active === false`; A2 `seat_type_code === 'vip'`; `array_keys($payload) === ['ok','room','seat_types','seats']`; `room.updated_at === '2030-03-02T03:04:05.654321Z'`; `array_column($payload['seat_types'],'code') === ['standard','vip']`; `businessRows()` trước = sau.
- **S3** `testRejectsMissingOrMalformedRoomId` — `[]`, `room_id='0'`, `room_id='abc'` ⇒ 400 `invalid_request`.
- **S4** `testGuestAndCustomerCannotReadSeatMap` — guest 401 `unauthenticated`, customer 403 `forbidden` (dự kiến xanh ngay nhờ guard `/api/admin/`).
- Regression Task 1: `AdminRoomDetailTest`.

### Task 2: API ghi lô — `POST /api/admin/rooms/seats/update`, đổi loại ghế + validate

**Interfaces (Produces):**
- `Seat::lockByRoomAndIds(int $roomId, list<int> $seatIds): list<array{id:int,seat_type_id:int,is_active:int}>` — `WHERE room_id = ? AND id IN (...) ORDER BY id FOR UPDATE`.
- `Seat::updateSeatType(int $roomId, list<int> $seatIds, int $seatTypeId): int`, `Seat::updateActive(int $roomId, list<int> $seatIds, bool $active): int` — ràng `room_id`, `updated_at = UTC_TIMESTAMP(6)`, trả số dòng.
- `Room::touchAdmin(int $roomId, ?string $expectedUpdatedAt): int` — chỉ `SET updated_at = NEXT_UPDATED_AT WHERE id = ? AND updated_at <=> ?`.
- `AdminRoomService::SEAT_ACTIONS = ['set_type', 'deactivate', 'activate']`.
- `AdminRoomService::updateSeats(int $roomId, ?string $expectedUpdatedAt, string $action, list<int> $seatIds, ?string $seatTypeCode): array{outcome:string,roomId:int,changedCount:int,updatedAt:?string}`.
- `AdminRoomController::updateSeats(Request $request): Response`. Body: `room_id`, `expected_updated_at`, `action`, `seat_ids[]`, `seat_type_code` (chỉ khi `set_type`). 200 `{ok:true, outcome, room_id, changed_count, updated_at}`.

Thứ tự trong `updateSeats()`: validate trước SQL (action ∈ `SEAT_ACTIONS`; `seat_type_code` có ⇔ `set_type` và ∈ allowlist, sai ⇒ `INVALID_INPUT field=seat_type_code`; `seat_ids` không rỗng, không trùng, sai ⇒ `INVALID_INPUT field=seat_ids`) → begin → `lockAdminById` (null ⇒ NOT_FOUND) → so token (⇒ STALE) → nếu `set_type`: `lockActiveSeatTypeId` (null ⇒ SEAT_TYPE_UNAVAILABLE) → `lockByRoomAndIds`, số dòng ≠ số id ⇒ `INVALID_INPUT field=seat_ids` → lọc id chưa ở trạng thái đích → rỗng ⇒ commit không ghi, `unchanged` → ghi ghế (affected ≠ số cần đổi ⇒ INCONSISTENT_STATE) → `touchAdmin` → `assertWritten` → commit.

Controller: `rejectFields` với `PROTECTED_FIELDS` + `UPDATE_ONLY_PROTECTED_FIELDS` + `code`, `name`; `seat_ids` phải `array_is_list`, 1..780 phần tử, mỗi phần tử chuỗi id dương ⇒ sai thì 400; `action` ∉ `SEAT_ACTIONS` ⇒ 400; `seat_type_code` có mặt mà không phải chuỗi ⇒ 400. Lỗi service qua `serviceError('update_seats', …)`.

**Slices (`AdminRoomSeatUpdateTest`, helper `body($roomId, $overrides)` mặc định `action=set_type`, `seat_type_code=vip`, `expected_updated_at=TOKEN`):**
- **S5** `testSetsVipOnSelectedSeatsOnly` — phòng 2×3, 6 ghế standard; lô [A1, B2] ⇒ 200, `array_keys === ['ok','outcome','room_id','changed_count','updated_at']`, `outcome='updated'`, `changed_count=2`, `updated_at > TOKEN` và bằng `apiToken(roomRow.updated_at)`; A1, B2 `seat_type_id = vipSeatTypeId()`; 4 ghế còn lại nguyên dòng; phòng chỉ đổi `updated_at` (`layout_version` giữ).
- **S6** `testStaleTokenRejectsWithoutChangingSeats` — token `…654320Z` ⇒ 409 `stale_room`; ghế + phòng không đổi.
- **S7** `testSeatFromAnotherRoomRejectsWholeBatch` — [ghế phòng này, ghế phòng khác] và [id không tồn tại] ⇒ 422 `{error:'invalid_room',field:'seat_ids'}`; hai phòng không đổi.
- **S8** `testRejectsDuplicateSeatIds` — `['5','5']` ⇒ 422 `field=seat_ids`.
- **S9** `testRejectsUnknownOrMissingSeatTypeCode` — `premium` và `set_type` thiếu `seat_type_code` ⇒ 422 `field=seat_type_code`.
- **S10** `testRejectsMalformedRequest` (DataProvider) ⇒ 400 `invalid_request`: thiếu `seat_ids`; `seat_ids='1'`; `[]`; `['0']`; `['x']`; `action='delete'`; `deactivate` + có `seat_type_code`; gửi kèm `row_count` / `is_active` / `layout_version` / `code`; `expected_updated_at` sai dạng.
- **S11** `testRejectsMoreThanMaxSeatIds` — 781 id ⇒ 400, `businessRows()` không đổi.
- **S12** `testUnknownRoomIsNotFound` — 404 `room_not_found`.
- **S13** `testSetTypeDoesNotRequirePriceRule` — rạp không có `price_rules` ⇒ 200 `updated` (có thể xanh ngay vì không có code kiểm giá).
- **S14** `testGuestCustomerAndBadCsrfCannotUpdateSeats` — 401/403/403/403; `businessRows()` không đổi (dự kiến xanh ngay nhờ guard).
- Regression Task 2: `AdminRoomUpdateTest`, `AdminRoomCreateTest`.

### Task 3: Khóa/mở ghế, no-op, snapshot suất đã publish

**Interfaces (Consumes):** toàn bộ Task 2; fixture thêm `insertSnapshotRow(int $showtimeId, int $seatId, int $roomId): void` (một dòng `showtime_seats` cho ghế có sẵn, track `$this->ids['showtime_seats'][] = $showtimeId` như `insertInventory`) và `snapshotRows(int $showtimeId): list<array>`.

**Slices (`AdminRoomSeatUpdateTest`):**
- **S15** `testDeactivatesAndReactivatesSeats` — `deactivate` [A1, A2] ⇒ `changed_count=2`, `is_active=0`; token mới `activate` [A1] ⇒ `changed_count=1`; GET seat map phản ánh đúng.
- **S16** `testMixedBatchCountsOnlyChangedSeats` — A1 đã inactive, `deactivate` [A1, B1] ⇒ `changed_count=1`; `updated_at` của A1 giữ giá trị fixture.
- **S17** `testAllSeatsAlreadyInTargetIsUnchanged` — `set_type standard` trên ghế standard ⇒ 200 `unchanged`, `changed_count=0`, `updated_at === TOKEN`; phòng/ghế không đổi.
- **S18** `testPublishedInventoryIsNotTouched` — suất `open` + `insertSnapshotRow` cho A1; `deactivate` A1 rồi `set_type vip` B1 ⇒ `snapshotRows` trước = sau; `showtimes` của phòng không đổi.
- **S19** `testDeactivatesWholeMaxRoomInOneRequest` — tạo phòng 26×30 qua `POST /api/admin/rooms`, `deactivate` 780 id ⇒ `changed_count=780`, 0 ghế active.
- Regression Task 3: cả `tests/Integration/Admin/AdminRoom*Test.php`.

### Task 4: UI sơ đồ ghế trên `/admin/rooms`

**View** (`app/Views/admin/rooms/index.php`): thêm `data-seat-map-api="/api/admin/rooms/seats"` và `data-seat-update-api="/api/admin/rooms/seats/update"` vào `#admin-rooms`. Trong `#admin-room-detail-panel` (**ngoài** `#admin-room-form`): nút `#admin-room-seatmap-open` "Xem sơ đồ ghế" và `<section id="admin-room-seatmap" hidden>` gồm lưới (mỗi ghế một `<button type="button" aria-pressed data-seat-id>` hiện mã ghế; VIP/đã khóa phân biệt bằng chữ, không chỉ màu), số ghế đang chọn, `<select id="rm-seat-type">` (không có `name`, option từ `seat_types` của API), nút `#admin-room-seat-set-type` "Đặt loại", `#admin-room-seat-deactivate` "Khóa ghế", `#admin-room-seat-activate` "Mở ghế", `#admin-room-seat-clear` "Bỏ chọn", và ghi chú cố định: "Thay đổi chỉ áp dụng cho các suất publish sau; suất đã publish giữ nguyên sơ đồ và giá đã chụp."

**JS** (`public/assets/js/admin-rooms.js`):
- `postForm()`: giá trị mảng ⇒ `body.append(key + '[]', v)` cho từng phần tử; giá trị chuỗi giữ nguyên hành vi cũ.
- `loadSeatMap(roomId)` chỉ gọi từ click `#admin-room-seatmap-open`; **không** gọi trong `renderDetail`/`openDetail`. Mở detail phòng khác hoặc đóng detail ⇒ ẩn và xoá sơ đồ đã tải.
- `renderSeatMap(payload)`: lưới `row_count × col_count`, ô không có ghế để trống; mọi text bằng `textContent`.
- `applySeatAction(action)` qua `runWrite()` với `seat_ids` = mảng id đang chọn, `expected_updated_at` = `room.updated_at` của lần đọc sơ đồ gần nhất. `updated` ⇒ báo "Đã cập nhật N ghế" rồi tải lại detail + sơ đồ; `unchanged` ⇒ "Không có ghế nào thay đổi"; lỗi đi qua `reportWriteFailure()` sẵn có (stale ⇒ khóa ghi + "Tải lại dữ liệu mới"; `commit_outcome_unknown`/mất mạng ⇒ khóa ghi, không báo thành công).

**Slices:**
- **S20** (`AdminRoomPageTest`) `testSeatMapToolbarAndApiAttributes` — `#admin-rooms` có `data-seat-map-api` = `/api/admin/rooms/seats`, `data-seat-update-api` = `/api/admin/rooms/seats/update`; `#admin-room-seatmap` và `#admin-room-seatmap-open` tồn tại và **không** nằm trong `//form[@id="admin-room-form"]`; danh sách `name` trong form giữ nguyên 5 trường; có ghi chú "chỉ áp dụng cho các suất publish sau".
- **S21** (jsdom) mở detail ⇒ không có call nào tới `/api/admin/rooms/seats`; số call detail như batch 1.
- **S22** (jsdom) bấm `#admin-room-seatmap-open` ⇒ đúng một GET `/api/admin/rooms/seats?room_id=<id>`; ghế có mã `<img src=x onerror=alert(1)>` hiện dạng chữ (`textContent` khớp, không có phần tử `img`).
- **S23** (jsdom) chọn 2 ghế + "Khóa ghế" ⇒ POST tới `/api/admin/rooms/seats/update`, body thô có `seat_ids%5B%5D=<id1>&seat_ids%5B%5D=<id2>` (giá trị lặp lại), `action=deactivate`, `expected_updated_at` = token đã đọc, header CSRF.
- **S24** (jsdom) phản hồi `updated` ⇒ thông báo thành công + tải lại; `unchanged` ⇒ "Không có ghế nào thay đổi", không có chữ "Đã cập nhật"; 409 `stale_room` / 503 `commit_outcome_unknown` / mạng lỗi ⇒ không có chữ "Đã cập nhật", nút ghi bị khóa.
- Regression Task 4: toàn bộ `AdminRoomsPageTest.mjs` (các check batch 1 vẫn đạt) + `AdminRoomPageTest`.
- **Docs:** `docs/requirements.md` 4.4 thêm tiểu mục batch 2 (phạm vi + 7 quyết định, semantics "chỉ áp dụng cho publish sau").
- Kiểm trình duyệt/responsive/bàn phím: bước riêng, xin phép sau automated verification.
