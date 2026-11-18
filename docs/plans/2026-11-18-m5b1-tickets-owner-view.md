# M5b1 — QR vé + "Vé của tôi" cho user đăng nhập (TASKS 10.2 phần 1) Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.
>
> Dòng trên là khuôn của skill `writing-plans`, không xác nhận runtime có skill `superpowers:*`; không cài skill, không tạo worktree, không dispatch sub-agent. **Vai trò (Q-M5b-10):** Opus điều phối, soát, stage/commit khi được duyệt; writer code = một phiên Codex; review = một phiên Codex **khác**, read-only, mỗi vòng một phiên mới. Một writer working tree tại một thời điểm. Quyền Docker/DB/PHPUnit/Git/Composer chỉ hiệu lực trong lượt được duyệt (`AGENTS.md` 6.2). TDD theo skill `tdd`.
>
> **Trạng thái:** r1 18/11/2026 — **người dùng đã duyệt plan + manifest (18/11/2026)**; G1 xong: branch `feature/m5b1-tickets-owner-view` @ `705bc39`. Chờ writer.

**Goal:** User đã đăng nhập mở `/account/bookings` thấy danh sách đơn của mình, mở `/account/bookings/show?code=<public_code>` (link trong email M5a1 cho đơn user) thấy chi tiết đơn và QR từng vé; QR chứa raw ticket token giải mã từ `tickets.qr_token_ciphertext`, không bao giờ xuất hiện dưới dạng chữ trong HTML, URL hay log.

**Architecture:** `App\Services\Ticket\TicketQrRenderer` bọc `chillerlan/php-qrcode`, trả `data:image/svg+xml;base64,…` (Q-M5b-1, không cần `ext-gd`). `App\Services\Ticket\BookingTicketReadService` dựng "bản đọc" một đơn (đơn + suất + ghế + combo + vé + QR) dùng chung cho owner (batch này) và guest link (M5b2). `AccountBookingController` render hai trang HTML; guard `/account/*` trong `routes/web.php` dùng lại phần xác thực của `RoleMiddleware` (tách thành `authenticate()`), không kiểm permission. Không migration.

**Tech Stack:** PHP 8.4.13, `chillerlan/php-qrcode` (bản/license kiểm lúc `composer require`), Bootstrap 5 (CDN có sẵn), PHPUnit 10.5 trên verify stack `cbcancelapiverify20261030a` (start kèm `--profile mail`).

**Spec:** `docs/plans/2026-11-04-full-project-completion-roadmap.md` mục M5 (dòng 300–316: "Trang owner", A04, `testTicketsVisibleWhileOutboxDead`, harness log leak ticket token); `docs/requirements.md` mục 7 Q4, Q8; `TASKS.md` 4.5, 10.2. Quyết định **Q-M5b-1…Q-M5b-10 đã duyệt 18/11/2026** (bảng dưới). Đường dẫn/dòng là snapshot lúc lập plan — đọc lại khi thực thi.

## Snapshot và phạm vi

- Git (đọc-only): branch `feature/m5a2-mail-transport-worker`, HEAD `705bc39` (C2 M5a2). Working tree có `AGENTS.md`, `docs/ai-tooling.md` (M) và untracked legacy (`.agents/skills/run-tests/`, `.claude/`, 5 plan cũ, 3 `scripts/*`) — **bảo toàn**, không stage.
- Branch thực thi: `feature/m5b1-tickets-owner-view` tách từ `705bc39` (Opus tạo khi được duyệt, Git mutation).
- Hiện trạng: `composer.json` require `php ^8.4`, `symfony/mailer ^7.4`; `composer.lock` được commit; `vendor/` gitignore, bind mount chung dev/verify. Dockerfile chỉ `pdo_mysql`, `zip` (không `gd`/`imagick`). Chưa có route `/account/*`; layout luôn hiện "Đăng nhập/Đăng ký".
- **Ngoài phạm vi (M5b2):** `GET /bookings/view`, `POST /api/bookings/view`, JS fragment, jsdom, dựng dữ liệu demo dev + G4 browser (gộp G4 M5a2), đóng 10.2/4.5. **Ngoài M5b:** QR trong email (Q-M5b-5), check-in (M5c), sửa `ShowtimeControllerTest.php:313` (batch `fix/` riêng).

## Quyết định đã duyệt (18/11/2026)

| # | Quyết định |
|---|---|
| Q-M5b-1 | QR xuất **SVG** dạng `data:image/svg+xml;base64,…`; không thêm `gd`, không build lại image. Nếu bản thư viện cài được không xuất SVG mà không cần extension ⇒ dừng, báo Opus. |
| Q-M5b-2 | `composer require chillerlan/php-qrcode` ràng buộc major mới nhất (`^<major>`), chạy **một lần** trong `app` verify. Bản/license thật lấy từ `composer show` + `composer licenses` + file `LICENSE` trong `vendor/`, gồm dependency kéo theo; ghi vào bàn giao. Pin major cũ hơn chỉ khi major mới không cài được (ghi lý do). |
| Q-M5b-3 | **Giữ nguyên `BookingAccessPolicy::canAccess`** (8 caller). Owner page kiểm `bookings.user_id = userId đăng nhập` riêng; token guest (M5b2) là đường đọc riêng. Chỉ sửa comment `shortcut:` của policy cho đúng thực tế. |
| Q-M5b-4 | **Không** có route `GET /tickets/qr?code=`; QR nhúng data URI ngay trong trang. |
| Q-M5b-5 | Email **không** chứa QR (lệch roadmap, ghi HANDOFF); email chỉ có link. |
| Q-M5b-6 | Chưa đăng nhập vào `/account/*` ⇒ `302 /login` (không return URL), `Cache-Control: no-store`. |
| Q-M5b-7 | "Vé của tôi" chỉ liệt kê đơn `bookings.user_id = <user>`; đơn tạo khi còn là guest xem qua link email (M5b2). |
| Q-M5b-8 | (M5b2) không rate limit `POST /api/bookings/view`; ghi `shortcut:`. |
| Q-M5b-9 | (M5b2) G4 dùng stack dev: migrate 007–009 `--allow-dev-db`, script demo qua stdin (không commit), `.env` mail/app URL, bật `worker` + `mailpit` profile `dev` — mỗi bước duyệt riêng. |
| Q-M5b-10 | Vai trò như M5a; quyền runtime theo lượt. |

## Global Constraints

- Raw ticket token **chỉ** tồn tại trong bộ nhớ giữa `TokenVault::decrypt` và `TicketQrRenderer::dataUri`. Không đưa vào HTML dạng chữ (kể cả attribute, comment, `data-*`), URL, header, `error_log`, exception message, `audit_logs`.
- Owner check bằng `bookings.user_id === (int) session.user_id`. Không dùng `session_id` cho trang `/account/*`. Đơn không tồn tại, không phải của mình, hoặc `code` sai định dạng ⇒ **cùng** một trang 404 (không phân biệt — A04).
- `code` hợp lệ: `/\A[0-9a-f]{48}\z/D` (khuôn `PaymentController.php:53`); `page` hợp lệ: chuỗi `/\A[1-9][0-9]{0,3}\z/D` hoặc vắng mặt (= 1); sai ⇒ 404 trước khi truy vấn DB.
- Mọi response `/account/*` (200/302/404/503): `Cache-Control: no-store`; trang 200 thêm `Referrer-Policy: no-referrer`.
- QR chỉ render cho vé `state IN ('issued','checked_in')` của đơn `status = 'confirmed'`; vé `void` hoặc đơn khác `confirmed` ⇒ không QR. Giải mã một vé thất bại (`TokenVaultException`) ⇒ vé đó hiện "Mã QR tạm thời không hiển thị được", `error_log('[account.bookings] ticket qr unavailable: <ExceptionClass>')` — không id, không token; các vé khác vẫn render.
- `CINEMA_APP_KEYS` không dựng được `TokenVault` ⇒ trang chi tiết 503 (trang `health/unavailable`), trang danh sách vẫn 200 (không cần khóa). Lỗi DB/`PDOException` ⇒ 503.
- Trang danh sách/chi tiết là GET thuần: **0 ghi DB** ngoài `refreshSession()` của guard.
- Không sửa file M2/M5a ngoài manifest (`BookingAccessPolicy` chỉ comment). Cần sửa thêm ⇒ dừng, báo Opus.
- PSR-12, LF, comment tiếng Việt, không `?>` ở file thuần PHP; view escape bằng `$this->e()`. Không migration, không JS mới.

