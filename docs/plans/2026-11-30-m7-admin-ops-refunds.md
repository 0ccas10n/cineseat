# M7 — Đối soát tay, hoàn tiền bù trừ, vận hành admin (TASKS 5.1, 5.5, 12.1–12.5) Implementation Plan

> **For agentic workers:** Claude Code là writer duy nhất, làm native, không sub-agent ghi code. Codex CLI review chỉ đọc theo commit, tắt fast; account một hết quota thì dùng account hai. Task ở phase A (tiền) phải `APPROVED` mới đi tiếp; phase B review cuối phase. TDD theo skill `tdd`. Bước dùng checkbox.
>
> **Trạng thái:** 30/11/2026 — người dùng duyệt D1–D17 và quyền P1–P8 ("Duyệt, làm ngay"). Phase A đã vào `main` (`18c6311`). Phase B đã fast-forward vào `main` theo duyệt ngày 30/11 (lúc đó Codex chưa `APPROVED`). Phần sửa sau đóng (`fix/m7-open-findings`, Codex `APPROVED`) đã fast-forward vào `main` theo duyệt ngày 01/12; xem "Kết quả thực thi".

**Goal:** Admin đối soát tay được lượt thanh toán bị kẹt, đóng review có tiền bằng luồng hoàn tiền thủ công có duyệt và chứng từ, xem đơn và doanh thu, quản lý giá vé và bắp nước, xem audit và gửi lại mail lỗi.

**Architecture:** Service sở hữu transaction (`RefundLedger`, `ManualReconciliation`) dùng lại khóa suất → đơn → attempt → review → refund và `AuditLogger`. Trang admin theo mẫu sẵn có: Blade chỉ dựng khung, `admin-*.js` đọc ghi JSON qua `AdminGate`, quyền khai trong `config/cinema/permissions.php`.

**Tech Stack:** Laravel, MySQL 8.4, Blade, Bootstrap 5.3.3, JS thuần, PHPUnit trên stack verify, jsdom. Không migration, không dependency mới.

**Spec:** `docs/requirements.md` Q3, Q13, Q19 (E7), Q20; `docs/database-design.md` mục "H. Hoàn tiền bù trừ"; `docs/integration-plan.md` R01–R08, A02, A05; roadmap `2026-11-04-full-project-completion-roadmap.md` mục M7; plan M3b ("Giới hạn đã biết") và M4 ("Follow-up", "Giới hạn dự kiến").

## Hiện trạng (đọc 30/11/2026, `main` = `a60afd4`)

- Review và `refunds.requested` đã được pipeline tạo (M2c). Chưa có đường nào chuyển trạng thái refund. Đóng review chỉ có CLI `cinema:resolve-payment-review` với kết luận "không thu tiền".
- Lượt `manual_review` không còn lịch hỏi; lượt của cổng đang tắt chỉ thấy ở `skipped=N`.
- `payment_notifications.source` bị CHECK chỉ nhận `ipn`, `query`. `payments.review`, `refunds.*`, `bookings.view`, `audit.view`, `outbox.resend` đã khai quyền, chưa route nào dùng.
- Mail lỗi nằm ở `failed_jobs` (E7), không còn `outbox_messages` như roadmap M7d viết.

## Quyết định cần duyệt

