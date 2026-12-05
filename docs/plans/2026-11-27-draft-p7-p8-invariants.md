> **NHÁP — CHƯA DUYỆT, CHƯA XÁC MINH.** Account 2 soạn tối 26/11/2026 (chỉ đọc source, không chạy lệnh) khi P4 chưa đóng. Kiểm lại với code trước khi dùng.

# Bất biến cần giữ khi port P7 (hold/idempotency/booking/pricing) và P8 (payment/vé/token/outbox) sang Laravel

> Phân tích chỉ đọc, làm ngày 26/11/2026 trên nhánh `feature/laravel-p4-identity`. Không sửa file, không chạy test, Docker hay DB.
> **Ký hiệu:** **[XM]** = đã đọc và xác minh trong source (có `file:line`). **[SĐ]** = suy đoán hoặc kiến thức chung về MySQL/Laravel, cần kiểm lại trước khi dựa vào.
> Đường dẫn `vendor/…` là Laravel `^13.43` đang cài trong repo (`composer.json:9`).

---

## 0. Bối cảnh rút ra từ source

- Mọi service P7/P8 hiện vẫn dùng `App\Core\Database` (PDO riêng) và `App\Legacy\Models\*` (SQL tay). Các model Eloquent của P3 có sẵn nhưng service chưa dùng. **[XM]** `app/Services/HoldService.php:7-10`, `app/Services/Payment/PaymentService.php:13-21`.
- `Database` được bind thành **một PDO mới, tách khỏi connection của Laravel**. **[XM]** `app/Providers/AppServiceProvider.php:33`. Legacy PDO chỉ đặt ERRMODE, FETCH_ASSOC và TIMEOUT. Nó không đặt `time_zone` và không đặt isolation. **[XM]** `app/Core/Database.php:69-73`.
- Connection Laravel đặt `timezone => '+00:00'` và collation `utf8mb4_0900_ai_ci`. Nó **không** có `isolation_level` và cũng không có `mask_bindings_in_exception_messages`. **[XM]** `config/database.php:9-26`.
- `config('app.timezone') = 'Asia/Ho_Chi_Minh'`, trong khi DB lưu UTC. **[XM]** `config/app.php:12`. `UtcMySqlConnection` đổi binding `DateTimeInterface` sang UTC `.u`. **[XM]** `app/Database/UtcMySqlConnection.php`. Trait `UsesUtcDatetimes` đọc và ghi theo UTC. **[XM]** `app/Models/Concerns/UsesUtcDatetimes.php:13-39`.
- Tên test bắt buộc trong roadmap **chưa có trong repo**. **[XM]**
  - `HoldRaceTest::test_two_processes_same_seat_exactly_one_wins` → test tương đương hiện có: `tests/Integration/Hold/HoldServiceRaceTest.php:44` (`testTwentySessionsRaceForOneSeat`).
  - `test_idempotent_replay_same_snapshot` → test gần nhất: `tests/Integration/Hold/HoldIdempotencyServiceTest.php:244,256`.

---

## 1. Transaction: khóa gì, kiểu khóa, thứ tự, isolation, retry

### 1.1. Khung transaction dùng chung (Hold, Booking, Payment, Idempotency) **[XM]**

| Bất biến | Nguồn |
|---|---|
| Service **tự sở hữu** transaction. Caller đang mở transaction thì ném `CALLER_TRANSACTION` (Idempotency ném `LogicException`), không dùng savepoint | `HoldService.php:538-544`, `BookingService.php:533-535`, `PaymentService.php:868-870`, `IdempotencyService.php:179-181`, `PaymentReconciler.php:40-42`. Test: `HoldServiceTest.php:233`, `IdempotencyServiceTest.php:249` |
| `SET TRANSACTION ISOLATION LEVEL READ COMMITTED` chạy **ngay trước** `beginTransaction()`, cho từng transaction | `HoldService.php:546`, `BookingService.php:536`, `PaymentService.php:871`, `IdempotencyService.php:182`, `PaymentReconciler.php:131` |
| Ngoại lệ: `OutboxWorker::claim` **không** đặt isolation, nên dùng mặc định của session (thường là REPEATABLE READ **[SĐ]**) | `app/Services/Outbox/OutboxWorker.php:71-72` |
| `writesAttempted = true` được đặt **trước** mỗi lệnh ghi, kể cả khi chưa biết có hàng tới hạn hay không | `HoldService.php:55-56,122,191,239,431,445`, `BookingService.php:51-52,116,173,239,279`, `PaymentService.php:55-56,285,341,347,676,814` |
| Commit ném lỗi hoặc trả khác `true`: có ghi ⇒ `COMMIT_OUTCOME_UNKNOWN`, không ghi ⇒ `TRANSACTION_CLOSE_FAILED`. **Không retry, không dùng lại connection** | `HoldService.php:566-584`, `BookingService.php:555-572`, `PaymentService.php:890-907`, `IdempotencyService.php:199-208` |
| Rollback ném lỗi hoặc trả khác `true` ⇒ `ROLLBACK_FAILED`, **giữ cả lỗi gốc** | `HoldService.php:587-606`, `BookingService.php:575-594`, `PaymentService.php:910-925`, `IdempotencyService.php:186-197,223-235` |
| Hai đường ra của `$work`: **ném** exception ⇒ rollback. **Trả về** exception ⇒ commit (giữ phần thu hồi hạn đã làm) rồi mới ném | `HoldService.php:525-563`, `BookingService.php:522-552`, `PaymentService.php:856-887`. Dùng cho: `HoldService.php:164-166,232-235,370`, `BookingService.php:139-142,296-299` |
| Gọi gateway hay gửi mail đều **ngoài** transaction, có guard `inTransaction()` | `PaymentService.php:766-784`, `OutboxWorker.php:119-121`, `PaymentReconciler.php:93-104`. Test: `PaymentServiceStartAttemptTest.php:78`, `OutboxWorkerTest.php:115`, `PaymentReconcilerTest.php:100` |

### 1.2. Thứ tự khóa theo luồng **[XM]**

