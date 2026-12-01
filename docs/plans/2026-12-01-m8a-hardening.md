# M8a: Hardening (security headers, rate limit, log leak, race, H07, 3.1.5) — Implementation Plan

> **For agentic workers:** Claude Code là writer duy nhất, làm native, không sub-agent ghi code. TDD theo skill `tdd`, test theo skill `run-tests`. Codex CLI chỉ đọc, tắt fast. Bước dùng checkbox.
>
> **Trạng thái:** 01/12/2026 — người dùng duyệt plan ("Duyệt plan"): D1–D9 theo cột Đề xuất (D9 = không diễn tập trên dev nên không cần P6), quyền P1–P5. Đang thực hiện trên `feature/m8a-hardening`.

**Goal:** Đóng TASKS 13.5: mọi trang có security headers và CSP không làm vỡ giao diện; tạo đơn, bắt đầu thanh toán và IPN/webhook có giới hạn tần suất; log không lộ token/PII ở route M2–M7; race sửa–publish, sửa–hủy suất và crash scheduler/worker có test; chốt 3.1.5.

**Architecture:** Một middleware toàn cục đặt header; `AttemptLimiter` có sẵn dùng thêm ba action; phần còn lại là test và một file runbook. Không migration, không dependency, không đổi compose, vhost hay Dockerfile, không cần build lại image.

**Spec:** `TASKS.md` 13.5; roadmap `docs/plans/2026-11-04-full-project-completion-roadmap.md` mục M8 và Global Constraints; `docs/requirements.md` mục 4.3 (giới hạn race của 5.4), Q14, Q20.

## Hiện trạng (đọc source tại `d40302b`)

Roadmap M8 viết trước khi chuyển Laravel. Đối chiếu:

| Hạng mục M8a | Đã có | Còn thiếu |
|---|---|---|
| Cookie `Secure` | `config/session.php`: bật khi `CINEMA_APP_ENV=production` | Không |
| `Referrer-Policy` | `no-referrer` ở trang xem đơn, thanh toán, vé, một số 503 | Mặc định cho mọi response khác |
| CSP, `nosniff`, chống nhúng khung | Không có | Toàn bộ |
| Log không lộ query/Referer | Apache `cinema_noquery`, sed cho error log, `HideGatewayReturnQuery`, `ExceptionSummary` | Không |
| Rate limit | `login`, `register`, `hold` qua `AttemptLimiter` (cache database) | `POST /api/bookings`, `POST /api/bookings/pay`, 3 route IPN/webhook |
| `LogLeakTest` | Route thanh toán, IPN fake/VNPay/payOS (cổng tắt nên 404), guest view, check-in | Route có tham số của M2–M7 (account, vé QR, admin, TMDB); body webhook chứa PII; đường 429 mới |
| Log của controller VNPay/payOS khi cổng bật | `VnpayIpnTest::testFailureLogCarriesNoSignatureSecretOrReference`, `PayosWebhookTest::testSystemErrorReturns500WithoutLoggingPayload`, `*ReconcileTest::testQueryFailureLogsReasonOnly` | Không bật cổng thêm trên Apache verify |
| Race 5.4 | Cancel–Publish hai process; Update–Publish, Update–Cancel mới tuần tự; Update chờ khóa phòng (một process) | Update–Publish, Update–Cancel hai process; Update–Update |
| H07 | Job quá hạn bị giết khi **đang chờ khóa** thì mutex được nhả; mutex hết hạn được tiếp quản; lease đối soát hết hạn được giành lại; `expire-holds` chạy lại không làm thêm | SIGKILL job dọn **giữa transaction đã ghi**; SIGKILL worker khi đang gửi mail |
| 3.1.5 | `GuardedMigrateCommand`, README mục migrate/baseline | Runbook cho migration Laravel lỗi giữa chừng |

MoMo hoãn (Q20): chỉ VNPay, payOS và cổng giả lập. `bin/*` đã gỡ: dùng `php artisan`.

## Quyết định cần duyệt

