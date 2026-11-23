# F6 — 404/405 của `/api/*` trả JSON + `no-store` (backlog Phiên 73) Implementation Plan

> Khuôn skill `writing-plans`; không cài skill, không tạo worktree, không dispatch sub-agent. **Vai trò:** Opus điều phối, soát, stage/commit khi được duyệt; writer code = một phiên Codex; review = một phiên Codex **khác**, read-only, mỗi vòng một phiên mới. Quyền Docker/DB/PHPUnit/Git chỉ hiệu lực trong lượt được duyệt (`AGENTS.md` 6.2). TDD theo skill `tdd`.
>
> **Trạng thái:** r1 22/11/2026 — **người dùng đã duyệt plan + manifest + Q-F6-1…3 theo đề xuất (22/11/2026)**; G1 xong: branch `fix/api-error-json` @ `b3f2ec0`. Chờ writer.

**Goal:** Mọi request tới `/api` hoặc `/api/*` mà Router không khớp route (404) hoặc khớp path nhưng sai method (405) nhận **JSON** `{"ok":false,"error":"not_found"|"method_not_allowed"}` với `Content-Type: application/json; charset=utf-8`, `Cache-Control: no-store` (405 giữ header `Allow`), thay cho trang HTML hiện tại. Trang HTML (ngoài `/api`) giữ nguyên.

**Architecture:** Chỉ sửa hai handler chung trong `routes/web.php` (`setNotFoundHandler`, `setMethodNotAllowedHandler`, ~dòng 590–637): thêm nhánh `$isApiPath($path)` **đặt sau nhánh `$isAccountPath`, trước nhánh HTML**, trả `Response` (không dùng `http_response_code()`/`header()` toàn cục) dựng bởi một closure cục bộ `$apiError(int $status, string $error, array $headers = [])` (cùng khuôn `jsonError` của các controller admin: `json_encode(..., JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)`). Không sửa `Router`, `Response`, `HomeController`, `RoleMiddleware`. Không migration, không dependency.

**Tech Stack:** PHP 8.4, PHPUnit 10.5 trên verify stack `cbcancelapiverify20261030a` (start kèm `--profile mail`).

## Snapshot và phạm vi

- Branch thực thi: `fix/api-error-json` tách từ `b3f2ec0` (Opus tạo khi được duyệt — G1).
- Hiện trạng (đọc 22/11/2026):
  - `setNotFoundHandler`: account ⇒ `AccountBookingController::notFound()`; HTML GET/HEAD (không `/api/`, không `/health`) ⇒ `errors/404` layout `main`; còn lại (gồm mọi `/api/*` và method ghi) ⇒ `HomeController::notFound()` = HTML 404 không layout, status qua `http_response_code(404)`, không `Cache-Control`.
  - `setMethodNotAllowedHandler`: account ⇒ `Response::methodNotAllowed(HTML, Allow, no-store)`; còn lại ⇒ `http_response_code(405)` + `header('Allow: …')` + HTML (`errors/405`, có layout nếu HTML read, không layout nếu `/api/*`), không `Cache-Control`.
  - Guard `before` chạy **trước** Router: `/api/admin*`, `/api/staff*` path chưa map ⇒ 403 JSON của `RoleMiddleware` (không tới 404 handler); sai method + đủ quyền ⇒ guard nhường ⇒ 405 handler. `/api/holds*`, `/api/bookings*`… có hook session/CSRF riêng — method ghi thiếu CSRF bị chặn 401/403 trước Router (giữ nguyên).
- **Ngoài phạm vi:** 404/405 cho trang HTML (giữ nguyên, kể cả `HEAD /staff/checkin` ⇒ 405 HTML — nợ "HEAD chưa kiểm" Phiên 72); gom render 404/405 lặp (P3 Phiên 72); `/health`; lỗi 4xx/5xx do controller tự trả.

## Quyết định cần duyệt