## Bản đồ source đã đọc

| Source | Ý nghĩa cho batch |
|---|---|
| `app/Services/Crypto/TokenVault.php` | `fromKeySpec(string)`, `decrypt(string $ciphertext, string $keyId): string` ném `TokenVaultException`; `hashToken()` (sha256 binary). |
| `app/Services/Payment/TicketIssuer.php`, `app/Models/Ticket.php` | 1 vé/`booking_item`, `public_code` = `bin2hex(random_bytes(24))`, `qr_token_ciphertext` + `qr_key_id`; Model chỉ có `insertMany`, `findIssuedByBooking` (id, seatId). |
| Migration 004 (`tickets`, dòng 230–262) | `state IN ('issued','checked_in','void')`, `checked_in_at`; UQ `public_code`, `qr_token_hash`; `idx_tickets_booking`. |
| Migration 003 (`bookings`, dòng 83–115) | `status IN ('pending_payment','confirmed','expired','cancelled')`; `idx_bookings_user_created (user_id, created_at)` đủ cho phân trang. |
| `app/Models/Booking.php` | `COLUMNS` (dòng 12), `findByPublicCode()`; chưa có đọc theo user. |
| `app/Models/BookingItem.php:45`, `BookingConcession.php:44`, `Showtime::findAdminById` (dòng 75) | Dữ liệu ghế/combo/suất — `BookingConfirmedEmail` đã dùng đúng bộ này; tái dùng. |
| `app/Services/Outbox/BookingConfirmedEmail.php` | Link đơn user `/account/bookings/show?code=<public_code>`; khuôn format giờ (`UTC` ⇒ `displayTimezone`, `d/m/Y H:i`) và tiền (`number_format(…, 0, ',', '.') . ' đ'`). |
| `app/Middleware/RoleMiddleware.php:57–97` | `authorize()`: load + refresh session, `user_id` NULL ⇒ `UNAUTHENTICATED`, user không `active` ⇒ `UNAUTHENTICATED`, rồi permission, CSRF; `PDOException`/`ServiceUnavailableException` ⇒ `SERVICE_UNAVAILABLE`. `/account` không có permission map ⇒ dùng nguyên `authorize()` sẽ ra `FORBIDDEN`. |
| `routes/web.php` (hook `before`, dòng ~165–260) | Khuôn guard `/staff` (`authorize()` + `guardFailure()`); `$displayTimezone` từ `config/app.php`; factory controller dạng closure. |
| `AdminShowtimePageController::guardFailure` (dòng 100) | `UNAUTHENTICATED` ⇒ `Response::redirect('/login')` + `no-store`; 503 ⇒ `unavailable()`. |
| `PaymentController::pageResponse` (dòng 167) | Khuôn 404 `errors/404` / 503 `health/unavailable` cho trang HTML. |
| `app/Views/layouts/main.php` | Nav tĩnh; `admin_nav` gán qua `View::assign`. Trang `/` không load session ⇒ link "Vé của tôi" phải **tĩnh** (không phụ thuộc trạng thái đăng nhập). |
| `tests/Integration/Outbox/OutboxFixtureTrait.php` | `confirmedBooking(guest: false, seatCount, withConcession)` tạo đơn user confirmed + vé thật với `tokenVault`/`tokenKeySpec` ngẫu nhiên; payload outbox chứa raw ticket token để đối chiếu. |
| `tests/Integration/Payment/PaymentRoutesTest.php:92–130` | Khuôn dispatch qua router thật với cookie `cinema_session` + `sessionManager->createSession()`. |

## Quyết định suy ra (không cần duyệt thêm — phản bác khi review nếu sai)

| # | Quyết định | Lý do |
|---|---|---|
| D1 | `TicketQrRenderer::__construct()` không tham số; `dataUri(string $rawToken): string` — ECC mức **M**, output SVG (lớp output SVG của bản đã cài), không nhúng chữ/tiêu đề; trả `'data:image/svg+xml;base64,' . base64_encode($svg)`. Token rỗng ⇒ `InvalidArgumentException`. Writer đọc API thật trong `vendor/chillerlan/php-qrcode` (tên option/lớp SVG khác nhau giữa major) **trước** khi code. | Q-M5b-1; một chỗ phụ thuộc thư viện. |
| D2 | `Booking::findPageByUser(int $userId, int $limit, int $offset): list<array>` — JOIN `showtimes` (`movie_title_snapshot`, `starts_at`), `ORDER BY b.created_at DESC, b.id DESC`, `LIMIT/OFFSET` bind `PARAM_INT` (khuôn `Showtime::findAdminPage`); trả `public_code`, `status`, `total_vnd`, `created_at`, `movie_title`, `starts_at`. Controller gọi với `limit = 11` (trang 10 dòng + 1 dòng dò "còn trang sau"), không `COUNT(*)`. | Index `(user_id, created_at)`; tránh đếm. |
| D3 | `Ticket::findForDisplayByBooking(int $bookingId): list<array{publicCode:string,seatId:int,state:string,checkedInAt:?string,ciphertext:string,keyId:string}>` — `ORDER BY seat_id ASC` (khớp thứ tự `BookingItem::findByBooking`). | Cột cần cho render. |
| D4 | `BookingTicketReadService::__construct(Database, ?TokenVault, TicketQrRenderer, string $displayTimezone)`; `forBooking(array $booking): array` nhận row `bookings` **đã kiểm quyền** (service không tự kiểm owner — M5b2 tái dùng với token) và trả `{code, status, statusLabel, createdAtLocal, customerName, movieTitle, cinemaName, roomCode, startsAtLocal, seats: list{seatCode, seatType, priceText}, concessions: list{name, quantity, lineTotalText}, totalText, tickets: list{seatCode, state, stateLabel, qrDataUri: ?string}}`. Vault `null` + đơn confirmed có vé ⇒ ném `TokenVaultException` (controller ⇒ 503). Ghép vé ↔ ghế theo `seat_id` (cả hai đã `ORDER BY seat_id`; số lượng lệch ⇒ `UnexpectedValueException`, controller ⇒ 503). | Dùng chung owner/guest; lỗi rõ. |
| D5 | Nhãn trạng thái: `pending_payment` "Chờ thanh toán", `confirmed` "Đã xác nhận", `expired` "Hết hạn thanh toán", `cancelled` "Đã hủy"; vé `issued` "Chưa sử dụng", `checked_in` "Đã check-in", `void` "Đã hủy". Hằng trong service. | Một nguồn nhãn. |
| D6 | `RoleMiddleware::authenticate(Request): ?string` — phần đầu của `authorize()` (load + refresh session, user tồn tại + `active`, bắt `PDOException`/`ServiceUnavailableException`), trả `null` \| `UNAUTHENTICATED` \| `SERVICE_UNAVAILABLE`. `authorize()` gọi `authenticate()` rồi mới kiểm permission/CSRF — hành vi `authorize()` **không đổi** (regression test RoleMiddleware hiện có phải xanh, không sửa). | Tái dùng thay vì chép guard. |
| D7 | Hook `before` trong `routes/web.php`: `$path === '/account' \|\| str_starts_with($path, '/account/')` ⇒ `authenticate()`; `null` ⇒ đi tiếp; `UNAUTHENTICATED` ⇒ `302 /login` + `no-store`; `SERVICE_UNAVAILABLE` ⇒ 503 HTML. Đặt **trước** nhánh Identity; `/accounts`, `/account-x` không khớp. Chỉ đăng ký `GET /account/bookings` và `GET /account/bookings/show`; `/account` trần ⇒ 404 router. | Khuôn guard `/staff`. |
| D8 | `AccountBookingController::__construct(AppContext, View, Booking, Closure(): BookingTicketReadService)` — service dựng lười để trang danh sách không cần `TokenVault`. `index()` / `show()` lấy `userId` từ `currentSessionRow()` (guard bảo đảm khác null). `show()`: `findByPublicCode` ⇒ null hoặc `user_id` khác ⇒ 404. | Q-M5b-3, A04. |
| D9 | View `account/bookings/index.php`: bảng (mã đơn rút gọn 8 ký tự đầu + link chi tiết, phim, giờ chiếu, trạng thái, tổng), trạng thái rỗng "Bạn chưa có đơn đặt vé nào.", nút "Trang trước/Trang sau" bằng `<a>`. `show.php`: thông tin đơn, ghế, combo, tổng, khối vé (`<img src="<data uri>" alt="Mã QR vé ghế <seatCode>" width="200" height="200">`), dòng nhắc "Không chia sẻ mã QR". Responsive bằng lớp Bootstrap có sẵn. | — |
| D10 | Layout: thêm `<li><a href="/account/bookings">Vé của tôi</a></li>` **tĩnh** trước "Đăng nhập". | `/` không load session (Phiên 22/26). shortcut: link hiện cả khi chưa đăng nhập (dẫn tới /login), đổi khi layout biết trạng thái đăng nhập. |
| D11 | `BookingAccessPolicy`: thay comment `shortcut:` bằng mô tả thực tế (owner/session cho đọc + hủy; token guest là đường đọc riêng ở M5b2, không qua policy). Không đổi code. | Q-M5b-3. |
| D12 | `THIRD-PARTY-NOTICES.md` mục "Composer dependencies (runtime)": thêm dòng cho `chillerlan/php-qrcode` + dependency kéo theo (gói, bản, license). Gói Apache-2.0 có file `NOTICE` ⇒ ghi nguồn NOTICE. License ngoài {MIT, BSD-2/3-Clause, Apache-2.0} ⇒ dừng, báo Opus. | Q8, R40. |