| # | Vấn đề | Đề xuất | Thay thế |
|---|---|---|---|
| D1 | Đặt header ở đâu | Middleware toàn cục `SecurityHeaders` (chỉ đặt khi response chưa có), thêm `nosniff` trong `public/.htaccess` cho file tĩnh. Có hiệu lực ngay ở dev qua bind mount, test được trong kernel. Trang 503 lúc boot (`index.php`) chỉ có `nosniff` | Đặt hết trong vhost Apache: phủ rộng hơn nhưng dev phải build lại image |
| D2 | CSP | Chặn thật (không Report-Only), chuỗi ở dưới; CDN ghim theo đường dẫn gói và phiên bản | `Report-Only` trước, hoặc cho cả host `cdn.jsdelivr.net` |
| D3 | `img-src` | `'self' data: https:`. Form phim và `safePosterUrl()` nhận mọi URL `https`, nên chỉ cho host TMDB sẽ vỡ poster nhập tay | Chỉ `image.tmdb.org`, đồng thời siết `safePosterUrl()` và form |
| D4 | Style inline | `style-src-attr 'unsafe-inline'` (sơ đồ ghế dùng `style="grid-column: N"`, hai bảng admin dùng `min-width`). Thẻ `<style>` và script inline vẫn bị chặn | Bỏ style inline, sửa Blade, CSS, `seat-map.js` và test của nó |
| D5 | `Referrer-Policy` mặc định | `strict-origin-when-cross-origin` (bằng mặc định trình duyệt nên VNPay/payOS không đổi hành vi; query không ra ngoài). Trang đang `no-referrer` giữ nguyên | `no-referrer` mọi nơi như roadmap; chưa biết cổng có cần Referer không |
| D6 | Hạn mức đặt vé và thanh toán (cửa sổ 900 s) | `booking_create`: 10/phiên, 100/IP. `payment_start`: 20/phiên, 200/IP. Request gửi lại cùng `Idempotency-Key` cũng được tính. Lỗi bảng cache ⇒ 503 như hold | Số khác |
| D7 | Giới hạn IPN/webhook theo IP | **Chỉ đếm thông báo bị từ chối** (sai chữ ký, body hỏng): quá 30/60 s mỗi IP thì trả 429 thay vì ack. Thông báo đúng chữ ký không bao giờ bị chặn; lỗi bảng cache thì ack như thường. Giới hạn: không giảm CPU khi bị spam, chỉ đáp lại 429 | Chặn trước khi kiểm chữ ký (trần 600/60 s mỗi IP): đỡ CPU hơn nhưng sau tunnel mọi nguồn chung IP, kẻ spam chặn được cả IPN thật (còn đối soát bù) |
| D8 | 3.1.5 | Chấp nhận giới hạn, viết `docs/runbooks/migration.md` (sao lưu, nhận biết migration dở, dọn tay, chạy lại); đánh 3.1.5 ❌ "chấp nhận giới hạn, có runbook". Không code (đúng hướng Q14) | Làm bảng ghi từng câu DDL |
| D9 | Diễn tập H07 trên dev | Không. Test tự động đủ làm bằng chứng | Có: tạo dữ liệu thử, `docker compose kill scheduler worker` rồi `start`, kiểm và dọn (thêm quyền P6) |

CSP đề xuất (D2–D4):

```
default-src 'self';
script-src 'self' https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/;
style-src 'self' https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/ https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/ https://fonts.googleapis.com;
style-src-attr 'unsafe-inline';
font-src 'self' https://fonts.gstatic.com https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/;
img-src 'self' data: https:;
connect-src 'self';
object-src 'none'; base-uri 'self'; form-action 'self'; frame-ancestors 'none'
```

Hai trang `/bookings/view` và `/account/bookings/show` (khai báo `local_scripts_only`) dùng `script-src 'self'`. Kèm `X-Content-Type-Options: nosniff`, `X-Frame-Options: DENY`.

## Quyền cần cấp (duyệt một lần cho phase này)