Mutex gốc là hàng `showtimes` (`Showtime::lockById`, `FOR UPDATE`, không JOIN để tránh khóa thêm, `app/Legacy/Models/Showtime.php:153-181`). Mốc thời gian **DB now chỉ đọc sau khi đã khóa suất**.

| Luồng | Thứ tự khóa (tất cả `FOR UPDATE`, trừ chỗ ghi khác) | Nguồn |
|---|---|---|
| `HoldService::create` | showtime → (HoldExpiry: `seat_holds` tới hạn theo id tăng → ghế của từng hold) → (BookingExpiry: `bookings` tới hạn theo id tăng → **mọi** `payment_transactions` của các đơn đó theo id tăng → ghế) → `seat_holds` active của session (qua `active_session_id`) → `showtime_seats` theo `seat_id` tăng → INSERT hold, UPDATE ghế → `idempotency_keys` (câu ghi cuối) | `HoldService.php:89-141,401-404,442-448`, `HoldExpiry.php:40-58`, `BookingExpiry.php:32-62`, `SeatHold.php:51-61,133-143`, `ShowtimeSeat.php:119-135`, `PaymentTransaction.php:97-107` |
| `replace` | showtime → expiry → hold theo `public_code` → ghế của hold → khóa **hợp tập ghế cũ và mới đã sắp tăng** | `HoldService.php:160-204,389-394` |
| `release` | showtime (không đòi đang bán) → expiry → hold → ghế | `HoldService.php:221-248` |
| `BookingService::createFromHold` | showtime (đang bán) → HoldExpiry → BookingExpiry → hold theo code → ghế `held` theo `seat_id` tăng → `concessions` **FOR SHARE** → INSERT bookings, items, concessions → UPDATE ghế → UPDATE hold → `idempotency_keys` | `BookingService.php:106-199,464-494`, `Concession.php:34-51`, `ShowtimeSeat.php:206-221` |
| `cancelPending` | showtime (không đòi đang bán) → expiry → booking theo code → `payment_transactions` của đơn (id tăng) → ghế `pending_payment` → UPDATE | `BookingService.php:273-325` |
| `PaymentService::createAttempt` | showtime → booking theo code → attempt active (`active_booking_id`) → INSERT attempt → `idempotency_keys` | `PaymentService.php:665-720,733-763`, `PaymentTransaction.php:72-79` |
| `applyCreateResult`, `applyVerified` | showtime → booking theo id → **mọi** attempt của booking (id tăng) → chỉ sau đó mới INSERT `payment_notifications` (FK làm InnoDB lấy S-lock trên dòng attempt) → reviews/refunds → ghế → tickets, access token, outbox | `PaymentService.php:247-266,285-319,798-807`, chú thích ở `:36-41` |
| `PaymentReconciler::claim` | showtime (wait ≤ budget, tối đa 5s) → `innodb_lock_wait_timeout=0` cho khóa con → booking → attempts | `PaymentReconciler.php:133-156` |
| `IdempotencyService::claim` | transaction ngắn riêng: IODKU (lấy X-lock trực tiếp, không qua S-lock rồi nâng cấp) → `SELECT … FOR UPDATE` kèm `db_now` | `IdempotencyKey.php:24-54,127-134` |
| `OutboxWorker::claim` | chọn ứng viên không khóa → `FOR UPDATE SKIP LOCKED` theo id + `available_at` | `OutboxMessage.php:36-80` |

Quy tắc kèm theo **[XM]**:
- Đọc không khóa **trước** transaction chỉ để biết cần khóa suất nào. Sau khi khóa phải **đọc lại dưới khóa** và kiểm lại chủ sở hữu và suất. Nguồn: `HoldService.php:342-352,361-366`, `BookingService.php:88-93,123-126,286-292`, `PaymentService.php:206-232`, `PaymentTransaction.php:124-135`.
- Mọi UPDATE đều kèm điều kiện trạng thái cũ (và `hold_id`/`booking_id`/token). **Số dòng bị ảnh hưởng luôn được so** với số kỳ vọng; lệch ⇒ `INCONSISTENT_STATE`. Nguồn: `ShowtimeSeat.php:178-282`, `SeatHold.php:168-174`, `Booking.php:52-58,127-136`, `PaymentTransaction.php:110-122,138-225`, `IdempotencyKey.php:57-120`, `OutboxMessage.php:12,98-131`.
- Các UPDATE đều `version = version + 1`. Vì vậy MySQL luôn báo "changed rows" ≥ 1 khi khớp, dù không bật `FOUND_ROWS`. **[XM]** cho các câu SQL. Hệ quả nếu bỏ `version+1` thì affected có thể về 0 là **[SĐ]**.
- Ràng buộc DB là lớp chặn cuối **[XM]** `database/schema/mysql-schema.sql`:
  - `uq_seat_holds_showtime_active_session` trên cột generated `active_session_id` (:624,628);
  - `uq_payment_transactions_active_booking` trên `active_booking_id` (:468,475);
  - `uq_bookings_hold_id` (:144);
  - CHECK trạng thái ghế (:726-732);
  - CHECK `total = subtotal - discount`, `total ≥ 0` (:158-159).

### 1.3. Retry deadlock và lock-wait timeout **[XM]**

| Nơi | Chính sách | Nguồn và test |
|---|---|---|
| Hold, Booking (service) | **Không retry**, không có vòng retry | `HoldService.php:535-563`, `BookingService.php:530-552` |
| Idempotency `claim`/`fail` | **Không retry** 1213/1205 | `IdempotencyService.php:166-167`. Test: `IdempotencyServiceTest.php:81,103,128,578` |
| `PaymentService::applyVerified`/`deferReconcile` | Retry **đúng 1 lần** khi lỗi 1213/1205, **chỉ khi** connection không còn transaction (rollback đã xác nhận), có jitter 1–10 ms. Lần retry chạy lại toàn bộ nghiệp vụ và **không gọi gateway** | `PaymentService.php:179-194`. Test: `PaymentServiceApplyVerifiedTest.php:539,560` |
| `PaymentReconciler::claim` | Retry 1 lần khi 1213/1205 nếu còn budget. Commit không chắc chắn ⇒ không query, không retry | `PaymentReconciler.php:194-218`. Test: `PaymentReconcilerTest.php:483,507,530` |
| IPN controller | `PDOException` 1213/1205 ⇒ 503 kèm `Retry-After: 1`, **không ACK** | `PaymentController.php:224-227` |
| Đường query đối soát | Hạ `innodb_lock_wait_timeout` (0 cho khóa con), luôn phục hồi trong `finally` | `PaymentService.php:251-283`, `PaymentReconciler.php:135-156`. **[SĐ]**: MySQL có thể chặn giá trị 0 về mức tối thiểu 1 giây, cần kiểm trên 8.4 |

