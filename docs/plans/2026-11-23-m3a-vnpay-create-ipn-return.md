# M3a — VNPay sandbox: create URL + IPN + return + golden vectors (TASKS 9.5) Implementation Plan

> Khuôn skill `writing-plans`; không cài skill, không tạo worktree, không dispatch sub-agent. **Vai trò:** Opus điều phối, soát, stage/commit khi được duyệt; writer code = một phiên Codex; review = một phiên Codex **khác**, read-only, mỗi vòng một phiên mới. Quyền Docker/DB/PHPUnit/Git chỉ hiệu lực trong lượt được duyệt (`AGENTS.md` 6.2). TDD theo skill `tdd`.
>
> **Trạng thái:** r1 23/11/2026 — **chờ người dùng duyệt** plan + manifest + Q-M3a-1…9. Chưa tạo branch.

**Goal:** Bật provider `vnpay` (sandbox, API 2.1.0) cạnh `fake`: `POST /api/bookings/pay` với `provider=vnpay` trả URL `vpcpay.html` đã ký HMAC-SHA512; `GET /api/payments/vnpay/ipn` xác minh chữ ký rồi đi qua **cùng** `PaymentService::applyVerified` (confirm/late/duplicate/mismatch như fake) và trả JSON `RspCode` đúng hợp đồng VNPay; `/payments/return?provider=vnpay` chỉ đọc DB. Golden vectors có oracle độc lập. Q17 giữ nguyên (MoMo hoãn; payOS ở M4).

**Architecture:** Một adapter mới `VnpayGateway implements PaymentGateway` (thuần: không DB, không HTTP, không đọc đồng hồ — mọi thời điểm nhận từ `PaymentRequest`), đăng ký trong `PaymentGatewayRegistry`. Contract mở rộng **tương thích ngược** (tham số tùy chọn) để mang `CreateDate`/`ExpireDate`/IP/booking code vào adapter và mang `provider_created_at(_raw)`/`gateway_expires_at` ra để lưu khi `markPending` — QueryDR ở M3b cần `vnp_TransactionDate` = `vnp_CreateDate` gốc. Không migration: CHECK `ck_payment_transactions_provider`/`ck_refunds_provider` đã có `'vnpay'`, các cột thời gian đã có từ 004. Không dependency, không HTTP ra ngoài ở M3a (create URL VNPay dựng cục bộ).

**Tech Stack:** PHP 8.4, PHPUnit 10.5 trên verify stack `cbcancelapiverify20261030a` (start kèm `--profile mail`); jsdom cho `checkout.js`; `openssl dgst` CLI làm oracle golden vector.