| # | Quyền |
|---|---|
| P1 | Tạo nhánh `feature/m8a-hardening` từ `main` (`d40302b`, cùng commit với `feature/ui-layout-v2` đang đứng nên không đổi file), chuyển thư mục chính sang nhánh; stage đúng từng path, commit từng task. File plan này cần `git add -f` vì `.gitignore` chưa commit của phiên khác đang bỏ qua `docs/plans/` |
| P2 | jsdom và `graphify update .` trên host; `ps`/`exec` (và `start` nếu đang dừng) stack verify `cbcancelapiverify20261030a` để chạy PHPUnit; tạo và gỡ trigger tạm trên `cinema_booking_test`; xóa đúng dòng test còn sót |
| P3 | Full suite một lần cuối phase (unit, feature, integration, mọi jsdom; integration khoảng 44 phút) |
| P4 | Codex CLI review chỉ đọc, tắt fast: sau Task 2, sau Task 3 và một lượt toàn nhánh (gửi mã cho dịch vụ Codex; account một hết quota thì dùng account hai) |
| P5 | Kiểm CSP trên dev `localhost:8080` bằng Edge headless và browser pane: sao lưu `mysqldump` vào `../cinema_booking_backups/`, tạo tài khoản và dữ liệu thử, cuối phase xóa đúng dòng theo id. Lưu ý: dev chạy thẳng thư mục làm việc nên nhận mã mới ngay khi sửa |
| P6 | Chỉ khi chọn D9 "Có": `kill`/`start` `scheduler`, `worker` dev |

Vẫn hỏi riêng: merge `main`, push, `up`/`down`/build, đọc `.env`, tải image, sửa `README.md`, `.gitignore`, `docs/requirements.md`, `docs/architecture.md`, `THIRD-PARTY-NOTICES.md`, `docker/php/Dockerfile`.

## Global Constraints

- Không đụng 6 file đang sửa dở và 3 script untracked của phiên khác; không `git add -A`, `stash`, `reset`.
- PHP chỉ chạy trong container; test chỉ trên stack verify; không in giá trị env hay token.
- Không ghi query, chữ ký, token, email, body webhook vào log. Khóa rate limit chỉ chứa tên action, id phiên, IP.
- IP lấy từ `REMOTE_ADDR` qua `AttemptLimiter::canonicalizeIp()`; không tin `X-Forwarded-For`.
- Cần đổi D1–D9, thêm migration, đổi compose/vhost, hoặc test cũ đỏ ngoài dự kiến ⇒ ghi mục "Lệch" và hỏi.
- Race hoặc H07 đỏ vì lỗi thật ⇒ chẩn đoán (skill `diagnosing-bugs`), báo trước khi sửa service.

## Review Focus

1. Thông báo đúng chữ ký đến từ IP vừa gửi rác quá hạn mức vẫn được xử lý và ack (Task 3).
2. 429 không để lại key idempotency `processing`, không gia hạn hold hay tạo attempt (Task 2).
3. Khách bấm thanh toán lại hợp lệ nhiều lần trong 15 phút không bị chặn trước hạn mức; thông báo 429 rõ trên `checkout.js` (Task 2).
4. CSP không chặn menu, offcanvas admin, icon, font, QR `data:`, poster TMDB; console không có lỗi CSP (Task 6).
5. Job bị giết giữa transaction không để lại ghế `available` trong khi hold/đơn vẫn `active`/`pending_payment` (Task 5).

## Lệnh test

- PHPUnit: `docker compose -f compose.verify.yaml -p cbcancelapiverify20261030a exec -T -e CINEMA_VERIFY_SERVER_UUID=ac980b57-d44b-11f1-bed6-eea7761b6d84 app vendor/bin/phpunit <path>`
- jsdom: `NODE_PATH=storage/logs/jsdom/node_modules node tests/JavaScript/<file>.mjs`
- Test của hành vi đã đúng sẵn (race, H07, log leak) có thể xanh ngay: chứng minh đỏ được bằng đột biến trên bản sao ở scratchpad, hoặc ghi "chưa chứng minh đỏ".

---

### Task 0: Mốc gốc

- [ ] Xác nhận `main`, tạo nhánh (P1), commit plan.
- [ ] Chạy `tests/Feature/Http`, `tests/Feature/Booking`, `tests/Feature/Payment`, `tests/Integration/Security`, `tests/Integration/Showtime`, mọi file jsdom; ghi dòng tổng kết và số dòng 37 bảng DB test.

### Task 1: Security headers

**Files:** Create `app/Http/Middleware/SecurityHeaders.php`; Modify `bootstrap/app.php`, `public/.htaccess`, `app/Http/Controllers/Booking/GuestBookingController.php`, `app/Http/Controllers/Account/BookingController.php`; Test `tests/Feature/Http/SecurityHeadersTest.php`, `tests/Unit/Security/ContentSecurityPolicyTest.php`, `tests/Integration/Security/ApacheSecurityHeadersTest.php`, cập nhật `UnmatchedRequestContractTest`.