## Review Focus

1. **A04 — xem đơn/QR người khác:** user B mở `show?code=<đơn của A>` ⇒ 404 giống hệt mã không tồn tại; đơn guest (user_id NULL) cùng session ⇒ cũng 404 ở `/account`. Test: `testShowOtherUsersBookingIs404`, `testShowGuestBookingIs404EvenSameSession`, `testNotFoundResponsesAreIdentical` (Task 4).
2. **Raw ticket token rò rỉ:** không có trong body (dạng chữ/base64 của chữ), header, `error_log`. Test: `testShowPageNeverContainsRawTicketToken`, `testDecryptFailureLogsNoTokenOrId` (Task 3/4).
3. **Guard:** chưa đăng nhập/session hết hạn/user `disabled` ⇒ 302 `/login`; lỗi storage ⇒ 503; `authorize()` cũ không đổi hành vi. Test: `testAccountRequiresLogin` (data provider), regression `tests/**/RoleMiddleware*` (Task 2/4).
4. **QR đúng nội dung:** SVG hợp lệ, cùng token ⇒ cùng ảnh, khác token ⇒ khác. **Không** decode QR tự động được (không có `gd`/`imagick` cho reader) ⇒ quét bằng camera ở G4 M5b2 (ghi rủi ro).
5. **Dependency:** chỉ `chillerlan/php-qrcode` + gói nó kéo theo; license hợp lệ, có trong notices. Kiểm: output `composer licenses` (Task 1, 5).

---

## Manifest (C1 = 18 path + plan; C2 = TASKS + HANDOFF)

| # | Path | Loại | Task |
|---|---|---|---|
| 1 | `composer.json` | M | 1 |
| 2 | `composer.lock` | M | 1 |
| 3 | `app/Services/Ticket/TicketQrRenderer.php` | A | 1 |
| 4 | `tests/Unit/Services/Ticket/TicketQrRendererTest.php` | A | 1 |
| 5 | `app/Middleware/RoleMiddleware.php` | M | 2 |
| 6 | `tests/Unit/Middleware/RoleMiddlewareAuthenticateTest.php` | A | 2 |
| 7 | `app/Models/Booking.php` | M | 3 |
| 8 | `app/Models/Ticket.php` | M | 3 |
| 9 | `app/Services/Ticket/BookingTicketReadService.php` | A | 3 |
| 10 | `tests/Integration/Account/BookingTicketReadServiceTest.php` | A | 3 |
| 11 | `app/Controllers/AccountBookingController.php` | A | 4 |
| 12 | `app/Views/account/bookings/index.php` | A | 4 |
| 13 | `app/Views/account/bookings/show.php` | A | 4 |
| 14 | `app/Views/layouts/main.php` | M | 4 |
| 15 | `routes/web.php` | M | 4 |
| 16 | `tests/Integration/Account/AccountBookingRoutesTest.php` | A | 4 |
| 17 | `app/Services/BookingAccessPolicy.php` (chỉ comment) | M | 5 |
| 18 | `THIRD-PARTY-NOTICES.md` | M | 5 |
| — | `docs/plans/2026-11-18-m5b1-tickets-owner-view.md` | A | plan |

`vendor/` thay đổi do Task 1 nhưng gitignore. Writer kiểm trước Task 2 xem `tests/Unit/Middleware/` có sẵn test `RoleMiddleware` không: nếu có file test cùng lớp, **thêm ca vào file đó thay cho #6** và ghi trong bàn giao (không tạo file trùng chức năng — `AGENTS.md` 6.2). Ngoài manifest ⇒ dừng, báo Opus, chờ duyệt.

**Thứ tự:** Task 1 → 2 → 3 → 4 → 5. Lệnh runtime cần duyệt **riêng** trong lượt writer: **R1** `composer require` (Task 1 Step 2). Exec PHPUnit/lint/`graphify update .` trên verify stack đã có trong quyền lượt writer khi người dùng duyệt.

---

### Task 1: Dependency `chillerlan/php-qrcode` + `TicketQrRenderer`

**Files:** Modify 1, 2; Create 3, 4.

- [ ] **Step 1 (P0, read-only):** trong `app` verify: `composer show --direct`, `php -m | grep -E 'mbstring|gd|imagick'`, `composer show chillerlan/php-qrcode --available --no-interaction` (lấy major mới nhất + `requires`). Ghi vào bàn giao.
- [ ] **Step 2 (R1):** `docker compose -f compose.verify.yaml -p cbcancelapiverify20261030a exec -T app composer require "chillerlan/php-qrcode:^<major>" --no-interaction`. Ghi nguyên văn dòng `Locking`/`Installing` và exit. Lỗi platform (thiếu extension/PHP) ⇒ dừng, báo Opus (không thêm extension).
- [ ] **Step 3:** `composer validate --no-check-publish`; `composer licenses --no-dev --format=json` (tóm tắt gói mới); đọc `vendor/chillerlan/*/LICENSE*` và `NOTICE` nếu có. Kiểm D12.
- [ ] **Step 4:** Đọc API output SVG trong `vendor/chillerlan/php-qrcode/src` (lớp output, option ECC/scale, có ghi `<title>`/`<desc>` hay không). Ghi tên lớp/option đã dùng vào bàn giao.
- [ ] **Step 5 (đỏ → xanh, unit):** `TicketQrRendererTest`
  - `testReturnsSvgDataUri` — prefix `data:image/svg+xml;base64,`; base64 decode strict thành chuỗi bắt đầu bằng `<?xml` hoặc `<svg` và chứa `</svg>`; `simplexml_load_string` parse được.
  - `testDeterministicPerTokenAndDistinctAcrossTokens` — cùng token 2 lần ⇒ bằng nhau; hai token `TokenVault::newToken()` khác ⇒ khác nhau.
  - `testSvgDoesNotContainRawTokenText` — SVG đã decode không chứa raw token (token 43 ký tự base64url).
  - `testRejectsEmptyToken` — `''` ⇒ `InvalidArgumentException`.
- [ ] **Step 6:** Full suite một lần (dependency mới không phá test cũ): `OK (...)` nguyên văn.

### Task 2: `RoleMiddleware::authenticate()`

**Files:** Modify 5; Create 6 (hoặc thêm vào file test RoleMiddleware có sẵn — xem Manifest).

**Interfaces — Produces:** D6.

- [ ] **Step 1 (đỏ):** test cho `authenticate()`: không cookie ⇒ `UNAUTHENTICATED`; guest session (`user_id` NULL) ⇒ `UNAUTHENTICATED`; user `active` ⇒ `null` và `currentSessionRow()['user_id']` đúng; user khác `active` ⇒ `UNAUTHENTICATED`; storage ném `PDOException` (khuôn `FaultInjectingPdo` nếu test có sẵn dùng) ⇒ `SERVICE_UNAVAILABLE`; path không có permission map (`/account/bookings`) ⇒ **không** `FORBIDDEN`. Nếu test cần DB thật ⇒ đặt dưới `tests/Integration/` và ghi lệch path trong bàn giao.
- [ ] **Step 2 (xanh):** tách phần đầu `authorize()` thành `authenticate()`; `authorize()` gọi lại. Không đổi hằng, message, thứ tự kiểm.
- [ ] **Step 3:** Regression mọi test hiện có của `RoleMiddleware` + `tests/Integration/Admin*` route guard (writer liệt kê file bằng `grep -rl RoleMiddleware tests`) ⇒ xanh, **không sửa** test cũ.

