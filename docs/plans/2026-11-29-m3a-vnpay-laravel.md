# M3a — VNPay sandbox: create URL, IPN, return, golden vectors (TASKS 9.5) Implementation Plan

> **For agentic workers:** Claude Code là writer duy nhất, làm trong một phiên (native, không sub-agent). Codex CLI review chỉ đọc theo commit; task thanh toán phải `APPROVED` mới đi tiếp. TDD theo skill `tdd`. Bước dùng checkbox.
>
> **Trạng thái:** 29/11/2026 — người dùng duyệt P1–P6, đã thực thi xong trên `feature/m3a-vnpay` (mục "Kết quả thực thi" ở cuối). Smoke sandbox bỏ qua theo người dùng: lúc đó bỏ qua smoke sandbox. Sau đó đã fast-forward vào `main` theo yêu cầu người dùng ngày 29/11, chưa push; người dùng mở lại smoke cùng ngày và đạt (IPN thật chưa RUN). Thay cho nháp untracked `2026-11-23-m3a-vnpay-create-ipn-return.md` (viết trước Laravel; không sửa, không xóa).

**Goal:** Bật provider `vnpay` (sandbox, API 2.1.0) cạnh `fake`: `POST /api/bookings/pay` trả URL `vpcpay.html` đã ký; `GET /api/payments/vnpay/ipn` xác minh chữ ký rồi đi qua `PaymentService::applyVerified`; `/payments/return` chỉ đọc DB.

**Architecture:** Một adapter `VnpayGateway implements PaymentGateway` thuần (không DB, không HTTP, không đọc đồng hồ), đăng ký trong `PaymentGatewayRegistry`. Contract chỉ thêm phần tùy chọn nên `FakeGateway` và test double không đổi. Không migration (hai CHECK provider đã có `'vnpay'`, ba cột thời gian đã có), không dependency mới, không gọi HTTP ra ngoài.

**Tech Stack:** Laravel, PHP trong container, PHPUnit trên stack verify, jsdom trên host, `openssl` CLI làm oracle chữ ký.