| # | Câu hỏi | Đề xuất | Thay thế |
|---|---|---|---|
| Q-F6-1 | Phạm vi status | **Cả 404 và 405** cho `/api` + `/api/*` — cùng lỗi gốc (client JS nhận HTML), cùng hai handler | Chỉ 405 (đúng chữ F6) |
| Q-F6-2 | Hình dạng body | `{"ok":false,"error":"not_found"}` / `{"ok":false,"error":"method_not_allowed"}` — khớp khuôn `jsonError` + `RoleMiddleware` | Thêm `allow` vào body 405 |
| Q-F6-3 | Nhận diện API path | `$path === '/api' \|\| str_starts_with($path, '/api/')` (khớp chuỗi guard sẵn có; `/apix`, `/api-docs` không phải API) | `str_starts_with($path, '/api')` |

## Global Constraints

- Response API lỗi: status 404/405; header `Content-Type: application/json; charset=utf-8`, `Cache-Control: no-store`; 405 thêm `Allow` đúng danh sách method của route (thứ tự Router trả); body đúng Q-F6-2, không có path/method/HTML/stack.
- Không đổi hành vi: trang HTML 404/405 (layout, nội dung), nhánh `/account*`, guard `before` (401/403/CSRF trước Router), `/health`, mọi route đã khớp.
- Không dùng `http_response_code()`/`header()` toàn cục trong nhánh API mới — trả `Response` (entrypoint đã emit `Response`).
- Không đọc/ghi session, không query DB trong nhánh API mới.

## Manifest (C1 = 4 path + plan; C2 = TASKS? + HANDOFF)

| # | Path | Loại | Ghi chú |
|---|---|---|---|
| 1 | `routes/web.php` | M | `$isApiPath`, `$apiError`, nhánh API trong 2 handler |
| 2 | `tests/Integration/Routing/ApiErrorResponseTest.php` | A | Router thật (khuôn `PermissionMatrixTest::router()` / `AdminShowtimePageTest::dispatchRaw`) |
| 3 | `tests/Integration/Auth/PermissionMatrixTest.php` | M | `testRegisteredPathWrongMethodIs405ForAuthorizedUser`: case `/api/admin/*` ⇒ assert `Response` JSON 405 + `Allow` + `no-store`; case `POST /admin/movies` giữ assert HTML |
| 4 | `tests/Integration/Auth/StaffRouteGuardTest.php` | M | `testStaffWrongMethodOnStaffProbeIs405` (probe `/api/staff/…`) ⇒ JSON 405 |
| — | `docs/plans/2026-11-22-f6-api-error-json.md` | A | plan |

Test có sẵn khác đỏ vì hành vi mới ⇒ **dừng, báo Opus** danh sách file + assertion. Ngoài manifest ⇒ dừng.

## Task 1 — test đỏ → xanh (`ApiErrorResponseTest`)

- [ ] `testUnknownApiPathIsJson404` — `GET /api/nope`, `POST /api/nope` (không cookie), `GET /api` ⇒ `Response` 404, JSON `not_found`, `no-store`, không `Set-Cookie`/không session mới.
- [ ] `testWrongMethodOnApiRouteIsJson405` — route public đã đăng ký (vd `GET /api/concessions` gửi `DELETE`/`PUT` nếu không bị hook chặn; writer chọn route không qua hook session/CSRF, ghi lý do) ⇒ 405 JSON `method_not_allowed`, `Allow` = `array_keys($router->getRoutes()[$path])`, `no-store`.
- [ ] `testHtmlPathsKeepHtmlErrors` — `GET /khong-co` ⇒ HTML 404 có layout; `POST /` (hoặc route HTML sai method không bị hook chặn) ⇒ HTML 405; không đổi so với trước (assert nội dung khóa của `errors/404`, `errors/405`).
- [ ] `testApiLikePrefixIsNotApi` — `GET /apix`, `GET /api-docs` ⇒ nhánh HTML (Q-F6-3).
- [ ] `testAccountPathsUnchanged` — `/account/khong-co` vẫn qua `AccountBookingController::notFound()`.
- [ ] RED thật trên code hiện tại (dán output) ⇒ sửa `routes/web.php` ⇒ GREEN.

