# M3b — VNPay QueryDR, đối soát, smoke sandbox (TASKS 9.6) Implementation Plan

> **For agentic workers:** Claude Code là writer duy nhất, làm trong một phiên (native, không sub-agent ghi code). Codex CLI review chỉ đọc theo commit, tắt fast; task thanh toán phải `APPROVED` mới đi tiếp. TDD theo skill `tdd`. Bước dùng checkbox.
>
> **Trạng thái:** 29/11/2026 — thực thi xong trên `feature/m3b-vnpay-querydr`, mã đến `14c49e4`, đã fast-forward vào `main` theo yêu cầu người dùng ngày 29/11, chưa push. Task 9.6 **đóng ✅ kèm giới hạn**: người dùng chấp nhận ngày 29/11 nghiệm thu bằng test tự động; chưa RUN thành công QueryDR sandbox (trả `99`) (xem "Kết quả thực thi").

**Goal:** `cinema:reconcile-payments` hỏi VNPay bằng QueryDR để chốt lượt thanh toán không nhận được IPN; lượt đã có kết quả thì thôi đối soát; cổng tắt không làm dừng cả lượt; có đường đóng review để khách trả lại được.

**Architecture:** `VnpayQueryDr` thuần (dựng request, kiểm chữ ký, phân loại); `VnpayGateway::query()` chỉ thêm HTTP qua Laravel HTTP client. Kết quả query đi qua pipeline `PaymentService` sẵn có, cùng bất biến với IPN. Không migration, không dependency mới (Guzzle đã theo `laravel/framework`).

**Tech Stack:** Laravel, PHP trong container, PHPUnit trên stack verify, `openssl` CLI làm oracle chữ ký.