**Spec:** `docs/requirements.md` Q2/Q9/Q11/Q17/Q19; roadmap `2026-11-04-full-project-completion-roadmap.md` mục M3; tài liệu chính thức [VNPay PAY](https://sandbox.vnpayment.vn/apis/docs/thanh-toan-pay/pay.html) (đọc lại 29/11/2026).

## Đã xác minh trên tài liệu VNPay (29/11/2026)

- URL sandbox `https://sandbox.vnpayment.vn/paymentv2/vpcpay.html`, GET. Tham số bắt buộc: `vnp_Version=2.1.0`, `vnp_Command=pay`, `vnp_TmnCode` (8), `vnp_Amount` (VND × 100, tối đa 12 chữ số), `vnp_CreateDate`/`vnp_ExpireDate` (`yyyyMMddHHmmss`, GMT+7), `vnp_CurrCode=VND`, `vnp_IpAddr` (7–45), `vnp_Locale`, `vnp_OrderInfo` (không dấu, không ký tự đặc biệt), `vnp_OrderType`, `vnp_ReturnUrl` (10–255), `vnp_TxnRef` (≤100, không trùng trong ngày). `vnp_BankCode` tùy chọn.
- Ký (code PHP mẫu): `ksort`; chuỗi `urlencode(k)=urlencode(v)` nối `&`; HMAC-SHA512 với secret; URL = chuỗi đó + `&vnp_SecureHash=…`. Chiều về: lấy mọi field `vnp_*`, bỏ `vnp_SecureHash`, ký lại cùng cách.
- IPN: GET, cần HTTPS, trả JSON `{RspCode, Message}`. `00`, `02` ⇒ VNPay dừng; `01`, `04`, `97`, `99` hoặc timeout ⇒ gọi lại, tối đa 10 lần, cách 5 phút.
- Return URL chỉ kiểm toàn vẹn và hiển thị, **không** cập nhật kết quả.
- Mã: `vnp_ResponseCode=07` = đã trừ tiền, giao dịch bị nghi ngờ; `24` = khách hủy. `vnp_TransactionStatus` `04` = đã trừ tiền nhưng chưa thành công, `07` = nghi gian lận, `05/06/09` = trạng thái hoàn tiền.
- URL đăng ký IPN được gửi cho VNPay (cấu hình phía merchant), không phải tham số request.
- **Chưa xác minh được, kiểm ở G4:** VNPay nối `vnp_*` đúng khi `ReturnUrl` đã có query; `vnp_TransactionNo` khi khách hủy.

## Credential và tunnel

Không đọc `.env`. Nháp 23/11 ghi rằng credential sandbox đã được ghi vào `.env` (đã đi qua chat, lệch Q9; chỉ là sandbox) — **người dùng cần xác nhận**.

| Có gì | Làm được |
|---|---|
| Không gì | T1–T5: toàn bộ code và test với secret test cố định. Ghi "chưa RUN sandbox" |
| Credential, không tunnel | Thêm: khách thanh toán thật trên sandbox, trình duyệt quay về `localhost:8080`; gửi lại query của return vào IPN nội bộ để kiểm chữ ký thật của VNPay và luồng confirm. Ghi "IPN thật chưa RUN" |
| Credential + tunnel HTTPS + IPN URL đã đăng ký | Smoke đầy đủ: IPN thật tới ⇒ confirmed, vé, email |

QueryDR, reconcile thật và nghiệm thu "chặn IPN" thuộc M3b.

## Quyết định cần duyệt

| # | Vấn đề | Đề xuất | Thay thế |
|---|---|---|---|
| D1 | Vị trí adapter | `app/Services/Payment/VnpayGateway.php` cạnh `FakeGateway`; sửa `docs/architecture.md` cho khớp | Thư mục `app/Infrastructure/Payments/Vnpay` |
| D2 | Golden vectors (P06) | Chuỗi canonical viết tay theo tài liệu, chữ ký tính bằng `openssl dgst -sha512 -hmac` (oracle ngoài PHP). Bằng chứng từ phía VNPay chỉ có ở G4 | Chạy code mẫu VNPay làm oracle |
| D3 | Phân loại kết quả | **Thành công**: `ResponseCode=00` **và** `TransactionStatus=00` (mẫu VNPay dùng OR — không theo). **Thất bại**: `TransactionStatus=02` và `ResponseCode` khác `00`, `07`. **Nghi ngờ**: mọi tổ hợp còn lại, kể cả `01` và mã lạ *(sửa 29/11 theo người dùng sau review toàn nhánh; bản duyệt đầu coi phần còn lại là thất bại)*. Nghi ngờ ⇒ review `unknown_outcome` + `manual_review`, attempt giữ nguyên (chặn mở lượt mới khi đơn còn hạn) | Coi nghi ngờ là thất bại: ít code hơn, nhưng khách có thể bị trừ tiền hai lần mà không ai thấy |
| D4 | `RspCode` (luôn HTTP 200) | Chữ ký sai, thiếu/sai định dạng field, TmnCode lạ ⇒ `97`; không thấy attempt ⇒ `01`; lệch tiền (đã ghi review) ⇒ `04`; đã xử lý ⇒ `02`; confirmed/failed/late/duplicate/unknown/ignored ⇒ `00`; lỗi khác ⇒ `99`. `00`/`02`/`04` chỉ sau commit | Lệch tiền ⇒ `00` để VNPay khỏi gọi lại |
| D5 | Thời gian và metadata | `CreateDate` = giờ DB lúc tạo attempt, `ExpireDate` = `bookings.expires_at`, đổi GMT+7. Lưu `provider_created_at`, `_raw`, `gateway_expires_at` **ngay khi INSERT attempt** (qua interface tùy chọn `RecordsCreateMetadata`) để QueryDR vẫn đủ dữ liệu nếu process chết hoặc IPN tới trước | Ghi ở `markPending` như nháp cũ |
| D6 | `vnp_IpAddr` | `$request->ip()` (không tin proxy); rỗng hoặc ngắn hơn 7 ⇒ `127.0.0.1` | Tin `X-Forwarded-For` |
| D7 | `query()` ở M3a | Ném `RuntimeException`; reconciler hoãn sẵn có. Hệ quả: khi còn attempt vnpay chờ, `cinema:reconcile-payments` exit 1 cho tới M3b. `vnpay` mặc định tắt | Trả `unknown`: exit 0 nhưng ghi "đã query" sai sự thật |
| D8 | Redirect trên checkout | Entry vnpay trong `availableProviders()` có thêm `redirect_prefix`; JS chỉ nhận URL bắt đầu bằng `prefix + '?'`. Fake giữ luật cùng origin. Không đổi view | Attribute riêng trong view |
| D9 | Cấu hình | Env mới chỉ `CINEMA_VNPAY_TMN_CODE`, `CINEMA_VNPAY_HASH_SECRET`; URL sandbox là hằng; gốc `ReturnUrl` dùng `CINEMA_APP_URL`. Bật `vnpay` mà thiếu/sai cấu hình, hoặc `production` ⇒ từ chối boot (503, như `fake`) | Thêm env `PAY_URL`, `RETURN_BASE` |
| D10 | `ReturnUrl` | `<APP_URL>/payments/return?provider=vnpay&code=<mã đơn>`, không route mới | Route riêng không query rồi redirect (làm nếu G4 cho thấy VNPay nối sai) |

## Global Constraints

- Nhánh `feature/m3a-vnpay` từ `main` = `5aa0cc1`. Mỗi task tối đa 10 file; commit rồi mới review.
- × 100 chỉ nằm trong adapter. Số tiền, mã đơn, cổng không lấy từ client.
- Kiểm chữ ký (`hash_equals`, không phân biệt hoa thường của hex) **trước** khi diễn giải field nào.
- Không log secret, URL đã ký, `vnp_SecureHash`. Secret chỉ qua env; `.env.example` để trống.
- `rawSafe` chỉ gồm `vnp_TxnRef, vnp_Amount, vnp_ResponseCode, vnp_TransactionStatus, vnp_TransactionNo, vnp_BankCode, vnp_CardType, vnp_PayDate`.
- Không in giá trị env ra output: kiểm compose bằng `config --quiet`.
- Cần file ngoài danh sách của task hoặc test cũ đỏ ngoài dự kiến ⇒ ghi vào mục "Lệch" và nêu trong báo cáo; đổi quyết định D1–D10 ⇒ dừng, hỏi.

## Review Focus

1. IPN tới khi attempt còn `creating` ⇒ vẫn confirm, metadata đã có (T2, T3).
2. VNPay gọi lại cùng IPN ⇒ `02`, không thêm vé/email (T3).
3. `ResponseCode=07` ⇒ có review, không mở được lượt mới, đơn chưa confirmed (T3).
4. Hai lượt bị hủy đều mang `TransactionNo=0` ⇒ không đụng UQ, khách thử lại được (T1, T3).
5. App bật vnpay còn scheduler thì không ⇒ cả lượt reconcile hỏng: compose truyền cùng biến cho hai service (T4).

---

### Task 0: Nhánh và precheck

- [x] Tạo `feature/m3a-vnpay` từ `main`; commit plan này.
- [x] Stack verify `cbcancelapiverify20261030a`: nếu đã dừng thì `start` (profile `mail`), kiểm `@@server_uuid` khớp HANDOFF, ghi số dòng các bảng.

Lệnh test dùng cho mọi task (`<uuid>` lấy ở HANDOFF):
`docker compose -f compose.verify.yaml -p cbcancelapiverify20261030a exec -T -e CINEMA_VERIFY_SERVER_UUID=<uuid> app vendor/bin/phpunit <path>`

### Task 1: Adapter, contract, golden vectors (unit)

**Files:** Create `app/Services/Payment/VnpayGateway.php`, `app/Contracts/Payment/RecordsCreateMetadata.php`, `tests/Support/Fixtures/vnpay/golden-vectors.json`, `tests/Unit/Payment/VnpayGatewayTest.php`; Modify `app/Contracts/Payment/PaymentRequest.php`, `app/Contracts/Payment/VerifiedNotification.php`.

**Interfaces — Produces:**
- `PaymentRequest` thêm cuối, mặc định null: `?string $bookingCode, ?string $createdAtUtc, ?string $expiresAtUtc, ?string $clientIp` (giờ dạng `Y-m-d H:i:s.u`).
- `RecordsCreateMetadata::createMetadata(string $createdAtUtc, string $expiresAtUtc): array{providerCreatedAt:string, providerCreatedAtRaw:string, gatewayExpiresAt:string}`; `gatewayExpiresAt` cắt phần lẻ giây.
- `VerifiedNotification::SUSPECT = 'suspect'`.
- `VnpayGateway implements PaymentGateway, RecordsCreateMetadata`; `__construct(string $tmnCode, string $hashSecret, string $returnBaseUrl)`; `const PAY_URL`; `provider()='vnpay'`, `merchantAccountCode()=$tmnCode`, `protocolVersion()='2.1.0'`; `public static function canonical(array $fields): string`.
- `acknowledge(NotificationOutcome)`: `reason` là `ApplyOutcome` khi `accepted`, ngược lại là một trong `invalid`, `not_found`, `error` ⇒ bảng D4; luôn HTTP 200, `Content-Type: application/json`.

**Giá trị cố định:** `vnp_Locale=vn`, `vnp_OrderType=other`, không gửi `vnp_BankCode`, `vnp_OrderInfo="Thanh toan don {merchantRef}"` (bỏ qua `description`). Thiếu field bắt buộc hoặc `ReturnUrl` > 255 ⇒ ném `InvalidArgumentException`.

**Verify:** mọi giá trị `vnp_*` phải là string; `vnp_TmnCode` khớp; `vnp_Amount` `^[1-9][0-9]{2,11}$` và chia hết 100; `vnp_TxnRef` `^[A-Za-z0-9]{1,64}$`; `vnp_ResponseCode`, `vnp_TransactionStatus` `^[0-9]{2}$`; `vnp_TransactionNo` `^[0-9]{1,15}$` (`0` ⇒ `null`); `vnp_PayDate` GMT+7 ⇒ UTC, sai/thiếu ⇒ `null`. Sai bất kỳ ⇒ `InvalidSignature`. `eventKey = hash('sha256', "vnpay|ref|no|rc|ts|amount", true)`.

- [x] Fixture: ≥ 2 vector PAY và ≥ 3 vector IPN (thành công; hủy `24` + `TransactionNo=0`; `07`), secret test cố định, giá trị có khoảng trắng, `&`, `=`, `+`, `:`, `/`; chữ ký tính bằng `printf '%s' "<canonical>" | openssl dgst -sha512 -hmac "<secret>"`; ghi lệnh và URL tài liệu trong fixture.
- [x] Viết test: `testCanonicalAndSignatureMatchGoldenVectors`, `testPayUrlFieldsAmountTimesHundredAndGmt7`, `testRejectsTamperedOrMalformedNotification` (data provider cho từng luật), `testAcceptsUppercaseHex`, `testClassifiesCapturedSuspectFailed`, `testZeroTransactionNoBecomesNull`, `testRawSafeAllowlist`, `testClientIpFallback`, `testAcknowledgeCodes`, `testQueryThrows`. Chạy `tests/Unit/Payment` ⇒ đỏ.
- [x] Viết code ⇒ xanh. Commit `feat(payment): add VNPay adapter and golden vectors`. Review Codex `APPROVED`.

### Task 2: Registry, config, tạo attempt

**Files:** Modify `PaymentGatewayRegistry.php`, `config/cinema/payment.php`, `PaymentService.php`, `PaymentQueries.php`, `Http/Controllers/Payment/PaymentController.php`; Test create `tests/Integration/Payment/VnpayStartAttemptTest.php`, modify `Unit/Payment/PaymentGatewayRegistryTest.php`, `Integration/Payment/{PaymentServiceStartAttemptTest,PaymentRoutesTest}.php`, `Integration/Booking/CheckoutPageTest.php` (10 file).

**Interfaces:**
- Registry: tham số cuối `array $vnpayConfig = []` (`tmn_code`, `hash_secret`, `return_base_url`); `fromConfig` đọc khóa `vnpay`. `availableProviders()` giữ fake trước, thêm `{code:'vnpay', label:'VNPay (sandbox)', redirect_prefix: VnpayGateway::PAY_URL}`.
- Kiểm khi bật vnpay: `tmn_code` `^[A-Za-z0-9]{8}$`, secret khác rỗng, base `http(s)://` và ≤ 170 ký tự, `appEnv !== 'production'`.
- `startAttempt(..., ?IdempotencyClaim $claim = null, ?string $clientIp = null)`; `createAttempt` trả thêm `now`, `expiresAt`.
- `insertCreating()` nhận thêm ba khóa tùy chọn `providerCreatedAt`, `providerCreatedAtRaw`, `gatewayExpiresAt`.

- [x] Test đỏ: registry (thiếu từng cấu hình, production, chưa bật ⇒ `UnsupportedProvider`); `testStartAttemptStoresMetadataAtInsert`, `testStoredUrlIsSignedSandboxUrl` (giải mã ciphertext = URL trả về, `vnp_Amount`, `ExpireDate` = hạn đơn GMT+7), `testMetadataPresentWhenCreateThrows`, `testReplayReturnsSameUrl`; fake vẫn để ba cột NULL.
- [x] Sửa các ca cũ coi `vnpay` là "chưa có adapter" (cấp cấu hình test hoặc dùng `payos`/`momo`), không giảm assertion.
- [x] Code ⇒ xanh: `tests/Unit/Payment`, `tests/Integration/Payment`, `CheckoutPageTest`. Commit `feat(payment): enable VNPay attempts`. Review `APPROVED`.

### Task 3: IPN và return

**Files:** Create `app/Http/Controllers/Payment/VnpayIpnController.php`, `tests/Integration/Payment/VnpayIpnTest.php`; Modify `PaymentService.php`, `routes/payment-ipn.php`, `Http/Routing/AllowedMethods.php`, `PaymentController.php`, `tests/Feature/Http/AllowedMethodsTest.php`, `tests/Integration/Security/LogLeakTest.php` (8 file).

**Interfaces:**
- Route `GET /api/payments/vnpay/ipn` ngoài nhóm `web`, middleware `ExactPath`. Controller: vnpay chưa bật hoặc `HEAD` ⇒ trả qua `UnmatchedController`; query thô > 8192 ⇒ `invalid`; `applyVerified('vnpay', $verified, <query thô>, 'ipn')`; mọi kết quả đi qua `acknowledge()`; lỗi chỉ log bằng `ExceptionSummary`.
- `AllowedMethods::vnpayEnabled(): bool`; path IPN chỉ có trong bảng khi bật.
- `branchAndApply`: nhánh `SUSPECT` đứng đầu — `recordReview(UNKNOWN_OUTCOME, notes 'provider_suspect')`, `setReconciliation(manual_review)`, đánh dấu notification `unknown_outcome`; không đổi booking/ghế/status attempt.
- `returned()`: thêm `Referrer-Policy: no-referrer`; không đọc `vnp_*`.
- **Thêm từ review T1 (finding chặn lượt 3):** capture có `gateway_transaction_id` đã thuộc attempt khác (UQ `uq_payment_transactions_provider_gateway_tx`) không được rollback cả audit: bắt riêng lỗi 1062 của khóa này ở bước ghi capture, tạo review `unknown_outcome` (notes `gateway_transaction_reused`) + `manual_review`, đánh dấu notification, không ghi capture lần hai, không đổi đơn/ghế ⇒ `00`. Test hai attempt cùng `TransactionNo`.

- [x] Test đỏ (HTTP thật + DB verify): success ⇒ `00`, confirmed, vé, 1 job mail; gọi lại ⇒ `02`, không thêm; chữ ký sai ⇒ `97`, không ghi bảng nào; ref lạ và ref của attempt `fake` ⇒ `01`; lệch tiền ⇒ `04` rồi `02`; hủy hai lượt `TransactionNo=0` ⇒ `00` và thử lại được; thành công sau thất bại / sau hạn ⇒ `00` + review; suspect ⇒ `00` + review, pay tiếp trả `attempt_in_progress`; suspect rồi success ⇒ confirmed; attempt `creating` ⇒ confirm; lỗi DB giả lập ⇒ `99`, không đổi trạng thái; tắt vnpay ⇒ 404 JSON; HEAD/POST ⇒ như path không nhận method; GET/HEAD không tạo phiên (method khác đi qua fallback nhóm `web` theo hợp đồng có sẵn); return `provider=vnpay` kèm `vnp_*` giả ⇒ 200, không ghi DB. Log leak: sentinel `vnp_SecureHash` và secret không có trong access/app log (IPN và return).
- [x] Code ⇒ xanh: `tests/Integration/Payment`, `tests/Feature/{Payment,Http}`, `LogLeakTest`. Commit `feat(payment): handle VNPay IPN and return`. Review `APPROVED`.

### Task 4: Checkout, env, tài liệu vận hành

**Files:** Modify `public/assets/js/checkout.js`, `tests/JavaScript/CheckoutPageTest.mjs`, `.env.example`, `compose.yaml`, `README.md`.

- [x] jsdom đỏ: URL đúng prefix ⇒ chuyển tới đó; host giả (`sandbox.vnpayment.vn.evil.test`), `http:`, path khác, `//evil`, ký tự điều khiển, URL tuyệt đối khi chọn fake ⇒ về trang return.
- [x] Sửa JS ⇒ xanh toàn bộ jsdom.
- [x] `compose.yaml`: `app` và `scheduler` nhận `CINEMA_PAYMENT_PROVIDERS` (không ghi giá trị trong compose: chỉ truyền khi có đặt), hai biến VNPay, `CINEMA_APP_URL`; kiểm `docker compose config --quiet`. Không `up`.
- [x] README: bật vnpay, đăng ký IPN URL, tunnel. Ghi rõ: **mở tunnel thì phải tắt `fake`** (secret fake mặc định nằm trong repo) và đóng tunnel sau smoke, vì tunnel đưa cả app dev ra Internet.
- [x] Commit `feat(payment): redirect to VNPay from checkout`. Review `APPROVED`.

### Task 5: Review nhánh, test cuối phase, smoke, docs

- [x] Review Codex toàn nhánh `5aa0cc1..HEAD`; sửa finding bằng commit riêng tới khi `APPROVED`.
- [x] Full suite một lần trên code cuối (chạy nền): unit, feature, integration, jsdom; so số ca với P11 (380 / 998 / 1516 / 9); số dòng bảng DB test khớp T0. Destructive không chạy (không đổi migration/seed), ghi rõ.
- [ ] G4 sandbox (chỉ khi được duyệt và có credential, theo bảng "Credential và tunnel"): người dùng tự sửa `.env`, tự chạy tunnel, tự nhập thẻ test; ghi kết quả thật, kể cả hai điểm chưa xác minh. Không làm được ⇒ ghi "chưa RUN sandbox".
- [x] `graphify update .`; mục "Kết quả thực thi" trong plan; `TASKS.md` 9.5, `HANDOFF.md`, `docs/architecture.md` (vị trí adapter, route IPN). Commit docs.

## Quyền xin duyệt (một lần, trong phiên này)

| # | Quyền | Phạm vi |
|---|---|---|
| P1 | Git | Tạo nhánh `feature/m3a-vnpay`; stage từng path và commit trên nhánh đó |
| P2 | Ghi file | File nêu trong T1–T5 và plan này; không đụng file untracked có sẵn |
| P3 | Docker verify | `ps`, `start` (không `up`/`down`), `exec` chạy `php -l`, `artisan route:list`, PHPUnit; ghi chỉ DB `cinema_booking_test`; xóa theo id dòng thử do chính phiên này để lại |
| P4 | Host | `openssl`, test jsdom, `graphify update .`, `docker compose config --quiet` |
| P5 | Codex CLI | Review chỉ đọc (gửi mã nguồn tới Codex như các phase trước), tắt fast, được dùng account hai |
| P6 | **Riêng cho G4, có thể từ chối** | Dev: `docker compose --profile dev up -d --no-deps app scheduler` (cần để nhận env mới — ngoại lệ với "không `up`"; không đụng `db`), restart `worker`, tạo dữ liệu smoke rồi xóa đúng dữ liệu đó |

**Không gồm, hỏi riêng:** merge `main`, push, `down`/`down -v`, đọc hoặc sửa `.env`, xóa nháp cũ, cài dependency/skill.

## Rủi ro còn mở

- Không có credential ⇒ quy tắc ký chỉ được chứng minh khớp tài liệu, chưa khớp VNPay thật.
- Cho tới M3b không có QueryDR: IPN không tới ⇒ đơn hết hạn dù khách đã trả; sau 24 giờ attempt vào `manual_review`. Vì vậy `vnpay` mặc định tắt.
- Tắt `vnpay` khi còn attempt vnpay chờ đối soát làm hỏng cả lượt reconcile (hành vi có sẵn của registry); xử lý ở M3b.

## Kết quả thực thi (29/11/2026)

Nhánh `feature/m3a-vnpay` từ `main` = `5aa0cc1`, code đến `ed481e6`; 34 file code, test và tài liệu (kể cả plan), +2741 / −56.

| Task | Commit | Codex (chỉ đọc) |
|---|---|---|
| T0 plan | `cb8646c` | — |
| T1 adapter, golden vectors | `4cbc7c2`, `42feac6`, `366ae02`, `f9f7bb9` | `APPROVED` lượt 4 |
| T2 registry, tạo attempt | `d4f3134`, `5c5cbb1`, `bcb082f` | `APPROVED` lượt 3 |
| T3 IPN, return | `e9f3e0a`, `364be9b`, `b263f03` | `APPROVED` lượt 3 |
| T4 checkout, env, README | `2481988` | `APPROVED` lượt 1 |
| T5 toàn nhánh | `3a1a4ad`, `3dbb7da`, `0d312f9`, `ed481e6` | `APPROVED` lượt 3 |

### Test cuối phase (một lần, trên `ed481e6`, stack verify `cbcancelapiverify20261030a`)

| Nhóm | Kết quả (ca / assertion) | Mốc P11 |
|---|---|---|
| unit | OK, 488 / 1116 | 380 / 835 |
| feature | OK, 1000 / 15093 | 998 / 15086 |
| integration | OK, 1553 / 32687 | 1516 / 31906 |
| jsdom | 9/9 file đạt (CheckoutPageTest 132/132) | 9/9 |

Số dòng các bảng DB test sau khi chạy khớp T0. Destructive không chạy (nhánh không đổi migration, seed). `docker compose config --quiet` (dev, verify) exit 0. `graphify update .` đã chạy. Chưa `up` lại stack nào, chưa smoke dev trên nhánh này.

Lúc chạy test cuối phase chưa có giao dịch sandbox nào; smoke sandbox làm sau, ghi ở mục dưới.

### Smoke sandbox (29/11, sau khi merge; dev, không tunnel)

Bật bằng biến shell `CINEMA_PAYMENT_PROVIDERS=fake,vnpay` lúc `up -d --no-deps app scheduler` (không sửa `.env`; mã sandbox đã có sẵn trong đó). Suất thử tạo bằng `ShowtimeCreator` + `ShowtimePublisher`. Người dùng thao tác trên VNPay; IPN do Claude gửi vào `localhost` bằng đúng các tham số `vnp_*` của địa chỉ quay về.

| Kiểm | Kết quả thật |
|---|---|
| Chữ ký chiều đi | VNPay sandbox nhận, hiện trang chọn phương thức |
| `ReturnUrl` đã có query | VNPay nối `vnp_*` đúng bằng `&` |
| Khách hủy | `ResponseCode=24`, `TransactionStatus=02`, `TransactionNo=0`; IPN `00` rồi `02`; lượt `failed`, đơn vẫn `pending_payment`, không có review |
| Trả tiền (thẻ test NCB) | `00`/`00`, có thêm `vnp_BankTranNo`; chữ ký khớp; IPN `00` rồi `02`; đơn `confirmed`, thu 75.000, lưu mã giao dịch, `PayDate` đổi đúng GMT+7 sang UTC, 1 vé, email tới Mailpit |
| Đối soát | Lệnh `cinema:reconcile-payments` exit 1 khi gặp lượt VNPay chờ (D7); cả lượt `failed` và `succeeded` còn `pending` |

**Chưa RUN:** IPN thật do VNPay gọi (không có tunnel); thử lại bằng VNPay trên **cùng** đơn sau khi hủy (smoke dùng đơn mới, đường này mới có test tự động bảo chứng).

Đã xóa dữ liệu smoke (được duyệt): đơn 19–20, mục đơn 28–29, vé 19, token 7, lượt thanh toán 17–18, notification 29 và 31, hold 28–29, khóa idempotency 42–43, `user_sessions` 53, suất 13 và 80 ghế, 4 khóa cache giới hạn hold, các phiên do `curl` kiểm tra tạo, 1 thư Mailpit. Số dòng các bảng nghiệp vụ khớp mốc trước smoke; `cache`, `cache_locks`, `sessions` lệch do khóa hết hạn và phiên khách. Sau đó build lại image `app` và tạo lại `app`, `scheduler`: `vnpay` tắt.

**Phát hiện khi smoke:**
- Image `app` dev build 21/10, cũ hơn cấu hình log F1c (06/11) nên access log dev ghi nguyên query (chữ ký, token). Có từ trước M3a; đã hết sau khi build lại (kiểm bằng sentinel: không còn query trong log). README chưa nhắc build lại image khi `docker/` đổi.
- Checkout chỉ phục hồi đơn đang chờ trong đúng tab đã đặt (`sessionStorage`) và `/checkout` bắt buộc `showtime_id`; trang trạng thái lúc đang chờ không có liên kết thử lại. Khách mở tab mới thì không quay lại được đơn. Follow-up UI.

### Lệch so với plan

- Ký: chỉ loại đúng `vnp_SecureHash` (không loại `vnp_SecureHashType`).
- Giá trị tùy chọn không lưu được (ngoài mẫu ASCII; `PayDate` sai hoặc năm UTC < 1000) bị bỏ khỏi `rawSafe` hoặc thành `null`.
- Gốc `ReturnUrl` kiểm chặt hơn D9 (IPv6, IPv4, nhãn DNS, cổng); không trả URL khi đã quá `gateway_expires_at`.
- Test registry cũ dùng `vnpay` làm "cổng chưa có adapter" đổi sang `payos`.
- D3 sửa theo người dùng: chỉ `TransactionStatus=02` (mã phản hồi khác `00`, `07`) là thất bại.
- T3 đụng thêm file ngoài danh sách: `BookingQueries` (đóng lượt vẫn giữ `manual_review`), `PaymentQueries`, `PaymentRecordQueries`, middleware `HideGatewayReturnQuery`, `bootstrap/app.php`, `GatewayReturnQueryTest`.
- Thành công sau thất bại trên đơn còn hạn thì confirm (quy tắc M2c); review chỉ có khi đơn đã đóng hoặc đã confirmed.
- Đơn còn review `unknown_outcome` hoặc `amount_mismatch` mở: không mở lượt mới (`attempt_in_progress`), không trả URL cũ.
- Kết quả không thu mà lệch số tiền: không đổi trạng thái, review `amount_mismatch`, trả `04`; gửi lại cùng payload nhận `02` (đúng D4).
- LogLeak ca return VNPay kỳ vọng 404 (Apache verify không bật `vnpay`).
- Compose để `CINEMA_PAYMENT_PROVIDERS` không giá trị thay cho `${CINEMA_PAYMENT_PROVIDERS-fake}`.

### Giới hạn và follow-up

- **M3b:** QueryDR; settle ngay khi confirm (lượt đã confirmed còn làm một lần reconcile exit 1); xử lý cổng đã tắt mà còn attempt chờ trước khi claim; đóng review thì phải mở chặn lượt mới.
- Capture `00`/`00` với `TransactionNo=0` lưu mã giao dịch `NULL`.
- **M7:** review trùng chỉ giữ ghi chú đầu; hiển thị cả hai lý do, giữ chặn khi đang điều tra.
- Replay sau `transaction_not_found`: hành vi có sẵn, chưa đổi.
- Sai method trên path IPN đi qua fallback nhóm `web` như mọi path (hợp đồng P11).
- Ba điểm cần sandbox (nối `ReturnUrl`, `TransactionNo` và `TransactionStatus` khi hủy) đã xác nhận ở mục smoke.