### Task 3: Model đọc + `BookingTicketReadService`

**Files:** Modify 7, 8; Create 9, 10.

**Interfaces — Produces:** D2, D3, D4, D5. **Consumes:** `TokenVault::decrypt`, `TicketQrRenderer::dataUri`, `BookingItem::findByBooking`, `BookingConcession::findByBooking`, `Showtime::findAdminById`.

- [ ] **Step 1 (đỏ → xanh, integration, `cinema_booking_test`, fixture `OutboxFixtureTrait`):** `BookingTicketReadServiceTest`
  - `testConfirmedUserBookingHasOneQrPerSeat` — `confirmedBooking(guest: false, seatCount: 2, withConcession: true)` ⇒ 2 vé, thứ tự ghế khớp `booking_items`, `qrDataUri` = `TicketQrRenderer::dataUri(<raw token từ payload outbox>)` (đối chiếu bằng renderer — chứng minh giải mã đúng token, đúng vé ↔ ghế), combo + tổng đúng định dạng, `statusLabel = 'Đã xác nhận'`.
  - `testCheckedInTicketStillRendersQrAndVoidDoesNot` — UPDATE trực tiếp trong fixture: 1 vé `checked_in` (+ `checked_in_at`), 1 vé `void` ⇒ nhãn đúng; `void` có `qrDataUri = null`.
  - `testNonConfirmedBookingRendersNoQr` — đơn `pending_payment` (tạo qua `BookingService::createFromHold`, không trả tiền) ⇒ `tickets = []`, không gọi vault (truyền vault `null` vẫn không ném).
  - `testDecryptFailureHidesOnlyThatTicketAndLogsNoSecret` — vault dựng từ khóa khác (cùng kid) ⇒ mọi vé `qrDataUri = null`; `error_log` chuyển tạm sang file trong thư mục tạm của test (`ini_set('error_log', …)`, khôi phục ở `finally`) ⇒ có dòng `[account.bookings] ticket qr unavailable: App\Services\Crypto\TokenVaultException`, **không** chứa raw token, `public_code` vé, `public_code` đơn, id.
  - `testMissingVaultForConfirmedBookingThrows` — vault `null` + đơn confirmed ⇒ `TokenVaultException`.
  - `testFindPageByUserOrdersNewestFirstAndPaginates` — 3 đơn của user A (chỉnh `created_at` trong fixture) + 1 đơn user B + 1 đơn guest ⇒ `findPageByUser(A, 2, 0)` 2 dòng mới nhất, `(A, 2, 2)` 1 dòng, không lẫn B/guest; `limit < 1` hoặc `offset < 0` ⇒ `InvalidArgumentException`.
  - `testTicketsVisibleWhileOutboxDead` — UPDATE outbox của đơn sang `dead` ⇒ `forBooking()` vẫn trả đủ vé + QR (roadmap mục E "Email tới trễ").
- [ ] **Step 2:** Ghi đột biến kiểm chứng vào bàn giao: bỏ `WHERE user_id = ?` trong `findPageByUser` ⇒ test pagination đỏ; đổi `ORDER BY seat_id` của Ticket ⇒ test ghép vé ↔ ghế đỏ (khôi phục, đối chiếu hash).

### Task 4: Controller + view + route + layout

**Files:** Create 11, 12, 13, 16; Modify 14, 15.

**Interfaces — Produces:** `GET /account/bookings[?page=N]`, `GET /account/bookings/show?code=<48 hex>` theo D7–D10 và Global Constraints. **Consumes:** Task 2, Task 3.

- [ ] **Step 1 (đỏ → xanh, integration qua router thật, khuôn `PaymentRoutesTest`):** `AccountBookingRoutesTest`
  - `testAccountRequiresLogin` (data provider: không cookie, guest session, session revoked/hết hạn, user `disabled`; cả 2 route) ⇒ 302 `Location: /login`, `Cache-Control: no-store`, body không chứa mã đơn.
  - `testAccountSessionStorageFailureIs503Html` — `FaultInjectingPdo` ném ở lookup session ⇒ 503 HTML, `no-store`.
  - `testIndexListsOnlyOwnBookingsNewestFirst` — user A 2 đơn (1 confirmed, 1 pending) + user B 1 đơn ⇒ body có 2 mã rút gọn của A theo thứ tự mới nhất, link `show?code=<mã đầy đủ>` escape đúng, không có mã của B; header `no-store` + `no-referrer`.
  - `testIndexPaginationAndInvalidPage` — 11 đơn ⇒ trang 1 có 10 + link "Trang sau", trang 2 có 1 + link "Trang trước"; `page=0`, `page=abc`, `page[]=1`, `page=10000` ⇒ 404 và **0 query** `bookings` (đếm bằng `FaultInjectingPdo`/log query nếu harness có; nếu không, kiểm bằng `bookings` không có dòng nào khớp — writer chọn, ghi bàn giao).
  - `testIndexEmptyState` — user không đơn ⇒ "Bạn chưa có đơn đặt vé nào."
  - `testShowRendersTicketsWithQr` — đơn confirmed 2 ghế ⇒ 200, 2 thẻ `<img src="data:image/svg+xml;base64,` với `alt` ghế đúng; tổng/combo đúng.
  - `testShowPageNeverContainsRawTicketToken` — body + mọi header không chứa raw ticket token, `base64_encode(raw)`, `rawurlencode(raw)`, raw access token, `public_code` vé.
  - `testShowOtherUsersBookingIs404`, `testShowGuestBookingIs404EvenSameSession` (guest đặt đơn rồi session đó đăng nhập — rotate giữ `id` — vẫn 404 ở `/account` theo Q-M5b-7), `testShowInvalidCodeIs404` (`code` thiếu, `abc`, 47/49 hex, hoa, `code[]=`).
  - `testNotFoundResponsesAreIdentical` — đơn người khác vs mã không tồn tại ⇒ cùng status, cùng header set, cùng body.
  - `testShowWithInvalidAppKeysIs503AndIndexStill200` — context có `appKeys` rỗng ⇒ show 503, index 200.
  - `testAccountPagesPerformNoWritesBesidesSessionRefresh` — snapshot count + `MAX(updated_at)` các bảng `bookings`, `tickets`, `outbox_messages`, `booking_access_tokens`, `audit_logs` trước/sau ⇒ không đổi.
  - `testLayoutHasMyTicketsLink` — `GET /` body chứa `href="/account/bookings"` và **vẫn không** `Set-Cookie` (giữ hợp đồng Phiên 22).
- [ ] **Step 2:** Regression: `tests/Unit/Controllers/HomeControllerTest.php`, `tests/Integration/Home/`, `tests/Integration/Payment/PaymentRoutesTest.php`, `tests/Integration/Security/` (layout + hook đổi).

### Task 5: Comment policy + notices

**Files:** Modify 17, 18.

- [ ] **Step 1:** `BookingAccessPolicy` — chỉ comment theo D11. `git diff` của file chỉ có dòng comment.
- [ ] **Step 2:** `THIRD-PARTY-NOTICES.md` theo D12 (bảng gói/bản/license từ Task 1 Step 3).

---

## Verification (writer, trước bàn giao)

| Gate | Lệnh / kiểm | Đạt khi |
|---|---|---|
| P1 | Script đọc-only như M5a2 P1 (env verify, server UUID DB, count `bookings`/`tickets`/`outbox_messages`/`booking_access_tokens`/`payment_transactions`) | đúng UUID, các bảng payment/outbox/ticket 0 dòng |
| V1 | `php -l` mọi PHP trong manifest | 0 lỗi |
| V2 | Targeted: `tests/Unit/Services/Ticket/`, test Task 2, `tests/Integration/Account/` | `OK` |
| V3 | Regression: Task 2 Step 3, Task 4 Step 2, `tests/Integration/Outbox/`, `tests/Integration/Payment/` | `OK` |
| V4 | Full suite **hai lần liên tiếp**, tuần tự, `--do-not-cache-result --display-skipped --display-warnings --display-deprecations --display-incomplete` | hai `OK (...)` cùng số, 0 skip. Nếu đỏ đúng ở `ShowtimeControllerTest.php:313` (chuỗi `55`) ⇒ ghi nguyên văn, chạy lại một lần, **không** sửa test đó |
| V5 | Lặp P1 sau V4 | như P1 |
| V6 | SHA256 host = container cho mọi file manifest (trừ plan); `git diff --check`; `git status --short`; `graphify update .` | khớp, exit 0 |

