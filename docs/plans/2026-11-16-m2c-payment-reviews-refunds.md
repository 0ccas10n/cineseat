# M2c — late/duplicate/amount mismatch → `payment_reviews` + `refunds.requested` (TASK 9.3) Implementation Plan

> **Plan đã được người dùng duyệt, bổ sung D2/N1/N2/L1–L3/F1–F3 ngày 16/11/2026.** Codex triển khai native trong lượt được giao; chỉ exec verify stack, DB test qua fixture; không lifecycle, stage/commit, migration/seed hay dọn residue. Hai test P10/F1 đã đỏ trên code M2b trước khi sửa production. Các kiểm chứng khác chỉ ghi hoàn tất khi có output thật.

**Goal:** Thay nhánh "mọi ca ngoài phạm vi ⇒ `deferred_review` rồi ném `OUTCOME_REQUIRES_REVIEW`"
(M2b) bằng phân loại **2 bước, đầy đủ và dứt điểm** (D1): bước 1 ghi nhận tiền thật (mọi `CAPTURED`
trừ attempt đã `succeeded`), bước 2 phân loại theo trạng thái booking. Mọi notification kết thúc ở
1 trong 8 `result_code` cuối — `confirmed`, `failed_by_gateway` (không đổi từ M2b), `replayed`
(mở rộng — không chỉ dùng cho trùng `event_key` mà còn cho tín hiệu lặp khác `event_key` cùng tiền,
D3), `late_capture`, `duplicate_capture`, `amount_mismatch`, `unknown_outcome`, `ignored` — không
còn ca nào rơi vào `deferred_review` kể từ batch này. Đúng 3 lý do có `refunds.requested` —
`late_capture`/`duplicate_capture`/`amount_mismatch` — khớp tên TASKS 9.3; `unknown_outcome` chỉ
tạo `payment_reviews`, KHÔNG tạo `refunds` (D11, sửa sau review — tiền chưa chắc cần hoàn khi còn
mơ hồ). Đồng thời: (a) giải quyết nợ chuyển tiếp — dòng `deferred_review` cũ bị UQ chặn gửi lại giờ
xử lý lại được (D5); (b) **sửa 1 bug thật trong code M2b đã commit** (`confirm()` không kiểm hạn —
H3/D4, xem dưới).

**Architecture:** 2 Model mới (`PaymentReview`, `Refund`), 1 method mới trên `PaymentTransaction`
(`markSucceededFromTerminal` — H1), 1 Service mới (`RefundService`, khuôn `TicketIssuer`/
`OutboxWriter` của M2b — `Database` ở constructor, không `PDO $tx`). `PaymentService::applyVerified()`
viết lại phần rẽ nhánh thành 2 bước (D1): bước 1 luôn ghi `captured_amount_vnd` thật lên `attempt`
khi nó chưa `succeeded` (từ `pending`/`unknown` qua `markSucceeded` sẵn có, hoặc từ `failed`/
`expired` qua `markSucceededFromTerminal` mới — H1); bước 2 đọc trạng thái `booking` (D2: confirm luôn khi đủ điều kiện) để quyết `confirmed`/`late_capture`/
`duplicate_capture`/`amount_mismatch`. Trùng khóa UQ `(provider,event_key)` xử lý NGUYÊN trong
transaction đang mở (D5), có retry-once khi deadlock (D6).

**Tech Stack:** PHP 8.4 MVC thuần, PDO MySQL 8.4 InnoDB, PHPUnit 10.5 trên verify stack
`cbcancelapiverify20261030a` (DB `cinema_booking_test`). Không HTTP/route trong batch này.

**Spec:** roadmap mục "M2" (dòng 273–298); `docs/requirements.md` Q3/D3 (strict deadline); dòng 202;
`docs/database-design.md` mục 5 (`payment_reviews`/`refunds`, dòng 104–105; CHECK
`ck_payment_transactions_failed_or_expired_no_captured` dòng 109–110 — **đọc lại cẩn thận: CHECK
chỉ ràng buộc DÒNG SAU khi UPDATE, không cấm transition `failed`/`expired` → `succeeded` trong CÙNG
câu UPDATE, vì điều kiện `status NOT IN ('failed','expired')` đã đúng ngay khi `status` vừa đổi
thành `succeeded`** — bản plan trước đọc SAI điều này, xem D1/H1); mục 6 (chuẩn khóa); mục 8 (dòng
334–335); `docs/integration-plan.md` P10, P11, P12, P13, P15 ("không bỏ sót tiền chỉ vì local
expired"), P16, P17, P18, P21, R01; migration `2026_10_19_004...` (UQ `active_booking_id` thêm ở
migration `2026_11_16_009...`, M2a — generated column `active_booking_id = booking_id` khi
`status ∈ {creating,pending,unknown}`, **tối đa 1 attempt active mỗi booking tại một thời điểm** —
dùng để loại bỏ 1 nhánh sai ở bản trước, xem H2); `TASKS.md` 9.3 + phần còn lại 9.9; plan M2b
`docs/plans/2026-11-16-m2b-payment-confirm-core.md`. HANDOFF Phiên 62.

**Nền:** HEAD hiện tại = `89be3bb` (M2b đóng). Branch mới `feature/m2c-payment-review-refund` tách
từ `89be3bb`. **Không migration mới.**

## Global Constraints

### Chốt bổ sung từ người dùng (Codex nhận ngày 16/11/2026)