## Task 2 — cập nhật test cũ + đột biến

- [ ] Sửa 2 test trong manifest #3, #4 đúng như cột ghi chú; không đổi case/fixture khác trong file.
- [ ] Đột biến (preload trong bộ nhớ, không sửa file trên đĩa; hash trước = sau): (a) bỏ `Cache-Control` ⇒ đỏ; (b) bỏ `Allow` ⇒ đỏ; (c) đổi `$isApiPath` thành `str_starts_with($path, '/api')` ⇒ `testApiLikePrefixIsNotApi` đỏ.

## Verification (writer, trước bàn giao)

| # | Việc | Kỳ vọng |
|---|---|---|
| V1 | `php -l` các PHP trong manifest | 0 lỗi |
| V2 | Targeted `tests/Integration/Routing/`, `PermissionMatrixTest`, `StaffRouteGuardTest` | `OK` |
| V3 | Regression `tests/Integration/Admin/`, `Auth/`, `Account/`, `Home/`, `Hold/`, `Payment/`, `Checkin/`, `Security/LogLeakTest.php`, `tests/Unit/` | `OK` |
| V4 | Full suite **2 lượt liên tiếp** | `OK (N tests, M assertions)` (flake `Killed` / `ShowtimeControllerTest.php:313` được thêm 1 lượt, ghi rõ) |
| V5 | Baseline DB verify trước/sau = P1 | khớp |
| V6 | SHA256 host = container mọi path manifest + LF; `git diff --check`; `graphify update .` | khớp |

## Gates của Opus

| Gate | Việc | Điều kiện |
|---|---|---|
| G1 | Tạo branch `fix/api-error-json` từ `b3f2ec0` (duyệt) | HEAD = `b3f2ec0` |
| G3 | Review độc lập (phiên Codex mới, read-only) | PASS |
| G4 | Smoke `curl` trên stack dev (chỉ đọc): `GET /api/nope`, `DELETE /api/concessions` (hoặc route Task 1 chọn), `GET /khong-co`, `GET /apix` ⇒ status/header/body đúng; log `app` không lỗi PHP | Opus kiểm, không cần người dùng thao tác trình duyệt |
| G2 | C1 `fix(router): return JSON 404/405 with no-store for API paths` (5 path, stage từng path); C2 `HANDOFF.md` (đóng backlog F6) | blob staged = working tree; `git diff --cached --check` sạch |

## Rủi ro

- JS client hiện có có thể đang đọc 404/405 HTML của `/api/*`? — writer grep `public/assets/js/` xử lý `status === 404/405`; nếu có nhánh parse HTML ⇒ dừng, báo Opus.
- Hook trước Router chặn nhiều route API sai method bằng 401/403 (CSRF) — đúng thiết kế, không phải lỗi; test 405 phải chọn route không bị hook chặn.

## Self-review

- Spec coverage: backlog F6 (405 thiếu `no-store`, API trả HTML) — Task 1–2; mở rộng 404 theo Q-F6-1.
- Không placeholder ngoài lựa chọn route test (writer ghi lý do).

## Bàn giao F6 — writer Codex

### Snapshot và phạm vi