---

## 2. Idempotency và exactly-once

### 2.1. Idempotency HTTP (F1a) **[XM]**

1. **Claim** chạy trong transaction ngắn riêng và **commit trước** business transaction. Nguồn: `IdempotencyService.php:20-22,57-80`.
2. Mốc thời gian (lease 30 s, TTL 86 400 s) **chỉ tính bằng `UTC_TIMESTAMP(6)` trong SQL**, không dùng đồng hồ PHP. Nguồn: `IdempotencyService.php:26-27`, `IdempotencyKey.php:36-41,72-120`.
3. Bảng quyết định trên hàng đã khóa, **theo đúng thứ tự** (`IdempotencyService.php:88-119`):
   1. token của chính mình ⇒ claimed;
   2. quá TTL ⇒ reset như claim mới;
   3. hash khác ⇒ conflict;
   4. completed ⇒ replay;
   5. failed ⇒ claim lại;
   6. lease còn hạn ⇒ in_progress;
   7. còn lại ⇒ tiếp quản bằng điều kiện `lease_token <=> old` (`IdempotencyKey.php:88-97`).
4. **`complete()` là câu ghi cuối trong business transaction, trên cùng connection và khi transaction đang mở** (`IdempotencyService.php:139-148`).
   - Token lệch ⇒ `StaleIdempotencyLease` ⇒ rollback toàn bộ ⇒ controller trả 409 `request_in_progress` và **không gọi `fail()`**. Nguồn: `HoldController.php:190-192`, `BookingController.php:165-167`, `PaymentController.php:85-86`.
   - Test: `IdempotencyServiceTest.php:352,418`, `HoldIdempotencyServiceTest.php:56,105,137`.
5. **`fail()` chỉ dùng cho lỗi 4xx xác định**, sau khi đã rollback, hoặc sau khi commit mà chỉ có phần thu hồi hạn, không có resource. **Không bao giờ gọi khi `COMMIT_OUTCOME_UNKNOWN`.**
   - Nguồn: `IdempotencyService.php:150-164`, `HoldController.php:193-212`, `HoldException.php:60+`, `BookingException.php:57+`, `PaymentException.php:57+`, `PaymentController.php:96-103`.
   - Test: `HoldIdempotencyApiTest.php:210,232`, `IdempotencyServiceTest.php:503,536`.
6. **Replay dựng lại kết quả từ trạng thái hiện tại của resource**, không lưu body response.
   - Hold đọc trong **một statement** (hold + `db_now` + trạng thái hiệu lực + ghế) nên không bị xé. Nguồn: `HoldService.php:271-310`, `SeatHold.php:77-101`. Test: `HoldIdempotencyServiceTest.php:244,256`.
   - Booking replay tính trạng thái hiệu lực `expired`. Nguồn: `BookingService.php:211-231`.
   - Payment replay chỉ giải mã URL khi đơn còn trả được tiền. Nguồn: `PaymentService.php:124-141`.
   - Header `Idempotent-Replayed: true`. Nguồn: `HoldController.php:232`, `PaymentController.php:79`.
7. **Payload canonical** và **scope**:
   - Hold: tập ghế đã sắp, không khử trùng (`HoldController.php:161-171`).
   - Booking: 3 field contact thô + concessions sắp theo id (`BookingController.php:111-131`).
   - Pay: `booking_code` + `provider` (`PaymentController.php:66-67`).
   - Scope = `'session:' . user_sessions.id` (`IdempotencyService.php:37-41`). Sau P4, id này **phải là visitor id, không phải id session của Laravel**.
8. Key phải khớp `[A-Za-z0-9_-]{8,128}` và hash phải đủ 32 byte, kiểm **trước khi chạm DB**. Nguồn: `IdempotencyService.php:28,59-64`. Test: `IdempotencyServiceTest.php:473`.

### 2.2. Exactly-once trong nghiệp vụ **[XM]**