- D2 thay thế: còn hạn, capture đúng tiền thì confirm luôn, kể cả attempt terminal và có attempt khác active. Không dùng D2 cũ để chuyển sang `unknown_outcome`.
- F1 HIGH: CHỈ ở nhánh confirm (bước 2 D1), ngay trước `confirmPending`, đọc `BookingItem::findSeatIdsByBooking()` sẵn có, map `seatId` và so sánh chính xác với `lockByBooking()` (hai danh sách int đã tăng dần). Lệch ⇒ `INCONSISTENT_STATE`, rollback toàn transaction, bao gồm bước 1 ghi nhận capture. Áp dụng cả confirm từ attempt terminal; không thêm method/path. Test đỏ trên đơn hai item chỉ còn một allocation đúng đơn; sau sửa phải ném lỗi, 0 vé, booking còn pending_payment, attempt không succeeded.
- F2 MEDIUM: lúc hai worker đang chờ khóa showtime của coordinator, đọc `performance_schema.data_locks` để xác nhận worker apply chưa giữ khóa trên `payment_transactions`/`payment_notifications`. Mutation đưa `insertReceived` trước khóa showtime phải đỏ tất định; bỏ mutation và chạy xanh, giữ output thật cả hai lần.
- F3 LOW: `recordUnmatchedNotification` đóng transaction với mọi `Throwable`; chỉ nuốt duplicate khi là `PDOException` 1062 đúng UQ event. Test unmatched ref với `rawSafe` chứa byte UTF-8 lỗi phải ném lỗi và connection không còn transaction.
- N1: so deadline bằng `now >= expires_at` (bằng hạn là hết hạn); kiểm cả mốc bằng nhau bằng clock fixture cố định.
- N2: retry-once 1213/1205 là policy roadmap để phòng tranh chấp với luồng khác; test tiêm 1213 ở lần đầu, lần hai thành công, không trùng notification/review/refund. Hai reprocessor cùng suất bị mutex tuần tự hóa; test hai process chỉ chứng minh không trùng/không treo.
- L1: D3 coi cùng gateway khi một trong hai ID là NULL hoặc hai ID bằng nhau; vẫn phải khớp captured_amount_vnd.
- L2: local close attempt khác sau amount_mismatch là nợ M2d, ghi rõ trong rủi ro; không thêm path ở batch này.
- L3: danh sách test cuối bên dưới là nguồn đếm; báo số thực tế từ PHPUnit khi bàn giao, không dùng ước lượng cũ.

Các chốt ở đây thay thế mô tả cũ mâu thuẫn bên dưới; chưa đánh dấu việc triển khai/verification đã hoàn tất.

- Không HTTP/route nào trong batch này.
- Không migration mới.
- **Mọi mutation (attempt/booking/seats/review/refund) của một notification nằm trong ĐÚNG MỘT
  transaction.**
- **Không bịa số tiền** — `refunds.amount_vnd` luôn từ `notification->amountVnd` (D10).
- **Không cấp vé/token/outbox** ở bất kỳ nhánh nào ngoài `confirmed`.
- **Không duyệt/thực thi refund** — `status` luôn dừng ở `requested`, `requested_by=NULL`.
- **`unknown_outcome` KHÔNG BAO GIỜ tạo `refunds`** trong batch này (D11, sửa sau review).
- Comment tiếng Việt, tên tiếng Anh, PSR-12, không dependency mới, LF.
- Không sửa `BookingService`/`BookingController`/`routes/web.php`/migration cũ/`TicketIssuer`/
  `BookingAccessTokenIssuer`/`OutboxWriter`/`PaymentGateway`/`FakeGateway`/`PaymentGatewayRegistry`/
  `Booking.php`/`ShowtimeSeat.php`/`startAttempt()`/`PaymentException.php` (D15).
- **`PaymentTransaction.php` ĐƯỢC sửa** trong batch này (thêm `markSucceededFromTerminal` — khác
  bản plan trước nói "không cần Model change", đã sai — xem H1).

## Quyết định cần người dùng duyệt