| # | Vấn đề | Đề xuất | Thay thế |
|---|---|---|---|
| D1 | Chia phase và thứ tự | **Phase A = M7b** (nợ M3b/M4, đụng tiền), nhánh `feature/m7b-payments-refunds`. **Phase B = M7a + M7c + M7d**, nhánh `feature/m7-admin-ops`, tách từ `main` sau khi A vào. Mỗi phase một phiên, một full suite | Theo roadmap a → d, bốn phase: bốn lần full suite, nợ tiền để sau |
| D2 | Đụng plan giao diện `2026-11-29-ui-refresh-web-admin.md` (đã duyệt, chưa chạy) | M7 trước. Trang mới dùng `layouts.main` và class Bootstrap thuần; ghi vào plan UI rằng Task 6–7 phải gồm các trang M7. Không chạy hai bên cùng lúc | UI trước: trang M7 làm một lần trên `layouts/admin`, nhưng việc bắt buộc phải chờ việc làm đẹp |
| D3 | Hoàn khoản nào, bao nhiêu | Chỉ lượt đã thu tiền, **không** phải `bookings.confirmed_payment_id` (không hủy vé đã trả). Yêu cầu do admin tạo = toàn bộ phần chưa hoàn, server tính; không nhập số tiền, trừ khoản ngoài app (D6). Tối đa một yêu cầu đang mở cho mỗi lượt | Admin nhập số tiền (hoàn một phần): ngoài MVP theo `database-design.md` |
| D4 | Ai duyệt | Một admin được tạo, duyệt và ghi kết quả; audit lưu người làm từng bước | Bắt người duyệt khác người tạo: demo cần hai tài khoản admin; yêu cầu do hệ thống tạo thì ai cũng duyệt được |
| D5 | Máy trạng thái refund | `requested → approved → processing → succeeded \| unknown \| failed`; `unknown → succeeded \| failed`; `requested \| approved → cancelled`. `rejected` không dùng. Duyệt kiểm Σ(`approved`, `processing`, `unknown`, `succeeded`) + số mới ≤ tiền thu. `succeeded` cần mã giao dịch hoàn, chứng từ, giờ hoàn (không ở tương lai); `failed` cần chứng từ. `succeeded` bất biến. Mỗi lệnh gửi `version`, lệch ⇒ 409. Ghi lại đúng kết quả cũ cùng mã ⇒ 200 không đổi; mã trùng với dòng khác ⇒ 409 | Gộp duyệt và xử lý thành một bước: mất mốc "đã bắt đầu chuyển" khi crash (R03) |
| D6 | Hoàn ngoài hệ thống (R08) | Nút "Ghi khoản đã hoàn ngoài": tạo thẳng dòng `succeeded` với số tiền ≤ phần chưa giữ chỗ, bắt buộc mã, chứng từ, giờ | Không làm: admin phải đi qua bốn bước cho tiền đã chuyển |
| D7 | Đóng review | Review có tiền (`late_capture`, `duplicate_capture`, `amount_mismatch`) **tự** `resolved` mã `refunded` khi Σ `succeeded` = tiền thu; không đóng tay. Cùng lúc, dòng `requested` còn thừa của lượt đó chuyển `cancelled`; lượt hết review mở thì rời `manual_review` sang `settled` (cũng áp khi đóng tay). `open → investigating` bằng nút; duyệt refund đặt `refund_required`. Đóng tay chỉ cho: lượt chưa thu (`confirmed_not_captured`, như CLI); `unknown_outcome` trên lượt đã thu (`no_extra_funds` hoặc `extra_funds_returned_externally`); mọi review chưa `resolved` của lượt **thắng** (đã phát vé), kể cả `amount_mismatch`, mã `no_extra_funds` (bổ sung, người dùng duyệt 30/11). Chi tiết hiện mọi thông báo của lượt để thấy cả lý do đến sau | Cho đóng tay mọi review kèm ghi chú: đóng được khi tiền chưa trả khách |
| D8 | Cổng có tiền mà hệ thống không biết (chuyển muộn không webhook, VNPay query lệch tiền) | "Ghi nhận khoản thu đã đối chiếu": **chỉ khi đơn không còn `pending_payment`**; ghi tiền thu và giờ trả, `gateway_transaction_id` để `NULL` (webhook thật cùng số tiền về sau thành replay), tạo review (`duplicate_capture` nếu đơn đã trả bằng lượt khác; không thì `late_capture` khi đúng số, `amount_mismatch` khi lệch) và `refunds.requested`; review chưa thu cũ đóng mã `capture_recorded`. **Không bao giờ** xác nhận đơn hay phát vé bằng nhập tay. Bằng chứng nằm ở review và audit, không thêm dòng thông báo (khỏi migration) | Cho xác nhận đơn bằng nhập tay: một người gõ số là ra vé. Không làm: review có tiền thật không đóng được |
| D9 | Màn đối soát tay | Một danh sách "Cần xử lý" ba nhóm: review chưa `resolved`; lượt `manual_review`; lượt đến hạn nhưng cổng tắt hoặc khác kênh/phiên bản (`skipped`, tính theo cấu hình của container `app`). Thao tác: **Hỏi lại cổng** (lượt `manual_review` chưa thu, cổng đang phục vụ: đặt `pending`, hẹn ngay, scheduler hỏi; web không gọi cổng); **Kết luận không thu** cho lượt không có review mở (đơn đã đóng ⇒ lượt `failed`, `settled`). Lượt đang có lease ⇒ từ chối `busy` | Gọi cổng ngay trong request: thêm đường gọi ngoài thứ hai và thời gian chờ |
| D10 | Hủy link payOS (sửa D14 của M4) | Trong đối soát: query trả "đang chờ" mà đơn không còn `pending_payment` ⇒ gọi `POST /v2/payment-requests/{orderCode}/cancel` ngoài transaction; lượt sau thấy `CANCELLED` rồi chốt. Lỗi ⇒ log, hỏi lại. Trễ tối đa một nhịp scheduler. Tiền tới trước khi hủy vẫn thành `late_capture`. Đo API trước (A6) | Gọi ngay trong request hủy đơn: chậm cho khách, không retry, bỏ sót đơn hết hạn. Không làm: giữ shortcut M4 |
| D11 | Dữ liệu người vận hành nhập | Mã giao dịch hoàn 1–64, chứng từ 1–255, mã tham chiếu 1–128 ký tự in được; form ghi rõ không nhập số tài khoản, tên khách, mật khẩu; không in vào log | Tải file chứng từ: cần upload và lưu trữ |
| D12 | Số liệu dashboard | Theo một rạp và một ngày theo giờ rạp. `gross` = mọi tiền thu có `captured_observed_at` trong ngày; `refunded` = refund `succeeded` có `provider_refunded_at` trong ngày; `net` = hiệu. `requested`, `approved` không trừ. Review mở, lượt cần xử lý, mail lỗi là số hiện tại toàn hệ thống. Cổng `fake` và sandbox vẫn tính | Loại cổng thử khỏi doanh thu: demo ra 0 |
| D13 | Danh sách đơn | Lọc `status`, `showtime_id`, `q` khớp **chính xác** mã đơn hoặc email; 20 dòng/trang, mới nhất trước. Chi tiết không trả token, QR, URL thanh toán | Tìm gần đúng: cần index và EXPLAIN |
| D14 | Giá vé | Chỉ liệt kê, tạo, ngừng. Từ chối rule đang bật cùng rạp, loại ghế, định dạng, priority mà khoảng hiệu lực, thứ và khung giờ đều giao nhau (bảo thủ), dưới khóa dòng rạp. Giá 1.000–10.000.000đ. Giờ nhập theo giờ rạp. Chỉ ảnh hưởng suất publish sau | Cho sửa rule: khó biết suất nào dùng giá nào |
| D15 | Bắp nước | Liệt kê, tạo, sửa tên, giá (0–10.000.000đ), bật/tắt; SKU bất biến; sửa kèm `expected_updated_at`; không ảnh, không xóa | — |
| D16 | Mail lỗi | Liệt kê `failed_jobs` (mã đơn, giờ, mã lý do; không payload). "Gửi lại" = `queue:retry` đúng job, dưới khóa dòng `failed_jobs`, giữ token cũ. Không gửi lại mail đã đi | Tạo mail mới từ đơn: phát token mới |
| D17 | Không làm | API hoàn tiền tự động; hủy vé đã trả; vé `void`; mail báo hoàn tiền; audit cho thao tác catalog, giá, bắp nước (giữ F1b D5); nút gộp nhiều dòng; xuất file; index mới (dữ liệu đồ án nhỏ) | — |

## Global Constraints

- Mỗi task tối đa khoảng 10 file; commit rồi mới review. Chỉ stage từng path; không đụng file untracked legacy.
- Trước khi tạo nhánh: kiểm không phiên nào khác đang ghi thư mục.
- Thứ tự khóa: suất → đơn → attempt → review → refund. Không gọi cổng trong transaction. Quy tắc lease M3b không đổi.
- Mọi thao tác ghi tiền, refund, review: một transaction, có `AuditLogger` với actor `staff`, lỗi audit ⇒ rollback.
- Route mới: khai ở `routes/admin.php`, `AllowedMethods`, `config/cinema/permissions.php`; POST có CSRF qua `AdminGate`; API trả `{ok:false,error}` mã cố định, `no-store`.
- Dữ liệu động trên trang: `textContent`; khóa nút khi đang gửi; kết quả có `aria-live`; không dựa vào `window.confirm` (browser pane tự đóng), dùng bước xác nhận trong trang.
- Không log, in, commit secret, token, email khách, nội dung chứng từ. Không đọc `.env`.
- Test không gọi cổng thật (`preventStrayRequests`). Test race chạy process thật, không `RefreshDatabase`.
- Không sửa `database/`. Cần migration ⇒ dừng, hỏi. Đổi D1–D17 ⇒ dừng, hỏi; file ngoài danh sách hoặc test cũ đỏ ngoài dự kiến ⇒ ghi mục "Lệch".

## Review Focus

1. Hai admin duyệt cùng lúc hai yêu cầu trên một khoản thu, hoặc bấm đúp ⇒ tổng không vượt tiền thu, một lần chuyển (A1).
2. Yêu cầu hoàn nhắm vào lượt đã phát vé ⇒ bị chặn ở mọi đường: tạo, duyệt, ghi ngoài (A1).
3. Webhook thật tới sau khi đã ghi nhận thu bằng tay ⇒ replay, không thêm refund (A2).
4. Chứng từ, ghi chú, tên khách chứa `<script>` ⇒ hiện nguyên chữ (A5, B1, B5).
5. Khách đã trả đúng lúc hệ thống hủy link ⇒ tiền được ghi, có yêu cầu hoàn, đơn không sống lại (A6).