| Bất biến | Nguồn và test |
|---|---|
| Một hold active cho mỗi (session, suất): kiểm dưới khóa và có UQ trên cột generated. Gửi lại đúng tập ghế ⇒ `existing`, không gia hạn | `HoldService.php:93-105`, schema :624,628. Test `HoldServiceTest.php:174,189` |
| Một ghế chỉ thuộc một hold hoặc đơn: `assignHeld` có điều kiện `status='available'` và đếm số dòng | `ShowtimeSeat.php:178-187`, `HoldService.php:124-131`. Test `HoldServiceRaceTest.php:44,73,100` |
| Một booking cho mỗi hold: hold `consumed` ⇒ trả booking cũ (`existing`), có UQ `hold_id` | `BookingService.php:128-138`. Test `BookingRaceTest.php:45`, `BookingServiceTest.php:133` |
| Thu hồi hạn chỉ thả ghế **còn thuộc** đúng hold hoặc đơn (UPDATE có điều kiện `hold_id`/`booking_id`) | `HoldExpiry.php:12-19,42-49`, `BookingExpiry.php:46-53`. Test `BookingServiceTest.php:244`, `ExpireHoldsCliTest.php:67` |
| Đơn chỉ chuyển trạng thái một lần (`version` tăng đúng 1) | Test `BookingRaceTest.php:79` |
| Tối đa một attempt đang xử lý cho mỗi booking: pre-check dưới khóa, UQ `active_booking_id`, lỗi 1062 dịch thành `ATTEMPT_IN_PROGRESS` | `PaymentService.php:669-705`. Test `PaymentServiceStartAttemptTest.php:143` |
| Idempotency của pay được **hoàn tất trong transaction tạo attempt, trước khi gọi gateway** ⇒ lost-ack retry chỉ replay `creating`, không tạo lần hai | `PaymentService.php:707-716`. Test `PaymentServiceStartAttemptTest.php:374`, `PaymentRoutesTest.php:341,369` |
| Notification dedupe bằng UQ `(provider, event_key)`, INSERT **sau** khi khóa. Trùng + `result_code` terminal ⇒ `REPLAYED` | `PaymentService.php:285-317`, schema :403. Test `PaymentServiceApplyVerifiedTest.php:503` |
| **Ghi tiền thật trước khi phân loại**: mark succeeded, đóng attempt khác, rồi mới xét mismatch, duplicate, late hay confirm. Tất cả trong một transaction | `PaymentService.php:454-496` |
| Review có UQ `(transaction_id, reason)` được tái dùng; mỗi review tối đa một refund | `PaymentService.php:513-548`, schema :425. Test `PaymentServiceApplyVerifiedTest.php:1073` |
| Confirm: `pending_payment → confirmed` có điều kiện; ghế `pending_payment → sold` có đếm số dòng; tập ghế phải khớp `booking_items`, lệch ⇒ manual review, giữ tiền | `PaymentService.php:551-601`, `Booking.php:127-136`, `ShowtimeSeat.php:260-269`. Test `PaymentReconcilerTest.php:378` |
| Vé phát **một bộ** cho mỗi đơn, access token chỉ cho guest, một outbox với `dedupe_key = booking-confirmed:{id}:v1` (UQ), tất cả trong transaction confirm | `PaymentService.php:581-596`, `BookingAccessTokenIssuer.php:37-39`, schema :376. Test `PaymentServiceApplyVerifiedTest.php:134,818` |
| Ghép vé với raw token **theo chỉ số**: cả hai danh sách đều `ORDER BY seat_id ASC` | `TicketIssuer.php:72-75`, `BookingItem.php:65-75`, `Ticket.php:61-71` |
| Raw token chỉ nằm **trong payload outbox đã mã hóa bằng TokenVault**; DB chỉ lưu hash/ciphertext | `OutboxWriter.php:48`, `TicketIssuer.php:46-57`. Test `PaymentServiceApplyVerifiedTest.php:773` |
| IPN chỉ ACK sau khi `applyVerified` return, tức là sau commit | `PaymentController.php:211-214`. Test `PaymentRoutesTest.php:500,539,556,608` |
| Lease đối soát có fencing theo owner và hạn lease | `PaymentTransaction.php:258-286`. Test `PaymentReconcilerTest.php:190,205` |
| **Email là at-least-once, không phải exactly-once**: mail gửi xong, `markSent` mất ⇒ `lost` ⇒ gửi lại sau lease 120 s. Fencing theo `locked_by` + `attempts` | `OutboxWorker.php:105-138`, `OutboxMessage.php:12`. Test `OutboxWorkerTest.php:42,184` |

---

## 3. Tiền: tính giá, làm tròn, snapshot **[XM]**

1. **Chỉ dùng VND số nguyên**, không float, không phần trăm. **Không có chỗ nào làm tròn** trong các file đã đọc. `discount_vnd` luôn là 0 và `total = subtotal`. Nguồn: `Booking.php:26-35`, `BookingItem.php:36-39`, schema :130-132,158-159.
2. **Giá ghế được chốt lúc publish** vào `showtime_seats.price_vnd`, qua `PriceRuleService::resolveForSeatTypes` mà chỉ `ShowtimePublisher` gọi (`ShowtimePublisher.php:248`). Lúc booking **chỉ cộng snapshot đã khóa**, không tra lại `price_rules` hay layout. Nguồn: `ShowtimeSeat.php:13-17,206-221`, `BookingService.php:147-154`, `BookingItem.php:9`.
3. **Giá đồ ăn** đọc dưới `FOR SHARE` lúc tạo đơn, `line = quantity * unit` rồi snapshot. id thiếu hoặc ngừng bán ⇒ rollback cả lượt, kể cả phần thu hồi hạn. Giới hạn: tối đa 10 dòng, số lượng 1–20, không trùng id. Nguồn: `BookingService.php:418-494`, `Concession.php:27-51`. Test `BookingServiceTest.php:423-568`.
4. **Số tiền thanh toán** = `bookings.total_vnd` tại thời điểm tạo attempt. Capture có `amountVnd !==` số tiền đó ⇒ `AMOUNT_MISMATCH` (đóng đơn, review, refund). Link fake phải khớp cả `merchantRef` và `amountVnd`. Nguồn: `PaymentService.php:687,473-478,111-113`.
5. Hợp đồng của **PriceRuleService** (`PriceRuleService.php:14-60`):
   - mốc áp giá = `starts_at` của suất;
   - khoảng hiệu lực nửa mở `[from, until)` tính ở UTC, giữ micro giây;
   - weekday và cặp giờ tính theo giờ địa phương truyền vào;
   - priority lớn nhất thắng; **hòa ở đỉnh ⇒ ném `TIE`**;
   - rule hỏng ⇒ ném `BROKEN_RULE`, không âm thầm rơi xuống rule khác;
   - `price_vnd` kiểm số nguyên không âm và vừa miền int **trước khi cast** (`:541-616`);
   - **`format` so trong PHP, phân biệt hoa thường; cố ý không đưa vào SQL vì collation `ai_ci`** (`app/Legacy/Models/PriceRule.php:17-18`, `PriceRuleService.php:252`).
   - Service không mở transaction và không đọc đồng hồ.
6. **[SĐ]** `array_sum` của int tràn sẽ ra float mà không báo, chưa có guard (rủi ro thấp). Nếu dùng SQL `SUM()` khi port thì MySQL trả DECIMAL, PDO trả chuỗi, cần ép kiểu có kiểm.

---

## 4. Thời gian **[XM]**