Bàn giao thêm vào **cuối plan này** mục "Bàn giao M5b1 — writer Codex": snapshot đầu, output P0/R1 nguyên văn (exit + dòng chính), bản + license thư viện, lớp/option SVG đã dùng, bảng RED/GREEN + đột biến, V1–V6, phần chưa kiểm. Writer **dừng trước review**.

## Gates của Opus

| Gate | Nội dung | Đạt khi |
|---|---|---|
| G1 | Trước writer: tạo branch `feature/m5b1-tickets-owner-view` từ `705bc39` (duyệt) | `git rev-parse HEAD` = `705bc39` trên branch mới |
| G3 | Review độc lập read-only (phiên Codex mới mỗi vòng) | PASS |
| G2 | Sau G3 và người dùng duyệt: C1 `feat(account): add my bookings pages and ticket QR rendering (M5b1)` (19 path, stage từng path); C2 TASKS 10.2 🟡 (M5b1 xong, còn M5b2) + HANDOFF (gồm lệch Q-M5b-5) | blob staged = working tree; `git diff --cached --check` sạch |

Không có G4 trong M5b1: kiểm trình duyệt (gồm quét QR bằng camera, 375px, bàn phím) gom vào G4 M5b2 theo Q-M5b-9.

## Rủi ro và giới hạn đã biết

- **QR chưa decode tự động:** test chỉ chứng minh renderer nhận đúng raw token; đọc ngược QR cần reader + `gd`/`imagick` (không có). Quét bằng camera ở G4 M5b2.
- **API thư viện theo major:** tên lớp/option SVG đổi giữa v5/v6 — writer xác nhận trong `vendor/` (Task 1 Step 4); không khớp kỳ vọng D1 ⇒ dừng.
- `vendor/` dùng chung: sau R1, stack dev cũng thấy thư viện ngay (bind mount); dev chưa dùng tới cho tới M5b2.
- Link "Vé của tôi" tĩnh (D10): người chưa đăng nhập bấm vào bị chuyển `/login` rồi về `/` (Q-M5b-6) — chấp nhận, ghi `shortcut:`.
- Trang chi tiết render QR cho mọi vé mỗi lần tải (giải mã + sinh SVG N lần); N ≤ số ghế một đơn (giới hạn hold) — chấp nhận, không cache.
- QR chứa raw token: ai chụp màn hình được vé là dùng được vé (đã chấp nhận ở roadmap "QR chứa token thô ⇒ chỉ hiển thị cho owner"); trang `no-store` + `no-referrer`.

## Self-review

- **Spec coverage (phần M5b1 của roadmap M5):** trang owner `/account/bookings` phân trang mới nhất trước + `/account/bookings/show?code=` owner check (Task 4); QR `chillerlan/php-qrcode` (Task 1) nhúng data URI thay route `/tickets/qr` (Q-M5b-4); `TokenVault::decrypt` từ `qr_token_ciphertext` (Task 3); A04 (Task 4); `testTicketsVisibleWhileOutboxDead` (Task 3); không lộ ticket token trong response/log (Task 3, 4). Link email đơn user của M5a1 giờ có đích. Phần guest (`/bookings/view`, CSRF body, jsdom, header guest, log leak guest token) và G4 thuộc M5b2.
- **Placeholder scan:** điểm phụ thuộc phiên bản (major thư viện, lớp SVG) có điều kiện dừng; file test `RoleMiddleware` có sẵn hay không có quy tắc chọn rõ.
- **Type consistency:** `forBooking(array): array` (D4) dùng ở Task 3 và Task 4; `findPageByUser(int,int,int)` (D2) khớp controller `limit = 11`; `authenticate()` trả cùng hằng với `authorize()` để `guardFailure()` dùng lại.


## Bàn giao M5b1 — writer Codex

### Snapshot đầu

- Branch `feature/m5b1-tickets-owner-view`
- HEAD `705bc39cd9b0ccdc081d6ca5328f78981d091504`
- SHA256 plan đầu `2112a03d421207ab3b857ab1d55ef6a122c704b5104c26c3485dd670995c5622`
- SHA256 plan cuối được tính sau khi ghi mục này và báo trong trả lời bàn giao.

```text
 M AGENTS.md
 M docs/ai-tooling.md
?? .agents/skills/run-tests/
?? .claude/
?? docs/plans/2026-10-18-wave1-seed.md
?? docs/plans/2026-10-19-wave4-payments-tickets-operations.md
?? docs/plans/2026-10-19-wave5-identity-auth-foundation.md
?? docs/plans/2026-11-04-m1-booking-pending-payment.md
?? docs/plans/2026-11-04-mvp-completion-roadmap.md
?? docs/plans/2026-11-18-m5b1-tickets-owner-view.md
?? scripts/audit_auth_rate_limits_schema.php
?? scripts/create_phase2.php
?? scripts/repair_auth_rate_limits_schema.php
```

### P0 và R1

Các lệnh dùng tiền tố `docker compose -f compose.verify.yaml -p cbcancelapiverify20261030a exec -T app`. `printenv CINEMA_VERIFY_STACK CINEMA_APP_ENV CINEMA_DB_NAME` xác nhận container đang chạy và trả `1` / `test` / `cinema_booking_test`.

```text
composer show --direct (exit 0)
phpunit/phpunit 10.5.67 The PHP Unit Testing framework.
symfony/mailer  7.4.22  Helps sending emails

sh -c 'php -m | grep -E "mbstring|gd|imagick"' (exit 0)
mbstring

composer show chillerlan/php-qrcode --available --no-interaction (exit 0)
name     : chillerlan/php-qrcode
descrip. : A QR Code generator and reader with a user-friendly API. PHP 8.2+
keywords : qr code, qrcode, qr, phpqrcode, qrcode-generator, qr-reader
versions : v6.0.x-dev, 6.0.1, 6.0.0, v5.0.x-dev, 5.0.5, 5.0.4, 5.0.3, 5.0.2, 5.0.1, 5.0.0, 5.0-beta, 4.4.2, 4.4.1, 4.4.0, v4.3.x-dev, 4.3.4, 4.3.3, 4.3.2, 4.3.1, 4.3.0, 4.2.0, 4.1.0, 4.0.1, 4.0.0, 3.4.1, 3.4.0, 3.3.0, v3.2.x-dev, 3.2.3, 3.2.2, 3.2.1, 3.2.0, 3.1.1, 3.1.0, 3.0.3, 3.0.2, 3.0.1, 3.0.0, v2.0.x-dev, 2.0.8, 2.0.7, 2.0.6, 2.0.5, 2.0.4, 2.0.3, 2.0.2, 2.0.1, 2.0.0, 1.0.9, 1.0.8, dev-main, dev-structured-append, dev-qrmatrix-mtype-rework, dev-v2.0.x-php5
type     : library
license  : MIT License (MIT) (OSI approved) https://spdx.org/licenses/MIT.html#licenseText
license  : Apache License 2.0 (Apache-2.0) (OSI approved) https://spdx.org/licenses/Apache-2.0.html#licenseText
homepage : https://github.com/chillerlan/php-qrcode
source   : [git] https://github.com/chillerlan/php-qrcode.git 3bc62890d3bd70c76496434520e28e6c8b99a6ce
dist     : [zip] https://api.github.com/repos/chillerlan/php-qrcode/zipball/3bc62890d3bd70c76496434520e28e6c8b99a6ce 3bc62890d3bd70c76496434520e28e6c8b99a6ce
names    : chillerlan/php-qrcode

support
docs : https://php-qrcode.readthedocs.io
issues : https://github.com/chillerlan/php-qrcode/issues
source : https://github.com/chillerlan/php-qrcode

autoload
psr-4
chillerlan\QRCode\ => src

requires
php ^8.2
ext-mbstring *
chillerlan/php-settings-container ^3.2.1

requires (dev)
ext-fileinfo *
chillerlan/php-authenticator ^5.3
intervention/image ^3.11
phpbench/phpbench ^1.4
phpunit/phpunit ^11.5
phpmd/phpmd ^2.15
phpstan/phpstan-deprecation-rules ^2.0.4
setasign/fpdf ^1.8.6
squizlabs/php_codesniffer ^4.0
phan/phan ^6.0.5
phpstan/phpstan ^2.2
slevomat/coding-standard ^8.29

suggests
chillerlan/php-authenticator Yet another Google authenticator! Also creates URIs for mobile apps.
intervention/image More advanced GD and ImageMagick output.
setasign/fpdf Required to use the QR FPDF output.
simple-icons/simple-icons SVG icons that you can use to embed as logos in the QR Code
```