- [ ] Test đỏ, kernel: trang chủ, API công khai, IPN, 404, 405, 403, 503 đều có CSP, `nosniff`, `X-Frame-Options`, Referrer mặc định; trang token giữ `no-referrer` và `script-src 'self'`.
- [ ] Test đỏ, chống lệch: mọi URL ngoài trong `resources/views/layouts` nằm trong CSP; `resources/views` không có `<script>` thiếu `src`, thẻ `<style>` hay thuộc tính `on*=`.
- [ ] Test đỏ, Apache verify: file `/assets/css/app.css` có `nosniff`; một trang PHP mỗi header đúng một lần.
- [ ] Viết middleware (`headers->has()` thì không ghi đè), đăng ký `$middleware->append()`, thêm `.htaccess` (`Header setifempty X-Content-Type-Options nosniff`).
- [ ] Sửa kỳ vọng Referrer trong test hợp đồng cũ; xanh `tests/Feature`, `tests/Unit`; commit.

### Task 2: Rate limit tạo đơn và bắt đầu thanh toán

**Files:** Modify `config/cinema/app.php`, `app/Http/Middleware/VisitorApiGate.php` (bảng path → action), `app/Http/Controllers/Payment/PaymentController.php`, `public/assets/js/checkout.js`, `tests/Support/booking_http_worker.php`; Test `tests/Feature/Booking/BookingHttpContractTest.php`, `tests/Feature/Payment/PaymentHttpContractTest.php`, `tests/JavaScript/CheckoutPageTest.mjs`.

**Vị trí kiểm:** `/api/bookings` sau visitor và CSRF, trước validation (như hold). `/api/bookings/pay` sau khi xác nhận visitor còn hiệu lực, trước `touch()` và `claim()`. `/api/bookings/cancel` không tính. Response 429 giống hold: `{"error":"too_many_requests","retry_after":N}` + `Retry-After`.

- [ ] Test đỏ: request thiếu phiên/CSRF không tính; đúng hạn mức thì qua, kế tiếp 429 theo phiên và theo IP; 429 không ghi `idempotency_keys`, `bookings`, `payment_transactions`; lỗi cache ⇒ 503; hai action không chung bucket.
- [ ] jsdom đỏ: pay nhận 429 hiện "Bạn thao tác quá nhiều lần", nút bấm lại được, giữ `Idempotency-Key`.
- [ ] Viết code. Worker test đặt `cache.prefix` riêng và dọn key để không để sót dòng `cache`.
- [ ] Xanh `tests/Feature/Booking`, `tests/Feature/Payment`, `tests/Integration/Booking`, `tests/Integration/Payment`; commit; Codex review.

### Task 3: Giới hạn IPN/webhook theo IP (D7)

**Files:** Modify `AttemptLimiter.php` (bucket phiên chỉ khi action khai `per_session`), `config/cinema/app.php` (`ipn_rejected`), `PaymentResponses.php`, `FakePaymentController.php`, `VnpayIpnController.php`, `PayosWebhookController.php`; Test `PaymentHttpContractTest`, `VnpayIpnTest`, `PayosWebhookTest`.

- [ ] Test đỏ cho từng cổng: thông báo bị từ chối trong hạn mức giữ ack cũ; vượt hạn mức ⇒ 429 + `Retry-After`; IP khác và cổng khác không bị ảnh hưởng; thông báo đúng chữ ký từ IP đang bị giới hạn vẫn xác nhận đơn; "không tìm thấy giao dịch" (đã đúng chữ ký) không tính; lỗi cache ⇒ ack như cũ; không tạo hàng `sessions`.
- [ ] Viết code; xanh `tests/Integration/Payment`, `tests/Feature/Payment`; commit; Codex review.

### Task 4: LogLeakTest cho route M2–M7

**Files:** Modify `tests/Integration/Security/LogLeakTest.php`.

- [ ] Thêm ca sentinel qua Apache: `/account/bookings`, `/account/bookings/show?code=`, `/staff/checkin?token=` đã có, `/checkout?code=`, `/api/bookings/payment-status?code=`, `/api/bookings/current?code=`; API admin có tham số (đơn `q=<email>`, audit, thanh toán, mail lỗi, TMDB tìm kiếm); webhook payOS body JSON chứa tên và số tài khoản giả; IPN fake vượt hạn mức (429). Chốt danh sách theo `routes/*.php` khi làm.
- [ ] Dọn dòng `cache`, `sessions` do Apache sinh. Đỏ thật (lộ sentinel) ⇒ sửa ở chỗ ghi log, báo trước.
- [ ] Xanh hai lần liên tiếp; commit.