| Bất biến | Nguồn |
|---|---|
| "Bây giờ" luôn là `SELECT UTC_TIMESTAMP(6)` đọc **sau** khi khóa suất. Service không dùng đồng hồ PHP | `HoldService.php:403-404,608-611`, `BookingService.php:366-367`, `PaymentService.php:258-259,745-746,799-800` |
| Mọi giá trị là chuỗi `Y-m-d H:i:s.u` (DATETIME(6)) và được **so sánh bằng chuỗi**, dựa vào định dạng đồng nhất. Có cả `min()` trên chuỗi | `HoldService.php:410-413`, `BookingService.php:155-159,227,260`, `IdempotencyService.php:84,97,113` |
| Hold: `hard = min(now+900, sales_close)`, `expires = min(now+300, hard)`. Gửi lại hoặc replace **không gia hạn** | `HoldService.php:33-34,109-112,195-198`. Test `HoldServiceTest.php:163,174,251` |
| Tới hạn khi `expires_at <= now`. Đang bán khi `open_at <= now < close_at` và `starts_at > now` | `SeatHold.php:138`, `Booking.php:45`, `HoldService.php:406-413`, `BookingService.php:368-374` |
| Booking: `expires = min(now+600, hold.hard_expires_at, sales_close_at)` | `BookingService.php:28,155-159`. Test `BookingServiceTest.php:102` |
| Thu hồi hạn **nằm trong transaction của request kế tiếp** (không phụ thuộc cron). CLI chỉ chọn ứng viên không khóa rồi khóa từng suất | `HoldExpiry.php:16-19`, `HoldService.php:316-328`, `SeatHold.php:151-165`, `Booking.php:144-158`, `bin/expire-holds.php:40-50` |
| Hủy đơn và bỏ giữ vẫn làm được sau khi đóng bán | `HoldService.php:207-210`, `BookingService.php:274` |
| Đọc hiển thị (`current`, `replay`) trả trạng thái hiệu lực `expired`, **không ghi** | `HoldService.php:251-269`, `BookingService.php:255-264`. Test `BookingServiceTest.php:378,644` |
| Pay: đòi `booking.expires_at ≥ now + 120 s` (chính xác tới micro giây) | `PaymentService.php:44-45,755-760`. Test `PaymentServiceStartAttemptTest.php:164,178` |
| Capture tại hoặc sau `expires_at`/`sales_close_at` ⇒ `LATE_CAPTURE` | `PaymentService.php:488-494`. Test `PaymentServiceApplyVerifiedTest.php:178,995` |
| Access token hết hạn = `showtime.ends_at + 24h` | `PaymentService.php:582` |
| Outbox: lease 120 s, backoff `[60,300,900,3600,14400]`, tối đa 6 lần, rồi `dead` | `OutboxWorker.php:26-28,180-190`. Test `OutboxWorkerTest.php:152` |
| Đối soát: lease 60 s, lần kế +30 s, grace 60 s cho `creating`, quá 24h ⇒ manual review | `PaymentReconciler.php:59,180,188`, `PaymentService.php:386-401,404` |

---

## 5. Test race/concurrency hiện có và lỗ hổng

### 5.1. Đã có (process hoặc connection thật, worker trong `tests/Support/*_worker.php`) **[XM]**

- **Hold:**
  - `HoldServiceRaceTest.php:44` — 20 session tranh 1 ghế;
  - `HoldServiceRaceTest.php:73` — hai tập ghế chồng nhau, một bên thắng trọn;
  - `HoldServiceRaceTest.php:100` — replace đồng thời được tuần tự hóa.
- **Idempotency:**
  - `IdempotencyRaceTest.php:51` — hai claim cùng key;
  - `IdempotencyRaceTest.php:104` — takeover chờ completion đang chạy rồi replay;
  - `IdempotencyRaceTest.php:139` — crash giữa business;
  - `HoldIdempotencyServiceTest.php:244,256` — replay không bị xé bởi release/expiry chạy song song.
- **Booking:**
  - `BookingRaceTest.php:45` — hai create từ cùng hold;
  - `BookingRaceTest.php:79` — cancel đua với expiry.
- **Payment:**
  - `PaymentServiceStartAttemptTest.php:143`;
  - `PaymentServiceApplyVerifiedTest.php:818` — 10 capture đồng thời;
  - `PaymentServiceApplyVerifiedTest.php:847,860,882,898,924,947,995,1034,1057,1073,1092,1130`;
  - `PaymentReconcilerTest.php:100,190,205,467`.
- **Outbox:** `OutboxMessageModelTest.php:29` (SKIP LOCKED với connection khác), `OutboxWorkerTest.php:184`.
- **Fault injection** (lỗi commit/rollback, mất ack) qua subclass PDO: `IdempotencyServiceTest.php:153,194,219,269,600`, `HoldIdempotencyApiTest.php:232,264`, `PaymentRoutesTest.php:539,556,608`, `OutboxWorkerTest.php:77,99`.
- Worker hiện **tự tạo PDO thô, không boot Laravel**: `tests/Support/hold_worker.php:36-42`.

### 5.2. Bất biến chưa có test (dò theo tên test và grep; cần kiểm lại trước khi kết luận) **[SĐ]**

1. **Isolation thực tế là READ COMMITTED bên trong transaction của Hold/Booking/Payment.** Grep `transaction_isolation` trong `tests/` không thấy test nào (chỉ có `AuditLoggerTest`). **[XM]** cho kết quả grep.
2. **Reconnect giữa `SET TRANSACTION` và `BEGIN`** làm mất isolation. Đây là bẫy riêng của Laravel, xem mục 6.
3. **Transaction lồng của Laravel** (`DB::transaction` bọc ngoài, tạo savepoint) phải bị từ chối bằng `CALLER_TRANSACTION`. Test hiện có chỉ dùng `beginTransaction()` của PDO thô.
4. **Biên hạn hold đúng tới micro giây** (`expires_at == now`). Payment đã có test biên (`StartAttempt:178`, `ApplyVerified:178`), hold chưa thấy.
5. **Race nhiều process giữa booking create và hold của session khác** trên ghế vừa hết hạn. Hiện chỉ có test tuần tự (`BookingServiceTest.php:218,244`).
6. **Hai request song song cùng Idempotency-Key trên route booking và pay.** Race chỉ có ở mức `IdempotencyService` dùng chung.
7. **Giá đồ ăn đổi song song với tạo đơn** (bảo vệ bằng `FOR SHARE`): không thấy test race.
8. **Ghép vé với raw token theo `seat_id`**: không chắc test `PaymentServiceApplyVerifiedTest.php:62` có kiểm đúng cặp hash ↔ vé hay không.
9. **Queue thay outbox** (E7): chưa có test nào, các test Review Focus 3 vẫn là dự kiến.
10. **Email trùng sau khi mất `markSent`** là hành vi theo thiết kế (at-least-once) nhưng chưa có test nêu rõ. Khi chuyển sang queue cần ghi rõ semantics này.