| # | Quyết định | Lý do |
|---|---|---|
| D1 | **Thuật toán 2 bước** thay bảng phân loại 10 dòng phẳng của bản trước (bản trước có lỗi ở H1/H2/H3, xem dưới). <br>**Bước 1 — ghi nhận tiền** (chỉ khi `outcome=CAPTURED`): nếu `attempt.status='succeeded'` ⇒ KHÔNG ghi lại, chuyển D3 (không chạy bước 2). Ngược lại (`pending`/`unknown`/`failed`/`expired`) ⇒ ghi `captured_amount_vnd=notification->amountVnd` thật — dùng `markSucceeded` (status cũ `pending`/`unknown`, hành vi M2b không đổi) hoặc `markSucceededFromTerminal` MỚI (status cũ `failed`/`expired` — H1, CHECK DB cho phép vì chỉ ràng buộc dòng SAU update). <br>**Bước 2 — phân loại theo booking** (chỉ chạy nếu bước 1 VỪA MỚI ghi, bỏ qua nếu rơi vào D3): `amountMatches = notification->amountVnd === attempt.amount_vnd` (so với số KỲ VỌNG ban đầu, tính trước bước 1) được xét TRƯỚC: sai ⇒ `amount_mismatch` (nếu `booking.status='pending_payment'` thì tự hủy — D4 cũ, đổi tên `closePendingBookingAndReleaseSeats(...,'cancelled',...)`); đúng ⇒ theo `booking.status`: `confirmed` bởi attempt KHÁC ⇒ `duplicate_capture`; `expired`/`cancelled` ⇒ `late_capture`; `pending_payment` quá hạn (`now >= expires_at`) ⇒ tự hết hạn (`closePendingBookingAndReleaseSeats(...,'expired',...)`) rồi `late_capture`; `pending_payment` còn hạn ⇒ `confirmed` (D2 chốt confirm luôn). | Sửa đúng 3 lỗi sub-agent chỉ ra: (H1) attempt `failed`/`expired` ĐƯỢC phép nhận capture muộn — CHECK DB không cấm transition, chỉ cấm TRẠNG THÁI CUỐI `failed`/`expired` có `captured_amount_vnd`; (H2) "dòng 5" bản trước (2 attempt cùng active, 1 đã confirmed) không xảy ra được dưới UQ `active_booking_id` — đường ĐÚNG để tới `duplicate_capture` là attempt1 `failed`/`expired` (không active) nhận capture muộn trong khi attempt2 (tạo SAU khi attempt1 đã terminal) đã confirm booking; (H3, xem D4) tách rõ "còn hạn" khỏi "quá hạn" ngay trong bước 2 khiến deadline check không còn là patch rời mà là hệ quả tự nhiên của cấu trúc. |
| D2 | **Đã chốt: confirm luôn** khi đúng tiền, booking pending còn hạn và toàn bộ ghế đúng đơn, kể cả attempt terminal và có attempt khác active. Bỏ lockActiveByBookingId trước confirm. | Attempt thu hợp lệ trước thắng; capture attempt còn lại tạo duplicate_capture + 1 refund, giữ nguyên vé/confirmed_payment_id. |
| D3 | **(H2, SỬA) Attempt đã `succeeded` nhận notification khác `event_key`** — so khớp với giá trị ĐÃ GHI (không phải kỳ vọng ban đầu): `gatewayTransactionId` của notification mới là `NULL` HOẶC ID đã lưu là `NULL` HOẶC bằng `attempt.gateway_transaction_id` ĐÃ GHI, VÀ `amountVnd` mới bằng `attempt.captured_amount_vnd` ĐÃ GHI ⇒ **cùng một khoản tiền, no-op** — `markProcessed(id,'replayed',now)`, trả `ApplyOutcome::REPLAYED`, KHÔNG review/refund/mutate gì. Ngược lại (lệch `gateway_transaction_id` thật hoặc lệch `amountVnd`) ⇒ **mâu thuẫn với bản ghi đã có** — `unknown_outcome` review, **KHÔNG refund** (D11) — không đủ bằng chứng đây là tiền thật thứ hai hay chỉ là nhiễu tín hiệu. | Bản trước (dòng 8 bảng cũ) coi MỌI notification thứ 2 trên attempt đã `succeeded` là `duplicate_capture` + refund — sai theo P18 ("callback lặp sau hạn ⇒ Replay bình thường... không tự refund một payment thắng vì đọc lại muộn") và theo lẽ thường: một redelivery của CHÍNH khoản tiền đã ghi không phải tiền mới, tạo refund cho nó là tự nguyện trả tiền khách đã trả đúng. |
| D4 | **(H3, SỬA BUG M2b đã commit) `confirm()` hiện tại (`PaymentService.php`, nhánh `branchAndApply` dòng ~196–201 trên `a408623`/`89be3bb`) KHÔNG kiểm `booking.expires_at` trước khi confirm** — một `CAPTURED` khớp tiền tới SAU hạn thanh toán nhưng TRƯỚC khi cron (`expire-bookings`) chạy sẽ bị code HIỆN TẠI confirm SAI, vi phạm Q3/D3 (strict deadline) và P10/P17. Sửa bằng cách tách "pending_payment còn hạn" (`confirm`) khỏi "pending_payment quá hạn" (`late_capture`, tự hết hạn) NGAY TRONG bước 2 của D1 — không phải một `if` chắp thêm, mà là nhánh có sẵn trong cấu trúc mới. **Bắt buộc viết test ĐỎ TRƯỚC trên hành vi HIỆN TẠI** (dựng ca P10: booking `pending_payment` quá hạn thật, attempt còn `pending`, gọi `applyVerified` với CAPTURED khớp tiền bằng code CHƯA sửa ⇒ quan sát nó SAI xác nhận confirmed) rồi mới sửa, rồi xanh. | Đọc lại chính code `PaymentService.php` xác nhận: điều kiện confirm chỉ có `outcome===CAPTURED && amountMatches && booking['status']==='pending_payment' && attemptOpen`, không có so sánh `now`/`expires_at` nào. Đây là bug thật trong code đã commit trên branch chưa merge main — sửa trong batch này (cùng branch logic, không tách batch riêng) vì chính cấu trúc D1 mới giải quyết nó miễn phí; không sửa sẽ để M2c "hoàn thành late_capture" nhưng vẫn để M2b âm thầm confirm sai một phần ca late. |
| D5 | Bắt 1062 đúng UQ event bên trong transaction sau khóa showtime→booking→attempt, lock notification cũ; mã final trả replay; deferred_review xử lý lại cùng id; mã lạ/transaction_id không khớp ⇒ INCONSISTENT_STATE. | Mutex showtime tuần tự hóa hai reprocessor cùng suất; không có kịch bản cùng nâng S-lock ở đây. |
| D6 | Retry toàn applyVerified tối đa 1 lần với PDOException 1213/1205, đọc lại từ đầu; lần hai lỗi ném nguyên. Chỉ retry sau rollback an toàn, không retry commit/rollback outcome unknown. | Policy roadmap M2 phòng deadlock với luồng khác (expiry M2d). FaultInjectingPdo ép 1213 lần đầu; hai process reprocess chỉ kiểm không trùng/không treo (N2). |
| D7 | Không CLI/admin tool cưỡng bức xử lý lại `deferred_review` không có provider retry — chỉ qua đường tự nhiên `applyVerified()` gọi lại cùng `event_key`. Nợ chuyển tiếp M2d/M7. | TASKS 9.3 không ghi "công cụ vận hành"; chưa có route HTTP nào gọi `applyVerified` nên chưa có "provider retry" thật để kiểm. |
| D8 | **Insert-or-reuse `payment_reviews` qua UQ `(transaction_id,reason)`** — thử `PaymentReview::insert()`; bắt `PDOException` 1062 (`uq_payment_reviews_tx_reason`) ⇒ `PaymentReview::lockByTransactionAndReason()` (mới, `FOR UPDATE`) lấy `reviewId` cũ. | UQ thật trong schema (migration 004) — 1 attempt tối đa 1 review/lý do; 2 notification khác `event_key` cùng kết luận cùng lý do cho cùng attempt cần insert-or-reuse để không vi phạm UQ. |
| D9 | **(MEDIUM M2, SỬA) Khi review được TÁI DÙNG (D8), TÁI DÙNG LUÔN refund của nó** — `Refund::lockByReviewId()` (mới, `FOR UPDATE`) — nếu đã có refund cho `review_id` đó, dùng lại `refundId`, KHÔNG `insert` refund thứ hai. Chỉ `insert` refund mới khi review VỪA tạo lần đầu (chưa có refund nào). | Bản trước cho phép "review có nhiều refund nếu nhiều notification khác `event_key` cùng lý do" — sub-agent chỉ ra điều này sai: vì D3 đã chặn các redelivery "cùng tiền" ở tầng attempt (không bao giờ tới được bước tạo review/refund), bất kỳ 2 sự kiện THỰC SỰ tới được bước review/refund cho cùng `(transaction_id,reason)` đều nên gộp vào 1 refund duy nhất (MVP chưa có khái niệm "nhiều khoản hoàn cho cùng 1 review"), tránh tạo nhiều yêu cầu hoàn tiền trùng lắp cho admin M7 phải tự lọc. |
| D10 | `refunds.amount_vnd = notification->amountVnd` (tiền THẬT), không bao giờ `attempt.amount_vnd` (kỳ vọng) khi 2 số khác nhau. `provider`/`merchant_account_code` copy từ `attempt`. `requested_by=NULL`. `review_id` = id từ D8/D9. `reason` (refunds, free text) mẫu `"{result_code}: {diễn giải ngắn}"`. | P21 "không bịa số tiền thu". |
| D11 | unknown_outcome chỉ sinh từ D3 khi tín hiệu mâu thuẫn; chỉ review, không refund. | Chỉ late_capture/duplicate_capture/amount_mismatch tạo refunds.requested. |
| D12 | **FAILED trên attempt đã ở trạng thái CUỐI (`succeeded`/`failed`/`expired`) ⇒ `ignored`** — không mutate, không review/refund. | P13: không có tiền liên quan tới tín hiệu `FAILED`, không cần điều tra tài chính. |
| D13 | Không migration mới. | Schema đủ từ M2a/M2b. |
| D14 | `HoldFixtureTrait`: thêm `refunds`, `payment_reviews` vào `BASELINE_TABLES`; `deleteOwned()` xóa thứ tự `refunds` → `payment_reviews` → `payment_notifications` → `payment_transactions`. | FK RESTRICT `fk_refunds_tx`, `fk_payment_reviews_tx` tới `payment_transactions`. |
| D15 | Giữ nguyên `PaymentException` — không thêm hằng mới (kể cả cho D6's retry-fail-lần-2, để nguyên `PDOException` lan ra vì chưa có route cần dịch mã lỗi HTTP ở batch này). | Giảm bề mặt thay đổi; `PaymentException.php` không nằm trong manifest. |

### Thuật toán đầy đủ (D1–D4, pseudocode cho Task 3)

```
if (outcome === FAILED) {
    if (attemptOpen) { markFailedByNotification(); return FAILED; }      // M2b, không đổi
    else { markProcessed(id,'ignored',now); return IGNORED; }             // D12
}

// outcome === CAPTURED
if (attempt.status === 'succeeded') {                                     // D3
    if (sameGatewayOrEitherNull(notification, attempt) && sameAmount(notification.amountVnd, attempt.captured_amount_vnd)) {
        markProcessed(id,'replayed',now); return REPLAYED;
    }
    reviewId = recordReview(attemptId,'unknown_outcome',notes);           // KHÔNG refund (D11)
    markProcessed(id,'unknown_outcome',now);
    return UNKNOWN_OUTCOME(reviewId, refundId=null);
}

// Bước 1 (D1)
amountMatches = (notification.amountVnd === attempt.amount_vnd);          // so với kỳ vọng GỐC
if (attemptOpen) { markSucceeded(attemptId, notification.amountVnd, ...); }
else { markSucceededFromTerminal(attemptId, notification.amountVnd, ...); }  // H1, mới

// Bước 2 (D1)
if (!amountMatches) {
    if (booking.status === 'pending_payment') { closePendingBookingAndReleaseSeats(booking,'cancelled',now); }
    [reviewId, refundId] = recordReviewAndRefund(attemptId,'amount_mismatch', notification.amountVnd, ...);
    markProcessed(id,'amount_mismatch',now);
    return AMOUNT_MISMATCH(reviewId, refundId);
}

if (booking.status === 'confirmed') {                                     // bởi attempt KHÁC (H2)
    [reviewId, refundId] = recordReviewAndRefund(attemptId,'duplicate_capture', notification.amountVnd, ...);
    markProcessed(id,'duplicate_capture',now);
    return DUPLICATE_CAPTURE(reviewId, refundId);
}

if (booking.status in {'expired','cancelled'}) {
    [reviewId, refundId] = recordReviewAndRefund(attemptId,'late_capture', notification.amountVnd, ...);
    markProcessed(id,'late_capture',now);
    return LATE_CAPTURE(reviewId, refundId);
}

// booking.status === 'pending_payment'
if (now >= booking.expires_at) {                                           // D4 (H3 fix)
    closePendingBookingAndReleaseSeats(booking,'expired',now);
    [reviewId, refundId] = recordReviewAndRefund(attemptId,'late_capture', notification.amountVnd, ...);
    markProcessed(id,'late_capture',now);
    return LATE_CAPTURE(reviewId, refundId);
}

// D2: confirm luôn khi đủ điều kiện, kể cả attempt khác active.

// confirm bình thường — hành vi vé/token/outbox KHÔNG đổi từ M2b
seatIds = seats.lockByBooking(...);
itemSeatIds = array_column(bookingItems.findSeatIdsByBooking(bookingId), 'seatId');
if (itemSeatIds !== seatIds || seatIds === []) { throw INCONSISTENT_STATE; } // F1: rollback cả bước 1
confirmPending(...); markSold(...); issue tickets/token/outbox;
markProcessed(id,'confirmed',now);
return CONFIRMED;
```

## Review Focus

1. Mọi nhánh mutate nằm trong ĐÚNG MỘT transaction với review + refund (nếu có) — lỗi tiêm ở bất
   kỳ bước nào phải rollback TOÀN BỘ.
2. **D5 không rollback khi dòng cũ là `deferred_review`** — test gọi `applyVerified` 2 lần cùng
   `event_key`: dòng CHỈ có 1, `result_code` đổi từ `deferred_review` sang mã thật.
3. **D4 (H3): confirm từ chối đúng khi quá hạn** — test ĐỎ trên hành vi cũ trước khi sửa.
4. **D2: confirm cả khi có attempt khác active** — attempt thu trước thắng; capture của attempt còn lại tạo duplicate_capture/refund, không đổi vé/confirmed_payment_id.
5. **D3: redelivery cùng tiền ⇒ `replayed`, KHÔNG refund; mâu thuẫn ⇒ `unknown_outcome`, KHÔNG
   refund** — không còn ca nào tạo `duplicate_capture`+refund chỉ vì 2 `event_key` khác nhau báo
   CÙNG một khoản tiền.
6. **D11: `unknown_outcome` chỉ sinh từ D3 và không bao giờ có `refunds`.**
7. **D8/D9: insert-or-reuse review VÀ refund** — 2 notification khác `event_key` cùng kết luận
   cùng `(transaction_id,reason)` ⇒ 1 review, 1 refund (không phải 1 review N refund).
8. **D6: retry-once không tạo review/refund trùng khi deadlock xảy ra ở lần thử đầu** — lần thử lại
   phải bắt đầu từ trạng thái DB mới nhất (đọc lại, không dùng biến cũ).
9. Nhánh `confirmed`/`failed_by_gateway` (hành vi M2b) không bị ảnh hưởng ngoài việc thêm điều kiện
   deadline và tập ghế (D4/F1) — test M2b cũ phải vẫn xanh (trừ các test đã SỬA theo D2/D3
   vì hành vi cũ của chúng chính là cái cần sửa).

---

## Manifest (dự kiến 10 path + plan — phát sinh thêm phải hỏi trước khi vượt)

| # | Path | Loại | Task |
|---|---|---|---|
| 1 | `app/Models/PaymentReview.php` | A | 1 |
| 2 | `app/Models/Refund.php` | A | 1 |
| 3 | `app/Models/PaymentNotification.php` | M | 1 |
| 4 | `app/Models/PaymentTransaction.php` | M | 1 (H1 — `markSucceededFromTerminal`, KHÁC bản trước nói không cần sửa) |
| 5 | `app/Services/Payment/RefundService.php` | A | 2 |
| 6 | `app/Services/Payment/ApplyOutcome.php` | M | 3 |
| 7 | `app/Services/Payment/PaymentService.php` | M | 3 |
| 8 | `tests/Integration/Hold/HoldFixtureTrait.php` | M | 4 |
| 9 | `tests/Integration/Payment/PaymentServiceApplyVerifiedTest.php` | M | 4 |
| 10 | `tests/Support/payment_apply_worker.php` | M | 4 (thêm 2 job type mới — `cancel_pending`, `reprocess_deferred` — cho test B04/D6, KHÔNG tạo file worker mới) |
| — | `docs/plans/2026-11-16-m2c-payment-reviews-refunds.md` | A | plan |

Ngoài danh sách này ⇒ dừng, hỏi người dùng. Không sửa `PaymentException.php` (D15).

---

### Task 1: 2 Model mới + method mới trên `PaymentNotification`/`PaymentTransaction`

**Files:** Create 1–2; Modify 3–4.

**Interfaces (Produces):**
- `PaymentReview(Database $database)` → `insert(array{transactionId:int,reason:string,notes:string,now:string}): int`; `lockByTransactionAndReason(int, string): ?array` (`FOR UPDATE`, D8).
- `Refund(Database $database)` → `insert(array{publicCode:string,transactionId:int,reviewId:int,amountVnd:int,refundRef:string,provider:string,merchantAccountCode:string,reason:string,now:string}): int`; `lockByReviewId(int $reviewId): ?array` (`FOR UPDATE`, D9 — mới so với bản trước).
- `PaymentNotification::lockByProviderEventKey(string, string): ?array` (`FOR UPDATE`, D5).
- `PaymentTransaction::markSucceededFromTerminal(int $id, int $capturedAmountVnd, ?string $gatewayTransactionId, ?string $providerPaidAt, string $now): int` — **H1, MỚI** — `WHERE id=? AND status IN ('failed','expired') AND captured_amount_vnd IS NULL` (cột ghi giống `markSucceeded`, chỉ khác điều kiện `WHERE`; không gộp chung 1 method vì 2 điều kiện `WHERE` khác hẳn, dễ đọc hơn khi tách).

- [x] **Step 1 (đỏ):** test tích hợp nhỏ cho method mới (gộp vào `PaymentServiceApplyVerifiedTest.php`, Task 4 — khuôn "Model theo consumer" đã dùng từ M2a). Riêng `markSucceededFromTerminal`: test trực tiếp xác nhận CHECK DB cho phép — `UPDATE` thành công khi `status='failed'`, dòng sau có `status='succeeded'` + `captured_amount_vnd` đúng (chứng minh H1 bằng hành vi DB thật, không chỉ đọc comment CHECK).
- [x] **Step 2:** code. **Step 3:** xanh.

### Task 2: `RefundService`

**Files:** Create 5.

**Interfaces:** `RefundService(Database $database)` → `requestCompensation(int $transactionId, int $reviewId, int $amountVnd, string $provider, string $merchantAccountCode, string $reason, string $now): int` — sinh `publicCode`/`refundRef` bằng `bin2hex(random_bytes(24))`, gọi `Refund::insert()`.

- [x] Đỏ → code → xanh (test trong Task 4).

### Task 3: `PaymentService::applyVerified()` viết lại + `ApplyOutcome` mở rộng

**Files:** Modify 6–7.

**Interfaces:**
- `ApplyOutcome`: thêm hằng `LATE_CAPTURE`, `DUPLICATE_CAPTURE`, `AMOUNT_MISMATCH`, `UNKNOWN_OUTCOME`, `IGNORED` (string = result_code tương ứng); thêm `?int $reviewId = null, ?int $refundId = null` cuối constructor.
- `PaymentService`: viết lại rẽ nhánh theo pseudocode trên (D1–D4); thêm private `closePendingBookingAndReleaseSeats(array $booking, string $toStatus, string $now): void` (tái dùng `ShowtimeSeat::lockByBooking`/`releasePending` + `Booking::markStatus` đã có — không gọi `BookingExpiry`/`BookingService::cancelPending`, lý do giữ từ bản trước: 2 service đó làm thừa việc hoặc cần actor không hợp); private `recordReview(...)`/`recordReviewAndRefund(...)` bọc insert-or-reuse D8/D9; xử lý trùng khóa D5 NGUYÊN trong closure (xóa method `resolveReplay()` cũ — không còn cần đọc ngoài transaction); bọc toàn `applyVerified()` trong retry-once D6.

- [x] Đỏ → code → xanh, thứ tự: D4 (test đỏ P10 trên code CŨ trước, rồi sửa) → nhánh `late_capture` (quá hạn tự đóng, đã đóng sẵn) → `amount_mismatch` → `duplicate_capture` (qua H1) → D2 (confirm cả khi attempt khác active) → D3 (`replayed`/`unknown_outcome` trên attempt đã succeeded) → D12 (`ignored`) → D5 (reprocess `deferred_review`) → D6 (retry-once) → D8/D9 (insert-or-reuse).

### Task 4: Fixture + test đầy đủ

**Files:** Modify 8–10.

**Interfaces:**
- `HoldFixtureTrait` (D14): thêm 2 bảng vào `BASELINE_TABLES`; 2 câu DELETE mới trong `deleteOwned()` trước dòng `payment_notifications` hiện có.
- `payment_apply_worker.php`: thêm job `cancel_pending` (gọi `BookingService::cancelPending`) và `reprocess_deferred` (gọi `applyVerified` với notification tái tạo từ cùng `event_key` một dòng `deferred_review` đã seed) — dùng lại coordinator/`waitForShowtimeWaits` đã có từ M2b.
- `PaymentServiceApplyVerifiedTest.php` — test tối thiểu (danh sách cuối sau các chốt; đếm thực tế bằng PHPUnit):
  - **Sửa** `testAmountMismatchDefersToReviewWithoutMutating` → `testAmountMismatchCancelsPendingBookingRecordsReviewAndRefund` (giờ ASSERT mutate: `cancelled`, ghế `available`, attempt `succeeded` captured=số sai, review+refund `amount_mismatch`).
  - **Sửa** `testNotificationForAlreadyConfirmedBookingDefersToReview` → tách thành 2 ca theo D3: `testSecondCapturedSignalOnSucceededAttemptWithSameMoneyIsReplayed` (cùng gateway_transaction_id/amount ⇒ `replayed`, không review/refund) và `testSecondCapturedSignalOnSucceededAttemptWithConflictingMoneyRecordsUnknownOutcomeNoRefund` (lệch ⇒ `unknown_outcome`, KHÔNG refund).
  - **Sửa** `testNotificationForTerminalAttemptDefersToReview` → tách thành 2 ca theo D1/D2 (hành vi hoàn toàn khác bản M2b: giờ CÓ THỂ confirm): `testLateCorrectCaptureOnFailedAttemptAutoConfirmsWhenNoCompetingAttempt` (attempt1 `failed`, không attempt khác active, capture muộn ĐÚNG tiền, booking còn hạn ⇒ confirm, phát vé) và `testLateCorrectCaptureOnFailedAttemptConfirmsEvenWithCompetingActiveAttempt` (có attempt2 active vẫn confirm attempt1; capture attempt2 sau đó duplicate_capture + 1 refund, giữ vé/confirmed_payment_id attempt1).
  - `testDuplicateCaptureSecondAttemptOnConfirmedBookingRecordsReviewAndRefund` (H1 — attempt1 `failed`/`expired`, attempt2 confirm booking, rồi tiền attempt1 tới đúng số ⇒ `duplicate_capture`, dùng `markSucceededFromTerminal`).
  - `testCaptureAfterCronExpiryIsLateCapture` (P11 — booking đã `expired` qua cron trước khi notification tới).
  - `testCaptureAfterCancelIsLateCapture` (**tên CHÍNH XÁC theo yêu cầu người dùng, dùng cho demo-scenarios M9a** — booking đã `cancelled` qua `BookingService::cancelPending` trước khi notification tới).
  - P17 tự hết hạn inline được kiểm cùng `testConfirmRejectsCaptureAfterDeadlineEvenWhenAttemptStillOpen`, không tạo test lặp cùng hành vi.
  - `testConfirmRejectsCaptureAfterDeadlineEvenWhenAttemptStillOpen` (**D4/H3 — test ĐỎ trước khi sửa code, bắt buộc chứng minh bug thật tồn tại rồi mới xanh sau khi sửa**).
  - `testAmountMismatchOnAlreadyClosedBookingOnlyRecordsReview` (booking đã `expired`/`cancelled`/`confirmed` khi mismatch tới).
  - `testStaleFailedSignalOnAlreadyTerminalAttemptIsIgnoredNoReview` (D12).
  - `testReprocessingLegacyDeferredReviewNotificationResolvesToConcreteOutcome` (D5 — ca trọng tâm yêu cầu người dùng).
  - `testConcurrentNotificationsSameCaptureReuseSingleReviewAndRefund` (hai event khác nhau cùng khoản tiền ⇒ 1 review/1 refund). Tên cũ "DifferentReason" không diễn tả đúng bất biến; `testExistingReviewAndRefundAreReused` kiểm riêng nhánh insert-or-reuse có dữ liệu legacy.
  - D10 kiểm qua `assertFinancialRows` trong các ca late/mismatch/duplicate/retry: amount thực tế, provider/merchant, review_id, requested_by NULL, status requested.
  - `testBookingCancelRaceWithLateCaptureResolvesExactlyOnce` (**B04, 2 process thật** — worker 1 `cancel_pending`, worker 2 `apply_verified` CAPTURED muộn cùng booking, cùng chờ khóa `showtimes`; đúng 1 trong 2 kết quả hợp lệ xảy ra — `cancelled`+`late_capture`, hoặc `BOOKING_NOT_CANCELLABLE`+... — không deadlock, không cả hai "thắng").
  - `testConcurrentReprocessingOfSameDeferredReviewRowDoesNotDuplicate` (**2 process thật** — cùng event_key, đúng 1 notification/review/refund, không treo; không dùng ca này làm bằng chứng retry).
  - `testDeadlockFirstAttemptRetriesWithoutDuplicateFinancialRows` (N2 — tiêm 1213 lần đầu, lần hai thành công, đúng 1 notification/review/refund).
  - `testCaptureExactlyAtDeadlineIsLateCapture` (N1 — cố định clock, now == expires_at, đỏ trên M2b).
  - `testSucceededAttemptWithMissingStoredGatewayIdReplaysSameMoney` (L1).
  - `testConfirmRejectsPartialSeatAllocationAndRollsBackCapture` và `testTerminalCaptureWithPartialAllocationRollsBack` (F1).
  - `testUnmatchedInvalidUtf8ClosesTransaction` (F3).
  - Test race M2b bổ sung kiểm khóa trước nhả mutex + mutation F2.

- [x] **Step 1:** sửa `HoldFixtureTrait` + `payment_apply_worker.php`, xác nhận no-op an toàn với test cũ.
- [x] **Step 2 (đỏ→xanh từng ca, xen Task 1–3 theo TDD):** đúng thứ tự Task 3's Step.

---

## Verification

| # | Việc | Đạt khi |
|---|---|---|
| G1 | Git chỉ đọc + tạo branch `feature/m2c-payment-review-refund` từ `89be3bb` | HEAD đúng |
| V1 | Mỗi Task: `php -l` + PHPUnit file liên quan (đỏ rồi xanh) trong container `app` | đỏ đúng lý do; xanh `OK` |
| V2 | Regression: `tests/Integration/Payment/` (cả M2a/M2b), `Booking/`, `Hold/`, `Wave4Test.php`, `tests/Unit/` | `OK` |
| V3 | Hash host = container cho 10 path | khớp |
| V4 | Full suite 2 lần, không chạy đồng thời lệnh verify khác | cùng số cả 2 lần, exit 0, 0 skip ngoài dự kiến |
| G2/G3 | Git đọc + sau review PASS + người dùng duyệt: C1 (10 path), C2 (TASKS 9.3 + 9.9, HANDOFF) | — |

Không migration/seed DB dev. Không lifecycle stack dùng chung/dev. Không `docker compose down -v`.

## Chưa kiểm / rủi ro còn lại

- F1 chỉ ngăn commit sai khi tập allocation lệch items; vẫn rollback cả captured_amount_vnd. Chính sách lưu tiền + integrity review ở cuối mục E vẫn là nợ, không được coi là đã xử lý bởi F1.

- **Route HTTP vẫn chưa làm** — M2d phải thiết kế hợp đồng ACK cho cả 8 outcome, kể cả khi D6's
  retry-once thất bại lần 2 (dịch 1213/1205 còn sót sang 503).
- **Nhánh `QueryResult` vẫn chưa tồn tại** (kế thừa M2b) — bảng D1 viết cho `VerifiedNotification`,
  chưa chắc đủ dùng cho P15/P20 khi M2d/M3b thêm `QueryResult`.
- **D7: không có CLI/admin ép xử lý `deferred_review` mồ côi** không ai gọi lại — nợ M2d/M7.
- **R01 ("requested không giảm doanh thu") chưa kiểm được bằng test tự động ở batch này** — chưa có
  công thức doanh thu (dashboard, M7); batch này chỉ đảm bảo `refunds.status` dừng ở `requested`
  (không có luồng nào tự chuyển `succeeded`), chưa chứng minh được bằng số cụ thể "doanh thu không
  đổi" vì phép tính đó chưa tồn tại.
- **Lệch toàn vẹn ghế lúc confirm (roadmap E4, đoạn cuối) chưa xử lý** — nếu `markSold` thất bại
  (đếm không khớp) ngay SAU khi `markSucceeded` đã ghi tiền thật trong CÙNG transaction, code hiện
  tại (kế thừa M2b, không đổi ở batch này) ném `INCONSISTENT_STATE` và ROLLBACK TOÀN BỘ — nghĩa là
  bản ghi `captured_amount_vnd` cũng mất theo, dù tiền thật đã về tay provider. Roadmap gợi ý nên
  "lưu capture + review thay vì rollback" cho đúng trường hợp cuối này — batch này KHÔNG sửa (ngoài
  phạm vi TASKS 9.3, cần quyết định riêng vì đổi bất biến "rollback toàn bộ khi lỗi" đã có từ M2b
  cho đúng 1 trường hợp hẹp) — ghi rõ làm rủi ro còn lại, không giả vờ đã xử lý.
- **L2:** amount_mismatch hủy đơn/release allocation nhưng chưa local close các attempt khác còn active; nợ M2d. Capture tiếp theo vẫn phải ghi nhận và đi bù trừ.
- P01/recovery attempt `creating` chưa được triển khai ở batch này: `markSucceeded` vẫn chỉ nhận pending/unknown; `markSucceededFromTerminal` chỉ nhận failed/expired. M2d phải bổ sung recovery/IPN sớm, không coi đã kiểm xong P01.
- Kiểm sales_close_at cùng deadline theo spec E4; booking bình thường đã có expires_at <= sales_close_at từ M1, kiểm thêm dưới khóa không nới hạn.

## Bàn giao thực thi Codex — 16/11/2026

**Trạng thái:** implementation và test consumer của Task 1–4 đã thực thi trong đúng 10 path PHP manifest + plan này; chưa stage/commit. G2/G3 commit và docs C2 chưa thực hiện; chưa official close. Branch
`feature/m2c-payment-review-refund`, HEAD `89be3bb73e9cd3dc5b9bd18a7de9155678325e6e`.
Dirty/untracked ngoài manifest có sẵn được giữ nguyên; không chỉnh HANDOFF.md/TASKS.md ngoài manifest.
**Delta ngoài task sau snapshot:** lúc postflight xuất hiện thêm `.gitignore` sửa để ignore `graphify-out/`.
Codex lượt này không ghi file đó; giữ nguyên, không đưa vào manifest M2c. Vì vậy postflight so tập
dirty với baseline đầu lượt báo mismatch `.gitignore`, không được tuyên bố toàn working tree chỉ có baseline + M2c.

**Cơ chế thực sự dùng:** đọc skill writing-plans/tdd/run-tests/verification-before-completion;
native một writer, không sub-agent code. Cuối batch áp dụng code-review với hai sub-agent
Standards/Spec read-only: mỗi bên PASS, 0 finding mới trong phạm vi, chỉ SOURCE_INSPECTION,
không chạy Docker/DB/test. Harness là PHPUnit thật trong verify stack, FaultInjectingPdo
và worker CLI hai process. Chưa commit hay official close.

### Lệnh và bằng chứng runtime

Mọi PHPUnit dưới đây dùng đúng prefix (PowerShell), không chạy hai suite đồng thời:

```powershell
docker compose -f compose.verify.yaml -p cbcancelapiverify20261030a exec -T -e CINEMA_VERIFY_SERVER_UUID=ac980b57-d44b-11f1-bed6-eea7761b6d84 app vendor/bin/phpunit --colors=never
```

Filter bên dưới thêm `--filter <tên>` và file `tests/Integration/Payment/PaymentServiceApplyVerifiedTest.php`.
P10/F1 và N1/F3 đỏ trên code M2b CHƯA sửa production, không phải kết quả cũ.

| Lệnh/phạm vi | Exit | Output thật / diễn giải lỗi |
|---|---:|---|
| `exec -T app printenv CINEMA_VERIFY_STACK CINEMA_APP_ENV CINEMA_DB_NAME` | 0 | `1`, `test`, `cinema_booking_test`; fixture kiểm UUID/version/user trước DML |
| `git switch -c feature/m2c-payment-review-refund 89be3bb` | 0 | `Switched to a new branch 'feature/m2c-payment-review-refund'` |
| P10 + F1: filter `testConfirmRejectsCaptureAfterDeadlineEvenWhenAttemptStillOpen\|testConfirmRejectsPartialSeatAllocationAndRollsBackCapture` | 1 | `Tests: 2, Assertions: 26, Failures: 2.` P10 actual `confirmed`, expected `late_capture`; F1 không ném `INCONSISTENT_STATE` |
| N1 + F3: filter `testCaptureExactlyAtDeadlineIsLateCapture\|testUnmatchedInvalidUtf8ClosesTransaction` | 1 | `Tests: 2, Assertions: 26, Failures: 2.` N1 actual `confirmed`; F3 `inTransaction()` true thay vì false |
| P10/N1/F1/F3 sau sửa slice đầu | 0 | `OK (4 tests, 67 assertions)` |
| F2 mutation đầu: đưa INSERT notification trước mutex | 1 (PHPUnit) | `Tests: 1, Assertions: 15, Failures: 1.` `Failed asserting that 3 is identical to 0.` Script `finally` khôi phục bytes, `F2_MUTATION_RESTORED=True` |
| F2 sau khôi phục | 0 | `OK (1 test, 22 assertions)` |
| Cancel slice, đỏ sau sửa thứ tự tham số fixture | 1 | `OUTCOME_REQUIRES_REVIEW` (hành vi M2b chưa xử lý capture đơn đóng) |
| Cancel + deadline/F1 sau sửa | 0 | `OK (4 tests, 83 assertions)` |
| Amount mismatch, đỏ → xanh | 1 → 0 | Đỏ `OUTCOME_REQUIRES_REVIEW`; xanh `OK (1 test, 31 assertions)` |
| D2/H1 + regression deadline/mismatch | 0 | `OK (5 tests, 119 assertions)`; trước sửa D2 test ném `OUTCOME_REQUIRES_REVIEW` |
| D3 replay/conflicting money | 0 | `OK (2 tests, 42 assertions)`; từng nhánh đã đỏ trước khi thêm logic |
| D12 stale FAILED | 0 | `OK (1 test, 17 assertions)`; đỏ trước sửa là exception thay vì ignored |
| D5 legacy reprocess + replay/race M2b | 0 | `OK (3 tests, 70 assertions)`; đỏ trước sửa là `Notification đã từng deferred_review` |
| N2 fault 1213 ở INSERT refund | 1 → 0 | Đỏ `PDOException: SQLSTATE[40001]: 1213 injected by FaultInjectingPdo`; xanh `OK (1 test, 29 assertions)` |
| Terminal/F1, L1, cron-expiry consumer, duplicate terminal, reuse | 0 | `OK (7 tests, 163 assertions)` |
| Hai process: deferred, khác event cùng capture, cancel/capture | 0 | `OK (3 tests, 75 assertions)` |
| Timeout 1205 retry, deadlock hai lần, refund FK failure rollback | 0 | `OK (3 tests, 73 assertions)` |
| F1 thiếu ghế + cùng số lượng nhưng khác seat_id | 0 | `OK (2 tests, 42 assertions)` |
| `php -l` từng file trong 10 path PHP manifest | 0 | `No syntax errors detected` cả 10 file |
| `sha256sum` container so với SHA256 host + kiểm LF | 0 | `HOST_CONTAINER_HASH_MATCH=10/10; LF=10/10` |
| PHPUnit `tests/Integration/Payment` | 0 | `OK (51 tests, 1086 assertions)` |
| F2 mutation trên CODE CUỐI | 1 (PHPUnit) | `Tests: 1, Assertions: 15, Failures: 1.` đúng assertion 3 khóa payment trước showtime; `F2_FINAL_MUTATION_RESTORED=True` |
| F2 code cuối sau khôi phục | 0 | `OK (1 test, 22 assertions)` |
| Postflight sau full suite | 0 | `POSTFLIGHT_CODE_HASH_UNCHANGED=10/10; HOST_CONTAINER_MATCH=10/10; INDEX_EMPTY=true; HEAD=89be3bb`; git diff --check exit 0. Ngoại biến .gitignore đã ghi riêng |
| Full suite mặc định lần 1, thêm `--display-skipped --display-warnings --display-deprecations --display-incomplete` | 0 | `OK (1949 tests, 28410 assertions)`; `Time: 05:12.323, Memory: 64.00 MB` |
| Full suite lần 2 | 1 | `Tests: 1949, Assertions: 28401, Failures: 1.` AdminRoomCreateTest dataset `name 101 chars` bị setup guard chặn: session ID 15552, COMMAND `Killed`, STATE null. Không phải lỗi assertion validation; preflight trước DML. `Time: 05:12.650, Memory: 62.00 MB` |
| Chẩn đoán filter `testBusinessValidationReturns422WithField`, file `tests/Integration/Admin/AdminRoomCreateTest.php` | 0 | `OK (24 tests, 528 assertions)`; không sửa file Admin/guard, không kill session hay cleanup residue |
| Full suite chạy lại (lần 3 tổng cộng) | 0 | `OK (1949 tests, 28410 assertions)`; `Time: 05:10.856, Memory: 64.00 MB`. Khớp lần 1, không warning/skipped/incomplete được báo |

Script điều phối mutation trả exit 0 sau khi hoàn tất/khôi phục; exit PHPUnit bên trong được ghi riêng là 1,
không coi mutation đỏ là test xanh. Một lần test cancel ban đầu bị lỗi harness do đảo userId/sessionId
(`BOOKING_NOT_FOUND`); đã sửa thứ tự rồi chạy lại đỏ đúng nghiệp vụ, không dùng lỗi harness làm chứng cứ bug.

### Số test và giới hạn bằng chứng

- Consumer ApplyVerified có 37 method test, 40 case sau data provider; StartAttempt có 11 case, tổng Payment 51.
- Cron-expiry test chạy BookingExpiry thật dưới mutex trong fixture rồi đặt attempt expired; không chạy CLI cron mới của M2d.
- V4 có hai lần full suite thành công (lần 1 và lần 3, không liên tiếp), cùng 1949 tests/28410 assertions trên cùng code. Lần 2 PREFLIGHT_BLOCKED bởi session Killed vẫn được ghi riêng, không xóa khỏi bằng chứng; targeted validation đạt 24/528. Chưa sửa nguyên nhân session thoáng qua nên không khẳng định harness hết flaky.
- Đã dùng thêm skill diagnosing-bugs với PHPUnit filter ở trên làm loop; session đã biến mất khi chạy targeted, chưa xác định nguồn. Giữ nguyên guard fail-closed ngoài manifest, không tuyên bố đã sửa guard.
- Không chạy browser/HTTP, destructive suite, Docker lifecycle, DB dev, migrate/seed ngoài test hoặc dọn residue.
- Nợ còn lại: lưu capture + integrity review khi F1 lỗi; local close attempt khác sau mismatch (L2); early-IPN/creating recovery (P01/M2d); query/HTTP và công cụ xử lý deferred mồ côi.