- Branch `fix/api-error-json`, HEAD `b3f2ec00aeed7b715963f61bc13b707f544ff9b7`, index trống tại preflight.
- SHA-256 plan đầu lượt `73231c0af51fe1b3e8f9f225486d54ff5f9760d33b379aaf9efce6b7ca149db3`. Hash đầu lượt của `routes/web.php` là `a42c891a3bc6537697b24dd1eec99ff1431b5cfdfd4f47dcbe827e55bc7afc54`, của `PermissionMatrixTest.php` là `f7d0db5155b1f6b28dec1db0c9741e90e73d514639bd03bada9799bb0787e5e0`, của `StaffRouteGuardTest.php` là `3de1b1be04241bfd9ff7ea479a9b455b2d044212277f797eb8b53e23f6c6e2fe`. `ApiErrorResponseTest.php` chưa tồn tại.
- Status đầu lượt có `AGENTS.md` và `docs/ai-tooling.md` modified, cùng `.agents/skills/run-tests/`, `.claude/`, năm plan cũ, plan F6 và ba script untracked. Diff F6 giới hạn trong bốn file PHP của manifest và mục bàn giao nối cuối plan.
- `docker compose -f compose.verify.yaml -p cbcancelapiverify20261030a --profile mail ps` exit 0. `app` Up, `db` và `mailpit` Up/healthy. Runtime PHP 8.4.13 và PHPUnit 10.5.67. PHPUnit dùng `--colors=never --do-not-cache-result --display-skipped --display-warnings --display-deprecations --display-incomplete` với UUID verify ghim từ hồ sơ.
- `rg -n -i '404|405' public/assets/js` thấy bảy nhánh 404 trong `admin-movies.js` (1), `admin-rooms.js` (2), `admin-showtimes.js` (1), `booking-view.js` (1) và `checkout.js` (2). Các nhánh xử lý status. Các client đọc phản hồi API bằng JSON, không thấy nhánh 404/405 phụ thuộc HTML.
- Ca 405 dùng `DELETE /api/concessions`. Path công khai chỉ đăng ký GET. DELETE đi qua nhánh mặc định của before-hook và đến Router mà không cần cookie hay CSRF.

### RED/GREEN

`vendor/bin/phpunit … tests/Integration/Routing/` trên stack verify. RED chạy trước khi sửa `routes/web.php`, exit 1. GREEN exit 0.

| Ca | RED | GREEN |
|---|---|---|
| `testUnknownApiPathIsJson404` GET `/api/nope` | FAIL, nhận string | PASS |
| `testUnknownApiPathIsJson404` POST `/api/nope` | FAIL, nhận string | PASS |
| `testUnknownApiPathIsJson404` GET `/api` | FAIL, nhận string | PASS |
| `testWrongMethodOnApiRouteIsJson405` | FAIL, nhận string | PASS |
| `testHtmlPathsKeepHtmlErrors` | PASS | PASS |
| `testApiLikePrefixIsNotApi` | PASS | PASS |
| `testAccountPathsUnchanged` | PASS | PASS |

```text
Failed asserting that a string is an instance of class App\Core\Response.
FAILURES!
Tests: 7, Assertions: 97, Failures: 4.

OK (7 tests, 117 assertions)
```

Hai test Auth trong manifest chuyển assertion API sang `Response` JSON, status 405, `no-store` và `Allow`. Case HTML `POST /admin/movies` giữ assertion chuỗi và status. Case staff kiểm thứ tự `GET, POST`.

### Đột biến trong bộ nhớ

Nạp bản sao route và test vào PHP qua stdin, giữ đường dẫn thật của hai file để resolve config. Gọi trực tiếp các method test đang dùng assertion PHPUnit. Lượt đầu harness exit 255 vì kiểm tra thông báo của ca (c) bằng chuỗi thiếu phần mô tả object. Lượt chỉnh matcher chạy lại cả ba đột biến, exit 0 với `F6_MUTATIONS_OK`. Mỗi ca thất bại ở assertion dự kiến.

```text
a testUnknownApiPathIsJson404 EXPECTED FAILURE: Failed asserting that null is identical to 'no-store'.
a testWrongMethodOnApiRouteIsJson405 EXPECTED FAILURE: Failed asserting that null is identical to 'no-store'.
b testWrongMethodOnApiRouteIsJson405 EXPECTED FAILURE: Failed asserting that null is identical to 'GET'.
c testApiLikePrefixIsNotApi EXPECTED FAILURE: /apix
```

Ca (c) nhận `App\Core\Response` JSON 404 khi assertion yêu cầu chuỗi HTML. Hash file thật trước và sau bằng nhau, `routes/web.php` là `3cf8c73499e1b18b65f33d28fea691401f9b4a60fc240821bca49c3cba0eb9bb` và `ApiErrorResponseTest.php` là `7c8cc145ddfc19f02ab2ec2af4c83692d6d7d3b800e71407bb4a272a2c87481d`.