### Task 5: Race suất chiếu và H07

**Files:** Modify `tests/Support/showtime_cancel_publish_worker.php` (thêm vai `update`), `tests/Integration/Showtime/ShowtimeUpdaterTest.php`, `tests/Integration/Booking/ExpireBookingsCliTest.php`, `tests/Integration/Hold/ExpireHoldsCliTest.php`, `tests/Integration/Outbox/QueueWorkerCliTest.php`. Không đổi mã production nếu test xanh.

Race (hai process, observer giữ khóa phòng tới khi cả hai cùng chờ; chạy hai thứ tự khởi động; kiểm theo kết quả thực tế):

| Cặp | Kết quả hợp lệ |
|---|---|
| Update–Publish | Update trước: cả hai thành công, ghế theo lịch mới. Publish trước: Update `NOT_EDITABLE`, lịch cũ, đủ ghế |
| Update–Cancel | Update trước: cả hai thành công, `cancelled` với lịch mới. Cancel trước: Update `NOT_EDITABLE`, lịch cũ. Luôn 0 ghế |
| Update–Update cùng token (giới hạn 4.3 mục 2) | Đúng một bên thắng, bên kia `STALE`, không trộn trường |

H07 (SIGKILL tiến trình thật; trigger tạm `SLEEP` để dừng giữa transaction):

- [ ] `expire-holds`: đã thả ghế, chưa đổi hold ⇒ giết ⇒ ghế và hold nguyên trạng ⇒ chạy lại thu hồi đúng một lần.
- [ ] `expire-bookings`: tương tự với đơn, ghế, attempt.
- [ ] `queue:work`: giết khi SMTP giả đang giữ thư ⇒ job còn trong `jobs`, đơn không đổi ⇒ chỉnh `reserved_at` quá `retry_after` ⇒ worker mới gửi, job biến mất, không vào `failed_jobs`.
- [ ] Đối soát không thêm test process: lease đã có test (`PaymentReconcilerTest`); ghi rõ trong kết quả.
- [ ] Xanh `Showtime`, `Hold`, `Booking`, `Outbox`; commit.

### Task 6: Runbook 3.1.5, kiểm trình duyệt, đóng phase

**Files:** Create `docs/runbooks/migration.md`; Modify `TASKS.md` (13.5, 3.1.5, ghi chú 5.4), `HANDOFF.md`, plan này.

- [ ] Viết runbook theo D8, chỉ lệnh đã đối chiếu code.
- [ ] Kiểm CSP trên dev (P5) ở 1366 và 375 px: trang chủ, phim, ghế, checkout, thanh toán giả lập, trang quay về, xem đơn, vé, đăng nhập, mọi trang admin, check-in; ghi lỗi console. Chưa chuyển hướng cổng VNPay/payOS thật.
- [ ] Review toàn nhánh (P4), sửa finding, rồi full suite (P3), so số dòng DB test với Task 0.
- [ ] `graphify update .`; commit docs. Dừng, hỏi merge.

## Rủi ro

- Dev sau tunnel hoặc NAT Docker: mọi khách chung IP, hạn mức theo IP thành hạn mức chung. Chỉ production có proxy mới cần trusted proxy (ngoài phạm vi).
- `AttemptLimiter` kiểm rồi mới tăng nên request đồng thời có thể vượt nhẹ hạn mức (shortcut đã ghi trong code).
- CSP làm vỡ thứ test tự động không thấy (jsdom không áp CSP) ⇒ chỉ Task 6 phát hiện. Trang lỗi debug của Laravel ở dev có thể mất định dạng.
- Đổi phiên bản Bootstrap hay thêm CDN phải sửa CSP; test chống lệch chỉ phủ Blade, không phủ URL tạo trong JS.
- Test race không ép được thứ tự thắng tuyệt đối; một nhánh có thể không xuất hiện trong một lần chạy (nhánh tuần tự đã có test riêng).
- Trigger `SLEEP` sót lại nếu tiến trình test chết ⇒ teardown gỡ theo tên, kiểm sau suite.
- Test hợp đồng cũ so header chính xác có thể đỏ nhiều hơn dự kiến.
- Phiên khác dùng chung thư mục: kiểm `git status` trước mỗi commit.

