# Kiến trúc web app bán vé xem phim — phân tích trước triển khai

Ngày phân tích và rà soát: 16/10/2026. Bản r2. Trạng thái: **đã đọc source, chỉ thiết kế; chưa lập trình ứng dụng**.

> **Cập nhật 04/11/2026 (M0, roadmap `docs/plans/2026-11-04-full-project-completion-roadmap.md` commit `b1ba07d`):** mục 9 — D1, D3, D4 **đã chốt** (D2 đã chốt 03/11/2026); D4 đổi phần UI: **không** thích nghi Lumière, giữ Bootstrap 5 + CSS/component riêng (Q5). Mục 4 ghi quy ước route thực tế. Các câu "chưa lập trình" ở mục 1–8 là trạng thái tại thời điểm phân tích 16/10/2026; trạng thái code hiện hành ở `TASKS.md`/`HANDOFF.md`.

> **Cập nhật 29/11/2026 (P11):** code MVC tự viết đã gỡ, ứng dụng chạy hoàn toàn trên Laravel. Cây thư mục ở mục 3 và câu về `Router` exact-match ở mục 4 là bản thiết kế cũ; cấu trúc hiện hành ở `AGENTS.md` mục 2. Quy ước route vẫn giữ: mã/ID đi trong query hoặc body, không dùng path param; request không khớp route do `UnmatchedController` trả lời.

> **Cập nhật 23/11/2026 (Q19, plan `docs/plans/2026-11-23-laravel-full-migration-roadmap.md`):** ứng dụng chuyển sang **Laravel đầy đủ**, làm ngay (M3–M9 đóng băng tới P11). Sơ đồ mục 3 đổi như sau: "Router + Middleware" là router và middleware Laravel (Auth, CSRF, `can:`, `throttle`); "MVC Controllers" là controller Laravel + FormRequest; "Application Services" giữ tên service; "Repositories: PDO" thành **Eloquent** (khóa bằng `lockForUpdate()`/`sharedLock()` trong `DB::transaction`); worker/scheduler là `queue:work` (queue `database`, thay outbox) và `schedule:work`. Schema không đổi, chỉ thêm bảng framework. Mọi câu "không framework"/"PDO" trong tài liệu này là trạng thái trước Q19.

## 1. Phạm vi và nguồn bằng chứng

Ba repo đã được clone chỉ để đọc. Cinema_Booking_System được đặt tại references/lumiere-cinema vì frontend có tên Lumière Cinema, được xác nhận trong frontend/index.html và README; không phải một repo thứ tư. main-project chưa có source ứng dụng do người dùng cung cấp; vì vậy đây là thiết kế mới, chưa phải kết luận về khả năng tương thích với một codebase PHP đang tồn tại.

| Thư mục | Repo | Branch | Commit được phân tích |
| --- | --- | --- | --- |
| references/vicinema | annghdev/vicinema | dev | 5b29008362507399eaa9873377a2790779008ce3 |
| references/lumiere-cinema | Nurek54/Cinema_Booking_System | main | f59f5eba2772db145b78626361909fc14b3d9d4a |
| references/popcorn-palace | louis-va/popcorn-palace | main | 692928b5ccdddf4f098ee8b2c89496b161573a47 |

Đã kiểm tra cây file, manifest, schema/model, endpoint, handler/service, UI và các test liên quan tới nghiệp vụ trọng yếu. Đây là review tĩnh có truy vết, không tuyên bố đã đọc từng dòng của dependency hoặc đã kiểm thử toàn bộ sản phẩm. Không chạy các ứng dụng tham khảo, không cài dependency, không gọi thanh toán thật, không gửi email. Không có kết quả pentest hay dependency audit/CVE scan. Sự hiện diện của test không đồng nghĩa test đã chạy đạt.

Các mã [V01], [L01], [P01]… trỏ tới file ở commit cố định, được liệt kê đầy đủ trong feature-mapping.md. Chi tiết bảng, trạng thái và giao dịch nằm trong database-design.md; thứ tự triển khai nằm trong integration-plan.md. Không có DDL, migration, Dockerfile hay mã ứng dụng được tạo ở bước này.

## 2. Cấu trúc và mức độ hoàn thiện thực tế

Quy ước: SRC = đã đối chiếu implementation tĩnh; TEST-SRC = thấy ca test nhưng chưa chạy; CLAIM = chỉ README/comment nêu ý định; RUN = có kết quả chạy kiểm chứng (hiện chưa có). “Có triển khai” chỉ là SRC, không có nghĩa đã chạy đúng. Bảng phân biệt lời mô tả và bằng chứng nằm ở mục 2a của feature-mapping.md; tính năng NEW là thiết kế của dự án PHP, không phải năng lực đã có trong repo.

### ViCinema

Cấu trúc: Domain chứa entity/rule; Application chứa command/query/event handler; Infrastructure chứa EF/PostgreSQL, Redis, Identity, MoMo/VNPay/Brevo; WebServer chứa API, SignalR và admin Razor MVC; WebApp là frontend React/TypeScript. Có Docker/Aspire và bộ test .NET. Không có PHP/MySQL để đưa nguyên vào sản phẩm cuối. [V01] [V02] [V03] [V04]

| Module | Mức độ | Nhận xét từ source |
| --- | --- | --- |
| Rạp, phòng, phim, suất chiếu | Có triển khai rộng | Controller, API, domain scheduling; có quy tắc thời lượng/chiếm phòng. Việc chuyển sang MySQL phải bổ sung khóa hàng phòng khi xếp lịch đồng thời. [V18] [V19] |
| Sơ đồ và quy tắc ghế | Có triển khai rộng | Tọa độ/loại ghế, sweet box, rule ghế lẻ, tối đa vé/hàng; không cần mang toàn bộ rule vào MVP. [V20] [V30] |
| Giữ ghế, hết hạn | Có triển khai + test liên quan | Redis gate, PostgreSQL advisory transaction lock, version xmin, timeout và recovery. Không tương thích MySQL; có điểm cần sửa trong timeout handler. [V05] [V06] [V07] [V08] [V09] [V22] |
| Đặt vé, giá, đồ ăn | Có triển khai | Aggregate booking, giá phía server, coupon/promotion/loyalty; gateway được gọi trong luồng trước commit, cần thiết kế lại biên giao dịch. [V10] [V11] [V23] |
| MoMo/VNPay | Có adapter, IPN, return và retry | Có chữ ký và kiểm tra amount tại IPN; không coi là production-ready do fake gateway, đường xác minh khác nhau và lỗi xử lý chữ ký. [V12] [V15] [V31] [V33] [V40] |
| Admin và tài khoản | Có triển khai rộng | Razor, permission policy, Identity, refresh/external login; không phải mọi endpoint nghiệp vụ đều được bảo vệ tương đương. [V17] [V24] [V25] |
| Hoàn tiền | CLAIM, chưa tìm thấy luồng hoàn tiền end-to-end | Comment BookingCancelled/ShowTimeCancelled nhắc refund, nhưng payment interface chỉ có Create/Confirm, không thấy refund adapter/ledger/handler. Hủy booking không phải hoàn tiền. [V46] [V47] [V48] |
| Email, QR, realtime | Có triển khai | Email handler + Brevo/log sender; SignalR phát trạng thái. Có nhánh nuốt lỗi email, cần outbox riêng. [V26] [V27] |
| Tests | Có source test | Có unit/integration/API và ca race giữ ghế; chưa chạy trong phiên này. [V22] [V28] |