## File chính

| File | Trách nhiệm |
|---|---|
| `app/Services/Payment/{RefundLedger,RefundException,RefundQueries}.php` (mới) | Máy trạng thái refund, hạn mức, tự đóng review |
| `app/Services/Payment/ManualReconciliation.php` (mới), `PaymentReviewResolver.php` | Hỏi lại, kết luận không thu, ghi nhận thu, đóng review |
| `app/Services/Payment/PaymentAdminReadService.php` (mới) | Danh sách "Cần xử lý", chi tiết lượt |
| `app/Contracts/Payment/CancelsPaymentLink.php` (mới), `PayosGateway.php`, `PaymentReconciler.php` | Hủy link |
| `app/Http/Controllers/Admin/*`, `app/Http/Requests/Admin/*`, `resources/views/admin/*`, `public/assets/js/admin-*.js` | API và trang |

## Route và quyền

| Route | Quyền |
|---|---|
| `GET /admin/payments`; `GET /api/admin/payments` (`?group=review\|manual\|skipped&page`), `/detail` (`?attempt_id=`) | `payments.review` |
| `POST /api/admin/payments/requeue`, `/dismiss`; `POST /api/admin/payment-reviews/investigate`, `/resolve` | `payments.review` |
| `POST /api/admin/payments/record-capture`; `POST /api/admin/refunds/mark-processing`, `/record-result`, `/record-external` | `refunds.record` |
| `POST /api/admin/refunds/request` | `refunds.request` |
| `POST /api/admin/refunds/approve`, `/cancel` | `refunds.approve` |
| `GET /admin` (dashboard), `/admin/bookings`; `GET /api/admin/dashboard`, `/api/admin/bookings`, `/api/admin/bookings/detail` | `bookings.view` |
| `GET /admin/price-rules`, `/admin/concessions`; `GET\|POST /api/admin/price-rules`, `/api/admin/concessions`; `POST …/price-rules/deactivate`, `…/concessions/update` | `catalog.manage` |
| `GET /admin/audit-logs`, `/api/admin/audit-logs` | `audit.view` |
| `GET /admin/failed-mails`, `/api/admin/failed-mails`; `POST /api/admin/failed-mails/retry` | `outbox.resend` |

Lệnh test (skill `run-tests`): `docker compose -f compose.verify.yaml -p cbcancelapiverify20261030a exec -T -e CINEMA_VERIFY_SERVER_UUID=<uuid> app vendor/bin/phpunit <path>`; jsdom chạy trên host. "Đỏ" = fail đúng lý do thiếu hành vi; "xanh" = dán dòng tổng kết thật.

---

## Phase A — M7b (TASKS 12.2, một phần 12.5)

### Task A0: Nhánh và mốc

- [ ] Kiểm `git status`, không phiên khác đang ghi; tạo `feature/m7b-payments-refunds` từ `main`; ghi số dòng bảng DB test; commit plan.

### Task A1: Sổ hoàn tiền

**Files:** Create `RefundLedger.php`, `RefundException.php`, `RefundQueries.php`, `tests/Integration/Payment/RefundLedgerTest.php`, `RefundApproveRaceTest.php`, `tests/Support/refund_worker.php`.

**Interfaces — Produces** (`RefundLedger(Connection $connection)`, mọi hàm nhận cuối cùng `AuditActor $actor`):
`request(int $transactionId, string $reason): int` · `approve(int $refundId, int $version): void` · `markProcessing(int $refundId, int $version): void` · `recordResult(int $refundId, int $version, string $outcome, ?string $providerRefundId, ?string $evidence, ?string $refundedAtUtc): void` · `cancel(int $refundId, int $version, string $reason): void` · `recordExternal(int $transactionId, int $amountVnd, string $providerRefundId, string $evidence, string $refundedAtUtc): int`.
`RefundException::reason()`: `not_found`, `invalid_state`, `stale_version`, `not_captured`, `winning_payment`, `over_limit`, `active_refund_exists`, `evidence_required`, `duplicate_refund_id`.

- [ ] Test đỏ: `testRequestUsesRemainingCapture`, `testSecondOpenRequestRejected`, `testWinningPaymentRejectedOnRequestApproveExternal` (Review Focus 2), `testApproveRejectsWhenReservedSumExceedsCapture`, `testUnknownKeepsReservation` (R03, R07), `testSucceededRequiresRefundIdEvidenceAndPastTime` (R04), `testReplaySameResultIsNoopAndOtherRowSameIdConflicts` (R05), `testFailedAllowsNewRequestWithNewRef`, `testFullRefundResolvesCaptureReviews` (R07; gồm dòng `requested` thừa thành `cancelled`, lượt `settled`), `testPartialExternalThenRequestRemainder` (R08), `testSucceededImmutableAndAttemptStaysSucceeded`, `testStaleVersionRejected`, `testAuditFailureRollsBack`; race: `testConcurrentApproveKeepsSumWithinCapture` (hai `refunds.requested` khác review, hai process, đúng một thắng — R02, Review Focus 1).
- [ ] Code theo D3–D7 ⇒ xanh `tests/Integration/Payment`. Commit `feat(refund): add compensation refund ledger`. Review `APPROVED`.

### Task A2: Đối soát tay

**Files:** Create `ManualReconciliation.php`, `tests/Integration/Payment/ManualReconciliationTest.php`; Modify `PaymentReviewResolver.php`, `PaymentRecordQueries.php` (`resolved_by`, `requested_by`), `RefundService.php` (người yêu cầu), `PaymentException.php`, `ResolvePaymentReviewTest.php`.

**Interfaces — Produces** (lỗi là `PaymentException`): `requeue(int $attemptId, AuditActor $actor): void` · `dismiss(int $attemptId, string $reference, AuditActor $actor): void` · `recordCapture(int $attemptId, int $amountVnd, string $reference, string $paidAtUtc, AuditActor $actor): int` (id refund) · `startInvestigation(int $reviewId, AuditActor $actor): void` · `resolveReview(int $reviewId, string $resolutionCode, string $reference, AuditActor $actor): void`. `PaymentReviewResolver::resolveNotCaptured(int $reviewId, string $reference, ?AuditActor $actor = null)` (mặc định `system`, CLI không đổi).

- [ ] Test đỏ: `testRequeueSchedulesNowAndReconcilerQueries`, `testRequeueRejectsDisabledGatewayCapturedLeasedOrDeferredReview` (lượt `deferred_review` cũ chỉ kết luận không thu hoặc ghi nhận thu), `testRequeuedInconclusiveOldAttemptReturnsToManualReview`, `testDismissNeedsClosedBookingAndNoOpenReview`, `testRecordCaptureRefusedWhilePendingPayment`, `testRecordCaptureReasonByBookingAndAmount` (ba nhánh D8), `testRecordCaptureIssuesNoTicketAndKeepsSeats`, `testWebhookAfterManualCaptureIsReplayed` (Review Focus 3), `testManualResolveCodesPerCase` (review có tiền không đóng tay được, trừ lượt thắng), `testWinningAttemptReviewClosableWithNoExtraFunds` (`amount_mismatch` ghi trước khi thu; cần mã tham chiếu, có audit, đơn và vé không đổi, lượt rời `manual_review`), `testNewEvidenceReopensResolvedReview`.
- [ ] Code ⇒ xanh `tests/Integration/Payment`. Commit `feat(payment): add manual reconciliation actions`. Review `APPROVED`.