## Không làm trong M8a

M8b (TASKS 13.6): backup/restore (O01), O02 lặp lại, `composer audit`, secret và image scan (O03), đo p95 (O04). Cũng không: rate limit `POST /api/bookings/view`, check-in, đổi/bỏ giữ ghế; HSTS; trusted proxy; MoMo.

## Kết quả thực thi (01/12/2026)

Nhánh `feature/m8a-hardening` từ `main` = `d40302b`. Xong Task 0–6. Người dùng duyệt merge: `main` trên máy fast-forward `d40302b` → `d5d8f43` + commit docs ghi merge; chưa push.

| Commit | Nội dung |
|---|---|
| `1af5e1d` | Plan |
| `d80a8dd` | Task 1: `SecurityHeaders` (CSP, `nosniff`, `X-Frame-Options`, Referrer mặc định), `nosniff` cho file tĩnh, CSP `script-src 'self'` ở trang xem đơn khách và chi tiết vé |
| `bedf516` | Task 2: hạn mức `booking_create`, `payment_start`; thông báo 429 trên `checkout.js` |
| `beaf886` | Sửa theo Codex lượt 1: middleware ngoài cùng, preview poster admin chỉ hiện https, worker race dùng cache prefix của ca |
| `cf9455b` | Task 3: `ipn_rejected` 30/60 s theo IP và cổng, chỉ đếm thông báo bị từ chối |
| `45c2ae0` | Thêm ca theo Codex lượt 2: bucket tách theo cổng, IPN đã ký nhưng không tìm thấy giao dịch không bị tính |
| `0ded7bc` | Task 4: `LogLeakTest` thêm 14 route có tham số (khách, tài khoản, quản trị, staff), body webhook payOS, IPN bị 429 |
| `3ce639b` | Docs tiến độ Task 0–4 |
| `eb1aeab` | Task 5: race Update–Publish, Update–Cancel, Update–Update; H07 cho `expire-holds`, `expire-bookings`, `queue:work` |
| `44a5f21` | Sửa theo Codex toàn nhánh: test race kiểm giá ghế, helper H07 gắn đúng trigger và xác nhận `SIGKILL`, preview poster `http` cùng origin |

### Bằng chứng (verify `cbcancelapiverify20261030a`, UUID `ac980b57-…`)

- Task 0: jsdom 17/17; `Feature/Http` 145, `Feature/Booking` 86, `Feature/Payment` 74, `Integration/Security` 26, `Integration/Showtime` 172, đều OK. Số dòng 37 bảng DB test ghi làm mốc.
- Sau Task 1: Unit `OK (742 tests, 2402 assertions)`; Feature 1025 ca có 1 đỏ (kỳ vọng cũ "không có `Referrer-Policy`", đã sửa theo D5).
- Sau sửa: `Feature/Ticket` 105, `Feature/Http` 160, `Feature/Booking` 89, `Feature/Payment` 80, `Integration/Payment` 424, `Integration/Hold` 138, `Feature/Auth` 161, `Unit/Services` 265, `Integration/Security` 44, đều OK. jsdom Checkout 150/150, AdminMovies 182/182.
- Test mới của Task 1, 2, 3 đỏ trước khi có mã (Task 2 chứng minh bằng cách tạm trả 2 file về `HEAD` rồi khôi phục).
- Số dòng 37 bảng DB test khớp mốc sau Task 4. Đã xóa dòng do chính phase này để sót: 8 khóa `cache` của worker race (trước bản sửa), 2 dòng `payment_notifications` mồ côi của hai lần chạy đỏ.