### Lumière Cinema

Cấu trúc: frontend/index.html, một app.js và styles.css; backend Java controller → service → repository; dữ liệu JSON, room trong bộ nhớ. frontend dùng Vite để phục vụ tài nguyên, không phải React. MIT có tên tác giả. [L01] [L02] [L03] [L04] [L12]

- Giao diện có hero, lưới phim, chi tiết/suất chiếu, sơ đồ ghế, tóm tắt chọn ghế, xác nhận và admin. CSS có biến màu, font, responsive. Đây là nền tham khảo UI thuận lợi nhất với HTML/CSS/JS. [L01] [L02] [L03]
- Có validation ghế rỗng, phạm vi, trùng trong request và ghế đã đặt; có kiểm tra suất chiếu chồng lấn, thời lượng phim + 15 phút. Tuy nhiên kiểm tra rồi ghi không được bao bởi transaction/critical section xuyên suốt. [L05] [L06] [L07]
- “Live seat map” ở đây là tải availability khi mở trang chọn ghế; chưa thấy polling/WebSocket trong app.js. Không có TTL giữ ghế, thanh toán, email hay tài khoản khách hàng trong source đã đọc. [L02] [L05]
- Admin login dùng biến JavaScript adminLogged và hash cố định ngay trên browser; API Java không có lớp bảo vệ tương ứng. JSON temp file + move không cung cấp bảo đảm chống trùng ghế khi nhiều request. [L02] [L07] [L08] [L09] [L10]
- Không tìm thấy bộ test tự động của ứng dụng. Repo còn commit node_modules bên backend; không mang thư mục đó sang dự án chính.

### Popcorn Palace

Cấu trúc: client React/TypeScript/Tailwind; server Express/TypeScript/Mongoose. Có auth, screening, booking, Stripe, Resend và TMDB; Docker chỉ bao server Node, không phải hệ PHP/MySQL hoàn chỉnh. Không tìm thấy LICENSE/COPYING hoặc khai báo giấy phép cấp dự án trong manifest được đọc. [P01] [P02] [P03] [P12]

- TMDB: lấy movie detail, credits, videos, map poster/backdrop/trailer vào screening. Có implementation thật; locale fr-FR, chưa thấy timeout/cache/retry; metadata phim bị nhúng lặp vào từng screening. [P04] [P05]
- Booking: chọn loại vé/ghế, tạo booking chưa thanh toán, dùng mốc created_dt + 15 phút khi truy vấn availability. Đây là lọc theo thời gian, không phải khóa DB nguyên tử. [P06] [P07] [P08]
- Stripe: dùng price ID cấu hình server theo loại vé, quantity từ booking. Vì vậy không kết luận price phía client trực tiếp quyết định số tiền Stripe; vấn đề thật là giá lưu bị tin cậy và chưa đối chiếu quantity/loại vé với số ghế. [P06] [P09]
- Xác nhận: frontend gọi endpoint status, server truy vấn Stripe và cập nhật payment_status, sau đó gọi email. Chưa thấy webhook, revalidation ghế sau hết hạn hay outbox; khách không quay về trang có thể làm xác nhận chậm/mất. [P06] [P09] [P10]
- Admin: có isAdmin bảo vệ API thêm screening; chưa thấy admin UI đầy đủ tương đương ViCinema. Không thấy bộ test tự động ứng dụng. [P14] [P15]

## 3. Quyết định kiến trúc

**Chọn một ứng dụng PHP MVC dạng modular monolith, một MySQL thống nhất.** Không chạy .NET/Java/Express làm backend phụ; không nhúng React hay MongoDB; không dùng API của các repo như một dịch vụ bắt buộc. Các repo chỉ là tài liệu tham khảo.

| Thành phần | Đề xuất | Vai trò |
| --- | --- | --- |
| PHP | PHP 8.4, bản vá được pin khi triển khai | MVC và PHP CLI; Composer PSR-4, PDO MySQL; không tự viết mật mã/mailer |
| Database | MySQL 8.4/InnoDB, utf8mb4 | Danh mục, tồn ghế, giữ chỗ, booking, payment, outbox |
| Frontend | HTML từ PHP view, CSS, JS ES modules, jQuery đầy đủ có AJAX | SEO trang phim; AJAX cho ghế, checkout, admin; không cần build React/Vite |
| HTTP | Apache 2.4 + mod_php, cùng origin | Chỉ `public/` làm document root; `mod_rewrite` + `mod_headers` bật sẵn; HTTPS ở môi trường triển khai (TLS terminate ở reverse proxy hoặc trực tiếp trên Apache ở production) |
| Nền | PHP CLI worker + scheduler, dùng chung image `app` nhưng chạy PHP CLI | Hết hạn hold, email outbox, đối soát payment |
| Dev | Docker Compose; Mailpit chỉ profile dev | `app` (Apache + mod_php), `db`, sau này thêm `worker`/`scheduler`/`mailpit` (chỉ dev); volume DB, healthcheck |
| Tích hợp ngoài | TMDB; MoMo/VNPay; SMTP/provider mail | Qua interface riêng, secret chỉ phía server |