### Task A3: API đọc

**Files:** Create `PaymentAdminReadService.php`, `Admin/PaymentController.php`, `Requests/Admin/PaymentListRequest.php`, `tests/Integration/Admin/AdminPaymentReadTest.php`; Modify `PaymentQueries.php` (liệt kê `skipped`, dùng chung điều kiện `DUE` và `targetClause`), `routes/admin.php`, `AllowedMethods.php`, `permissions.php`.

**Produces:** list → `{ok, items:[{attempt_id, booking_code, provider, amount_vnd, captured_amount_vnd, status, reconciliation_state, review_reasons, created_at}], pagination, counts:{review,manual,skipped}}`; detail → `{ok, attempt, booking, reviews[], refunds[] (kèm version), notifications[] (source, result_code, observed_amount_vnd, received_at), audit[], actions[]}`; `actions` là tên thao tác server cho phép lúc đọc.

- [ ] Test đỏ: `testThreeGroupsAndCounts`, `testSkippedMatchesReconcilerCount`, `testDetailOmitsPaymentUrlAndPayload`, `testCustomerAndStaffForbidden` (R06, A02), `testBadGroupOrIdRejected`.
- [ ] Code ⇒ xanh, cùng `AllowedMethodsTest`, `PermissionMatrixTest`. Commit `feat(admin): list payments needing attention`. Review `APPROVED`.

### Task A4: API ghi

**Files:** Create `Admin/PaymentActionController.php`, `Admin/RefundController.php`, `Requests/Admin/PaymentActionRequest.php`, `RefundActionRequest.php`, `tests/Integration/Admin/AdminRefundActionTest.php`; Modify `routes/admin.php`, `AllowedMethods.php`, `permissions.php`.

**Consumes:** A1, A2. Mã HTTP: input sai 400; không thấy 404; `invalid_state`, `stale_version`, `over_limit`, `winning_payment`, `active_refund_exists`, `duplicate_refund_id`, `busy`, điều kiện đối soát 409; `COMMIT_OUTCOME_UNKNOWN` 503. Giờ nhập là UTC RFC 3339.

- [ ] Test đỏ: một ca thành công cho mỗi route, bảng mã lỗi, `testActorTakenFromSessionNotBody` (A02), `testMissingCsrfRejected`, `testStaffCannotApproveOrRecord` (R06), `testControlCharactersAndOverlongReferenceRejected`.
- [ ] Code ⇒ xanh. Commit `feat(admin): add refund and reconciliation endpoints`. Review `APPROVED`.

### Task A5: Trang "Thanh toán"

**Files:** Create `Admin/PaymentPageController.php`, `resources/views/admin/payments/index.blade.php`, `public/assets/js/admin-payments.js`, `tests/JavaScript/AdminPaymentsPageTest.mjs`, `tests/Integration/Admin/AdminPaymentPageTest.php`; Modify `routes/admin.php`, `AllowedMethods.php`, `permissions.php`, `layouts/main.blade.php` (link).

- [ ] Test đỏ: ba tab và số đếm; chỉ hiện nút có trong `actions`; mỗi thao tác tiền qua bước xác nhận trong trang nêu số tiền, mã đơn; 409 ⇒ tải lại chi tiết và báo; bấm đúp gửi một lần; `<script>` trong chứng từ hiện nguyên chữ (Review Focus 4).
- [ ] Code ⇒ xanh jsdom, `tests/Integration/Admin`. Commit `feat(admin): add payment operations page`. Review `APPROVED`.

### Task A6: Hủy link payOS

**Files:** Create `CancelsPaymentLink.php`, `tests/Integration/Payment/PayosCancelTest.php`; Modify `PayosGateway.php`, `PaymentReconciler.php`, `app/Console/ScheduleOutput.php`, `tests/Unit/Payment/…` (gateway payOS), `README.md`.

**Produces:** `CancelsPaymentLink::cancelPayment(PaymentQuery $query): void`, ném `QueryFailed`; cùng timeout như `query()`. Log `cancel_failed provider=… attempt=… reason=…`.

- [ ] Đo trước: đọc tài liệu API hủy; script tạm ngoài repo, tối đa 8 request: tạo link 2.000đ, hủy, tra, hủy lại, hủy mã lạ. Không chuyển tiền. Kết quả trái D10 ⇒ dừng, hỏi.
- [ ] Test đỏ: `testClosedBookingPendingLinkIsCancelled`, `testOpenBookingLinkNotCancelled`, `testNoCancelWhenBudgetShort`, `testCancelFailureKeepsAttemptScheduled`, `testPaidBeforeCancelBecomesLateCapture` (Review Focus 5), `testCancelResponseSignatureNotTrustedForState` (trạng thái chỉ đổi qua query).
- [ ] Code ⇒ xanh `tests/Integration/Payment`, `tests/Unit/Payment`. Commit `feat(payment): cancel payOS links of closed bookings`. Review `APPROVED`.

### Task A7: Đóng phase A

- [ ] Codex review toàn nhánh tới `APPROVED`.
- [ ] Full suite một lần, chạy nền: unit, feature, integration, jsdom (mốc M4: 669 / 1001 / 1661 / 9). Số dòng DB test khớp A0. Destructive không chạy (không đổi `database/`).
- [ ] Smoke dev bằng `fake`: đơn hủy rồi IPN thành công ⇒ review ⇒ duyệt ⇒ đang xử lý ⇒ ghi kết quả ⇒ review tự đóng; tắt `fake` với một lượt chờ ⇒ thấy ở nhóm `skipped`; payOS: hủy đơn có link ⇒ scheduler hủy link. Không chạy được ⇒ ghi "chưa RUN". Xóa đúng dữ liệu smoke, tắt cổng đã bật.
- [ ] `README.md`, `docs/architecture.md`, `TASKS.md` 12.2, 12.5, `HANDOFF.md`, "Kết quả thực thi"; `graphify update .`; commit docs.

## Phase B — M7a, M7c, M7d (TASKS 5.1, 5.5, 12.1, 12.3, 12.4, 12.5)

Quyền xin lại ở đầu phiên phase B theo bảng dưới. Mỗi task gồm hai commit (API + service, rồi trang + JS), mỗi commit tối đa khoảng 10 file; route, quyền, `AllowedMethods` đi cùng commit tạo controller.

### Task B0: Nhánh và mốc

- [ ] Tạo `feature/m7-admin-ops` từ `main` đã có phase A; ghi số dòng DB test.

### Task B1: Đơn đặt vé (5.5)