---

## 6. Bẫy khi chuyển sang Eloquent và `DB::transaction`

### 6.1. Đã xác minh trong `vendor/` hoặc trong repo

| # | Bẫy | Bằng chứng | Cách giữ bất biến |
|---|---|---|---|
| T1 | `transaction()` **bỏ qua giá trị trả về** của `commit()`/`rollBack()`. Test hiện có kiểm trường hợp commit/rollback trả `false` | `vendor/.../ManagesTransactions.php:54`. Test: `OutboxWorkerTest.php:77,99`, `IdempotencyServiceTest.php:269` | Viết helper transaction riêng gọi `DB::beginTransaction/commit/rollBack` trong try/catch, phân loại lỗi như cũ. Hoặc người dùng quyết định đổi assertion "trả false" (trái E10) |
| T2 | Callback ném lỗi ⇒ Laravel tự `rollBack()`; rollback lỗi thì **lỗi gốc bị mất** | `ManagesTransactions.php:84-118` | Không dùng `DB::transaction` cho các service này. Giữ `ROLLBACK_FAILED` kèm lỗi gốc |
| T3 | `attempts > 1` sẽ **retry cả closure**, kể cả khi lỗi concurrency xảy ra **lúc commit** | `ManagesTransactions.php:238-253` | **Luôn `attempts = 1`.** Retry chỉ ở `applyVerified` và reconciler, viết tay như hiện nay |
| T4 | Commit mất connection ⇒ `pdo = null` ⇒ query kế tiếp **tự reconnect** | `ManagesTransactions.php:254-262` | Sau `COMMIT_OUTCOME_UNKNOWN`, không chạy thêm query hay `fail()` trong request đó, giữ như controller hiện tại |
| T5 | Ngoài transaction (theo bộ đếm của Laravel), query lỗi lost-connection được **chạy lại sau reconnect** | `vendor/.../Connection.php:1018-1027` | **Không bao giờ** gọi `getPdo()->beginTransaction()` rồi chạy query qua `DB::`: bộ đếm vẫn là 0, query chạy lại ở chế độ autocommit trên connection mới ⇒ ghi lẻ một phần. Mỗi transaction chỉ dùng một API |
| T6 | `SET TRANSACTION ISOLATION LEVEL` chỉ áp cho transaction kế tiếp. Nếu `beginTransaction` phải reconnect thì mất ⇒ chạy REPEATABLE READ **[SĐ: cơ chế reconnect khi begin]** | `MySqlConnector.php:96-97` hỗ trợ `isolation_level` (SET SESSION) | Đặt `'isolation_level' => 'READ COMMITTED'` trong `config/database.php` **và** giữ lệnh SET trước mỗi transaction. Cần quyết định: lệnh này đổi luôn isolation của `OutboxWorker::claim`, queue, session và cache |
| T7 | `sharedLock()` sinh `lock in share mode`. `SKIP LOCKED` và `FOR UPDATE OF t` phải truyền chuỗi | `MySqlGrammar.php:378-385` | `->lock('for update skip locked')`. `lock in share mode` tương đương `FOR SHARE` trên MySQL 8 **[SĐ]** |
| T8 | `QueryException` có `errorInfo`, nhưng **message chứa SQL và binding** (token nhị phân, email) | `QueryException.php:58-71`; option `mask_bindings_in_exception_messages` ở `Connection.php:871` | Bật mask. Context exception hiện ghép `getMessage()` vào `commit_error`/`rollback_error` (`HoldService.php:580,599`). `ExceptionSummary` thì an toàn (`app/Core/ExceptionSummary.php:13-15`) |
| T9 | `DeadlockException` (lỗi lồng) extends `PDOException`, nhưng `errorInfo[1]` có thể rỗng **[SĐ]** | `DeadlockException.php:7`, `ManagesTransactions.php:89-104` | Không để `applyVerified` chạy lồng. Giữ check `CALLER_TRANSACTION` bằng cả `DB::transactionLevel() > 0` và `getPdo()->inTransaction()` |
| T10 | `Eloquent\Builder::update()` **tự thêm `updated_at` theo đồng hồ PHP** | `Eloquent/Builder.php` `addUpdatedAtColumn` (~:1464) | Câu ghi có điều kiện nên dùng `DB::table()` hoặc truyền `updated_at = $now` (DB now) tường minh. `$model->save()` chỉ `WHERE id` nên **mất điều kiện trạng thái**: cấm dùng cho chuyển trạng thái |
| T11 | P3 cast `status` thành **enum**: `SeatHold` (`HoldStatus`), `Booking.php:22`, `PaymentTransaction.php:24`, `ShowtimeSeat.php:26`, `Showtime.php:24`, `Ticket.php:20` | `app/Models/*` | Mọi chỗ `=== 'active'`, `in_array(…, true)`, `match((string) $x['status'])` sẽ sai hoặc ném `Error` (`HoldService.php:368`, `BookingService.php:128-145`, `PaymentService.php:424-486`…). Đường khóa và quyết định nên đọc bằng `DB::table` (mảng hoặc chuỗi thô), hoặc so `->value` một cách nhất quán |
| T12 | P3 cast thời gian thành `immutable_datetime` | `SeatHold`, `Booking.php:23-26`, `PaymentTransaction.php:25-34` | `(string) $carbon` mất `.u` **[SĐ: theo `toStringFormat` mặc định]** ⇒ phá so sánh chuỗi, phá `min()` (`BookingService.php:155-159`) và đổi JSON `expiresAt`. Đường khóa dùng giá trị thô (`getRawOriginal()` hoặc query builder) |
| T13 | `app.timezone = Asia/Ho_Chi_Minh` | `config/app.php:12` | Truyền chuỗi `now()->toDateTimeString()` vào SQL sẽ lệch 7 giờ (chuỗi không qua `UtcMySqlConnection`). Chỉ dùng DB now đã đọc, hoặc `DateTimeInterface` |
| T14 | Cột generated `active_session_id`, `active_booking_id` không được ghi | schema :468,624. Đã guarded ở `SeatHold`, `PaymentTransaction.php:17` | Không `replicate()`, không insert từ `toArray()`. Lookup phải dùng cột `active_*` để đi qua UQ index (`SeatHold.php:56`, `PaymentTransaction.php:76`) |
| T15 | Collation `utf8mb4_0900_ai_ci` (không phân biệt hoa thường) trên `public_code`, `format`, `route`… | schema :28,122 | Giữ regex `[0-9a-f]{48}` **trước** query (`HoldService.php:45,344`, `BookingService.php:35,88`, `PaymentController.php:53`). FormRequest không được nới lỏng regex này. `format` giữ so sánh trong PHP |
| T16 | Cột BINARY (`lease_token`, các hash) | schema :251-259 | Không cast. So sánh `===` (`IdempotencyService.php:94`). Không `toJson()` (chuỗi nhị phân không phải UTF-8), giữ `$hidden`. Giữ ngữ nghĩa `<=>` khi token cũ là NULL (`IdempotencyKey.php:93`) |
| T17 | `whereIn([])` không ném lỗi (sinh `0 = 1`), trong khi legacy ném lỗi | `ShowtimeSeat.php:285-291` | Giữ guard `!== []` ở caller (`HoldExpiry.php:43`, `BookingExpiry.php:47`…) và vẫn so số dòng bị ảnh hưởng |
| T18 | Hai connection | `AppServiceProvider.php:33`; `complete()` kiểm cùng PDO ở `IdempotencyService.php:142` | Trong **một** transaction, mọi lệnh phải trên cùng connection: `complete()`, HoldExpiry, BookingExpiry, TicketIssuer, OutboxWriter. Code cũ và code mới **được phép chạy song song trên hai connection khác nhau**, vì khóa nằm ở DB |
| T19 | Queue mặc định của framework: `database`, `after_commit = false`, connection null (connection mặc định). `phpunit.xml` không đặt `QUEUE_CONNECTION` | `vendor/laravel/framework/config/queue.php:16,40,44`, `phpunit.xml` | Không bật `after_commit` và không dùng `sync` (job chạy ngay trong transaction ⇒ gửi mail trong transaction, vi phạm `OutboxWorker.php:119-121`). Thêm `config/queue.php` có ghi chú lý do |
| T20 | `jobs.payload` là JSON không mã hóa; `failed_jobs` lưu payload kèm exception | — **[SĐ]** về nội dung `failed_jobs` | Payload job chỉ được chứa **ciphertext của TokenVault** (giữ `OutboxWriter.php:48` và E9), không chứa raw token. `ShouldBeEncrypted` dùng `APP_KEY`, không thay được TokenVault |
| T21 | Queue không có UQ dedupe | schema :376 | Exactly-once khi enqueue dựa vào `confirmPending` có điều kiện trong transaction. `ShouldBeUnique` dùng cache lock ngoài transaction nên không thay được |
| T22 | Worker trong test race phải boot Laravel (E10) | `hold_worker.php:36-42` | Worker phải dùng cùng cấu hình isolation, timezone và mask như app |
| T23 | Mẫu "trả exception để commit" | `HoldService.php:559-561` | Nếu dùng `DB::transaction`, **trả về** exception, không ném, nếu không phần thu hồi hạn sẽ bị rollback |