**Spec:** `docs/requirements.md` Q3/Q9/Q19; roadmap `2026-11-04-full-project-completion-roadmap.md` mục M3 (P15, P20); mục "Kết quả thực thi" của `2026-11-29-m3a-vnpay-laravel.md`; tài liệu VNPay [QueryDR](https://sandbox.vnpayment.vn/apis/docs/truy-van-hoan-tien/querydr&refund.html), [bảng mã lỗi](https://sandbox.vnpayment.vn/apis/docs/bang-ma-loi/), [chuyển đổi thuật toán](https://sandbox.vnpayment.vn/apis/docs/chuyen-doi-thuat-toan/changeTypeHash.html) (đọc 29/11/2026).

## Đã đọc trên tài liệu VNPay

- `POST https://sandbox.vnpayment.vn/merchant_webapi/api/transaction`, Content-Type JSON.
- Request: `vnp_RequestId` (≤32, không trùng trong ngày), `vnp_Version=2.1.0`, `vnp_Command=querydr`, `vnp_TmnCode`, `vnp_TxnRef`, `vnp_OrderInfo` (≤255), `vnp_TransactionNo` (tùy chọn), `vnp_TransactionDate` (bằng `vnp_CreateDate` lúc pay, GMT+7), `vnp_CreateDate`, `vnp_IpAddr` (7–45, IP máy chủ gọi), `vnp_SecureHash`.
- Chuỗi ký request, nối `|`: RequestId, Version, Command, TmnCode, TxnRef, TransactionDate, CreateDate, IpAddr, OrderInfo.
- Chuỗi ký response, nối `|`: ResponseId, Command, ResponseCode, Message, TmnCode, TxnRef, Amount, BankCode, PayDate, TransactionNo, TransactionType, TransactionStatus, OrderInfo, PromotionCode, PromotionAmount.
- `vnp_ResponseCode` là kết quả **gọi API** (`00`, `02`, `03`, `91` không thấy giao dịch, `94` request trùng, `97` sai chữ ký, `99`), không phải kết quả thanh toán. Trang bảng mã lỗi ghi `94` giới hạn **5 phút**.
- `vnp_TransactionStatus`: `00` thành công, `01` chưa hoàn tất, `02` lỗi, `04` đảo, `05/06/09` hoàn tiền, `07` nghi gian lận. `vnp_TransactionType`: `01` thanh toán, `02/03` hoàn.

**Tài liệu không nói hoặc mâu thuẫn (T1 phải đo):** thuật toán của chuỗi `|` (suy ra HMAC-SHA512 từ hướng dẫn 2.1.0); không có ví dụ body hay code; field tùy chọn vắng mặt được ký thế nào; response lỗi có chữ ký không; công thức response thiếu một dấu `+`; `vnp_Amount` response có ×100 không; "trùng trong 5 phút" tính theo `RequestId` hay theo giao dịch; giao dịch đang chờ và giao dịch khách hủy trả `TransactionStatus` gì.

## Quyết định cần duyệt

| # | Vấn đề | Đề xuất | Thay thế |
|---|---|---|---|
| D1 | Đo sandbox trước khi code | T1: script tạm ngoài repo gọi QueryDR cho giao dịch thật (chờ trả, đã trả, đã hủy, mã lạ). Kết quả trái D2–D5 ⇒ dừng, hỏi | Code theo suy đoán, đo ở smoke cuối: ít một lần bạn thanh toán, dễ phải sửa lại |
| D2 | Phân loại QueryDR (API `00`, chữ ký đúng) | `TransactionType` khác `01` ⇒ nghi ngờ; status `00` ⇒ đã thu; `01` ⇒ **đang chờ**; `02` ⇒ **thất bại**; mọi mã khác ⇒ nghi ngờ (review `unknown_outcome` + `manual_review`). **Khác luật IPN M3a ở hai điểm:** response query không có mã phản hồi thanh toán nên `02` một mình là thất bại; `01` giữa lúc khách đang trả là bình thường nên không coi là nghi ngờ (quá 24 giờ vẫn vào `manual_review`). T1 thấy `02` cho giao dịch đang chờ ⇒ dừng | `01` = nghi ngờ (mọi lần hỏi sớm đều khóa đơn); `02` = nghi ngờ (đơn không bao giờ được mở lại bằng query) |
| D3 | Mã API và lỗi | `91` ⇒ `not_found`; `94` ⇒ `unknown`; cả hai không đòi chữ ký vì không đổi được tiền. `00` bắt buộc đúng chữ ký, `TmnCode`, `TxnRef`. Còn lại (`02/03/97/99`, HTTP khác 200, timeout, JSON hỏng, chữ ký sai) ⇒ lỗi: đếm `failed`, hẹn lại, không đổi trạng thái; log một dòng lý do (mã hoặc loại lỗi), không log body | Coi `91` là lỗi: lượt khách bỏ dở làm lệnh exit 1 suốt 24 giờ |
| D4 | HTTP | URL sandbox là hằng; connect 2 s, tổng 4 s (reconciler giả định ≤ 5 s); không retry, không theo redirect; `vnp_IpAddr=127.0.0.1`; `vnp_RequestId` = 32 hex ngẫu nhiên; không gửi `vnp_TransactionNo` | IP từ env; T1 bị từ chối thì đổi |
| D5 | Nhịp hỏi VNPay | Lần đầu 180 s sau khi tạo lượt, các lần sau cách 300 s; đóng đơn/lượt vẫn hỏi ngay (như hiện nay). Cổng `fake` giữ 30 s. Hệ quả: IPN mất thì query chỉ kịp xác nhận giao dịch trả trước khoảng giây 480 của cửa sổ 600 s; muộn hơn ⇒ `late_capture` + yêu cầu hoàn (Q3). T1 thấy `94` chỉ theo `RequestId` ⇒ hỏi lại trước khi hạ còn 60/60 | Giữ 30 s: dễ dính `94` liên tục |
| D6 | Settle ngay | IPN thất bại chắc chắn hoặc lượt đã thu: `settled`, xóa lịch và lease, ngay trong transaction IPN. Có review chưa resolved trên lượt (muộn, trùng, lệch tiền, nghi ngờ) ⇒ `manual_review`. Lượt khác bị đóng kèm vẫn được hỏi | Chỉ settle lượt confirmed |
| D7 | Cổng tắt hoặc metadata không khớp | Truy vấn lượt đến hạn chỉ lấy lượt khớp (cổng, mã merchant, phiên bản) của cổng đang bật, **trước** khi claim. Lượt bị bỏ qua không bị ghi gì, in `skipped=N`, exit không đổi; chờ bật lại cổng (không vào mốc 24 giờ trong lúc tắt) | Chuyển chúng sang `manual_review`; exit 1 khi `skipped>0` |
| D8 | Chặn lượt mới theo review | Chặn khi review **khác `resolved`** (`open`, `investigating`, `refund_required`), áp cho cả pay mới, replay URL, trang trạng thái, trạng thái đối soát | Giữ chỉ `open` (M7 đổi sang `investigating` sẽ vô tình mở chặn) |
| D9 | Đóng review | Lệnh `cinema:resolve-payment-review <id> --reference=<bằng chứng>`, một kết luận duy nhất: **cổng xác nhận không thu tiền**. Chỉ nhận review `unknown_outcome`/`amount_mismatch`, lượt chưa ghi tiền. Review ⇒ `resolved`, `resolution_code=confirmed_not_captured`, ghi audit; hết review thì lượt còn mở ⇒ `failed`, `settled`; đơn không đổi. Review có tiền để M7b (hoàn tiền) | Dời hẳn sang M7b, M3b chỉ làm D8; hoặc tự đóng review khi provider báo thất bại sau nghi ngờ |
| D10 | `00`/`00` với `TransactionNo=0` | **Giữ**: vẫn xác nhận, mã giao dịch `NULL` (cả IPN và query), thêm test ghim. Chữ ký đúng + hai mã thành công; chặn lại là khách mất tiền không có vé; sandbox thật luôn có số khi thành công | Coi là nghi ngờ (review, không phát vé) |
| D11 | Bằng chứng lưu từ query | `QueryResult` thêm trạng thái `suspect` và số tiền quan sát cho kết quả không thu (lệch ⇒ review `amount_mismatch` như IPN). `safe_payload` thêm `vnp_ResponseCode`, `vnp_TransactionStatus`, `vnp_TransactionType`, `vnp_TransactionNo` | Chỉ lưu trạng thái và tiền thu như hiện tại |

## Global Constraints

- Nhánh `feature/m3b-vnpay-querydr` từ `main` = `53e50f8`. Mỗi task tối đa 10 file; commit rồi mới review.
- Không log/in secret, `TmnCode`, `vnp_SecureHash`, body request/response. Không đọc `.env`.
- Kiểm chữ ký (`hash_equals`, hex không phân biệt hoa thường) **trước** khi diễn giải field của response `00`.
- Gọi cổng ngoài transaction; thứ tự khóa suất → đơn → attempt giữ nguyên.
- Test không bao giờ gọi VNPay thật: HTTP fake có `preventStrayRequests`.
- Test race chạy process thật, không `RefreshDatabase`.
- File ngoài danh sách của task hoặc test cũ đỏ ngoài dự kiến ⇒ ghi mục "Lệch"; đổi D1–D11 ⇒ dừng, hỏi.

## Review Focus

1. Query lúc khách còn đang ở trang VNPay ⇒ không đóng lượt, không khóa đơn (T1 đo, T3 test `pending`/`not_found`).
2. Response ký đúng nhưng của `TxnRef` khác, hoặc `vnp_Amount` không chia hết 100 ⇒ không ghi tiền (T2).
3. Khách bỏ dở (`91`) ⇒ exit 0, không đóng lượt trước hạn (T2, T4).
4. Tắt `vnpay` khi còn lượt chờ ⇒ lượt `fake` vẫn được đối soát, lượt vnpay không bị claim (T4).
5. Đóng review khi đơn còn hạn ⇒ trả được lượt mới; đơn đã hết hạn thì không sống lại (T5).

## File chính

| File | Trách nhiệm |
|---|---|
| `app/Services/Payment/VnpayQueryDr.php` (mới) | Body, chữ ký, kiểm và phân loại response; thuần |
| `app/Services/Payment/VnpayGateway.php` | `query()` gọi HTTP; nhịp hỏi |
| `app/Contracts/Payment/PacesQueries.php` (mới) | Nhịp hỏi riêng của cổng |
| `app/Services/Payment/PaymentService.php` | `suspect`, settle sau IPN, lịch hẹn theo cổng |
| `app/Services/Payment/{PaymentReconciler,PaymentQueries,PaymentGatewayRegistry}.php` | Lọc cổng trước claim, `skipped` |
| `app/Services/Payment/PaymentReviewResolver.php`, `app/Console/Commands/ResolvePaymentReview.php` (mới) | Đóng review |

---

### Task 0: Nhánh và precheck

- [ ] Tạo nhánh từ `main`; commit plan.
- [ ] Verify stack `cbcancelapiverify20261030a`: nếu dừng thì `start` (profile `mail`), `@@server_uuid` = `ac980b57-d44b-11f1-bed6-eea7761b6d84`, ghi số dòng các bảng.

Lệnh test: `docker compose -f compose.verify.yaml -p cbcancelapiverify20261030a exec -T -e CINEMA_VERIFY_SERVER_UUID=ac980b57-d44b-11f1-bed6-eea7761b6d84 app vendor/bin/phpunit <path>`

### Task 1: Đo QueryDR trên sandbox (P6)

**Files:** script trong scratchpad (không commit); Modify plan này (mục "Kết quả đo").

- [ ] Dev: `up -d --no-deps app scheduler` với `CINEMA_PAYMENT_PROVIDERS=fake,vnpay`; tạo suất thử và đơn; người dùng mở trang VNPay.
- [ ] Gọi QueryDR (chạy trong container `app` dev, đọc env tại chỗ, chỉ in tên field và giá trị không nhạy cảm; che `TmnCode`, không in chữ ký): (a) mã lạ; (b) hai lần liên tiếp cùng giao dịch, khác `RequestId`; (c) đang chờ trả; (d) sau khi người dùng trả; (e) một giao dịch người dùng hủy.
- [ ] Ghi: thuật toán và chuỗi ký khớp không (hai chiều), field vắng được ký ra sao, đơn vị `vnp_Amount`, mã `91/94`, `TransactionStatus` của (c)–(e), response lỗi có chữ ký không.
- [ ] Đối chiếu D2–D5; lệch ⇒ dừng, hỏi. Commit docs.

### Task 2: Contract, `VnpayQueryDr`, HTTP

**Files:** Create `app/Services/Payment/VnpayQueryDr.php`, `tests/Unit/Payment/VnpayQueryTest.php`, `tests/Support/Fixtures/vnpay/querydr-vectors.json`; Modify `app/Contracts/Payment/QueryResult.php`, `VnpayGateway.php`, `PaymentGatewayRegistry.php`, `app/Providers/AppServiceProvider.php`, `tests/Unit/Payment/VnpayGatewayTest.php`.

**Interfaces — Produces:**
- `QueryResult`: status thêm `'suspect'`; tham số cuối `?int $observedAmountVnd = null` (chỉ khi status khác `captured`, > 0).
- `VnpayQueryDr::__construct(string $tmnCode, string $hashSecret)`; `request(PaymentQuery $query, string $requestId, DateTimeImmutable $now): array<string,string>`; `interpret(array $response, PaymentQuery $query): QueryResult`; `const API_URL`. Thiếu `providerCreatedAtRaw` hoặc lỗi theo D3 ⇒ `RuntimeException` (message chỉ chứa loại lỗi/mã).
- `VnpayGateway::__construct(..., ?Illuminate\Http\Client\Factory $http = null, ?Closure $clock = null)`; `PaymentGatewayRegistry::__construct`/`fromConfig` nhận thêm `?Factory $http = null` ở cuối; provider app truyền `app(Factory::class)`.

- [ ] Fixture: ≥ 1 vector request và ≥ 3 response (đã thu, `02`, đang chờ), secret test, chữ ký tính bằng `openssl dgst -sha512 -hmac`; hình dạng field theo T1.
- [ ] Test đỏ: `testRequestCanonicalMatchesGoldenVector`, `testTransactionDateComesFromStoredRaw`, `testClassification` (data provider đủ bảng D2), `testRejectsBadSignatureWrongRefWrongMerchantBadAmount`, `testNotFoundAndDuplicateNeedNoSignature`, `testApiErrorsThrow`, `testZeroTransactionNoBecomesNull`, `testQueryPostsJsonWithTimeoutsAndNoRedirect`, `testHttpFailureThrows`. Thay `testQueryThrows`.
- [ ] Code ⇒ xanh `tests/Unit/Payment`. Commit `feat(payment): query VNPay transactions`. Review `APPROVED`.

### Task 3: Pipeline — `suspect`, settle ngay

**Files:** Modify `PaymentService.php`; Create `tests/Integration/Payment/VnpayReconcileTest.php`; Modify `PaymentServiceApplyVerifiedTest.php`, `VnpayIpnTest.php`, `PaymentReconcilerTest.php`.

**Interfaces — Consumes:** `QueryResult` T2. `applyVerified()` không đổi chữ ký.

- [ ] Test đỏ: `testIpnConfirmSettlesImmediately`, `testIpnFailureSettlesImmediately` (cả lượt đã `expired`), `testIpnLateCaptureGoesToManualReview`, `testSuspectThenSuccessStaysManualReview`, `testQueryRecoversWhenIpnBlocked` (confirmed, vé, 1 job mail), `testQueryFailedUnlocksRetry`, `testQueryPendingAndNotFoundKeepAttemptActive`, `testQuerySuspectHoldsForReview`, `testQueryAfterExpiryRecordsLateCapture` (P15), `testQueryFailedWithWrongAmountRecordsMismatch`, `testQueryCaptureWithoutTransactionNoConfirms` (D10).
- [ ] Code ⇒ xanh `tests/Integration/Payment`. Commit `feat(payment): settle verified attempts and apply query suspects`. Review `APPROVED`.

### Task 4: Reconciler — lọc cổng, nhịp hỏi, log

**Files:** Create `app/Contracts/Payment/PacesQueries.php`; Modify `VnpayGateway.php`, `PaymentService.php`, `PaymentReconciler.php`, `PaymentQueries.php`, `PaymentGatewayRegistry.php`, `tests/Integration/Payment/{PaymentReconcilerTest,VnpayReconcileTest}.php`, `tests/Feature/Console/ExpiryCommandRecoveryTest.php`, `tests/Integration/Hold/SchedulerCliTest.php` (10 file).

**Interfaces:**
- `PacesQueries { public function firstQueryDelaySeconds(): int; public function requeryDelaySeconds(): int; }` — VNPay 180 / 300; cổng không implement giữ hành vi cũ (ngay / 30).
- `PaymentGatewayRegistry::queryTargets(): list<array{provider:string,merchantAccountCode:string,protocolVersion:string}>` (cổng bật có adapter).
- `PaymentQueries::dueReconcileIds(string $now, int $limit, int $creatingGraceSeconds, array $targets)` và `countSkippedDue(...)` cùng điều kiện, phủ định target.
- `run()` trả thêm khóa `skipped` cuối.
- Lịch đầu đặt khi lượt rời `creating` ở `applyCreateResult`; lease hoãn vì hết budget (chưa query) vẫn 30 s.

- [ ] Test đỏ: `testDisabledProviderIsSkippedWithoutClaimAndOthersRun`, `testMismatchedMerchantIsSkipped`, `testNoEnabledProviderRunsCleanly`, `testVnpayFirstQueryWaits180Seconds`, `testVnpayRequeryWaits300Seconds`, `testBudgetDeferralKeeps30Seconds`, `testExpiryStillQueriesImmediately`, `testQueryFailureLogsReasonOnly`, dòng bộ đếm có `skipped=0`.
- [ ] Code ⇒ xanh `tests/Integration/Payment`, `tests/Integration/Hold`, `tests/Feature/Console`. Commit `feat(payment): reconcile only enabled gateways at their pace`. Review `APPROVED`.

### Task 5: Đóng review

**Files:** Create `PaymentReviewResolver.php`, `ResolvePaymentReview.php`, `tests/Integration/Payment/ResolvePaymentReviewTest.php`; Modify `PaymentRecordQueries.php`, `PaymentQueries.php`. Audit dùng `new AuditLogger(['payment_review' => ['status', 'resolution_code', 'action_reference']])` như `TicketCheckinService`.

**Interfaces:** `PaymentReviewResolver::resolveNotCaptured(int $reviewId, string $reference): string` (`resolved`; lỗi nghiệp vụ ném `PaymentException`). Lệnh: exit 0 thành công, 1 bị từ chối/lỗi, 2 tham số sai (`--reference` 1–128 ký tự in được); output chỉ id và kết quả. Transaction khóa suất → đơn → attempt → review; audit `payment_review.resolved`, actor `system`.

- [ ] Test đỏ: `testInvestigatingAndRefundRequiredStillBlockPayment` (D8), `testResolveUnblocksNewAttemptOnPendingBooking`, `testResolveKeepsBlockWhileAnotherReviewUnresolved`, `testRefusesCapturedAttemptAndMoneyReasons`, `testRefusesAlreadyResolved`, `testResolveDoesNotReviveExpiredBooking`, `testResolveFencesInFlightQuery`, `testCommandExitCodes`.
- [ ] Code ⇒ xanh `tests/Integration/Payment`, `tests/Feature/Console`. Commit `feat(payment): resolve uncaptured payment reviews`. Review `APPROVED`.

### Task 6: Review nhánh, test cuối phase, smoke, docs

- [ ] Review Codex toàn nhánh `53e50f8..HEAD`; sửa tới `APPROVED`.
- [ ] Full suite một lần trên code cuối, chạy nền: unit, feature, integration, jsdom; so mốc M3a (488 / 1000 / 1553 / 9); số dòng DB test khớp T0. Destructive không chạy nếu không đổi migration/seed.
- [ ] Smoke sandbox, **không gửi IPN**: (1) trả tiền, chờ ≥ 180 s, scheduler tự query ⇒ `confirmed`, vé, email, `settled`; (2) hủy ⇒ query ⇒ `failed`, trả lại được; (3) tắt `vnpay` còn lượt chờ ⇒ `skipped`, exit 0. Ghi đúng cái đã chạy và chưa chạy (IPN thật vẫn cần tunnel).
- [ ] Xóa đúng dữ liệu smoke, tắt `vnpay`. README (đối soát, nhịp hỏi, lệnh đóng review, build lại image khi `docker/` đổi), `docs/architecture.md`, `TASKS.md` 9.6, `HANDOFF.md`, mục "Kết quả thực thi"; `graphify update .`. Commit docs.

## Quyền xin duyệt (một lần, trong phiên này)

| # | Quyền | Phạm vi |
|---|---|---|
| P1 | Git | Tạo `feature/m3b-vnpay-querydr`; stage từng path, commit trên nhánh |
| P2 | Ghi file | File nêu trong T1–T6 và plan này; không đụng file untracked có sẵn |
| P3 | Docker verify | `ps`, `start` (không `up`/`down`), `exec` `php -l`, `artisan`, PHPUnit; ghi chỉ DB `cinema_booking_test`; xóa theo id dòng thử do phiên này để lại |
| P4 | Host | `openssl`, test jsdom, `graphify update .`, `docker compose config --quiet` |
| P5 | Codex CLI | Review chỉ đọc (gửi mã nguồn tới Codex như các phase trước), tắt fast, được dùng account hai |
| P6 | Dev + sandbox (T1, T6) | `docker compose --profile dev up -d --no-deps app scheduler` để bật rồi tắt `vnpay` (không đụng `db`), restart `worker`; `exec app` chạy script đo và lệnh đối soát; gọi QueryDR sandbox bằng mã có sẵn trong env (không đọc, không in); tạo dữ liệu smoke ở DB dev, đọc để kiểm, rồi xóa đúng dữ liệu đó |
| P7 | Bạn làm tay | Thanh toán/hủy trên VNPay: T1 (một trả, một hủy), T6 (một trả, một hủy) |

**Không gồm, hỏi riêng:** merge `main`, push, `down`/`down -v`, đọc/sửa `.env`, mở tunnel, cài dependency/skill, xóa file untracked.

## Kết quả đo T1 (29/11/2026, 15:05–15:22)

Script tạm ngoài repo, chạy trong container `app` dev, gọi QueryDR sandbox thật bằng mã có sẵn. Hai link thử 10.000 VND sinh bằng `VnpayGateway` (không tạo đơn, không bật `vnpay`, không ghi DB dev). `vnp_TransactionDate` = `20261129150601`.

| Gửi | Kết quả thật |
|---|---|
| Không có `User-Agent` | HTTP 403 HTML (`openresty`). Có `User-Agent: cinema-booking` ⇒ HTTP 200 JSON |
| Mã lạ; giao dịch chưa mở, đang ở trang thẻ, ở bước OTP, sau khi trang quay về | `{"vnp_ResponseCode":"99","vnp_Message":"Unexpected error"}`, không chữ ký, không field nào khác |
| Chữ ký sai, bỏ hẳn `vnp_SecureHash`, `TmnCode` lạ | Vẫn `99 Unexpected error` (không phải `97`/`02`) |
| Bỏ `vnp_Version` hoặc `vnp_OrderInfo` | `99 Parameter required` |
| `vnp_Command` lạ hoặc body `{}` | `99 Command not support` |
| Đổi `RequestId`, `OrderInfo`, `TxnRef`, `IpAddr`, `TransactionDate`, `Version` 2.0.0/2.0.1; thêm `TransactionNo`, `TransactionType`, `Amount`, `SecureHashType`; `Content-Type` khác; HTTP/1.1 và HTTP/2 | Vẫn `99 Unexpected error` |

Đồng hồ máy khớp header `Date` của VNPay. Log dev có hai lượt quay về `/payments/return` (15:19:37 và 15:20:16, 404 vì `vnpay` tắt, query không ghi log).

**Suy luận:** lỗi xảy ra sau bước kiểm đủ tham số và trước bước kiểm chữ ký, nên không phụ thuộc chữ ký hay giao dịch; nhiều khả năng do phía sandbox (sự cố hoặc tài khoản chưa dùng được QueryDR). **Chưa xác minh được** điểm nào trong danh sách "tài liệu không nói": thuật toán, field vắng, đơn vị `vnp_Amount`, `91/94`, `TransactionStatus` đang chờ/hủy. Điểm duy nhất mới: adapter bắt buộc gửi `User-Agent`.

**Đo lại 17:34 ngày 29/11 (sau T5, trước T2):** vẫn `99 Unexpected error` cho giao dịch A, B và mã lạ; một lần kết nối quá hạn 5 s, hỏi lại ngay thì ra `99`. T2 viết theo tài liệu, **chưa xác minh trên sandbox** (người dùng đã chọn hướng này).

## Lệch so với plan

- Sau T1 (QueryDR sandbox lỗi) người dùng duyệt đổi thứ tự: T3 → T4 → T5 → đo lại → T2 → T6. Phần `QueryResult` (`suspect`, `observedAmountVnd`) cùng `QueryResultTest` chuyển từ T2 sang T3.
- T3 đổi hai ca cũ theo D6: capture thứ hai mâu thuẫn trên lượt đã `settled` nay chuyển `manual_review` (`PaymentServiceApplyVerifiedTest`); ca query trên lượt đã thu phải mở lại `pending` trước (`PaymentReconcilerTest`).
- `safe_payload` của query: `PaymentService` lọc theo allowlist bốn mã VNPay, giá trị chỉ chữ số.
- Ngoại lệ D6 (theo review T3): thông báo tới khi lượt còn lease hạn thì không đóng phần đối soát, để query đang chạy tự chốt. Sau IPN thất bại như vậy, query chưa ngã ngũ hoặc lỗi sẽ hẹn lại và tới mốc 24 giờ có thể vào `manual_review`.
- T4 thêm ngoài danh sách: contract `QueryFailed` (mã lý do an toàn; T2 ném) và `ScheduleOutput` cho dòng `query_failed` khớp mẫu chặt ra log container (nếu không, dòng lý do của D3 bị bộ lọc nuốt); vì vậy T4 hơn 10 file. `SchedulerOverlapTest` đổi chuỗi bộ đếm.
- Theo review T4: bộ lọc cổng so nhị phân; mốc 24 giờ chỉ áp sau lượt đã hỏi cổng (sửa hành vi M2d); lịch đầu tính từ `created_at` và không đè lượt đã có lịch, đã hỏi hay đang claim.
- Giữ nguyên: lượt có audit `deferred_review` (dữ liệu cũ) vẫn bị quarantine dù cổng tắt. Đó là chốt an toàn không gọi cổng, không phải truy vấn đến hạn của D7.
- Giữ nguyên (review T4 lượt 2): lượt VNPay kẹt `creating` do tiến trình chết vẫn được hỏi sau 60 giây. Khách chưa bao giờ nhận URL của lượt đó nên hỏi sớm không bỏ lỡ khoản thu nào.
- Theo review T5: lệnh đóng review từ chối khi lượt còn lease (`REVIEW_BUSY`, thay cho ý "fence query" của Task 5); review đã đóng mà có bằng chứng mới cùng lý do thì mở lại, ghi audit `payment_review.reopened`.
- Giữ nguyên (review T5): chặn lượt mới vẫn chỉ theo hai lý do `unknown_outcome`/`amount_mismatch` như M3a; D8 đổi tập **trạng thái**. `late_capture` và `duplicate_capture` luôn đi cùng đơn đã đóng hoặc đã xác nhận.
- T2: `VnpayGateway::paidAtUtc()` thành public static để `VnpayQueryDr` dùng chung. `vnp_Amount` response được hiểu là × 100 như tài liệu; nếu sai, mọi kết quả "đã thu" thành nghi ngờ (xem D2 sửa) nên QueryDR không xác nhận được đơn nào cho tới khi đối chiếu một response thật.
- **D2 sửa theo người dùng (29/11, sau review T2), tới khi có response thật:** (1) query báo đã thu mà số tiền khác số phải thu ⇒ nghi ngờ (review `amount_mismatch`, không hủy đơn, không yêu cầu hoàn); (2) `02` chỉ là thất bại khi link thanh toán đã hết hạn lúc **gửi** query, trước đó là đang chờ. `PaymentQuery` thêm `amountVnd`. Hệ quả: mất IPN thì khách hủy không trả lại được trên đơn đó trong thời gian còn hạn.
- Giữ nguyên (review T2 lượt 3): `vnp_Command` vắng vẫn nhận vì tài liệu ghi field này tùy chọn; có mặt mà khác `querydr` thì từ chối.
- **Quy tắc lease, người dùng duyệt 29/11 sau ba lượt review toàn nhánh** (thay D6 khi đang query và đổi hành vi M2d): (1) chỉ query giữ lease, hoặc hết hạn 60 giây, mới nhả lease; IPN, hủy và hết hạn đơn không xóa. (2) Còn lease thì không ai chuyển lượt khỏi `pending` đối soát; query đó hoặc lượt sau quyết định theo review còn mở. (3) Query lỗi hoặc quá chậm không đẩy lượt có review sang `manual_review`; hỏi lại tới khi ghi được hoặc quá 24 giờ. Hệ quả: hủy đơn giữa query thì kết quả được ghi ngay (tiền muộn ⇒ yêu cầu hoàn).
- Theo review toàn nhánh: đơn có lượt còn lease hạn thì chưa mở lượt mới; mã cổng của kết quả không thu nằm trong khóa dedupe.
- Không có query đang chạy thì thông báo nghi ngờ vẫn chuyển `manual_review` ngay như M3a. Kết quả đang bay bị bỏ rồi được hỏi lại; có thể gặp `94` và chờ thêm 300 giây, không mất tiền.
- Review toàn nhánh lượt 4: query chưa ngã ngũ khi có review mở thì hỏi tiếp (tới mốc 24 giờ).

## Giới hạn đã biết

**Người dùng chấp nhận ngày 29/11 (review toàn nhánh lượt 4), không sửa ở M3b.** Cả hai cần query đã có câu trả lời nhưng không ghi được (kẹt khóa hoặc quá 5 giây):

- Một thông báo khác tới sau khi lease hết hạn và trước lần hỏi bù (khoảng 90 giây nếu scheduler chạy đúng nhịp và còn budget) chuyển lượt sang `manual_review` hoặc `settled`: ngừng hỏi, thiếu vé hoặc thiếu yêu cầu hoàn nếu IPN thành công không tới.
- IPN báo thất bại mâu thuẫn với query "đã thu": khách mở được lượt mới trước lần hỏi bù. Yêu cầu hoàn cho khoản thu trùng chỉ có khi bằng chứng thu được ghi (lần hỏi bù ghi được, hoặc IPN thành công tới); không thì không có.

**Theo D6, không phải lỗi mới:** IPN thất bại chắc chắn cho mở lượt mới: ngay khi không có query đang chạy, còn nếu nó tới giữa một query thì sau khi query trả "đang chờ" và nhả lease. Khác ca không có query ở chỗ lượt cũ còn được hỏi lại (`failed` + `pending`), nên khoản thu muộn còn cơ hội được ghi và hoàn. Điều kiện gây hại là VNPay thu tiền sau khi chính nó báo thất bại.

- shortcut: lượt của cổng đang tắt nằm chờ vô hạn, chỉ thấy ở `skipped=N`; M7 thêm màn đối soát tay.
- shortcut: đóng review chỉ có kết luận "không thu"; hoàn tiền và đóng review có tiền ở M7b.
- Lượt khách bỏ dở trả `91` suốt 24 giờ rồi vào `manual_review` (hành vi mốc 24 giờ sẵn có).
- Chưa có IPN thật (cần tunnel, Q9).

## Kết quả thực thi (29/11/2026)

Thứ tự thật: T0, T1, T3, T4, T5, T2, T6. Nhánh từ `main` = `53e50f8`, 31 file, không migration, không dependency mới.

| Phần | Commit | Codex (chỉ đọc, `service_tier` default) |
|---|---|---|
| T0, T1 plan và đo | `0a250ed`, `6404c7b` | — |
| T3 `suspect`, settle | `03bdbe8`, `b589395` | `APPROVED` lượt 2 |
| T4 lọc cổng, nhịp hỏi | `a6eb48e`, `2f2ecd6`, `8d8e2f4` | `APPROVED` lượt 2 |
| T5 đóng review | `11053d5`, `4d99cad`, `8bbf56f` | `APPROVED` lượt 2 |
| T2 adapter QueryDR | `6fbb63e`, `d468359`, `ba4917e`, `2ecba79`, `8c689bb` | `APPROVED` lượt 3 (tại `2ecba79`) |
| T6 toàn nhánh | `b9e131f`, `422a3f0`, `2163b44`, `14c49e4`, `0fbdc54`, `99e0e9b` | `APPROVED` lượt 6 (tại `0fbdc54`), sau khi người dùng chấp nhận hai giới hạn |

Bản tóm tắt từng lượt ở `storage/logs/codex-m3b-*.md` (không commit).

### Test cuối phase (một lần, trên `99e0e9b`, stack verify `cbcancelapiverify20261030a`)

| Nhóm | Kết quả (ca / assertion) | Mốc M3a |
|---|---|---|
| unit | OK, 555 / 1208 | 488 / 1116 |
| feature | OK, 1000 / 15093 | 1000 / 15093 |
| integration | OK, 1624 / 33797 | 1553 / 32687 |
| jsdom | 9/9 file đạt | 9/9 |

Không có warning, deprecation, skipped hay incomplete trong output. Số dòng mọi bảng DB test khớp T0. Destructive không chạy (nhánh không đổi `database/`). `graphify update .` đã chạy.

### Smoke dev (29/11, không tunnel)

| Kiểm | Kết quả thật |
|---|---|
| Lịch hỏi đầu | `next_reconcile_at` = `created_at` + 180 s |
| `scheduler` hỏi VNPay thật | Lượt hỏi đầu sau 196 s; log container có `query_failed provider=vnpay attempt=19 reason=api_99` và `claimed=1 queried=1 resolved=0 deferred=0 failed=1 skipped=0`; lượt giữ `pending`, hẹn đúng 300 s sau |
| Tắt `vnpay` khi còn lượt đến hạn (hủy đơn thử) | `claimed=0 queried=0 resolved=0 deferred=0 failed=0 skipped=1`; hàng lượt không đổi (`version` giữ nguyên) |
| `scheduler`, trang chủ | `healthy`, HTTP 200 |

**Chưa đạt / chưa RUN:** QueryDR xác nhận được đơn đã trả hoặc đã hủy (sandbox trả `99` cho mọi request lúc 15:06, 17:34, 18:49 và trong smoke), nên mục (1), (2) của Task 6 không chạy và người dùng không phải thanh toán; định dạng response, chữ ký response, đơn vị `vnp_Amount`, `TransactionStatus` đang chờ/hủy **chưa xác minh**; IPN thật (cần tunnel); `cinema:resolve-payment-review` trên dev (chỉ có test, kể cả chạy artisan thật trên verify).

Dữ liệu smoke đã xóa: suất 14 (80 `showtime_seats`), phiên khách 54, đơn 21 (1 `booking_items`), hold 1 hàng, lượt thanh toán 19, 1 phiên do `curl` tạo. Số dòng mọi bảng dev khớp trước smoke, trừ `cache_locks` thêm một mutex của scheduler. `app`, `scheduler` đã tạo lại không có `vnpay`.

### Follow-up

- Hỏi `hotrovnpay@vnpay.vn` vì sao `querydr` trả `99` (terminal có được dùng API này không). Khi có response thật: đối chiếu chữ ký, field vắng, `vnp_Amount`, `TransactionStatus`; rồi xem lại hai chỗ siết D2 và nhịp 180/300.
- M7b: màn đối soát tay, đóng review có tiền, hoàn tiền; thấy lượt `skipped`.
- Hai giới hạn được chấp nhận ở mục "Giới hạn đã biết" (cần lưu trạng thái "cần hỏi lại" nếu muốn đóng).
- Từ M3a, còn mở: checkout không phục hồi đơn chờ ở tab mới; IPN thật qua tunnel.