**Files:** `app/Services/Admin/AdminBookingQueries.php`, `Admin/BookingController.php`, `BookingPageController.php`, `BookingListRequest.php`, `views/admin/bookings/index.blade.php`, `admin-bookings.js`, `AdminBookingTest.php`, `AdminBookingsPageTest.mjs`.
**Produces:** `search(array $filters, int $page, int $perPage): array`, `detail(string $code): ?array` (items, concessions, attempts kèm `attempt_id` để mở trang Thanh toán, tickets không token, reviews, refunds, audit).

- [ ] Test đỏ: lọc từng tiêu chí; `q` khớp một phần không ra; chi tiết không có `qr_`, `token`, `payment_url`; mã lạ 404; staff 403; JS hiện tên khách chứa HTML nguyên chữ.
- [ ] Code ⇒ xanh. Commits `feat(admin): …`.

### Task B2: Dashboard (5.1)

**Files:** `app/Services/Admin/AdminDashboard.php`, `Admin/DashboardController.php`, `DashboardPageController.php`, `DashboardRequest.php`, `views/admin/dashboard.blade.php`, `admin-dashboard.js`, `AdminDashboardTest.php`, jsdom; `layouts/main` đổi các link admin thành một link "Quản trị" cùng menu ở trang `/admin`.
**Produces:** `summary(int $cinemaId, string $date): array{bookings_confirmed:int,tickets_sold:int,gross_captured_vnd:int,refunded_vnd:int,net_vnd:int,open_reviews:int,attention_attempts:int,failed_mails:int}`.

- [ ] Test đỏ: `testRequestedRefundDoesNotReduceNet` (R01), `testSucceededRefundCountsOnRefundDay`, `testCompensationCaptureCountedOnce`, `testDayBoundaryFollowsCinemaTimezone` (16:59:59Z và 17:00:00Z), `testOtherCinemaExcluded`, ngày sai 400.
- [ ] Code ⇒ xanh. Commits.

### Task B3: Giá vé

**Files:** `app/Services/Admin/AdminPriceRuleService.php`, `Admin/PriceRuleController.php`, `PriceRulePageController.php`, `PriceRuleCreateRequest.php`, trang + JS, `AdminPriceRuleTest.php`, race + worker, jsdom.
**Produces:** `create(array $input): int`, `deactivate(int $id): void`, `list(int $cinemaId, int $page, int $perPage): array`.

- [ ] Test đỏ: chồng lấn từng chiều (hiệu lực nửa mở kề nhau được nhận; thứ không giao; khung giờ qua nửa đêm; priority khác); `testConcurrentOverlappingCreateOnlyOne`; `testCreatedRuleResolvableByPriceRuleService`; cấu hình hỏng theo hợp đồng `PriceRuleService` bị từ chối; giá ngoài miền; ngừng rule không đổi giá suất đã publish.
- [ ] Code ⇒ xanh cùng `tests/*/Pricing`. Commits.

### Task B4: Bắp nước

**Files:** `app/Services/Admin/AdminConcessionService.php`, controller, page controller, hai request, trang + JS, `AdminConcessionTest.php`, jsdom.

- [ ] Test đỏ: SKU trùng 409; sửa SKU bị từ chối; `expected_updated_at` cũ 409; ngừng bán biến khỏi `/api/concessions`; đơn cũ giữ snapshot.
- [ ] Code ⇒ xanh. Commits.

### Task B5: Audit và mail lỗi

**Files:** `app/Services/Admin/{AuditLogQueries,FailedMailService}.php`, hai controller, page controller, hai trang + JS, `AdminAuditLogTest.php`, `AdminFailedMailTest.php`, jsdom. Quá 10 file ⇒ tách commit audit và mail.
**Produces:** `AuditLogQueries::page(?string $entityType, ?int $entityId, int $page, int $perPage): array`; `FailedMailService::page(int $page, int $perPage): array`, `retry(string $uuid): void`.

- [ ] Test đỏ: lọc audit; `before_safe` chứa HTML hiện nguyên chữ; danh sách mail không trả payload, ciphertext, email; payload lạ ⇒ dòng "không đọc được", không unserialize class khác; retry chuyển đúng một job sang `jobs` cùng token; hai process retry cùng uuid ⇒ một job (race); uuid lạ 404; thiếu quyền 403.
- [ ] Code ⇒ xanh cùng `tests/Integration/Outbox`. Commits.

### Task B6: Đóng M7

- [ ] Codex review toàn nhánh; full suite một lần; kiểm trình duyệt các trang admin (roadmap: M7 kiểm browser cuối milestone) gồm bề rộng 375 px; smoke gửi lại mail lỗi bằng Mailpit tắt rồi bật; xóa dữ liệu thử.
- [ ] `TASKS.md` 5.1, 5.5, 12.1, 12.3–12.5; `HANDOFF.md`; ghi chú trang mới vào plan UI (D2); `graphify update .`; commit docs.

## Quyền xin duyệt (cho phase A; phase B xin lại cùng bảng, trừ P8)

| # | Quyền | Phạm vi |
|---|---|---|
| P1 | Git | Tạo nhánh phase; stage từng path, commit trên nhánh (gồm plan này) |
| P2 | Ghi file | File nêu trong task của phase, docs nêu ở task đóng phase, `HANDOFF.md`, `TASKS.md` |
| P3 | Docker verify | `ps`, `start`, `exec` `php -l`, `artisan`, PHPUnit; xóa theo id dòng thử do phiên này để lại |
| P4 | Host | Test jsdom, `graphify update .`, `docker compose config --quiet` |
| P5 | Codex CLI | Review chỉ đọc (gửi mã nguồn tới Codex như các phase trước), tắt fast, được dùng account hai |
| P6 | Dev | `docker compose --profile dev up -d --no-deps app scheduler` (bật/tắt cổng bằng biến shell), restart `worker`; sao lưu `mysqldump` ra ngoài repo; tạo dữ liệu smoke (gồm một admin thử nếu cần), đọc để kiểm, xóa đúng dữ liệu đó |
| P7 | Trình duyệt | Browser pane tại `localhost:8080`, đăng nhập bằng tài khoản thử do phiên tạo |
| P8 | API payOS thật (A6) | Tối đa 8 request đo và một lượt smoke tạo/hủy, bằng khóa trong env container (không đọc, không in); không chuyển tiền |

**Không gồm, hỏi riêng:** merge `main`, push, `down`/`down -v`, đọc/sửa `.env`, mở tunnel, chạy migration, cài dependency/skill, xóa file untracked, mọi thao tác chuyển hoặc hoàn tiền thật.

**Điểm dừng khi thiếu quota:** sau commit đã `APPROVED` của một task bất kỳ; ghi `HANDOFF.md` và nhắc người dùng. A1–A2 dùng được ngay qua test; từ A5 mới dùng được trên giao diện.

## Kết quả thực thi