R1 chạy đúng một lần với `composer require "chillerlan/php-qrcode:^6" --no-interaction`, exit 0. Các dòng kết quả chính:

```text
./composer.json has been updated
Running composer update chillerlan/php-qrcode
Loading composer repositories with package information
Updating dependencies
Lock file operations: 2 installs, 0 updates, 0 removals
  - Locking chillerlan/php-qrcode (6.0.1)
  - Locking chillerlan/php-settings-container (3.3.0)
Writing lock file
Installing dependencies from lock file (including require-dev)
Package operations: 2 installs, 0 updates, 0 removals
  - Downloading chillerlan/php-settings-container (3.3.0)
  - Downloading chillerlan/php-qrcode (6.0.1)
    Failed to download chillerlan/php-qrcode from dist: curl error 56 while downloading https://codeload.github.com/chillerlan/php-qrcode/legacy.zip/49006e34bd5328f163e80329e7312f34dceea59b: OpenSSL SSL_read: OpenSSL/3.5.7: error:0A000126:SSL routines::unexpected eof while reading, errno 0
    Now trying to download from source
  - Syncing chillerlan/php-qrcode (6.0.1) into cache
  - Installing chillerlan/php-settings-container (3.3.0): Extracting archive
  - Installing chillerlan/php-qrcode (6.0.1): Cloning 49006e34bd from cache
4 package suggestions were added by new dependencies, use `composer suggest` to see details.
Generating optimized autoload files
37 packages you are using are looking for funding.
Use the `composer fund` command to find out more!
No security vulnerability advisories found.
```

- `composer validate --no-check-publish` exit 0, `./composer.json is valid`. Hai lệnh `composer show <gói>` và `composer licenses --no-dev --format=json` exit 0.
- `chillerlan/php-qrcode` 6.0.1, MIT và Apache-2.0. Nguồn `vendor/chillerlan/php-qrcode/LICENSE-MIT`, `LICENSE-ASL-2.0` và `NOTICE` trong cùng thư mục. NOTICE ghi nhận ZXing và Ashot Khanamiryan.
- `chillerlan/php-settings-container` 3.3.0, MIT. Nguồn `vendor/chillerlan/php-settings-container/LICENSE`.
- Renderer dùng `chillerlan\QRCode\Output\QRMarkupSVG` với `eccLevel = EccLevel::M`, `outputBase64 = false` và `base64_encode` trên SVG cuối. Giữ `svgDefs` rỗng, XML header và quiet zone mặc định. Renderer xuất `viewBox` theo số module, view đặt ảnh 200 × 200. Đã đọc `QRCode::render()`, `QROptionsTrait`, `QRMarkup` và `QRMarkupSVG` trong gói đã cài. Lớp SVG không gắn `<title>` hay `<desc>`.

### P1

`docker compose -f compose.verify.yaml -p cbcancelapiverify20261030a exec -T -e CINEMA_VERIFY_SERVER_UUID=ac980b57-d44b-11f1-bed6-eea7761b6d84 app php` nhận script chỉ đọc qua stdin. UUID kỳ vọng lấy từ hồ sơ verify trong `HANDOFF.md`. Script so khớp env verify, DB, user, phiên bản MySQL và UUID trước khi đếm. Lần đầu script yêu cầu cả `bookings` bằng 0 và exit 1. Lần chạy lại dùng đúng tiêu chí trong handoff, yêu cầu bốn bảng payment/outbox/ticket/access token bằng 0, ghi nhận `bookings` làm baseline. Exit 0:

```text
cinema_booking_test / cinema_app@% / 8.4.11 / ac980b57-d44b-11f1-bed6-eea7761b6d84
bookings=2
tickets=0
outbox_messages=0
booking_access_tokens=0
payment_transactions=0
```

### RED, GREEN và đột biến

Các lệnh test dưới đây dùng tiền tố:

```powershell
docker compose -f compose.verify.yaml -p cbcancelapiverify20261030a exec -T -e CINEMA_VERIFY_SERVER_UUID=ac980b57-d44b-11f1-bed6-eea7761b6d84 app vendor/bin/phpunit --do-not-cache-result --display-skipped --display-warnings --display-deprecations --display-incomplete
```

| Task và đối số PHPUnit | RED | GREEN |
|---|---|---|
| 1 `tests/Unit/Services/Ticket/TicketQrRendererTest.php` | Exit 2, lớp chưa có. `Tests: 4, Assertions: 0, Errors: 4.` | Exit 0, `OK (4 tests, 11 assertions)` |
| 2 `tests/Unit/Middleware/RoleMiddlewareAuthenticateTest.php` | Exit 2, phương thức chưa có. `Tests: 6, Assertions: 0, Errors: 6.` | Exit 0, `OK (6 tests, 7 assertions)` |
| 3 `tests/Integration/Account/BookingTicketReadServiceTest.php` | Exit 2, lớp và phương thức chưa có. `Tests: 9, Assertions: 145, Errors: 6, Failures: 3.` | Exit 0, `OK (9 tests, 167 assertions)` |
| 4 `tests/Integration/Account/AccountBookingRoutesTest.php` | Exit 1 sau khi sửa fixture theo schema. `Tests: 24, Assertions: 420, Failures: 24.` | Exit 0, `OK (24 tests, 599 assertions)` |

Full suite sau Task 1 dùng cùng tiền tố không có đối số path, exit 0, `OK (2174 tests, 32555 assertions)`.

Đột biến Task 3 chạy `app php` với script PHP qua stdin. Script preload một class đã đột biến trong bộ nhớ của từng tiến trình, rồi chạy `vendor/bin/phpunit --do-not-cache-result --filter <tên ca> tests/Integration/Account/BookingTicketReadServiceTest.php`. Source trên đĩa giữ cùng SHA256 trước và sau.

| Đột biến và ca test | Kết quả đột biến | SHA256 trước = sau |
|---|---|---|
| Bỏ `WHERE b.user_id = :user_id` và bind tương ứng, `testFindPageByUserOrdersNewestFirstAndPaginates` | Exit 1, `Tests: 1, Assertions: 17, Failures: 1.` | `1c5a1fc875b18c46e08d1909d2c290038a8ec93ab3c4faa5ddd5f5ee1180b5ce` |
| Đảo `ORDER BY seat_id ASC` thành `DESC` ở query đọc vé, `testConfirmedUserBookingHasOneQrPerSeat` | Exit 2, `UnexpectedValueException: Vé không khớp ghế của đơn.` `Tests: 1, Assertions: 18, Errors: 1.` | `ba4973935681b276ba162fcd0c26c82efc7249a39287bd34ba54df25e51a57d8` |

Lượt thử harness đột biến đầu tiên dừng trước PHPUnit vì cách nạp `eval` chưa chấp nhận `strict_types` và mẫu tìm query ghế trùng. Hai kết quả trên là lần chạy sau khi sửa harness. V2 chạy lại cả hai ca trên source thật.

### V1–V6

V1 chạy `app sh -ec 'for file in <15 path PHP>; do php -l "$file"; done'` trên stack verify. Exit 0. Mỗi path dưới đây trả `No syntax errors detected in <path>`.

- `app/Services/Ticket/TicketQrRenderer.php`
- `tests/Unit/Services/Ticket/TicketQrRendererTest.php`
- `app/Middleware/RoleMiddleware.php`
- `tests/Unit/Middleware/RoleMiddlewareAuthenticateTest.php`
- `app/Models/Booking.php`
- `app/Models/Ticket.php`
- `app/Services/Ticket/BookingTicketReadService.php`
- `tests/Integration/Account/BookingTicketReadServiceTest.php`
- `app/Controllers/AccountBookingController.php`
- `app/Views/account/bookings/index.php`
- `app/Views/account/bookings/show.php`
- `app/Views/layouts/main.php`
- `routes/web.php`
- `tests/Integration/Account/AccountBookingRoutesTest.php`
- `app/Services/BookingAccessPolicy.php`

V2 và V3 dùng tiền tố PHPUnit ở trên. Các lệnh dưới đây đều exit 0, không skip, warning, deprecation hoặc incomplete.