### 6.2. Khác biệt PDO **[SĐ]**

Laravel mặc định `ATTR_EMULATE_PREPARES = false` và `STRINGIFY_FETCHES = false`; legacy dùng mặc định của pdo_mysql (emulate). Với PHP 8.4, số nguyên trả về là int ở cả hai cách. DATETIME luôn là chuỗi có 6 chữ số thập phân. Cần chạy lại `PriceRuleServiceTest` (nhánh `is_int`/chuỗi ở `PriceRuleService.php:551-567`).

---

## 7. Chia P7, P8 thành task nhỏ (mỗi task ≤ ~10 file), thứ tự an toàn

**Nguyên tắc:** mỗi transaction nằm trọn trên một connection (T18). Port theo **chuỗi khóa**, không theo bảng. Test race được port **cùng** service. Mỗi bước cần người dùng duyệt chạy PHPUnit trong lượt đó.

### P7

| Task | Nội dung | File (ước lượng) | Điều kiện xong |
|---|---|---|---|
| **P7.0** Hạ tầng transaction | `ServiceTransaction` (helper): kiểm caller transaction (cả `transactionLevel` lẫn PDO), SET isolation, theo dõi `writesAttempted`, phân loại commit/rollback, mẫu trả exception. Quyết định T6 (`isolation_level`) và T8 (mask). Chưa đổi service nào | helper, `config/database.php`, test helper với PDO lỗi, `tests/Support` boot Laravel cho worker ≈ 5 | Test: commit trả false hoặc ném lỗi ⇒ UNKNOWN; rollback lỗi giữ lỗi gốc; transaction lồng bị từ chối; `@@transaction_isolation` = RC trong transaction (bù 5.2.1–5.2.3) |
| **P7.1** Idempotency | `IdempotencyService` trên connection Laravel: SQL IODKU/UPDATE giữ nguyên qua `DB::` (không qua Eloquent); `complete()` nhận Connection. Port `IdempotencyServiceTest`, `IdempotencyRaceTest`, `idempotency_worker` | ≈ 6 | Assertion giữ nguyên. Controller cũ vẫn dùng bản legacy trên PDO cũ (bảng dùng chung, khóa ở DB) |
| **P7.2** Hold core | `HoldService` + `HoldExpiry` + `BookingExpiry` (**phải đi cùng nhau**, vì BookingExpiry khóa cả `payment_transactions` trong cùng transaction), dùng truy vấn khóa qua `DB::table` (T10–T12). Bản legacy của hai expiry chuyển vào `app/Legacy` cho `BookingService` cũ dùng tạm | ≈ 6 + `HoldServiceTest` | Giữ đúng thứ tự khóa ở 1.2; mọi UPDATE so số dòng; **thêm test biên micro giây cho hold** (5.2.4) |
| **P7.3** Race hold | Port `HoldServiceRaceTest`, `HoldIdempotencyServiceTest`, `ExpireHoldsCliTest`, `hold_worker` (boot Laravel). Đặt tên `HoldRaceTest::test_two_processes_same_seat_exactly_one_wins` như roadmap, hoặc alias tới `:44` | ≈ 5 | Race chạy bằng process thật, không `RefreshDatabase` |
| **P7.4** Hold HTTP | FormRequest + `HoldController` Laravel + route. Luồng idempotent **không** bọc business transaction trong middleware: claim → commit → business → `fail()` chỉ khi 4xx xác định | ≈ 6 + `HoldApiTest`, `HoldIdempotencyApiTest` | 409, 410, 503 `commit_outcome_unknown` và header replay không đổi |
| **P7.5** Booking core | `BookingService` (dùng expiry mới), concessions `sharedLock()`, items/concessions snapshot. Bỏ bản expiry legacy nếu không còn ai gọi | ≈ 5 + `BookingServiceTest`, `BookingRaceTest`, `booking_worker`, `ExpireBookingsCliTest` | **Thêm** race: booking create vs hold create ở session khác (5.2.5); idempotent booking song song (5.2.6) |
| **P7.6** Booking HTTP | FormRequest + `BookingController` + route (canonical hash giữ ở `BookingController.php:111-131`) | ≈ 5 + `BookingApiTest`, `ConcessionApiTest` | JSON lỗi giữ nguyên |
| **P7.7** Pricing | `PriceRuleService` đọc qua query builder, **chỉ khi** `ShowtimePublisher` (P6) đã port; nếu chưa thì để nguyên | ≈ 3 + 2 test | `format` vẫn so trong PHP; nhánh int/chuỗi của giá có test |
| **P7.8** Dọn dẹp | Xóa class legacy của module, đối chiếu số test của full suite | ≤ 10 | Ghi rõ baseline ± số test |