| Phần | Commit | Codex (chỉ đọc, `service_tier` default) |
|---|---|---|
| A0 plan, mốc DB (37 bảng) | `1fcbb05` | — |
| A1 sổ hoàn tiền | `d8e3380`, `4f1c5d9`, `07d37fd`, `2ff5be8` | `APPROVED` lượt 4 (tại `2ff5be8`) |
| A2 đối soát tay | `17dceec`, `f7ec384`, `625d6ca` | `APPROVED` lượt 3 (tại `625d6ca`) |
| A3 API đọc | `7e8d314`, `cba34c2`, `5b91213`, `2814be8` | `APPROVED` lượt 4 (tại `2814be8`) |
| A4 API ghi | `b9899ba`, `7670a12`, `24c5b52`, `987a9ad`, `58141b0`, `46fa6e6`, `cd2bd20`, `0038f58`, `815b452`, `8ec9c43`, `68da946` | Chưa `APPROVED`; người dùng cho dừng vòng sau khi sửa `68da946` |
| A5 trang Thanh toán | `3b6bb1d`, `d4f4c3a` và các commit sửa chung với A4, `67ff202` | Như A4 |
| A6 hủy link payOS | `5ab1b81`, `79925b9`, `b4fa2d2`, `58bf102` (gỡ `b4fa2d2`) | `APPROVED` lượt 4 (tại `58bf102`) |
| A7 đóng phase A | `f34c195`, commit docs | Toàn nhánh: lượt 2 còn `CHANGES REQUESTED` chỉ vì ca chiều ngược (ghi ở "Giới hạn dự kiến"); người dùng duyệt merge khi full suite đạt |

Bản tóm tắt từng lượt ở `storage/logs/codex-m7-a1*.md` (không commit). Test trên stack verify: `tests/Integration/Payment` tại `07d37fd` `OK (381 tests, 7149 assertions)`; sau `2ff5be8` chỉ chạy lại hai class của sổ hoàn tiền, `OK (21 tests, 485 assertions)`. Số dòng DB test khớp A0. Unit, feature, jsdom và full suite chưa chạy.

### Lệch so với plan (A1)

- Thêm file `tests/Integration/Payment/RefundFixtureTrait.php` (dùng lại ở A2). `PaymentRecordQueries::resolveReview()` đã nhận `?int $resolvedBy` (phần của A2).
- `RefundException` thêm `invalid_input`, `commit_unknown`; A4 trả `invalid_input`, `evidence_required` là 400 và `commit_unknown` là 503.
- Sổ chỉ nhận actor loại `staff`. Audit refund có `reason`, **không** có `evidence_reference`; duyệt ghi thêm audit `payment_review.refund_required`.
- `PaymentService`: thông báo không thu tiền sai số trên lượt **đã thu** vẫn trả `amount_mismatch` cho cổng nhưng review lưu là `unknown_outcome`.
- Hoàn đủ không đưa lượt còn thông báo `deferred_review` cũ ra khỏi `manual_review` (đã đổi ở A2).
- Chuyển tiền hoàn khác số của yêu cầu: giữ D5; ghi `failed`, nhập số đã chuyển bằng "hoàn ngoài", yêu cầu phần còn lại. Bước xác nhận ở A5 phải hiện số tiền và nêu quy trình này.
- Không sửa theo review: hoàn đủ đóng mọi review tiền của lượt, kể cả `amount_mismatch` ghi trước khi thu (D7); `refund_worker.php` không tự kiểm server UUID (theo mẫu sẵn có).

### Lệch so với plan (A2)

Bản tóm tắt review ở `storage/logs/codex-m7-a2*.md`. `tests/Integration/Payment` tại `f7ec384` `OK (399 tests, 7590 assertions)`, `tests/Unit/Payment` tại `17dceec` `OK (326 tests, 1269 assertions)`; sau `625d6ca` chỉ chạy lại bốn class sổ hoàn tiền và đối soát tay, `OK (52 tests, 1183 assertions)`. Số dòng DB test khớp A0.

- Thêm file `OperatorInput.php` (kiểm dữ liệu nhập, dùng chung với sổ hoàn tiền). `PaymentGatewayRegistry::serves()` thay hàm riêng của `PaymentService`.
- `resolveReview()` thêm tham số `int $seenNotificationId` trước `$actor`: lệch thông báo mới nhất ⇒ `STALE_VIEW`. **A3 phải trả id thông báo mới nhất của lượt trong chi tiết; A4 nhận lại nó và trả 409.** CLI không kiểm.
- Mã lỗi mới của `PaymentException`: `ATTEMPT_NOT_FOUND` (404), `ACTION_NOT_ALLOWED`, `STALE_VIEW`, `REVIEW_BUSY`, `REVIEW_NOT_RESOLVABLE` (409), `INVALID_INPUT` (400).
- D7 siết thêm: `unknown_outcome` trên lượt đã thu **không thắng** chỉ đóng khi còn review tiền khác đang mở hoặc đã hoàn đủ (ca thu mà không phát vé phải hoàn trước).
- D8 bổ sung: lượt ghi thu bằng tay nhận mã giao dịch của thông báo cùng số tiền đầu tiên; mã khác về sau ⇒ `unknown_outcome`. Lượt cổng tự báo thu giữ luật replay M2c. Dấu ghi tay là `payment_reviews.notes = manual_capture`.
- Người đã kết luận (hoàn đủ, đóng review cuối, kết luận không thu, ghi nhận thu) thì thông báo `deferred_review` cũ chuyển `ignored` và lượt thôi bị cách ly; thay hành vi giữ `manual_review` ghi ở A1.

### Lệch so với plan (A3)

Bản tóm tắt review ở `storage/logs/codex-m7-a3*.md`. Test trên stack verify: unit `OK (669 tests, 2015 assertions)`; feature 1001 ca, 1 ca đỏ `AdminGateTest` (coi mọi route admin là `catalog.manage`), sửa rồi chạy lại class đó `OK (34 tests, 756 assertions)`, không chạy lại cả feature; unit cùng `tests/Integration/{Database,Admin,Payment}` tại `5b91213` `OK (1757 tests, 25826 assertions)`; sau `2814be8` chỉ chạy lại `AdminPaymentReadTest` `OK (14 tests, 263 assertions)`. Số dòng DB test khớp A0.

- Thêm file `PaymentDetailRequest.php`. Luật cho phép thao tác thành hàm tĩnh ở `ManualReconciliation` (`attemptActions`, `resolutionCodes`) và `RefundLedger` (`attemptActions`, `refundActions`), lệnh ghi và trang đọc dùng chung. Ba test cũ ghim danh sách route đã cập nhật.
- Chi tiết trả thêm `latest_notification_id`, `busy`; `actions` cấp lượt gồm `requeue`, `dismiss`, `record_capture`, `request_refund`, `record_external`; mỗi review có `actions` (`investigate`) và `resolution_codes`; mỗi refund có `actions` (`approve`, `cancel`, `mark_processing`, `record_result`).
- `OwnedTransaction::begin()` thêm tham số `$snapshot` (`REPEATABLE READ`); danh sách và chi tiết đọc trong một transaction.
- Không sửa theo review: chi tiết vẫn trả email khách cho người có `payments.review` (ràng buộc plan cấm log và commit email, không cấm màn quản trị; người hoàn tiền tay cần liên hệ).
- Cho A4: đóng review nhận `latest_notification_id` người dùng đã xem. Cho A5: nút chỉ hiện theo `actions`, `resolution_codes`; `busy` thì báo đang hỏi cổng.