| Gate | Đối số PHPUnit | Kết quả |
|---|---|---|
| V2 | `tests/Unit/Services/Ticket/` | `OK (4 tests, 11 assertions)` |
| V2 | `tests/Unit/Middleware/RoleMiddlewareAuthenticateTest.php` | `OK (6 tests, 7 assertions)` |
| V2 | `tests/Integration/Account/` | `OK (33 tests, 766 assertions)` |
| V3 | `tests/Unit/Services/AuthServiceTest.php` | `OK (25 tests, 35 assertions)` |
| V3 | `tests/Integration/Auth/PermissionMatrixTest.php` | `OK (19 tests, 539 assertions)` |
| V3 | `tests/Integration/Auth/StaffRouteGuardTest.php` | `OK (16 tests, 309 assertions)` |
| V3 | `tests/Integration/Admin/AdminRouteGuardTest.php` | `OK (29 tests, 688 assertions)` |
| V3 | `tests/Unit/Controllers/HomeControllerTest.php` | `OK (35 tests, 103 assertions)` |
| V3 | `tests/Integration/Home/` | `OK (14 tests, 63 assertions)` |
| V3 | `tests/Integration/Payment/PaymentRoutesTest.php` | `OK (43 tests, 826 assertions)` |
| V3 | `tests/Integration/Security/` | `OK (21 tests, 267 assertions)` |
| V3 | `tests/Integration/Outbox/` | `OK (38 tests, 1000 assertions)` |
| V3 | `tests/Integration/Payment/` | `OK (201 tests, 3980 assertions)` |

V4 chạy tuần tự hai lần với tiền tố PHPUnit trên, không có đối số path.

Lượt 1 chạy đến 2213/2213 và exit 1. Guard fixture dừng một ca trước dispatch.

```text
1) App\Tests\Integration\Admin\AdminMoviePageTest::testInvalidPageReturns404 with data set "array" ([['1']])
BLOCKED: có session khác đang chạy lệnh trên cinema_booking_test: [{"ID":36321,"COMMAND":"Killed","STATE":null}]

/var/www/html/tests/Integration/Admin/AdminMovieFixtureTrait.php:534
/var/www/html/tests/Integration/Admin/AdminMovieFixtureTrait.php:82
/var/www/html/tests/Integration/Admin/AdminMoviePageTest.php:22

FAILURES!
Tests: 2213, Assertions: 33325, Failures: 1.
```

Chạy riêng `--filter 'testInvalidPageReturns404@array' tests/Integration/Admin/AdminMoviePageTest.php` bằng cùng tiền tố PHPUnit. Exit 0, `OK (1 test, 16 assertions)`. Đọc source xác nhận guard `assertNoForeignActiveSessions()` chạy trong `setUp()` trước đoạn dispatch và chỉ loại `Sleep`, `Daemon`. Chưa xác định nguồn kết nối `Killed`.

Lượt 2 exit 0. `OK (2213 tests, 33328 assertions)`.

**V4 chưa đạt hai lượt xanh liên tiếp.** Lượt 3 chưa chạy, đang chờ duyệt bổ sung.

V5 lặp script P1 sau V4. Exit 0, các số đếm khớp P1.

```text
cinema_booking_test / cinema_app@% / 8.4.11 / ac980b57-d44b-11f1-bed6-eea7761b6d84
bookings=2
tickets=0
outbox_messages=0
booking_access_tokens=0
payment_transactions=0
```

V6 dùng `app sha256sum <18 path>` và `Get-FileHash -Algorithm SHA256` trên host. Cả 18 path khớp.

| Path | SHA256 host | SHA256 container |
|---|---|---|
| `composer.json` | `becfb167c47950ac3f01bb89f1466a3937fe4ce6528850941aa577b196732941` | `becfb167c47950ac3f01bb89f1466a3937fe4ce6528850941aa577b196732941` |
| `composer.lock` | `06ffdb6d83efd0f65ff24704bdc136edff7a0136a23fc7a0fad198ba5505b6da` | `06ffdb6d83efd0f65ff24704bdc136edff7a0136a23fc7a0fad198ba5505b6da` |
| `app/Services/Ticket/TicketQrRenderer.php` | `caca4326c0edaef5f50511f5feaf272cb58b20a1e221a83264a1187a3dfb2dc9` | `caca4326c0edaef5f50511f5feaf272cb58b20a1e221a83264a1187a3dfb2dc9` |
| `tests/Unit/Services/Ticket/TicketQrRendererTest.php` | `f59b5a98a1f48584e0aa315f33cc312e3d4125b57391b8b2d459e4a82b463f0e` | `f59b5a98a1f48584e0aa315f33cc312e3d4125b57391b8b2d459e4a82b463f0e` |
| `app/Middleware/RoleMiddleware.php` | `855083e8727b9f5e8760c310041f35617176a7d934fdbe3b45487c3b957c1417` | `855083e8727b9f5e8760c310041f35617176a7d934fdbe3b45487c3b957c1417` |
| `tests/Unit/Middleware/RoleMiddlewareAuthenticateTest.php` | `f7ea4edcff29b360c697d402c329018f7b30493a6b27f6dcaa5291ab0502e44c` | `f7ea4edcff29b360c697d402c329018f7b30493a6b27f6dcaa5291ab0502e44c` |
| `app/Models/Booking.php` | `1c5a1fc875b18c46e08d1909d2c290038a8ec93ab3c4faa5ddd5f5ee1180b5ce` | `1c5a1fc875b18c46e08d1909d2c290038a8ec93ab3c4faa5ddd5f5ee1180b5ce` |
| `app/Models/Ticket.php` | `ba4973935681b276ba162fcd0c26c82efc7249a39287bd34ba54df25e51a57d8` | `ba4973935681b276ba162fcd0c26c82efc7249a39287bd34ba54df25e51a57d8` |
| `app/Services/Ticket/BookingTicketReadService.php` | `6e8cda09fb16b0bbe710d76b8553adb4099524bd67a8ba2c9c48479a0527ddbe` | `6e8cda09fb16b0bbe710d76b8553adb4099524bd67a8ba2c9c48479a0527ddbe` |
| `tests/Integration/Account/BookingTicketReadServiceTest.php` | `dd140c53cfbf2f8041d201ef04845dbb9db212e0be133d29a23d4c5b4b2e3bb6` | `dd140c53cfbf2f8041d201ef04845dbb9db212e0be133d29a23d4c5b4b2e3bb6` |
| `app/Controllers/AccountBookingController.php` | `17ac6c6ab8aa20d0305d83222cdea03993f2ff96575799fcd729e6a1ca87ca1b` | `17ac6c6ab8aa20d0305d83222cdea03993f2ff96575799fcd729e6a1ca87ca1b` |
| `app/Views/account/bookings/index.php` | `7d96e43099482132068a0d98d5746d864a516b28c2f2eeaebdab076e803f39ae` | `7d96e43099482132068a0d98d5746d864a516b28c2f2eeaebdab076e803f39ae` |
| `app/Views/account/bookings/show.php` | `8c2209788bb392deb2f06a65318a70297b4f3c39ee0c759509cf9b3e064a74df` | `8c2209788bb392deb2f06a65318a70297b4f3c39ee0c759509cf9b3e064a74df` |
| `app/Views/layouts/main.php` | `59d238b3d76872b846a4258cee1c634de8dc2293b57549ce69c85f03b0228244` | `59d238b3d76872b846a4258cee1c634de8dc2293b57549ce69c85f03b0228244` |
| `routes/web.php` | `0eca356611a0bff43783f29974f3dc7e28e5f1c585fa115945693e25407e87da` | `0eca356611a0bff43783f29974f3dc7e28e5f1c585fa115945693e25407e87da` |
| `tests/Integration/Account/AccountBookingRoutesTest.php` | `c3fc6555ac8720384d9b6546d8f43e67733c160aacc63d7b59ae3c1ca22e2fed` | `c3fc6555ac8720384d9b6546d8f43e67733c160aacc63d7b59ae3c1ca22e2fed` |
| `app/Services/BookingAccessPolicy.php` | `517f58f1a5737155a50e2aab14a70df9663538eab9a54a24076b9ad2b132b47b` | `517f58f1a5737155a50e2aab14a70df9663538eab9a54a24076b9ad2b132b47b` |
| `THIRD-PARTY-NOTICES.md` | `a775011e43a40e955e631aadd472dcdabc1ec6a8aea2c5296cc62cf51b7e92ee` | `a775011e43a40e955e631aadd472dcdabc1ec6a8aea2c5296cc62cf51b7e92ee` |