### Xác minh V1–V6

| Gate | Kết quả trên stack verify |
|---|---|
| V1 | `php -l` exit 0 trên cả bốn file PHP. |
| V2 Routing | Exit 0. `OK (7 tests, 117 assertions)`. |
| V2 PermissionMatrix | Exit 0. `OK (19 tests, 590 assertions)`. |
| V2 StaffRouteGuard | Exit 0. `OK (16 tests, 312 assertions)`. |
| V3 | `tests/Integration/{Admin,Auth,Account,Home,Hold,Payment,Checkin}/`, `tests/Integration/Security/LogLeakTest.php`, `tests/Unit/`. Exit 0. `OK (1723 tests, 26477 assertions)`. |
| V4 lượt 1 | Exit 0. `OK (2287 tests, 35076 assertions)`. |
| V4 lượt 2 | Exit 0. `OK (2287 tests, 35076 assertions)`. |
| V5 | Exit 0. `V5_MATCH_P1`, danh tính DB và bảy số đếm đều khớp. |
| V6 | SHA-256 host và container khớp 4/4 trước và sau V4. Cả bốn file dùng LF và kết thúc bằng LF. `git diff --check` exit 0, có cảnh báo CRLF hiện hữu ở `AGENTS.md`. `graphify update .` exit 0, trích lại AST đúng 4 file. |

```text
V4_RUN=1
Time: 10:13.164, Memory: 88.00 MB
OK (2287 tests, 35076 assertions)
V4_RUN_EXIT=0
V4_RUN=2
Time: 09:57.616, Memory: 88.00 MB
OK (2287 tests, 35076 assertions)
V4_RUN_EXIT=0
V4_CONSECUTIVE_PASS=2
```

Cả hai lượt full suite trả `OK` sạch, không có skip, warning, deprecation hoặc incomplete. Không cần lượt chạy bổ sung.

P1 và V5 chạy cùng script PHP qua stdin, dùng transaction chỉ đọc và xác minh env, database, user, version và UUID trước khi đếm. Cả hai lần exit 0 với cùng output.

```text
cinema_booking_test / cinema_app@% / 8.4.11 / ac980b57-d44b-11f1-bed6-eea7761b6d84
bookings=2
tickets=0
outbox_messages=0
booking_access_tokens=0
payment_transactions=0
audit_logs=0
user_sessions=16
VERIFY_BASELINE_OK
```

SHA-256 cuối lượt, cả bốn dòng có `HOST=CONTAINER LF`.

```text
3cf8c73499e1b18b65f33d28fea691401f9b4a60fc240821bca49c3cba0eb9bb  routes/web.php  HOST=CONTAINER LF
7c8cc145ddfc19f02ab2ec2af4c83692d6d7d3b800e71407bb4a272a2c87481d  tests/Integration/Routing/ApiErrorResponseTest.php  HOST=CONTAINER LF
86b586b8429b3611a598edc178a0d5220b9a44bab6bfe95bbe0180b9f9ec44b0  tests/Integration/Auth/PermissionMatrixTest.php  HOST=CONTAINER LF
a268312d26610aec222e39704145ff859cadf3fd8363f54c3ef79e270c985140  tests/Integration/Auth/StaffRouteGuardTest.php  HOST=CONTAINER LF
```

### Trạng thái bàn giao

Phần triển khai và xác minh của writer đã hoàn tất. Hash plan thay đổi do nối mục bàn giao này. Dữ liệu của plan trước mục bàn giao được đối chiếu theo hash đầu lượt. Các skill đã dùng gồm `tdd`, `run-tests`, `verification-before-completion` và `graphify`. Harness thực thi là PHPUnit trên verify và assertion PHPUnit qua PHP stdin cho ba đột biến. G3 review độc lập, G4 smoke stack dev, G2 stage/commit và đóng batch thuộc lượt tiếp theo của điều phối.