### Lệch so với plan (A4–A5)

- Thêm file `RespondsToMoneyAction.php`; sửa thêm `AdminFormRequest.php` (giờ UTC `Z` hoặc `+00:00`, trường tùy chọn, `no-store`), `AdminGate.php`, `bootstrap/app.php`. Mọi phản hồi API tiền là JSON `no-store`, kể cả khi bị chặn; lỗi hạ tầng ở lớp chung trên POST là `commit_unknown`.
- Mã lỗi: đối soát `attempt_not_found`, `review_not_found`, `action_not_allowed`, `stale_view`, `busy`, `review_not_resolvable`, `duplicate_reference`, `invalid_input`, `commit_unknown`; sổ hoàn tiền trả `reason()` (thêm `not_executor`); sai dạng hoặc mã kết luận lạ là `invalid_request`.
- Chuỗi nhập chỉ cắt dấu cách hai đầu; ký tự điều khiển và `U+2028/2029` bị từ chối.
- Thay đổi hành vi (người dùng duyệt 30/11): **đổi D5** — ghi `failed` phải nêu số đã chuyển (`transferred_vnd`, `0` được); số khác 0 ghi thêm khoản đã hoàn ngoài trong cùng transaction (thay quy trình hai bước ở mục A1); chỉ admin đã bấm "Bắt đầu chuyển tiền" được ghi `failed`; `failed` không có đường gửi lại; mã hoặc giờ hoàn kèm kết quả không có tiền đi bị từ chối.
- `POST /api/admin/refunds/request` nhận `expected_amount_vnd`; chi tiết lượt trả `refund_remaining_vnd`.
- Một mã chứng từ thu chỉ ghi được một lần (kiểm trên audit, không phân biệt hoa thường).
- Review: `storage/logs/codex-m7-a4*.md`, `a5*.md`, `a45*.md`. Tài khoản Codex một hết quota giữa chừng, dùng tài khoản hai; sandbox của tài khoản hai không đọc được file nên diff được đưa thẳng vào prompt.
- Ngày 30/11 người dùng quyết định: ý gia cố nhập liệu ngoài D1–D17 ghi thành giới hạn, không chạy thêm lượt cho A4/A5.

### Lệch so với plan (A6)

- Đo API thật 30/11 (5 request, link 2.000đ, không trả tiền): hủy và hủy lại đều `00`, `data.status` `CANCELLED`; mã lạ `101`.
- Test đối soát nằm trong `PayosReconcileTest.php` (không tạo `PayosCancelTest.php`), test gateway trong `PayosQueryTest.php`.
- Chỉ hủy khi lượt còn trong hàng đối soát. Lượt chạy hết ngân sách sau query thì lượt hỏi sau mới hủy (đã thử đưa lượt về đến hạn ngay ở `b4fa2d2`, review chỉ ra lỗi, gỡ ở `58bf102`).

### Đóng phase A (A7)

- Full suite một lần tại `f34c195` (30/11, stack verify): unit `OK (677 tests, 2048 assertions)`, feature `OK (1001 tests, 15508 assertions)`, integration `OK (1776 tests, 37002 assertions)`, jsdom 10/10; số dòng DB test khớp A0. Destructive không chạy (không đổi `database/`).
- Smoke dev đạt: (1) `fake`: đơn hủy rồi IPN thành công ⇒ review ⇒ duyệt ⇒ đang chuyển ⇒ ghi `failed` kèm 25.000đ đã chuyển ⇒ yêu cầu 50.000đ ⇒ duyệt ⇒ đang chuyển ⇒ `succeeded` ⇒ review tự đóng "Đã hoàn đủ", lượt `settled`; (2) chỉ bật `payos`: lượt `fake` đang chờ hiện ở nhóm `skipped`; (3) payOS thật, link 2.000đ: hủy đơn ⇒ query `PENDING` ⇒ hủy ⇒ query `CANCELLED` ⇒ `settled`, không review, không chuyển tiền; (4) trang Thanh toán ở 375px không tràn ngang. Dữ liệu smoke đã xóa, số dòng khớp bản sao lưu (`Downloads/cinema_booking_backups/dev-before-m7a-smoke-20261130.sql`).
- Review toàn nhánh (`storage/logs/codex-m7-a7*.md`): lượt 1 sửa dùng lại mã giao dịch cổng làm chứng từ thu và `no-store` trên lỗi nhập của API đọc (`f34c195`); lượt 2 chỉ còn ca chiều ngược, không sửa.

### Quyết định bổ sung trước A2

- Review `amount_mismatch` ghi trước khi thu trên lượt sau đó **thắng** (đã phát vé) không hoàn được (D3) và D7 cũ không cho đóng tay. Người dùng duyệt ngày 30/11: đóng tay được, mã `no_extra_funds`, áp cho mọi review của lượt thắng (đã ghi vào D7 và test A2).

### Phase B (30/11, `feature/m7-admin-ops` từ `main` = `18c6311`)

| Phần | Commit |
|---|---|
| B1 đơn đặt vé: API, trang | `ac53167`, `840aa33` |
| B2 dashboard và menu quản trị | `a885455` |
| B3 giá vé | `0645bdc` |
| B4 bắp nước | `b23f223` |
| B5 audit và mail lỗi | `8e6560e` |
| Sửa theo review và kiểm trình duyệt | `6da9164`, `f42f67e`, `ab69019`, `a41865b` |

**Codex (chỉ đọc, ba lượt cuối phase): chưa `APPROVED`.** Lượt 3 còn một lỗi do lượt sửa trước tạo ra (job mail mang middleware dạng chuỗi vẫn gửi lại được), đã sửa ở `a41865b` kèm test; commit này **chưa** được review lại. Bản tóm tắt ở `storage/logs/codex-m7-b6*.md`.

- Đã sửa: tra đơn khớp cả dấu; mốc ngày dashboard khi rạp đổi giờ đúng nửa đêm; chỉ đưa lại job mail đúng dạng chuẩn; API M7 giữ `no-store` và `commit_unknown` khi lỗi ở lớp chung; xóa hàng cũ khi đang tải; mọi lần gửi lại đều cảnh báo thư trùng.
- Không sửa: chặn gửi lại thư có thể đã tới (gửi là at-least-once, muốn chặn cần migration); `per_page` tới 100 (quy ước chung, mặc định 20); lý do hoàn tiền do người vận hành gõ hiện trong audit (D11, chỉ `audit.view`).