- `git --no-optional-locks diff --check` exit 0, Git có cảnh báo CRLF ở `AGENTS.md` vốn đã sửa trước lượt này. Kiểm byte cả 18 path manifest, gồm file mới, xác nhận UTF-8 không BOM, LF và không có khoảng trắng thừa cuối dòng.
- `git --no-optional-locks status --short --branch` giữ branch và các mục ngoài manifest từ snapshot đầu. `git diff -- app/Services/BookingAccessPolicy.php` chỉ có hai dòng comment thay đổi. HEAD vẫn ở `705bc39cd9b0ccdc081d6ca5328f78981d091504`.
- `py -3.12 -m graphify query` dùng graph hiện có để tra `RoleMiddleware`, `Booking`, `Ticket` và `SessionManager`. `py -3.12 -m graphify update .` exit 0. AST rebuild ghi `5138 nodes, 16795 edges, 196 communities` trong `graphify-out`. Tool cảnh báo ba PHP view không có symbol AST và dựng bản HTML tổng hợp theo community.

### Điểm lệch và phần chờ

- Schema `users.status` nhận `active` và `locked`. RED lần đầu cho Task 4 có `Tests: 24, Assertions: 416, Errors: 3, Failures: 21.` Hai lỗi là fixture `disabled` vi phạm `ck_users_status`, lỗi thứ ba do `outbox_messages` thiếu `updated_at`. Lần RED và GREEN chính thức ở trên dùng `locked` và `MAX(created_at)` cho `outbox_messages`, `audit_logs`. Test đếm SQL trên `FaultInjectingPdo` để xác nhận page/code lỗi không truy vấn booking và hai GET thành công chỉ ghi refresh session.
- `AccountBookingController::index()` nhận múi giờ hiển thị từ closure route. Constructor giữ bốn dependency theo D8. Router đặt `no-store` cho cả 404 chưa có route trong vùng account và 405 sai method. Test bổ sung phủ 404 tại `/account`.
- Hai đột biến Task 3 được nạp trong bộ nhớ tiến trình PHPUnit. File thật và source mà dev bind mount giữ cùng hash trong hai lần chạy.
- Tuyến account đạt danh sách 200, chi tiết 503 khi factory khóa lỗi ở lớp router. `public/index.php` giữ cổng F1c có sẵn: ở production, khóa thiếu hoặc sai gây 503 toàn site trước dispatch. Cổng này ở ngoài manifest và regression `FrontControllerBootTest` vẫn chạy trong V3. Cần Opus xác nhận cách hiểu yêu cầu khóa lỗi của plan trước khi đóng M5b1 nếu yêu cầu danh sách 200 cũng áp dụng khi production không qua boot.
- Chưa kiểm camera giải ngược QR, kích thước 375px hay điều hướng bàn phím ở G4. Các kiểm tra đó thuộc M5b2. G3 review độc lập, G2 commit và cập nhật `TASKS.md`/`HANDOFF.md` còn chờ Opus.

### V4 lượt 3 và V5 (Opus, 18/11/2026, người dùng duyệt phương án A)

- Cùng tiền tố PHPUnit của writer, không đối số path: exit 0, `OK (2213 tests, 33328 assertions)`, `Time: 09:10.005`. Lượt 2 (writer) + lượt 3 (Opus) liên tiếp xanh, cùng số ⇒ **V4 đạt**. Lượt 1 đỏ do guard `setUp` gặp connection `Killed` — flake có sẵn, đã gặp ở M2c (`docs/plans/2026-11-16-m2c-payment-reviews-refunds.md:358`).
- V5 lặp (script đọc-only qua stdin): `cinema_booking_test / cinema_app@% / 8.4.11 / ac980b57-d44b-11f1-bed6-eea7761b6d84`, `bookings=2`, `tickets=0`, `outbox_messages=0`, `booking_access_tokens=0`, `payment_transactions=0` — khớp P1.
- Khóa lỗi ở production: Opus chấp nhận cổng F1c trong `public/index.php` (503 toàn site trước dispatch) là hành vi có sẵn, chặt hơn yêu cầu; yêu cầu "danh sách 200 / chi tiết 503" áp dụng ngoài production và đã có test qua router. Không sửa file ngoài manifest.

## Sửa review M5b1 — vòng 1

### Snapshot đầu

- Branch `feature/m5b1-tickets-owner-view`, HEAD `705bc39cd9b0ccdc081d6ca5328f78981d091504`.
- SHA256 plan đầu `4d65f7ab557e709fd0300198210e089a47dd1716b241c03b3caeea33d833ee66`. Cả 18 SHA256 của bảng V6 khớp trên host và container trước khi sửa.

### Thay đổi

- F1: so sánh status, toàn bộ header và body của 404 khi xem đơn guest sau khi rotate cùng session và khi gửi từng mã sai định dạng với 404 từ một mã 48 ký tự hex hợp lệ nhưng không tồn tại. Mỗi ca dùng cùng session cho cả response chuẩn và response cần kiểm tra. Response chuẩn của ca mã sai dùng PDO thường. Sáu lần gọi với mã sai dùng `FaultInjectingPdo` và vẫn phải có 0 lượt execute khớp `/FROM bookings/i`.
- F2: giải mã data URI rồi kiểm tra SVG với token thô, base64 có hoặc không có padding, URL encoding và hex. Thông báo lỗi chỉ nêu dạng mã hóa.

### Đột biến trong bộ nhớ

Script PHP preload từng class qua stdin trên `compose.verify.yaml`, project `cbcancelapiverify20261030a`, service `app`, rồi chạy PHPUnit 10.5.67 với `--do-not-cache-result --filter` cho đúng ca. SHA256 trước và sau từng lần chạy khớp trên cả host và container.

| Ca và đột biến | Kết quả | SHA256 source trước = sau |
|---|---|---|
| F1 `testShowGuestBookingIs404EvenSameSession`, thêm `X-Probe: guest` ở nhánh đơn guest | Exit 1. Header khác response chuẩn. `Tests: 1, Assertions: 26, Failures: 1.` | `17ac6c6ab8aa20d0305d83222cdea03993f2ff96575799fcd729e6a1ca87ca1b` |
| F1 `testShowInvalidCodeIs404`, thêm `X-Probe: invalid` ở nhánh mã sai định dạng | Exit 1. Header khác response chuẩn. `Tests: 1, Assertions: 19, Failures: 1.` | `17ac6c6ab8aa20d0305d83222cdea03993f2ff96575799fcd729e6a1ca87ca1b` |
| F2 `testSvgDoesNotContainTokenTextInCommonEncodings`, chèn `<desc>` chứa base64 của token fixture | Exit 1. `SVG chứa token ở dạng base64.` `Tests: 1, Assertions: 3, Failures: 1.` | `caca4326c0edaef5f50511f5feaf272cb58b20a1e221a83264a1187a3dfb2dc9` |

### Targeted, P1/V5 và SHA256

Cùng stack verify trên, PHP 8.4.13. `php -l` exit 0 cho cả hai file test.

| PHPUnit `--do-not-cache-result` | Exit | Tổng kết |
|---|---:|---|
| `tests/Unit/Services/Ticket/` | 0 | `OK (4 tests, 15 assertions)` |
| `tests/Integration/Account/` | 0 | `OK (33 tests, 789 assertions)` |

P1 trước khi sửa và V5 sau targeted đều exit 0, cùng output:

```text
cinema_booking_test / cinema_app@% / 8.4.11 / ac980b57-d44b-11f1-bed6-eea7761b6d84
bookings=2
tickets=0
outbox_messages=0
booking_access_tokens=0
payment_transactions=0
```

Cả 18 SHA256 khớp giữa host và container. Mười sáu path giữ SHA256 của bảng V6. Hai SHA256 mới:

| Path | SHA256 host = container |
|---|---|
| `tests/Integration/Account/AccountBookingRoutesTest.php` | `200216f184c9010eb9d3064df9e5d0a0b3b2eaf8d340042ba0f17fbef47b9c82` |
| `tests/Unit/Services/Ticket/TicketQrRendererTest.php` | `2b84b8b481b45f6dfc02928417b4c7efe42816436efade15c31a6410c406a6a7` |

`git --no-optional-locks diff --check` exit 0, có cảnh báo CRLF từ thay đổi có sẵn trong `AGENTS.md`. Hai file test và plan được kiểm riêng vì đang untracked. SHA256 plan sau khi thêm mục này ghi trong trả lời bàn giao.

### Phần chưa kiểm

- Chưa chạy full suite trong vòng sửa chỉ có test. Chưa chạy hai đột biến F1 với bản test cũ. Graphify chưa cập nhật trong vòng này.
- G3 review độc lập và G2 commit còn chờ. G4 thuộc M5b2.