**Spec:** `docs/requirements.md` Q2/Q9/Q11/Q17; `docs/integration-plan.md` bước 9 + P06/P09; `docs/database-design.md` mục 116, 273; tài liệu VNPay đã đọc 23/11/2026: [PAY](https://sandbox.vnpayment.vn/apis/docs/thanh-toan-pay/pay.html), [bảng mã lỗi](https://sandbox.vnpayment.vn/apis/docs/bang-ma-loi/), [QueryDR/Refund](https://sandbox.vnpayment.vn/apis/docs/truy-van-hoan-tien/querydr&refund.html) (QueryDR chỉ để thiết kế lưu dữ liệu, code ở M3b).

## Snapshot và phạm vi

- Branch thực thi: `feature/m3a-vnpay` tách từ `main` @ `bde190b` (Opus tạo khi được duyệt — G1).
- **Credential/tunnel (23/11/2026):** người dùng cấp credential sandbox; Opus đã ghi `CINEMA_VNPAY_TMN_CODE`, `CINEMA_VNPAY_HASH_SECRET`, `CINEMA_VNPAY_PAY_URL` vào `.env` (gitignored, chưa có tác dụng runtime). Credential đã đi qua chat (lệch Q9) — chỉ là sandbox, không tiền thật. Có thẻ test NCB (trong email đăng ký, không ghi vào repo) và cổng kịch bản SIT `https://sandbox.vnpayment.vn/vnpaygw-sit-testing/` để kiểm IPN. Tunnel: người dùng chưa xác nhận. M3a code + test **không cần** cả hai (secret test cố định). G4 sandbox cần credential; IPN thật cần thêm tunnel HTTPS + đăng ký IPN URL với VNPay (IPN URL cấu hình phía merchant VNPay, **không** là tham số request). Thiếu ⇒ ghi "chưa RUN sandbox" (Q9).
- Hiện trạng đã đọc:
  - `PaymentGateway` có đủ 7 method (`createPayment`, `verifyNotification(query, body, raw)`, `query`, `acknowledge`…); `FakeGateway` là adapter duy nhất; `Registry::forProvider` `match` chỉ `'fake'`, `availableProviders()` chỉ fake.
  - `PaymentService::startAttempt` → `createAttempt` (tx1, `merchantRef = bin2hex(random_bytes(24))` = 48 hex, hợp lệ `vnp_TxnRef` Alphanumeric[1,100]) → `callGatewayOutsideTransaction` (`PaymentRequest(bookingId, merchantRef, amountVnd, "Thanh toán đơn …")` — **có dấu**, không hợp lệ cho `vnp_OrderInfo`) → `applyCreateResult` (`markPending` chỉ ghi ciphertext URL + `gateway_transaction_id`; **không ai ghi** `provider_created_at`, `provider_created_at_raw`, `gateway_expires_at`). Kiểm URL hậu-create chỉ có nhánh `fake`.
  - `PaymentReconciler` đã truyền `provider_created_at(_raw)`/`gateway_expires_at` vào `PaymentQuery` — chờ dữ liệu.
  - `PaymentController::fakeIpn` trả 400/404/503 JSON riêng khi lỗi; VNPay yêu cầu **HTTP 200 + `{"RspCode","Message"}`** cho mọi kết quả ⇒ cần method IPN riêng.
  - `public/assets/js/checkout.js:158` chỉ nhận `redirect_url` là path cùng origin ⇒ **URL VNPay tuyệt đối sẽ bị bỏ qua** (khách bị đưa thẳng tới trang return).
  - `compose.yaml` service `app` không truyền `CINEMA_PAYMENT_*`, `CINEMA_APP_URL` ⇒ cần thêm biến VNPay (đổi compose ⇒ phải recreate `app` bằng `--no-deps`).
  - Cookie session `SameSite=Lax` ⇒ redirect GET top-level từ VNPay về `/payments/return` vẫn mang cookie.
- **Ngoài phạm vi (M3b 9.6):** QueryDR + reconcile thật, smoke sandbox đầy đủ, refund API (Q3 vẫn thủ công). Không đổi UI chọn cổng ngoài việc VNPay xuất hiện trong danh sách server cho phép.

## Quyết định cần duyệt

| # | Câu hỏi | Đề xuất | Thay thế |
|---|---|---|---|
| Q-M3a-1 | Vị trí adapter | `app/Services/Payment/VnpayGateway.php` cạnh `FakeGateway` (theo code thực tế); ghi lệch so với `docs/architecture.md:120` (`app/Infrastructure/Payments/Vnpay`) để đồng bộ docs ở batch 9.10 đã lên lịch | Tạo `app/Infrastructure/Payments/Vnpay/` |
| Q-M3a-2 | Nguồn golden vector (P06) | Chuỗi canonical viết tay đúng quy tắc tài liệu (ksort, `urlencode` → space = `+`, nối `&`), chữ ký tính bằng **`openssl dgst -sha512 -hmac` CLI** với secret test cố định ⇒ oracle độc lập với code PHP; lưu `tests/Fixtures/vnpay/golden-vectors.json` kèm lệnh tái tạo + URL tài liệu. Vector có ký tự khó: space, `&`, `=`, `+`, `/`, `:` trong ReturnUrl. Xác nhận thêm bằng sandbox ở G4 khi có credential | Chạy code mẫu PHP của VNPay trong scratch làm oracle (cần duyệt riêng theo `AGENTS.md` §4) |
| Q-M3a-3 | Điều kiện "đã thu" | `CAPTURED` khi **cả** `vnp_ResponseCode === '00'` **và** `vnp_TransactionStatus === '00'`; mọi tổ hợp khác ⇒ `FAILED` (mẫu PHP của VNPay dùng OR — không theo) | Chỉ `ResponseCode` |
| Q-M3a-4 | Ánh xạ `RspCode` IPN (luôn HTTP 200 JSON) | chữ ký sai / thiếu field / TmnCode lạ / amount không chia hết 100 ⇒ `97`; `NOTIFICATION_TRANSACTION_NOT_FOUND` ⇒ `01`; `AMOUNT_MISMATCH` ⇒ `04` (đã ghi review; VNPay retry sẽ thành `REPLAYED`); `REPLAYED` ⇒ `02`; `CONFIRMED`/`FAILED`/`LATE_CAPTURE`/`DUPLICATE_CAPTURE`/`UNKNOWN_OUTCOME`/`IGNORED` ⇒ `00` (đã ghi bền, review/refund xử lý tiếp); lỗi DB/khác ⇒ `99` (VNPay retry tối đa 10 lần, 5 phút/lần). `00`/`02` chỉ trả **sau commit** | `AMOUNT_MISMATCH` ⇒ `00` (không để VNPay retry) |
| Q-M3a-5 | `vnp_ExpireDate` / `vnp_CreateDate` | `CreateDate` = DB `UTC_TIMESTAMP(6)` của tx1 đổi sang GMT+7; `ExpireDate` = `bookings.expires_at` đổi GMT+7 (cửa sổ D2 ≤ 10 phút, guard 120 s giữ nguyên); lưu `provider_created_at` (UTC), `provider_created_at_raw` (`yyyyMMddHHmmss` đã gửi), `gateway_expires_at` (UTC) | `ExpireDate` = now + 15 phút như mẫu VNPay (vượt hạn booking ⇒ late capture nhiều hơn) |
| Q-M3a-6 | `vnp_IpAddr` | `Request::getClientIp()` (REMOTE_ADDR), không tin `X-Forwarded-For`; null/không hợp lệ ⇒ `127.0.0.1`. Qua tunnel sẽ là IP của tunnel/docker — chấp nhận cho sandbox | Tin XFF từ proxy đã cấu hình |
| Q-M3a-7 | `query()` ở M3a | Ném `RuntimeException('QueryDR: M3b')` ⇒ reconciler đi nhánh `deferReconcile` có sẵn (không giả `not_found`/`unknown`). `vnpay` **mặc định không bật** (chỉ bật khi `CINEMA_PAYMENT_PROVIDERS` liệt kê + đủ credential) cho tới M3b | Trả `QueryResult('unknown')` |
| Q-M3a-8 | Redirect trong `checkout.js` | Chỉ thêm nhánh: `provider === 'vnpay'` **và** URL parse được, `https:`, host **đúng** `sandbox.vnpayment.vn`, path `/paymentv2/vpcpay.html` ⇒ cho phép; giữ nguyên nhánh path cùng origin cho fake. Host allowlist do server gửi qua `data-payment-redirect-hosts` (lấy từ config) để không viết cứng 2 nơi | Viết cứng host trong JS |
| Q-M3a-9 | `vnp_TransactionNo = "0"` (VNPay gửi khi khách hủy — **cần xác minh sandbox**) | Adapter đổi `"0"`/rỗng ⇒ `gatewayTransactionId = null` để không đụng UQ `(provider, merchant_account_code, gateway_transaction_id)` giữa các attempt hủy | Giữ nguyên chuỗi |

## Global Constraints

- API 2.1.0: `vnp_Version=2.1.0`, `vnp_Command=pay`, `vnp_CurrCode=VND`, `vnp_Locale=vn`, `vnp_OrderType=other`, không gửi `vnp_BankCode`; `vnp_Amount = amount_vnd * 100` (chỉ ở adapter — `docs/architecture.md:159`); `vnp_OrderInfo = "Thanh toan don " . merchantRef` (ASCII, không dấu, không ký tự đặc biệt); `vnp_ReturnUrl = <CINEMA_VNPAY_RETURN_BASE>/payments/return?provider=vnpay&code=<booking_code>` (≤ 255 ký tự, adapter ném nếu vượt).
- Chữ ký: lấy mọi field `vnp_*` khác `vnp_SecureHash`, `vnp_SecureHashType`; `ksort` (byte-order); chuỗi = `urlencode(k)=urlencode(v)` nối `&`; `hash_hmac('sha512', data, secret)` hex; so sánh `hash_equals(strtolower(expected), strtolower(got))`. URL gửi đi dùng **cùng** chuỗi query + `&vnp_SecureHash=…`.
- IPN: chỉ `GET`; mọi giá trị query phải là string (mảng/trùng key ⇒ `97`); kiểm chữ ký **trước** khi diễn giải field; sau chữ ký: `vnp_TmnCode` = config, `vnp_Amount` `^[1-9][0-9]{2,13}$` và chia hết 100, `vnp_TxnRef` `^[0-9a-f]{48}$`, `vnp_PayDate` `yyyyMMddHHmmss` GMT+7 ⇒ UTC (sai định dạng ⇒ `providerPaidAt = null`, không ném). `eventKey = sha256(raw binary)` của `vnpay|TxnRef|TransactionNo|ResponseCode|TransactionStatus|Amount`. `rawSafe` chỉ chứa: TxnRef, Amount, ResponseCode, TransactionStatus, TransactionNo, BankCode, CardType, PayDate — **không** SecureHash, không BankTranNo. `rawBody` truyền vào `applyVerified` = query string thô.
- Provider được bind từ DB (P09): ref của attempt `fake` gửi vào IPN VNPay (hoặc ngược lại) ⇒ không confirm (`applyVerified('vnpay', …)` không khớp provider ⇒ `01`).
- Return page: không đọc/diễn giải/verify `vnp_*`, không cập nhật DB (tài liệu VNPay: "Không cập nhật kết quả giao dịch tại địa chỉ này").
- Config fail-closed: `vnpay` bật mà thiếu `tmn_code` (8 ký tự alnum) / `hash_secret` / `pay_url` / `return_base` ⇒ constructor Registry ném. `CINEMA_APP_ENV=production` + host `sandbox.vnpayment.vn` ⇒ ném (Q2: production chỉ là tài liệu).
- Secret chỉ qua env (`.env`, không commit; `.env.example` để trống). Không log secret, URL đã ký, hay `vnp_SecureHash` từ code PHP. (Apache access log vẫn ghi query IPN/return — xem Rủi ro.)
- Mọi thay đổi contract là tham số **tùy chọn, mặc định null** — `FakeGateway` và test cũ không đổi hành vi.

## Manifest (C1 = 18 path + plan; C2 = TASKS + HANDOFF)

| # | Path | Loại | Ghi chú |
|---|---|---|---|
| 1 | `app/Contracts/Payment/PaymentRequest.php` | M | + `?string $bookingCode`, `?string $createdAtUtc`, `?string $expiresAtUtc`, `?string $clientIp` (mặc định null) |
| 2 | `app/Contracts/Payment/CreateResult.php` | M | + `?string $providerCreatedAt`, `?string $providerCreatedAtRaw`, `?string $gatewayExpiresAt` (mặc định null) |
| 3 | `app/Services/Payment/VnpayGateway.php` | A | adapter thuần; `provider()='vnpay'`, `merchantAccountCode()=TmnCode`, `protocolVersion()='2.1.0'`; `canonical()`/`sign()` public static cho golden test |
| 4 | `app/Services/Payment/PaymentGatewayRegistry.php` | M | nhận `vnpayConfig`, validate fail-closed, `match 'vnpay'`, `availableProviders()` thêm `['code'=>'vnpay','label'=>'VNPay (sandbox)']`, `redirectHosts()` |
| 5 | `app/Services/Payment/PaymentService.php` | M | `startAttempt(..., ?string $clientIp = null)`; `createAttempt` trả thêm `bookingCode`, `now`, `expiresAt`; `PaymentRequest` đủ field; `OrderInfo` không còn dựng ở service; truyền metadata create vào `markPending` |
| 6 | `app/Models/PaymentTransaction.php` | M | `markPending(..., ?providerCreatedAt, ?providerCreatedAtRaw, ?gatewayExpiresAt)` ghi 3 cột |
| 7 | `app/Controllers/PaymentController.php` | M | `pay()` truyền `getClientIp()`; method mới `vnpayIpn()` luôn trả qua `acknowledge()` theo Q-M3a-4 |
| 8 | `routes/web.php` | M | `GET /api/payments/vnpay/ipn` chỉ đăng ký khi `isEnabled('vnpay')`; checkout view nhận `data-payment-redirect-hosts` |
| 9 | `config/payment.php` | M | khối `vnpay`: `tmn_code`, `hash_secret`, `pay_url` (mặc định sandbox), `return_base` (mặc định `CINEMA_APP_URL` → `http://localhost:8080`) |
| 10 | `.env.example` | M | `CINEMA_PAYMENT_PROVIDERS`, `CINEMA_VNPAY_TMN_CODE=`, `CINEMA_VNPAY_HASH_SECRET=`, `CINEMA_VNPAY_PAY_URL=`, `CINEMA_VNPAY_RETURN_BASE=` (trống) |
| 11 | `compose.yaml` | M | truyền 5 biến trên vào service `app` (và `scheduler` để M3b dùng) — mặc định rỗng |
| 12 | `app/Views/booking/checkout.php` (dòng 40 render `data-payment-providers`) | M | `data-payment-redirect-hosts` |
| 13 | `public/assets/js/checkout.js` | M | nhánh redirect Q-M3a-8 |
| 14 | `tests/Fixtures/vnpay/golden-vectors.json` | A | ≥ 3 vector PAY + ≥ 3 vector IPN (success, cancel 24/`TransactionNo=0`, ký tự đặc biệt), kèm lệnh `openssl` tái tạo |
| 15 | `tests/Unit/Payment/VnpayGatewayTest.php` | A | golden vectors, ×100, GMT+7, field allowlist, verify từ chối (sai chữ ký, sai TmnCode, amount lẻ, mảng, thiếu field), Q-M3a-3, Q-M3a-9, `rawSafe` không có hash |
| 16 | `tests/Unit/Payment/PaymentGatewayRegistryTest.php` | M | fail-closed thiếu credential, production + sandbox host, vnpay không bật ⇒ `UnsupportedProvider` |
| 17 | `tests/Integration/Payment/VnpayIpnRoutesTest.php` | A | Router thật + DB verify: IPN success ⇒ confirmed + vé + `RspCode 00`; gửi lại ⇒ `02`, không vé thêm; sai chữ ký ⇒ `97`, không ghi DB; ref lạ ⇒ `01`; amount lệch ⇒ `04` + review; ref attempt `fake` vào IPN vnpay ⇒ không confirm (P09); late capture ⇒ `00` + review/refund; lỗi DB giả lập ⇒ `99`; startAttempt vnpay lưu đủ 3 cột thời gian + URL `https://sandbox.vnpayment.vn/paymentv2/vpcpay.html?...` ký đúng; return `provider=vnpay` chỉ đọc (0 write) |
| 18 | `tests/JavaScript/CheckoutPageTest.mjs` | M | redirect VNPay đúng host ⇒ đi; host lạ / `http:` / `//evil` / provider fake với URL tuyệt đối ⇒ về trang return |
| — | `docs/plans/2026-11-23-m3a-vnpay-create-ipn-return.md` | A | plan |

Test có sẵn khác đỏ ⇒ **dừng, báo Opus** (file + assertion). Cần path ngoài manifest ⇒ dừng. `Security/LogLeakTest.php` chỉ chạy ở V3; nếu writer thấy cần ca sentinel `hash_secret` thì xin mở rộng manifest.

## Task 1 — contract + adapter + golden vectors (unit, không DB)

- [ ] Tạo fixture #14: viết tay chuỗi canonical từng vector, tính chữ ký bằng `printf '%s' "<data>" | openssl dgst -sha512 -hmac '<test-secret>'` trong container PHP; dán lệnh + output vào phần bàn giao.
- [ ] Viết `VnpayGatewayTest` (đỏ: class chưa có) — dán output RED.
- [ ] Mở rộng #1, #2 (tham số tùy chọn); viết `VnpayGateway` tới khi GREEN.
- [ ] Đột biến trong bộ nhớ (hash file trước = sau): `rawurlencode` thay `urlencode`; bỏ `ksort`; OR thay AND (Q-M3a-3); bỏ ×100; dùng `==` thay `hash_equals` (test chữ ký khác hoa/thường vẫn phải qua với `hash_equals(strtolower…)`, test chữ ký sai phải đỏ) ⇒ mỗi đột biến đỏ đúng ca.

## Task 2 — Registry + config + persist metadata create

- [ ] Test đỏ ở #16 và ca startAttempt vnpay ở #17 (3 cột thời gian, `merchant_account_code` = TmnCode, `protocol_version` = `2.1.0`, URL giải mã từ ciphertext = URL trả về).
- [ ] Sửa #4, #5, #6, #9 tới GREEN; regression `PaymentServiceStartAttemptTest` (fake) không đổi.
- [ ] Đột biến: bỏ ghi `provider_created_at_raw` ⇒ đỏ; Registry bỏ check production + sandbox ⇒ đỏ.

## Task 3 — IPN route + controller + return

- [ ] Ca IPN/return ở #17 đỏ ⇒ sửa #7, #8 tới GREEN.
- [ ] Đột biến: trả `00` trước commit (gọi ack trước `applyVerified`) ⇒ ca lỗi DB đỏ; bỏ kiểm TmnCode ⇒ đỏ; route đăng ký khi vnpay chưa bật ⇒ đỏ.

## Task 4 — checkout redirect + env wiring

- [ ] jsdom #18 đỏ ⇒ sửa #12, #13 tới GREEN; jsdom checkout cũ xanh.
- [ ] #10, #11: chỉ thêm biến, mặc định rỗng; `docker compose config` (verify + dev) hợp lệ — **không** `up`/recreate trong lượt writer.

## Verification (writer, trước bàn giao)

| # | Việc | Kỳ vọng |
|---|---|---|
| V1 | `php -l` mọi PHP trong manifest; `node --check checkout.js` | 0 lỗi |
| V2 | Targeted `tests/Unit/Payment/`, `tests/Integration/Payment/`, jsdom checkout | `OK` |
| V3 | Regression `Integration/Booking/`, `Hold/`, `Checkin/`, `GuestView/`, `Routing/`, `Security/LogLeakTest.php`, `tests/Unit/` | `OK` |
| V4 | Full suite **2 lượt liên tiếp** | `OK (N tests, M assertions)` (flake `Killed` / `ShowtimeControllerTest.php:313` được thêm 1 lượt, ghi rõ) |
| V5 | Baseline DB verify trước/sau = P1 | khớp |
| V6 | SHA256 host = container mọi path manifest + LF; `git diff --check`; `graphify update .` | khớp |

## Gates của Opus

| Gate | Việc | Điều kiện |
|---|---|---|
| G1 | Tạo branch `feature/m3a-vnpay` từ `main` @ `bde190b` (duyệt) | HEAD = `bde190b` |
| G3 | Review độc lập (phiên Codex mới, read-only) — trọng tâm: canonical/encoding, thứ tự verify → diễn giải, ack sau commit, P09, contract tương thích ngược | PASS |
| G4a | (Luôn làm) Trên dev: recreate `app` bằng `docker compose --profile dev up -d --no-deps app` (duyệt riêng) với `CINEMA_PAYMENT_PROVIDERS=fake` ⇒ checkout chỉ hiện fake, `GET /api/payments/vnpay/ipn` ⇒ 404 JSON; flow fake vẫn PASS | Opus kiểm |
| G4b | (Đã có credential) bật `fake,vnpay`; người dùng thanh toán bằng thẻ test NCB sandbox ⇒ redirect VNPay, về `/payments/return?provider=vnpay`; **có tunnel + IPN URL đã đăng ký** ⇒ đơn `confirmed`, vé phát, 1 outbox, `payment_notifications` 1 dòng `RspCode 00`; **không tunnel** ⇒ đơn vẫn `pending_payment`, ghi "IPN chưa RUN sandbox", Opus replay IPN ký bằng secret thật qua `curl` nội bộ để kiểm `00`/`02`. Hủy trên VNPay (mã 24) ⇒ xác minh Q-M3a-9 | người dùng thao tác, Opus kiểm DB/log; dò `hash_secret` trong log `app` ⇒ `found=0` |
| G2 | C1 `feat(payment): add VNPay sandbox create, IPN and return (M3a)` (19 path, stage từng path); C2 `TASKS.md` (9.5 ✅ hoặc ✅ kèm "chưa RUN sandbox") + `HANDOFF.md` | blob staged = working tree; `git diff --cached --check` sạch |

## Rủi ro

- **Encoding không nhất quán trong tài liệu VNPay** (mẫu Node ký chuỗi chưa encode; PHP/Java ký chuỗi `urlencode`). Plan theo PHP/Java; golden vector chỉ chứng minh khớp quy tắc đã chọn — bằng chứng cuối là G4b sandbox. Không có credential ⇒ rủi ro này còn mở, ghi rõ.
- Apache `combined` log ghi query của IPN/return (`vnp_SecureHash`, TxnRef, số tiền, `code` booking). Không phải secret key; `code` booking đã có trong log từ M2d. Chưa che — đề xuất xử lý ở M8a (13.5) nếu cần.
- `vnp_ResponseCode=07` ("trừ tiền thành công, giao dịch bị nghi ngờ") ⇒ theo Q-M3a-3 thành `FAILED`; tiền có thể đã bị trừ. M3b QueryDR phải phủ ca này (attempt `failed` hiện không được reconcile) — ghi nợ cho M3b.
- Đổi `compose.yaml` ⇒ container `app` (và `scheduler`) phải recreate; không được làm recreate `db` (memory: dùng `--no-deps`, so config-hash).
- `vnp_ReturnUrl` chứa `?provider=…&code=…`; VNPay nối thêm `vnp_*` — chưa có bằng chứng VNPay xử lý đúng URL đã có query (xác nhận ở G4b). Nếu sai ⇒ đổi sang path `/payments/return/vnpay/<code>` (cần duyệt, đổi route).

## Self-review

- Spec coverage: 9.5 create (Task 1–2, 4), IPN (Task 3), return (Task 3), golden vectors (Task 1, P06); P09 (#17); lưu `CreateDate` gốc cho QueryDR (`docs/integration-plan.md` bước 9, `database-design.md:116`) — Task 2. QueryDR/reconcile/smoke đầy đủ để M3b.
- Không placeholder ngoài các điểm "cần xác minh sandbox" đã đánh dấu.