PHP 8.4 được chọn theo nhánh còn được hỗ trợ tại thời điểm tra cứu; phải kiểm tra bản vá khi đóng image, không gắn nhãn “latest”. Tham khảo [PHP Supported Versions](https://www.php.net/supported-versions.php).

PHP/MySQL/HTML/CSS/JavaScript/jQuery/AJAX là stack ứng dụng; Docker Compose đóng gói Apache (mod_php), MySQL và tiến trình PHP CLI. Composer và thư liệu PHP phục vụ mail/QR/HTTP được phép; AJAX là cách gọi HTTP, không phải backend riêng. Mailpit chỉ là công cụ dev. Không chạy Java, .NET, React, Express, MongoDB, Redis, Node/Vite hay dịch vụ các repo cũ trong sản phẩm. TMDB/MoMo/VNPay/SMTP là API ngoài, không thay backend PHP.

Không cần Redis để chứng minh tính đúng ở MVP. Polling 3–5 giây là lựa chọn hiển thị; MySQL transaction mới quyết định ai giữ được ghế. Có thể thêm SSE sau; không dùng SignalR trong sản phẩm PHP.

~~~mermaid
flowchart TD
    U["Trình duyệt: HTML / jQuery"] --> H["Router + Middleware"]
    H --> C["MVC Controllers"]
    C --> S["Application Services"]
    W["PHP Worker / Scheduler"] --> S
    S --> R["Repositories: PDO"]
    R --> D[("MySQL InnoDB")]
    S --> A["Payment / TMDB / Mail adapters"]
~~~

### Ranh giới MVC và module

| Module | Trách nhiệm và dữ liệu sở hữu |
| --- | --- |
| Identity | Session store PDO/MySQL, login/logout, RBAC; cùng session dùng cho khách vãng lai; không phụ thuộc file session riêng từng container |
| Catalog | Phim, thể loại, import TMDB có preview; không tự mở bán từ TMDB |
| Cinema & Scheduling | Rạp/phòng/ghế, bố cục, lịch và khoảng chiếm phòng |
| Availability & Holds | Một bản ghi ghế/suất, giữ nhiều ghế nguyên tử, expiry và quyền sở hữu |
| Booking & Pricing | Giá chuẩn phía server, snapshot vé/đồ ăn; tạo đơn từ hold |
| Payments | Attempt, capture, chữ ký, IPN, query đối soát; tách khỏi trạng thái booking |
| Refunds | Sổ hoàn tiền theo từng payment, kiểm trần tiền, admin duyệt và bằng chứng đã hoàn; không tự giải phóng vé/ghế |
| Fulfillment | Phát bản ghi vé và outbox trong transaction xác nhận; tạo/gửi email sau commit |
| Admin & Audit | Permission, quản trị danh mục/lịch, nhật ký; staff check-in |

Controller chỉ đọc request, xác thực/authorize, gọi service, trả HTML/JSON. Service sở hữu transaction và invariant. Repository chỉ truy xuất/khóa dữ liệu; không commit riêng. View không truy vấn DB hay tính tổng giá. Adapter không thay đổi trạng thái booking trực tiếp. Worker gọi lại cùng service, tránh một bộ nghiệp vụ riêng cho cron.

Cấu trúc **dự kiến** của bản thiết kế đầu (trước khi chuyển Laravel); cấu trúc hiện hành ở `AGENTS.md` mục 2. Adapter thanh toán nằm ở `app/Services/Payment/` (`FakeGateway`, `VnpayGateway` cùng `VnpayQueryDr`), không ở `app/Infrastructure/Payments/`. Đối soát (M3b): `cinema:reconcile-payments` claim lượt đến hạn của cổng đang bật, hỏi cổng ngoài transaction rồi áp kết quả qua cùng pipeline với IPN. Lease chỉ được query đang giữ nó hoặc thời hạn 60 giây nhả; còn lease thì lượt ở `pending` đối soát và đơn chưa mở lượt mới. Review chưa `resolved` chặn thu tiếp; `cinema:resolve-payment-review` đóng review khi cổng không thu tiền. Chi tiết và giới hạn: `docs/plans/2026-11-29-m3b-vnpay-querydr-reconcile.md`. payOS (M4): `PayosGateway` cùng `PayosSignature`, `PayosPaymentStatus`; `merchant_ref` là `orderCode` số do cổng sinh (`GeneratesMerchantRef`); webhook và tra cứu đi chung pipeline, mã giao dịch là `reference` của ngân hàng; không có sandbox nên có trần số tiền mỗi lượt. Chi tiết và giới hạn: `docs/plans/2026-11-29-m4ab-payos.md`. M7b: `RefundLedger` (sổ hoàn tiền thủ công), `ManualReconciliation` và trang `/admin/payments`; đối soát xin payOS hủy link còn chờ của đơn đã đóng (`CancelsPaymentLink`), trạng thái chỉ đổi qua query. M7a, M7c, M7d: service trong `app/Services/Admin/` cho đơn, dashboard, giá vé, bắp nước, audit và mail lỗi; gửi lại mail đưa đúng payload cũ từ `failed_jobs` về `jobs` trong một transaction. Chi tiết: `docs/plans/2026-11-30-m7-admin-ops-refunds.md`.

~~~text
main-project/
  public/index.php, assets/css/, assets/js/, assets/vendor/jquery/
  app/Core/                  Router, Request, Response, Database, View
  app/Http/Controllers/      Web/, Api/, Admin/
  app/Http/Middleware/       Session, CSRF, Auth, Permission, RateLimit
  app/Services/              Catalog, Hold, Booking, Pricing, Payment, Ticket
  app/Repositories/          PDO implementations
  app/Domain/                Value objects, states, validation rules
  app/Contracts/             PaymentGateway (create/verify/query), RefundRecorder (manual), Mailer, MovieMetadataProvider
  app/Infrastructure/        Payments/Momo, Payments/Vnpay, Tmdb, Mail
  app/Views/                 layouts, movies, seats, checkout, account, admin
  app/Jobs/                  Outbox handlers, expiry, reconciliation
  config/, routes/, database/migrations/, database/seeds/
  bin/, tests/Unit/, tests/Integration/, tests/Http/, docker/
~~~

## 4. Luồng và hợp đồng API đề xuất

Luồng khách: phim → rạp/ngày/suất → chọn ghế → giữ ghế thành công → thông tin khách/đồ ăn → đơn chờ thanh toán → cổng thanh toán → kết quả từ DB → vé/email. Mặc định hold 5 phút, cửa sổ thanh toán tối đa 10 phút và trần 15 phút từ lúc tạo hold, đều là cấu hình đề xuất. expires_at không vượt sales_close_at; chỉ nhận thao tác khi DB now < expires_at và < sales_close_at. Tại ranh bằng hạn coi là hết hạn. Retry không tự tăng hạn. Thời gian server và DB quyết định; countdown không cấp quyền giữ ghế.

| API dự kiến | Quyền | Hợp đồng chính |
| --- | --- | --- |
| GET /api/movies; /api/showtimes | Public | Filter/pagination allowlist, chỉ dữ liệu đã công bố |
| GET /api/showtimes/{id}/seats | Public/session | Tọa độ, loại, giá, available/held_by_me/held/pending/sold/blocked; server_now, expires_at nếu của mình; không lộ owner/session người khác |
| POST /api/holds | Guest session hoặc user + CSRF | showtime_id, tập seat_id, idempotency key; không nhận owner/giá từ client |
| PUT /api/holds/{code} | Chủ hold active + CSRF | Thay toàn bộ tập ghế trong một transaction; giữ ghế cũ nếu ghế mới không lấy được; không gia hạn |
| DELETE /api/holds/{id} | Chủ hold + CSRF | Chỉ hủy active của mình; pending payment không giải phóng bằng endpoint này |
| POST /api/bookings | Chủ hold + CSRF | hold_id, thông tin liên hệ, concession IDs/qty; service định giá và tạo snapshot |
| POST /api/bookings/{code}/payments | Chủ đơn + CSRF | provider allowlist, idempotency key; server tự dựng return/IPN URL và IP tin cậy |
| GET /api/bookings/{code}; /payment-status | Chủ đơn, token view hợp lệ hoặc staff có quyền | Mã đơn không đủ để truy cập; no-store; không side effect |
| POST /api/payments/momo/ipn | Chữ ký provider, không dùng cookie/CSRF | Payload đúng schema, merchant/ref/amount, dedupe rồi commit |
| POST /api/payments/payos/webhook | Chữ ký HMAC-SHA256 trên `data`, không dùng cookie/CSRF | Chữ ký trước khi đọc field; lượt theo `orderCode`; không tìm thấy vẫn trả 200; không lưu thông tin người chuyển |
| GET /api/payments/vnpay/ipn | Chữ ký provider, không dùng cookie/CSRF | Canonical query đúng chuẩn, cùng PaymentService |
| GET /payments/{provider}/return | Public nhưng response tối thiểu | Hiển thị/chuyển đến trang trạng thái; không tự xác nhận chỉ vì query success |
| GET /api/admin/payments; /detail | `payments.review` | Lượt cần xử lý, chi tiết kèm thao tác được phép; `no-store`; không trả URL thanh toán, khóa, payload cổng |
| POST /api/admin/payments/requeue, /dismiss; /api/admin/payment-reviews/investigate, /resolve | `payments.review` + CSRF | Đối soát tay; web không gọi cổng; đóng review kèm thông báo mới nhất đã xem |
| POST /api/admin/refunds/request; /approve, /cancel | `refunds.request`; `refunds.approve` + CSRF | Tạo, duyệt, hủy yêu cầu hoàn bù trừ; không chuyển tiền tự động; gửi kèm `version` |
| POST /api/admin/payments/record-capture; /api/admin/refunds/mark-processing, /record-result, /record-external | `refunds.record` + CSRF | Ghi sổ khoản thu và hoàn đã làm ngoài hệ thống, có mã và chứng từ; không xác nhận đơn, không phát vé |
| GET /api/admin/dashboard; /bookings; /bookings/detail | `bookings.view` | Số liệu theo rạp và ngày giờ rạp; đơn khớp chính xác mã hoặc email; `no-store`; không token, QR, URL thanh toán |
| GET, POST /api/admin/price-rules; /concessions; POST …/price-rules/deactivate, …/concessions/update | `catalog.manage` + CSRF cho POST | Giá vé chỉ tạo và ngừng, chống chồng lấn; bắp nước sửa kèm `expected_updated_at` |
| GET /api/admin/audit-logs | `audit.view` | Chỉ đọc, không trả IP |
| GET /api/admin/failed-mails; POST /api/admin/failed-mails/retry | `outbox.resend` + CSRF cho POST | Không trả payload; chỉ đưa lại job mail đọc được, giữ token cũ |
| /api/admin/* | Admin/permission + CSRF cho mutation | CRUD có validation; lịch và sơ đồ bị giới hạn khi đã mở bán |
| POST /api/staff/checkins | Staff có quyền + CSRF | QR token hợp lệ, chỉ một check-in/vé, audit |

**Quy ước route thực tế (chốt 04/11/2026, roadmap mục 2.3 điểm 8):** bảng trên là hợp đồng nghiệp vụ; đường dẫn REST có path param (`{id}`, `{code}`) là minh họa. Code giữ Router **exact-match** hiện có (`app/Core/Router.php`): khớp theo (method, path) chính xác, **không có path param**; hiện có `get()`, `post()`, `put()`, `delete()` và **chưa có** `patch()`.

Riêng cho API mới, roadmap **chủ động chọn** quy ước: mã/ID đi trong query (`GET …?code=`) hoặc body JSON của `POST` có hậu tố hành động — ví dụ `POST /api/holds/replace`, `POST /api/holds/release` (đã có), `POST /api/bookings/cancel`, `POST /api/bookings/pay`, `POST /api/admin/refunds/approve` (dự kiến). Lý do là thống nhất với các route đang chạy và vì Router không có path param — **không phải** vì Router thiếu `PUT`/`DELETE`. Quyền, CSRF, idempotency và mã lỗi giữ nguyên như bảng. Không đổi Router chỉ để khớp ký hiệu REST.

JSON thống nhất: data hoặc error gồm code/message/fields; request_id dùng truy vết. HTTP 201 tạo mới, 200 replay hợp lệ, 202 gateway chưa rõ kết quả, 401 chưa login, 403 không quyền, 404 không thấy/không được đọc, 409 xung đột ghế/trạng thái/idempotency payload, 422 lỗi input, 429 giới hạn. Chi tiết giá chỉ do server trả; không dùng lỗi kết nối như availability rỗng rồi coi hết ghế.

## 5. Invariant bắt buộc

1. Mỗi ghế của một suất chỉ có một hàng tồn kho và một chủ giữ/đơn hiện hành. Giữ nhiều ghế phải all-or-nothing.
2. Lock theo thứ tự nhất quán trong database-design.md. Không dùng SELECT kiểm tra rồi INSERT không khóa như hai repo nhỏ.
3. Giá/tổng tiền bằng số nguyên VND; tính từ dữ liệu server. VNPay đổi đơn vị tại adapter; không nhân 100 trong domain.
4. Booking có nhiều payment attempt nhưng tối đa một attempt đang tạo/chưa rõ/chờ. Callback luôn ràng buộc provider của bản ghi, merchant_ref, amount, merchant và currency tương ứng.
5. Sai chữ ký không được đổi attempt thành failed. Thanh toán thật đến muộn/đến hai lần phải ghi nhận tiền và đưa đối soát, không chiếm ghế đã cấp người khác.
6. Booking chỉ có pending_payment/confirmed/expired/cancelled; payment_review là hàng xử lý tài chính, không là booking status. Chuyển booking confirmed, ghế sold, vé và outbox nằm cùng transaction. Gửi email sau commit; mail lỗi không rollback vé.
7. Không gọi HTTP provider trong transaction đang giữ khóa ghế. Ghi attempt trước, gọi gateway sau; timeout là unknown, không đồng nghĩa failed.
8. Mọi đọc/sửa đơn, hủy và check-in đều kiểm tra quyền phía server. Session/lock owner không nhận từ JSON tùy ý.
9. Khoảng chiếm phòng là [starts_at, occupied_until); khóa hàng room để tránh hai admin đồng thời tạo lịch chồng nhau.
10. MVP đề xuất không cho hủy/đổi vé đã phát hoặc hủy suất có vé paid; hoàn tiền bù trừ late/duplicate/amount mismatch phải được theo dõi ở refunds và có xác nhận đã hoàn. Số refund đang xử lý + đã hoàn không vượt captured_amount_vnd; refund không đổi succeeded thành failed và không giải phóng ghế của booking thắng.

## 6. Giấy phép và quyết định tái sử dụng

| Repo | Bằng chứng | Quyết định |
| --- | --- | --- |
| ViCinema | LICENSE.txt có nội dung MIT nhưng copyright còn [year] [fullname]. [V29] | Tham khảo nghiệp vụ. Không coi placeholder là bằng chứng giấy phép vô hiệu; giữ nguyên notice và làm rõ tác giả trước khi dùng phần đáng kể. C#/.NET/React/SQL PostgreSQL đều viết lại. |
| Lumière | LICENSE MIT, Copyright 2026 Nurek54. [L12] | Có thể thích nghi HTML/CSS/vanilla JS có chọn lọc với notice MIT. Chuyển view PHP, API, session, sơ đồ ghế, ngôn ngữ; không mang Java hay demo login. **Quyết định 04/11/2026 (Q5/D4): không sao chép/thích nghi file nào của Lumière; chỉ học bố cục.** |
| Popcorn Palace | Không có license cấp dự án trong tracked files, README/manifest đã kiểm tra. [P01] [P02] | Không sao chép, dịch từng dòng hay mang template/asset/React/TS vào sản phẩm. Chỉ hiểu yêu cầu chức năng; tự triển khai từ docs TMDB/payment/mail. Nếu sau này có giấy phép rõ ràng mới đánh giá lại; không cần chờ cấp phép để tự triển khai từ API docs, không tự liên hệ tác giả. |

Repo public không tự động cho phép tái phân phối hoặc tạo bản phái sinh; xem [GitHub licensing](https://docs.github.com/en/repositories/managing-your-repositorys-settings-and-features/customizing-your-repository/licensing-a-repository). Asset phim, logo, ảnh, font và thư viện bên thứ ba có quyền riêng, không mặc định được bao trùm bởi MIT của repo. Không lấy nguyên poster, tên thương hiệu, key, tài khoản mẫu hay bundled node_modules.

TMDB cung cấp metadata/ảnh; không cung cấp tồn ghế/lịch rạp chính thức. Theo [TMDB FAQ](https://developer.themoviedb.org/docs/faq), dùng phi thương mại cần attribution, mục đích thương mại cần làm việc về giấy phép. Bán vé thật phải kiểm tra quyền sử dụng dữ liệu/ảnh trước phát hành. Tránh xem demo học tập là căn cứ cấp phép cho bán vé thật.

## 7. Rủi ro bảo mật phát hiện qua review tĩnh

Mức độ dưới đây là ưu tiên kỹ thuật trong snapshot, không phải CVSS hay chứng nhận khai thác trên hệ thống đang chạy.

| ID | Mức độ | Bằng chứng và hệ quả | Cách loại bỏ trong PHP |
| --- | --- | --- | --- |
| V-S1 | Nghiêm trọng | FakeCallback anonymous chọn method None; NoPaymentGatewayService chấp nhận không chữ ký; đăng ký vô điều kiện; VerifyPayment lấy method từ command thay vì ràng buộc transaction.Method. Có đường xác nhận không qua gateway thật. [V12] [V13] [V14] [V15] | Production không có fake route/service; provider lấy từ attempt DB; test gateway chỉ được nạp trong test/dev rõ ràng. |
| V-S2 | Cao | Cancel/checkin route thiếu RequireAuthorization; handler không IUserContext. Không có fallback authorization policy trong đăng ký đã đọc. [V43] [V16] [V17] [V24] | Owner check khi cancel pending, staff permission khi check-in; kiểm tra ở service cả khi worker gọi. Không quy chụp toàn bộ auth ViCinema bị thiếu: GetBookingById có owner check. [V25] |
| V-S3 | Cao | GetPaymentResult anonymous trả booking detail và QR theo txnRef; có thể bỏ bookingId. [V12] | Result endpoint phải kiểm tra session/user/token và trả dữ liệu tối thiểu. |
| V-S4 | Cao | ConfirmPayment trả lỗi chữ ký → VerifyPayment gọi HandleFailure lưu failed. Một request giả có thể ảnh hưởng attempt pending nếu biết ref. Amount được kiểm ở IPN nhưng return fallback đi thẳng VerifyPayment không cùng amount guard. [V12] [V13] [V14] [V15] | Verify toàn bộ trước mutation; một hàm thống nhất; invalid không làm thay đổi payment. |
| V-S5 | Cao | ReleaseTicketPaymentByTimeoutHandler schedule lại khi hạn còn tương lai nhưng thiếu return, tiếp tục Release. [V09] | Sau kiểm tra chưa đến hạn phải dừng; dùng lock + so khớp booking/expiry/version; có test stale job. |
| V-S6 | Trung bình/Cao | LockBy/CustomerSessionId nhận từ body; event public có lockingBy. ReturnUrl/IP từ client đi tới gateway. [V10] [V21] [V27] [V38] [V42] | Chủ khóa từ session server, event không phát secret; URL từ cấu hình; IP chỉ tin proxy cho phép. |
| V-S7 | Trung bình | Gateway HTTP trước commit; email handler bắt lỗi không rethrow; callback/expiry cùng tranh trạng thái cần test thêm. [V10] [V26] | Attempt durable trước HTTP, outbox và đối soát; không tuyên bố không có transaction: repo có Wolverine/EF và xmin. [V04] [V08] |
| L-S1 | Nghiêm trọng | adminLogged/hash cố định ở frontend; backend login chỉ trả OK; API tạo/xóa và logs không auth. [L02] [L08] [L09] [L10] | Viết lại auth, session/RBAC/CSRF phía server. |
| L-S2 | Cao | ReservationService đọc ghế rồi repository.save; ArrayList/nextId++/file write không khóa xuyên luồng; ghi file lỗi chỉ log. [L05] [L07] | MySQL transaction, khóa hàng; lỗi persistence trả thất bại và rollback. |
| L-S3 | Trung bình | Seat div chỉ tương tác click, thiếu keyboard; API lỗi trả [] như dữ liệu rỗng. [L02] | button + aria, trạng thái lỗi tường minh; đây là rủi ro UX/accessibility, không gọi là lỗ hổng XSS đã xác nhận. |
| P-S1 | Cao | checkSeatsDisponibility và save tách rời; schema không unique ghế/suất; validation chỉ regex A-K/1-9. [P06] [P07] [P08] | Tồn kho từng ghế, khóa all-or-nothing, reject duplicate/empty/invalid seat. |
| P-S2 | Cao | getBooking không auth; checkout xác thực user nhưng không xác nhận chủ đơn, gán lại user_id theo request. [P06] [P11] | Tách read DTO, owner checks; không cho nhận lại đơn người khác. |
| P-S3 | Cao | tickets/price lưu từ request, không đối chiếu số ghế và quantity Stripe; callback chưa kiểm hold sau 15 phút. [P06] [P09] | Giá và quantity server, một vé/một ghế; xác nhận đúng allocation; late-payment review. |
| P-S4 | Trung bình/Cao | Xác nhận/gửi email phụ thuộc GET status; update paid trước email, không retry durable; QR gửi ID tới dịch vụ ngoài. [P06] [P10] | IPN + reconcile, outbox; tạo QR nội bộ, token có entropy cao và check-in có quyền. |
| ALL-S1 | Chưa định lượng | Không chạy audit dependency, secret scanner hoặc kiểm tra lịch sử đầy đủ; manifest/version cũ không tự chứng minh CVE cụ thể. | Audit dependency sản phẩm PHP mới, scan secret và image trước tích hợp; không tái dùng dependency cũ. |

### Baseline bảo mật của sản phẩm mới

PDO prepared statements cho giá trị; allowlist ORDER BY/filter. Escape output theo context (HTML, attribute, JS/URL); tránh đưa dữ liệu TMDB chưa kiểm vào innerHTML. CSRF cho mutation dùng cookie; IPN miễn CSRF nhưng bắt buộc verify chữ ký/đối chiếu. password_hash/password_verify, session regeneration sau login, cookie HttpOnly/Secure/SameSite=Lax, logout revoke session. Không dùng SHA-256 thuần cho mật khẩu.

Upload chỉ admin: giới hạn dung lượng, kiểm MIME bằng fileinfo và decode ảnh, tên random, không cho SVG/HTML thực thi, lưu ngoài document root. Secret trong env/secret mount, .env thật không commit; chặn source/config/log/backup/references khỏi Apache (bằng `<Directory /var/www/html> Require all denied` ở môi trường dev, tương đương cho production) và image production. Không log token, chữ ký, payment URL hay payload có PII nguyên vẹn. Rate limit riêng login/hold/IPN; giới hạn ghế/request và số hold/session để hạn chế chiếm ghế. Không coi CORS là authorization.

## 8. Quyết định và giới hạn còn lại

Phạm vi MVP đề xuất: danh mục, rạp/phòng/ghế, lịch, giữ ghế/đổi tập ghế nguyên tử, đặt vé, VNPay + MoMo sandbox, email, tài khoản/lịch sử, admin, check-in và sổ hoàn tiền bù trừ có admin duyệt/thực hiện thủ công. Chưa có refund API tự động hay đổi/hủy vé đã phát. Coupon/promotion/loyalty, sweet box phức tạp, OAuth, tự xếp lịch và realtime push là giai đoạn sau. Nội dung các module đó trong ViCinema là nguồn yêu cầu, không kéo theo toàn bộ kiến trúc DDD/CQRS/Redis/Aspire.

Cần dữ liệu/credential sandbox của chủ dự án ở bước tích hợp thật; hiện không có source main-project cũ để so migration. Chưa có xác minh giao diện bằng browser, hiệu năng, DB concurrency hay callback thực tế. Bốn tài liệu hoàn thành giai đoạn phân tích; không tự bắt đầu lập trình trong lượt này.


## 9. Kết luận rà soát r2 và quyết định cần chốt

**Khả thi có điều kiện ở mức thiết kế cho MVP sandbox**, chưa phải hệ thống đã được kiểm chứng chạy đúng. MVC và stack phù hợp yêu cầu. MySQL là nguồn allocation duy nhất; mutex mỗi suất là lựa chọn ưu tiên tính đúng cho quy mô đồ án, có giới hạn throughput cần đo. Điều kiện vào bước lập trình là chốt nghiệp vụ dưới đây và thực hiện các exit criteria; không coi các test chưa chạy là kết quả đạt.

| Điểm r2 đã sửa | Quyết định thống nhất trong bốn tài liệu |
| --- | --- |
| Đổi ghế thả rồi giữ lại có thể mất ghế | Thay tập ghế nguyên tử dưới mutex suất; lỗi giữ nguyên tập cũ; không tăng TTL |
| payment_review lẫn với trạng thái vé | Booking chỉ phản ánh quyền mua/nhận vé; payment/review/refund phản ánh tiền riêng |
| Callback đến muộn khi cron chưa chạy | Expire toàn đơn và giải phóng đúng ghế còn thuộc đơn trong cùng transaction trước khi ghi review; không để pending_payment bị kẹt |
| Chỉ có review nhưng không chứng minh đã hoàn | Thêm refunds, số tiền thực thu, thông tin provider, trạng thái đang xử lý/unknown/succeeded và audit |
| Khởi tạo/query gateway thiếu dữ liệu bền vững | Lưu merchant/ref/request ID, thời gian tạo gửi provider, protocol, idempotency/reconcile lease; xác minh cả response create/query |
| Session đổi sau login mất owner | Giữ user_sessions.id nội bộ ổn định, rotate cookie secret; không lấy owner từ client |
| Gán năng lực từ manifest/README | Bổ sung file frontend cụ thể và nhãn SRC/TEST-SRC/CLAIM/RUN/NEW; refund của repo mới là comment, không implementation |
| FK vòng và đóng attempt để tránh UQ | Không có FK vòng giữa booking và tồn ghế; FK tới payment thắng được thêm sau cùng; succeeded không nằm trong tập active nên không có lỗi UQ đó; đóng attempt thừa là quy tắc nghiệp vụ |

Bảng dưới ban đầu là đề xuất mặc định để phê duyệt. **Tình trạng 04/11/2026: D1–D4 đều đã chốt** (D2 ngày 03/11/2026; D1/D3/D4 ngày 04/11/2026 qua Q2/Q3/Q4 + Q5 của roadmap, ghi ở `docs/requirements.md` mục 7). Cột "Đề xuất" giữ nguyên văn r2 để truy vết; phần **Đã chốt** đầu mỗi ô là quyết định hiện hành.

| Mã | Quyết định | Đề xuất | Tác động nếu đổi |
| --- | --- | --- | --- |
| D1 | Mục tiêu nghiệm thu | **Đã chốt 04/11/2026 (Q2):** chỉ sandbox VNPay/MoMo; không nhận tiền thật; production chỉ là checklist tài liệu (README "Triển khai production (chưa kiểm)", Q16). — *Đề xuất r2:* MVP sandbox trước; chưa nhận tiền thật | Production cần merchant contract, quyền dữ liệu/ảnh, kiểm thử và quy trình đối soát/hoàn tiền có người phụ trách |
| D2 | Thời hạn và đổi ghế | **Đã chốt 03/11/2026 (người dùng duyệt nguyên đề xuất):** Hold 5 phút, thanh toán tối đa 10 phút, trần 15 phút, max 8 ghế; đổi tập nguyên tử không renew; tối thiểu 120 giây còn lại để mở cổng | Điều chỉnh UX, tải giữ ghế và test expiry; ngưỡng 120 giây vẫn phải kiểm với provider ở bước 8–10 |
| D3 | Tiền về muộn/hoàn tiền/hủy vé | **Đã chốt 04/11/2026 (Q3), giữ nguyên đề xuất:** strict deadline; tiền sau hạn ⇒ `late_capture` review + refund bù trừ thủ công có admin duyệt và chứng từ; không hủy vé paid, không hủy suất có vé paid. — *Đề xuất r2:* Strict deadline: tiền chỉ đủ điều kiện cấp vé khi được xác minh dưới khóa trước hạn; sau hạn hoàn bù trừ có admin duyệt và xác nhận thủ công. Không cho hủy vé paid hoặc hủy suất có vé paid trong MVP | Có thể phải hoàn dù khách trả đúng giờ nhưng IPN bị trễ. Grace period, tự động refund hoặc hủy vé paid cần thiết kế/test phạm vi bổ sung |
| D4 | Khách và phạm vi UI | **Đã chốt 04/11/2026 (Q4 + Q5), sửa phần UI:** cho guest đặt bằng session + họ tên/email/điện thoại; sau `confirmed` gửi link xem đơn có hạn (`booking_access_tokens`, purpose `view_booking`, token trong fragment `#token=`); tài khoản tùy chọn, user đăng nhập xem đơn ở "Vé của tôi"; ghế standard/vip. **UI: Bootstrap 5 + CSS/component riêng của dự án, thống nhất với UI hiện có; không sao chép Lumière hay template ngoài** (Lumière chỉ để học bố cục, không phát sinh notice). — *Đề xuất r2:* Cho guest đặt bằng session + link đọc đơn có hạn; tài khoản tùy chọn; UI thích nghi Lumière theo MIT, ghế standard/vip | Bắt buộc login hoặc đổi UI làm thay luồng/độ dài triển khai; không ảnh hưởng stack đã yêu cầu |

Lumière MIT là điều kiện kỹ thuật để thích nghi mã với notice, không cần xin phép lại tác giả chỉ vì sử dụng theo MIT. *(Theo D4/Q5 đã chốt, dự án không dùng quyền thích nghi này; muốn đổi phải hỏi người dùng và thêm notice.)* ViCinema có placeholder copyright cần giữ notice và làm rõ nếu định lấy phần đáng kể; kế hoạch hiện chỉ tham khảo. Popcorn không được copy trong kế hoạch hiện tại. Không có việc liên hệ, gửi email, triển khai hoặc chuyển tiền trong nhiệm vụ này.

<!-- Pinned source references -->
[L01]: https://github.com/Nurek54/Cinema_Booking_System/blob/f59f5eba2772db145b78626361909fc14b3d9d4a/frontend/index.html#L1-L274
[L02]: https://github.com/Nurek54/Cinema_Booking_System/blob/f59f5eba2772db145b78626361909fc14b3d9d4a/frontend/src/js/app.js#L1-L640
[L03]: https://github.com/Nurek54/Cinema_Booking_System/blob/f59f5eba2772db145b78626361909fc14b3d9d4a/frontend/src/css/styles.css#L1-L1100
[L04]: https://github.com/Nurek54/Cinema_Booking_System/blob/f59f5eba2772db145b78626361909fc14b3d9d4a/backend/pom.xml#L1-L54
[L05]: https://github.com/Nurek54/Cinema_Booking_System/blob/f59f5eba2772db145b78626361909fc14b3d9d4a/backend/src/cinema/service/ReservationService.java#L31-L115
[L06]: https://github.com/Nurek54/Cinema_Booking_System/blob/f59f5eba2772db145b78626361909fc14b3d9d4a/backend/src/cinema/service/ScreeningService.java#L34-L92
[L07]: https://github.com/Nurek54/Cinema_Booking_System/blob/f59f5eba2772db145b78626361909fc14b3d9d4a/backend/src/cinema/repository/ReservationRepository.java#L16-L75
[L08]: https://github.com/Nurek54/Cinema_Booking_System/blob/f59f5eba2772db145b78626361909fc14b3d9d4a/backend/src/cinema/controller/LoginController.java#L13-L63
[L09]: https://github.com/Nurek54/Cinema_Booking_System/blob/f59f5eba2772db145b78626361909fc14b3d9d4a/backend/src/cinema/controller/MovieController.java#L11-L59
[L10]: https://github.com/Nurek54/Cinema_Booking_System/blob/f59f5eba2772db145b78626361909fc14b3d9d4a/backend/src/cinema/controller/ReservationController.java#L11-L52
[L12]: https://github.com/Nurek54/Cinema_Booking_System/blob/f59f5eba2772db145b78626361909fc14b3d9d4a/LICENSE#L1-L21
[P01]: https://github.com/louis-va/popcorn-palace/blob/692928b5ccdddf4f098ee8b2c89496b161573a47/README.md#L1-L100
[P02]: https://github.com/louis-va/popcorn-palace/blob/692928b5ccdddf4f098ee8b2c89496b161573a47/server/package.json#L1-L41
[P03]: https://github.com/louis-va/popcorn-palace/blob/692928b5ccdddf4f098ee8b2c89496b161573a47/client/package.json#L1-L39
[P04]: https://github.com/louis-va/popcorn-palace/blob/692928b5ccdddf4f098ee8b2c89496b161573a47/server/services/tmdb.services.ts#L8-L82
[P05]: https://github.com/louis-va/popcorn-palace/blob/692928b5ccdddf4f098ee8b2c89496b161573a47/server/controllers/screening.controller.ts#L10-L90
[P06]: https://github.com/louis-va/popcorn-palace/blob/692928b5ccdddf4f098ee8b2c89496b161573a47/server/controllers/booking.controller.ts#L9-L84
[P07]: https://github.com/louis-va/popcorn-palace/blob/692928b5ccdddf4f098ee8b2c89496b161573a47/server/middlewares/verifyBooking.ts#L7-L79
[P08]: https://github.com/louis-va/popcorn-palace/blob/692928b5ccdddf4f098ee8b2c89496b161573a47/server/models/booking.model.ts#L23-L50
[P09]: https://github.com/louis-va/popcorn-palace/blob/692928b5ccdddf4f098ee8b2c89496b161573a47/server/services/stripe.services.ts#L9-L59
[P10]: https://github.com/louis-va/popcorn-palace/blob/692928b5ccdddf4f098ee8b2c89496b161573a47/server/services/email.services.ts#L16-L49
[P11]: https://github.com/louis-va/popcorn-palace/blob/692928b5ccdddf4f098ee8b2c89496b161573a47/server/routes/booking.routes.ts#L9-L39
[P12]: https://github.com/louis-va/popcorn-palace/blob/692928b5ccdddf4f098ee8b2c89496b161573a47/server/Dockerfile#L1-L15
[P14]: https://github.com/louis-va/popcorn-palace/blob/692928b5ccdddf4f098ee8b2c89496b161573a47/server/routes/screening.routes.ts#L9-L35
[P15]: https://github.com/louis-va/popcorn-palace/blob/692928b5ccdddf4f098ee8b2c89496b161573a47/server/middlewares/verifyAuth.ts#L18-L63
[V01]: https://github.com/annghdev/vicinema/blob/5b29008362507399eaa9873377a2790779008ce3/src/CinemaTicketBooking.Domain/Entities/Ticket.cs#L10-L169
[V02]: https://github.com/annghdev/vicinema/blob/5b29008362507399eaa9873377a2790779008ce3/src/CinemaTicketBooking.WebApp/package.json#L1-L42
[V03]: https://github.com/annghdev/vicinema/blob/5b29008362507399eaa9873377a2790779008ce3/src/CinemaTicketBooking.Infrastructure/CinemaTicketBooking.Infrastructure.csproj#L1-L38
[V04]: https://github.com/annghdev/vicinema/blob/5b29008362507399eaa9873377a2790779008ce3/src/CinemaTicketBooking.WebServer/Extensions/WebApplicationBuilderExtensions.cs#L20-L115
[V05]: https://github.com/annghdev/vicinema/blob/5b29008362507399eaa9873377a2790779008ce3/src/CinemaTicketBooking.Infrastructure/Cache/TicketLocker.cs#L9-L94
[V06]: https://github.com/annghdev/vicinema/blob/5b29008362507399eaa9873377a2790779008ce3/src/CinemaTicketBooking.Application/Features/Tickets/Commands/LockTicketCommand.cs#L18-L75
[V07]: https://github.com/annghdev/vicinema/blob/5b29008362507399eaa9873377a2790779008ce3/src/CinemaTicketBooking.Infrastructure/Persistence/Repositories/TicketRepository.cs#L6-L21
[V08]: https://github.com/annghdev/vicinema/blob/5b29008362507399eaa9873377a2790779008ce3/src/CinemaTicketBooking.Infrastructure/Persistence/Configurations/BaseEntityConfigurationExtensions.cs#L8-L43
[V09]: https://github.com/annghdev/vicinema/blob/5b29008362507399eaa9873377a2790779008ce3/src/CinemaTicketBooking.Application/Features/Tickets/Commands/ReleaseTicketPaymentByTimeoutCommand.cs#L24-L44
[V10]: https://github.com/annghdev/vicinema/blob/5b29008362507399eaa9873377a2790779008ce3/src/CinemaTicketBooking.Application/Features/Bookings/Commands/CreateBookingCommand.cs#L97-L255
[V11]: https://github.com/annghdev/vicinema/blob/5b29008362507399eaa9873377a2790779008ce3/src/CinemaTicketBooking.Domain/Entities/Booking.cs#L91-L258
[V12]: https://github.com/annghdev/vicinema/blob/5b29008362507399eaa9873377a2790779008ce3/src/CinemaTicketBooking.WebServer/ApiEndpoints/PaymentEndpoints.cs#L16-L479
[V13]: https://github.com/annghdev/vicinema/blob/5b29008362507399eaa9873377a2790779008ce3/src/CinemaTicketBooking.Infrastructure/Payments/NoPaymentGatewayService.cs#L52-L98
[V14]: https://github.com/annghdev/vicinema/blob/5b29008362507399eaa9873377a2790779008ce3/src/CinemaTicketBooking.Infrastructure/DependencyInjection.cs#L83-L106
[V15]: https://github.com/annghdev/vicinema/blob/5b29008362507399eaa9873377a2790779008ce3/src/CinemaTicketBooking.Application/Features/Payments/Commands/VerifyPaymentCommand.cs#L36-L198
[V16]: https://github.com/annghdev/vicinema/blob/5b29008362507399eaa9873377a2790779008ce3/src/CinemaTicketBooking.Application/Features/Bookings/Commands/CancelBookingCommand.cs#L9-L42
[V17]: https://github.com/annghdev/vicinema/blob/5b29008362507399eaa9873377a2790779008ce3/src/CinemaTicketBooking.Application/Features/Bookings/Commands/CheckinBookingCommand.cs#L9-L22
[V18]: https://github.com/annghdev/vicinema/blob/5b29008362507399eaa9873377a2790779008ce3/src/CinemaTicketBooking.Domain/Services/ShowTimeSchedulingService.cs#L24-L92
[V19]: https://github.com/annghdev/vicinema/blob/5b29008362507399eaa9873377a2790779008ce3/src/CinemaTicketBooking.WebServer/Controllers/ShowTimeController.cs#L1-L100
[V20]: https://github.com/annghdev/vicinema/blob/5b29008362507399eaa9873377a2790779008ce3/src/CinemaTicketBooking.Domain/Entities/Screen.cs#L34-L66
[V21]: https://github.com/annghdev/vicinema/blob/5b29008362507399eaa9873377a2790779008ce3/src/CinemaTicketBooking.WebServer/ApiEndpoints/ShowTimeEndpoints.cs#L17-L190
[V22]: https://github.com/annghdev/vicinema/blob/5b29008362507399eaa9873377a2790779008ce3/tests/CinemaTicketBooking.IntegrationTests/ApplicationTests/FeatureTests/TicketLockFeatureTests.cs#L9-L196
[V23]: https://github.com/annghdev/vicinema/blob/5b29008362507399eaa9873377a2790779008ce3/src/CinemaTicketBooking.Application/Features/Bookings/Services/BookingPricingService.cs#L13-L170
[V24]: https://github.com/annghdev/vicinema/blob/5b29008362507399eaa9873377a2790779008ce3/src/CinemaTicketBooking.Infrastructure/Auth/AuthDependencyInjection.cs#L29-L148
[V25]: https://github.com/annghdev/vicinema/blob/5b29008362507399eaa9873377a2790779008ce3/src/CinemaTicketBooking.Application/Features/Bookings/Queries/GetBookingByIdQuery.cs#L18-L61
[V26]: https://github.com/annghdev/vicinema/blob/5b29008362507399eaa9873377a2790779008ce3/src/CinemaTicketBooking.Application/EventHandling/BookingEventHandlers/BookingConfirmedHandlers.cs#L20-L105
[V27]: https://github.com/annghdev/vicinema/blob/5b29008362507399eaa9873377a2790779008ce3/src/CinemaTicketBooking.WebServer/Hubs/SignalRTicketRealtimePublisher.cs#L9-L18
[V28]: https://github.com/annghdev/vicinema/blob/5b29008362507399eaa9873377a2790779008ce3/tests/CinemaTicketBooking.IntegrationTests/ApiTests/PaymentEndpointsTests.cs#L20-L155
[V29]: https://github.com/annghdev/vicinema/blob/5b29008362507399eaa9873377a2790779008ce3/LICENSE.txt#L1-L21
[V30]: https://github.com/annghdev/vicinema/blob/5b29008362507399eaa9873377a2790779008ce3/src/CinemaTicketBooking.Domain/Services/SeatSelection/SeatSelectionValidator.cs#L1-L100
[V31]: https://github.com/annghdev/vicinema/blob/5b29008362507399eaa9873377a2790779008ce3/src/CinemaTicketBooking.Infrastructure/Payments/Momo/MomoPaymentService.cs#L31-L304
[V33]: https://github.com/annghdev/vicinema/blob/5b29008362507399eaa9873377a2790779008ce3/src/CinemaTicketBooking.Infrastructure/Payments/Vnpay/VnpayPaymentService.cs#L25-L144
[V38]: https://github.com/annghdev/vicinema/blob/5b29008362507399eaa9873377a2790779008ce3/src/CinemaTicketBooking.WebServer/Hubs/TicketStatusHub.cs#L9-L36
[V40]: https://github.com/annghdev/vicinema/blob/5b29008362507399eaa9873377a2790779008ce3/src/CinemaTicketBooking.Application/Features/Payments/Commands/RetryPaymentCommand.cs#L28-L145
[V42]: https://github.com/annghdev/vicinema/blob/5b29008362507399eaa9873377a2790779008ce3/src/CinemaTicketBooking.Application/Abstractions/Realtime/ITicketRealtimePublisher.cs#L1-L23
[V43]: https://github.com/annghdev/vicinema/blob/5b29008362507399eaa9873377a2790779008ce3/src/CinemaTicketBooking.WebServer/ApiEndpoints/BookingEndpoints.cs#L17-L119
[V46]: https://github.com/annghdev/vicinema/blob/5b29008362507399eaa9873377a2790779008ce3/src/CinemaTicketBooking.Domain/Events/BookingEvents.cs#L30-L43
[V47]: https://github.com/annghdev/vicinema/blob/5b29008362507399eaa9873377a2790779008ce3/src/CinemaTicketBooking.Domain/Events/ShowTimeEvents.cs#L19-L30
[V48]: https://github.com/annghdev/vicinema/blob/5b29008362507399eaa9873377a2790779008ce3/src/CinemaTicketBooking.Application/Abstractions/Payments/IPaymentService.cs#L9-L35