**Test.** Full suite một lần tại `a41865b` (stack verify): unit `OK (677 tests, 2066 assertions)`, feature `OK (1001 tests, 15945 assertions)`, integration `OK (1929 tests, 39739 assertions)`, jsdom 16/16; số dòng DB test khớp A0. Destructive không chạy (không đổi `database/`). TDD: PHPUnit có lượt đỏ cho B1–B4 và các lượt sửa review, jsdom có lượt đỏ cho B1, B2; test jsdom của B3–B5 và PHPUnit của B5 viết trước nhưng không chạy lượt đỏ.

**Smoke dev đạt** (30/11, sao lưu `Documents/cinema_booking_backups/dev-before-m7b-smoke-20261130.sql`): dashboard đúng 1 đơn, 1 vé, 120.000đ; tạo giá 90.000đ, rule chồng lấn bị từ chối, suất publish sau đó mang giá mới; món bắp nước mới hiện ở checkout; thanh toán `fake`; tắt Mailpit ⇒ mail vào `failed_jobs` (`mail_transport`) ⇒ bật lại ⇒ gửi lại từ trang ⇒ đúng một thư; link từ chi tiết đơn sang trang Thanh toán; 375px: bảy trang quản trị không tràn ngang. Bước gửi lại chạy trên mã `6da9164`; kiểm payload chặt hơn ở hai commit sau chỉ có PHPUnit. Dữ liệu smoke đã xóa, số dòng khớp trước smoke.

**Lệch so với plan:**

- B1: thêm `BookingDetailRequest.php`; `snapshot()` chuyển từ `PaymentAdminReadService` sang `OwnedTransaction`; trang Thanh toán mở chi tiết theo `?attempt_id=`.
- B2–B5 mỗi task một commit (plan ghi hai); B5 gộp audit và mail trong một commit 35 file, không tách như plan.
- B3–B5 thêm file request, trait `RespondsToAdminAction`, `OwnsAdminTransaction`; `AdminCatalogException` đổi tên `AdminWriteException`.
- B5 (D16): "Gửi lại" tự `pushRaw` đúng payload rồi xóa dòng lỗi trong một transaction, không gọi `queue:retry`.
- `AdminGate::isMoneyApi` đổi thành `isStrictApi`, áp thêm cho API M7.
- Sự cố test: hai tên hàm request (`date()`, `uuid()`) đè `Illuminate\Http\Request` làm PHPUnit chết giữa chừng, để lại dòng thử trong DB test; đã đổi tên và xóa đúng các dòng đó.

### Sửa sau khi đóng M7 (30/11, `fix/m7-open-findings` từ `main` = `f1b073c`)

| Commit | Sửa gì |
|---|---|
| `bde6863` | Cổng báo thu bằng mã đã được ghi thu tay cho lượt khác ⇒ lượt này không được ghi thu, không phát vé, vào đối soát tay (`gateway_transaction_reused`). Giờ hoàn sớm hơn giờ khách trả đã biết bị từ chối (`evidence_required`) |
| `6c61dd1` | Mail lỗi chỉ gửi lại được khi chuỗi job trùng đúng job `BookingMailQueue` tạo ra; thay các phép soát từng thuộc tính |
| `7310c67` | Đối chiếu mã ghi tay ở thông báo cổng chỉ trong cùng provider và tài khoản merchant. Đường ghi thu tay vẫn kiểm toàn cục |

**Codex (chỉ đọc, ba lượt): lượt 3 `APPROVED` toàn nhánh tại `7310c67`** (review tĩnh, không chạy test). Lượt 1 còn job mail mang callback dạng chuỗi; lượt 2 còn mã ghi tay của cổng khác chặn nhầm giao dịch hợp lệ. Bản tóm tắt ở `storage/logs/codex-m7-fix*.md`.

**Test.** Full suite một lần tại `7310c67` (stack verify): unit `OK (677 tests, 2066 assertions)`, feature `OK (1001 tests, 15945 assertions)`, integration `OK (1935 tests, 39876 assertions)`, jsdom 16/16; số dòng DB test khớp A0. Destructive không chạy (không đổi `database/`). Không chạy smoke dev hay trình duyệt cho các sửa này; `worker`, `scheduler` dev chưa khởi động lại.

## Giới hạn dự kiến

- shortcut: khoản chuyển lần hai vào cùng một lượt (payOS chuyển bù) không vào sổ vì hạn mức là tiền thu đã ghi; trả tay rồi đóng review mã `extra_funds_returned_externally`.
- shortcut: nhập tay sai số tiền hoặc kết quả hoàn không sửa được trong app (dòng `succeeded` và tiền thu bất biến); đính chính cần thao tác DB có chứng từ.
- shortcut: nhóm `skipped` tính theo cấu hình container `app`; lệch với `scheduler` thì số hiện khác log.
- shortcut: dashboard và danh sách chưa có index riêng; thêm migration khi dữ liệu lớn.
- shortcut: người đã bắt đầu chuyển không còn thì dòng kẹt ở `processing`/`unknown`, gỡ bằng thao tác DB có chứng từ.
- shortcut: chứng từ thu trùng chỉ chặn bằng kiểm dưới khóa suất, không có unique index.
- shortcut: hai suất khóa riêng nên ghi thu tay cho lượt A và thông báo cổng mang cùng mã cho lượt B đến đúng cùng lúc vẫn lọt cả hai; muốn chặn cần unique index (migration).
- shortcut: ghi nhầm mã cho lượt A thì lượt B bị giữ ở đối soát tay, khách chưa có vé; chứng từ đã ghi không sửa được trong app.
- shortcut: người đã kết luận (ghi thu tay, hoàn đủ, đóng review) thì thông báo `deferred_review` cũ của M2b thành `ignored`, không đối chiếu từng thông báo; vẫn hiện trong chi tiết lượt.
- shortcut: lượt không biết giờ khách trả thì giờ hoàn chỉ kiểm không ở tương lai.
- shortcut: hệ thống không thấy ngân hàng; số tiền và kết quả người vận hành khai là nguồn sự thật, có audit và chứng từ.
- shortcut: lượt đối soát hết ngân sách sau query thì hủy link ở lượt hỏi sau (thêm một giãn cách 30 giây).
- shortcut: gửi lại mail là at-least-once; thư đã tới mà job vẫn lỗi thì gửi lại ra thư thứ hai, trang chỉ cảnh báo.
- shortcut: kiểm job trước khi gửi lại chỉ soát handler và dữ liệu job, không soát metadata cấp payload (sửa được `failed_jobs` nghĩa là đã có quyền ghi DB).
- shortcut: job lỗi phải trùng đúng dạng serialize hiện tại; đổi lớp job hoặc nâng Laravel làm đổi dạng thì job cũ hiện "không đọc được" và chỉ còn đường dòng lệnh.
- shortcut: sai method hoặc URI lạ dưới API M7 vẫn đi fallback chung, không có `no-store` (phản hồi không mang dữ liệu).
- shortcut: `php artisan queue:retry` bỏ qua mọi kiểm tra của trang mail lỗi.
- Hoàn tiền thật luôn làm tay ngoài hệ thống (Q3); app chỉ ghi sổ.