- Task 5: 5 ca race xanh; tạm bỏ kiểm trạng thái draft trong `ShowtimeUpdater` thì đúng các ca "publish trước" và "cancel trước" đỏ. 3 ca H07 xanh; bản đột biến (commit giữa transaction, xóa job trước khi gửi) làm cả ba đỏ. Nhóm `Showtime` 177, `Hold` 139, `Booking` 113, `Outbox` 24 đều OK. Đối soát không thêm test process: lease đã có test trong `PaymentReconcilerTest`.
- Task 6, CSP trên dev (Edge headless qua CDP, 1366 và 375 px): trang công khai, đăng nhập, ghế, checkout, thanh toán giả lập, trang quay về, link xem đơn khách, vé, check-in, mọi trang admin, menu và offcanvas: 0 vi phạm CSP, không ảnh vỡ hay tràn ngang, font và icon tải được; lỗi console duy nhất là favicon 404. Đối chứng chèn script ngoài và inline bị chặn và được ghi nhận. Dữ liệu thử đã xóa theo id; so với bản sao lưu `cinema_booking_backups/dev-before-m8a-csp-20261201.sql` chỉ lệch một dòng `sessions` do lệnh `curl` kiểm header, sau đó đã xóa dòng này và 2 thư thử trong Mailpit (không so lại lần nữa).
- Full suite tại `44a5f21`: jsdom 17/17; Unit `OK (742 tests, 2402 assertions)`; Feature `OK (1035 tests, 16571 assertions)`; Integration `OK (2010 tests, 42115 assertions)` (55 phút). Số dòng DB test khớp mốc Task 0, không còn trigger.

### Review Codex (chỉ đọc, tắt fast)

- Lượt 1 (`d80a8dd`, `bedf516`): CHANGES REQUESTED, 5 finding. Sửa 4 (`beaf886`, `cf9455b`). Không sửa: "429 vẫn gia hạn phiên".
- Lượt 2 (`beaf886`, `cf9455b`): CHANGES REQUESTED, 3 finding. Sửa phần test (`45c2ae0`). Không sửa hai finding dưới.
- Lượt 3, toàn nhánh (tới `eb1aeab` và runbook): CHANGES REQUESTED, 7 finding đều có thật, đã sửa: web vẫn ghi DB trong lúc sao lưu và dọn; sao lưu ghi đè file cũ; baseline nạp dở vẫn qua được kiểm tra; helper H07 nhận bất kỳ connection đang ngủ; trigger tạm có thể sót hoặc treo suite; race Update–Publish có thể xanh với giá cũ; preview poster chặn cả `http` cùng origin. Runbook sửa trong commit docs, phần còn lại ở `44a5f21`. Các bản sửa chưa được Codex review lại.

### Lệch so với plan

- `ValidateVisitorSession` (nhóm `web`) gia hạn visitor trước khi limiter chạy, nên request bị 429 vẫn có thể đẩy `user_sessions.expires_at`. Có từ trước, áp cho mọi request nhóm web kể cả bị từ chối CSRF; giới hạn tần suất không nhằm việc này. Request bị chặn không claim key, không đổi hold, đơn hay attempt (có test).
- Thông báo đã khớp chữ ký nhưng dữ liệu sai (sai mã merchant, thiếu field) vẫn được đếm vào `ipn_rejected` vì gateway ném cùng `InvalidSignature`. Thông báo đó vốn bị từ chối, nên 429 thay cho 97/400 không đổi kết quả; thông báo hợp lệ không đi qua limiter.
- Preview poster trong trang quản trị không hiện ảnh `http://` (CSP D3), thay bằng lời nhắc dùng https. API vẫn nhận URL http như trước.
- Apache của verify stack mất 2–7 giây mỗi request, nên ca 429 của `LogLeakTest` ghi sẵn bộ đếm ở đúng hạn mức thay vì gửi 30 request.
- `per_session = 0` không chặn được (Laravel chỉ chặn khi đã có timer); test dùng hạn mức 1 và tiêu trước một lượt.
- Chứng minh test race đỏ bằng cách sửa tạm `app/Services/ShowtimeUpdater.php` ngay trong thư mục làm việc (dev chạy mã này khoảng một phút), không phải trên bản sao; đã khôi phục. Đột biến H07 chạy trên bản sao trong container verify, đã xóa.
- Kiểm CSP bằng Edge headless, không dùng browser pane.

### Chưa kiểm

- Các lệnh `docker compose stop`, `run --rm --no-deps … artisan`, `start` trong runbook chưa chạy thử (lifecycle chưa được duyệt); chỉ chạy lệnh sao lưu và `cp` trên stack verify. Khôi phục từ bản sao lưu thuộc M8b.
- CSP: chưa chuyển hướng cổng VNPay/payOS thật, chưa xem preview tìm TMDB và poster trang chi tiết phim quản trị.
- Push; M8b (TASKS 13.6).