### P8 (giữ bảng `outbox_messages` cho tới P8.5, đổi sang queue ở bước riêng)

| Task | Nội dung | File | Điều kiện xong |
|---|---|---|---|
| **P8.1** Start attempt | `startAttempt`, `createAttempt`, `applyCreateResult` trên helper P7.0; gọi gateway ngoài transaction; `complete()` trước gateway | ≈ 4 + `PaymentServiceStartAttemptTest`, `payment_worker` | Test `:78,143,178,374` giữ nguyên |
| **P8.2** applyVerified | Retry 1 lần khi 1213/1205 (viết tay, `attempts = 1`), khóa theo thứ tự rồi mới INSERT notification, review/refund. `TicketIssuer`, `BookingAccessTokenIssuer`, `OutboxWriter` (vẫn ghi bảng outbox) **cùng connection** | ≈ 8 | Port `PaymentServiceApplyVerifiedTest` (file lớn, có thể chia 2 lượt) + `payment_apply_worker` |
| **P8.3** Reconciler | `PaymentReconciler` (lock wait timeout, lease, budget) | ≈ 3 + `PaymentReconcilerTest` | Test `:483,507,530,749` giữ nguyên |
| **P8.4** Route payment | `PaymentController` Laravel: pay (CSRF), IPN **ngoài CSRF và session**, route fake vắng mặt ở production; ACK chỉ sau commit | ≈ 6 + `PaymentRoutesTest`, `CsrfCoverageTest` | Review Focus 5 + `test_fake_routes_absent_in_production` |
| **P8.5** Outbox → queue (E7) | `config/queue.php` (database, `after_commit = false`), job `SendBookingConfirmedMail` chỉ mang ciphertext TokenVault, Mailable Blade, tries 6 + backoff giữ nguyên. Dispatch trong transaction confirm thay `OutboxWriter` | ≈ 7 | `PaymentConfirmQueueTest::test_job_absent_when_confirm_transaction_rolls_back`, `test_job_present_after_commit`; port `:773` sang bảng `jobs`/`failed_jobs` (T20); đúng một job cho 10 capture đồng thời (port `:818`, T21) |
| **P8.6** Worker, mail, dọn dẹp | Xóa `OutboxWorker`/`bin/worker.php` theo E7; port `BookingConfirmedEmailTest`, `WorkerCliTest` (heartbeat chuyển sang P10); dữ liệu cũ trong `outbox_messages` giữ nguyên (AGENTS 3.4) | ≤ 10 | Ghi rõ email là at-least-once (5.2.10) |

**Thứ tự an toàn:** P7.0 → P7.1 → P7.2 → P7.3 → P7.4 → P7.5 → P7.6 → (P7.7 sau P6) → P7.8 → P8.1 → P8.2 → P8.3 → P8.4 → P8.5 → P8.6.

Lý do sắp như vậy:
- Idempotency đi trước mọi service gọi `complete()`.
- HoldExpiry và BookingExpiry đi cùng HoldService (một transaction).
- Payment đi sau Booking, vì BookingExpiry đã đóng attempt từ P7.2.
- Queue thay outbox đi sau cùng, khi luồng confirm đã chạy ổn trên Laravel với bảng outbox cũ. Như vậy hai rủi ro "port transaction" và "đổi cơ chế email" không dồn vào cùng một commit.

**Cần người dùng quyết định trước khi code:**
1. **T1:** giữ assertion "commit/rollback trả false" (cần helper riêng) hay chấp nhận đổi assertion (trái E10)?
2. **T6:** có đặt `isolation_level` cho cả connection không? Lệnh này kéo theo outbox, queue, session, cache.
3. **T11/T12:** đường khóa đọc bằng query builder (giá trị thô), hay sửa cast của model P3?
4. **E7:** payload job mang ciphertext của TokenVault, hay giữ `outbox_messages` làm nguồn sự thật và job chỉ mang id?
