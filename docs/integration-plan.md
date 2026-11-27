# Kế hoạch tích hợp và kiểm thử độc lập

Ngày rà soát: 16/10/2026. Bản r2. **Kế hoạch cho giai đoạn tiếp theo; chưa thực hiện các bước lập trình hay chạy ứng dụng.** Phân tích chỉ sinh bốn tài liệu Markdown. Thiết kế chuẩn: architecture.md, database-design.md; file nguồn cụ thể và license: feature-mapping.md.

## 1. Nguyên tắc thực hiện

Xây một lõi PHP MVC/MySQL thống nhất; tích hợp theo invariant rồi mới nối API ngoài. Không ghép ba backend hay dùng backend tham khảo như sidecar. HTML/CSS Lumière là phần duy nhất dự kiến có thể thích nghi mã trực tiếp sau khi ghi nhận MIT; mọi business service được viết mới. Có thể thích nghi thêm phần vanilla JS presentation của Lumière đã chọn, nhưng session/API/hold/giá/quyền đều viết lại. Popcorn Palace chỉ là nguồn hiểu chức năng vì chưa có license dự án; tuyệt đối không đưa source/asset của nó vào main-project.

Mỗi bước có fixture dữ liệu, điều kiện hoàn thành và đường kiểm thử không phụ thuộc bước sau. Một nhánh/commit triển khai cho một mốc, migration có version, không làm đổi schema âm thầm. Thay đổi được kiểm bằng test có ý nghĩa về hành vi/race; không cần test từng dòng CSS hay helper tầm thường. Chỉ chuyển bước khi đạt exit criteria; thất bại thì sửa trong bước đó.

Giữ references/ ở trạng thái đọc. Không chạy npm install/mvn/dotnet từ repo tham khảo để kéo runtime vào sản phẩm. Không sao chép khóa/mật khẩu/Stripe price ID, dữ liệu người dùng hoặc poster chưa có quyền. main-project hiện không có source cũ; nếu người dùng cung cấp sau, kiểm inventory/migration trước khi áp kế hoạch, không ghi đè tùy ý.

**Phạm vi database & migration (bổ sung phiên 7, ngày 16/10/2026)**

- Toàn bộ schema tham chiếu `docs/database-design.md` (bản r2). Tài liệu đó là nguồn sự thật duy nhất cho tên bảng, cột, FK, UNIQUE/CHECK, snapshot, chỉ số. Mọi sửa đổi phải cập nhật `docs/database-design.md` trước rồi mới đổi migration.
- **MySQL DDL implicit commit:** `CREATE TABLE` / `ALTER TABLE` / `DROP TABLE` / `RENAME` chạy ngoài transaction ngầm; **không thể rollback bằng `ROLLBACK` SQL thông thường.** Mọi down-script phải viết tay, kiểm thử trên database test (`cinema_booking_test`) trước khi áp dev.
- **Database test bắt buộc cho mọi migration/seed/FK/UQ/CHECK** — tên `cinema_booking_test`, tách khỏi dev DB `cinema_booking`. Mọi script migration/seed phải đọc tên DB từ config, **từ chối thực thi** nếu nằm trong danh sách cấm (`cinema_booking`, `mysql`, `information_schema`, `performance_schema`, `sys`). Reset bằng `migrate down` đến mốc 0 rồi `migrate up` lại; **không dùng `docker compose down -v`** cho dev DB đang chạy (mất dữ liệu dev).
- **Tách migration (DDL) và seed (DML).** File seed chỉ `INSERT` vào bảng đã tồn tại; **không chứa** `CREATE TABLE` / `ALTER TABLE`. Mỗi file seed khai báo rõ phụ thuộc (bảng cha + cột FK) và chỉ chèn khi bảng đó đã có ở đợt migration tương ứng. Một đợt seed chỉ tham chiếu bảng đã tạo ở đợt ≤ N — ví dụ: đợt 1 chưa có `showtimes` thì **không seed suất chiếu**, fixture suất chiếu chuyển sang đợt 2.
- **Mật khẩu seed:** đọc từ env, hash bằng `password_hash()` (PASSWORD_BCRYPT, cost ≥ 10), verify mẫu qua `password_verify()` trong test. **Không log, không in ra console, không commit giá trị thật vào repo hay tài liệu.** Seed chỉ chạy khi `CINEMA_APP_ENV ∈ {dev, test}`; từ chối ở `production`. Không tạo tài khoản mặc định có quyền admin/staff trong production.
- **Test có dùng MySQL thật thuộc nhóm `integration`** (PHPUnit group `integration`), chạy trên `cinema_booking_test`; unit test vẫn dùng SQLite in-memory. **Tiêu chí nghiệm thu dựa trên hành vi dữ liệu và ràng buộc** (FK/UQ/CHECK vi phạm → exception đúng loại; `down` phục hồi đúng; seed idempotent khi chạy lại), **không đặt số lượng test cố định**.
- **Tổng số bảng vật lý:** `docs/database-design.md` định nghĩa **28 bảng nghiệp vụ** (dòng 42–96, dictionary). Ngoài ra migration tool tạo thêm **1 bảng metadata `schema_migrations`** (version, applied_at, checksum) để ghi vết các bản migration đã chạy — bảng này **không** nằm trong `database-design.md` và **không** tính vào 28 nghiệp vụ. Vậy sau 4 đợt, database có **29 bảng vật lý** = 28 nghiệp vụ + 1 `schema_migrations`. Mọi test `SHOW TABLES` / `information_schema.tables` phải tính đúng con số này.
- **Ánh xạ tên bảng `TASKS.md` ↔ `database-design.md`:** `TASKS.md` 3.1 (bản gốc) liệt kê `users, movies, rooms, seats, showtimes, bookings, booking_seats`. `database-design.md` quy định hai bảng tách biệt — `booking_items` (1 hàng = 1 ghế, **không có `quantity`**) và `booking_concessions` (1 dòng đồ ăn, `quantity 1..20`). `booking_seats` trong `TASKS.md` 3.1 chuẩn hoá thành `booking_items` (giữ nguyên ý nghĩa "ghế thuộc đơn"); bổ sung `booking_concessions` cùng đợt 3 vì cùng phụ thuộc `bookings`. Trong 28 bảng nghiệp vụ: **3 bảng payment_*** = `payment_transactions`, `payment_notifications`, `payment_reviews`; **`refunds` là 1 bảng riêng** (đợt 4). Xem chi tiết mapping ở `TASKS.md` giai đoạn 3.
- **Session database (chốt ở `database-design.md` dòng 45, 106 và `architecture.md` dòng 220):** phân biệt rõ 4 tình huống — (1) guest session bình thường (`user_id` NULL); (2) **guest → authenticated lúc login**: giữ nguyên `user_sessions.id` để `seat_holds`/`bookings` không đổi owner, **rotate `secret` cookie + `sid_hash`**, cập nhật `rotated_at`; (3) **logout/revoke**: ghi `revoked_at`, secret cũ vô hiệu; (4) **một lần đăng nhập độc lập sau khi session cũ đã revoke**: tạo hàng `user_sessions` mới với `id` mới, `secret` mới, `sid_hash` mới, `rotated_at` NULL. **KHÔNG viết chung** rằng `user_sessions.id` "giữ nguyên kể cả khi đăng nhập lại" — chỉ đúng cho tình huống (2); tình huống (4) tạo id mới là hành vi bình thường.

## 2. Thứ tự và điểm dừng kiểm thử

| Bước | Phụ thuộc | Công việc dự kiến | Kiểm chứng độc lập / điều kiện hoàn thành |
| --- | --- | --- | --- |
| 0. Chốt thiết kế và nguồn | Không | Đóng băng SHA, phạm vi MVP, invariant/state, file license/notice; ghi rõ P không được copy | Bốn tài liệu khớp; không còn giả định main-project có source cũ; có danh sách tài sản được dùng |
| 1. Khung PHP + Docker + DB | 0 | Apache 2.4 + mod_php / MySQL 8.4; Composer 2.8.12 autoload; router, errors, PDO, UTC, config; worker/scheduler dùng chung image nhưng chạy PHP CLI, chưa gọi ngoài | Healthcheck DB/app; fresh database migrate + seed; chỉ public/ truy cập web; container restart giữ dữ liệu; không image .NET/Java/Express/Mongo/React |
| 2. Database foundation (migration waves) | 1 | Migration tool (`bin/migrate.php` + `bin/seed.php`) có guardrail chống trỏ nhầm DB; test DB `cinema_booking_test` tách khỏi dev `cinema_booking`; 4 đợt migration theo phụ thuộc FK trong `docs/database-design.md` (28 bảng nghiệp vụ, cộng 1 bảng metadata `schema_migrations` của migrator = 29 bảng vật lý): **đợt 1** identity + catalog (roles, users, user_roles, user_sessions, cinemas, rooms, seat_types, seats, movies, genres, movie_genres) + `schema_migrations`; **đợt 2** scheduling + inventory (showtimes, price_rules, showtime_seats); **đợt 3** holds + bookings + concessions (seat_holds, bookings, booking_items, booking_concessions, concessions); **đợt 4** payments + tickets + operations (3 bảng `payment_*` = payment_transactions, payment_notifications, payment_reviews; 1 bảng `refunds` riêng; tickets, booking_access_tokens, outbox_messages, idempotency_keys, audit_logs) + FK ngược `bookings.confirmed_payment_id`. Model PHP tương ứng từng bảng (kế thừa `App\Core\Model`). **Chỉ hoàn tất cả 4 đợt mới đánh dấu giai đoạn 3 (TASKS.md) xong.** | MySQL DDL implicit commit → mọi `down` viết tay, kiểm trên `cinema_booking_test`; integration test (PHPUnit group `integration`) cho FK/UQ/CHECK/ENUM; `SHOW TABLES` đếm 29 sau 4 đợt (28 nghiệp vụ + 1 `schema_migrations`); seed chỉ `INSERT` vào bảng đã có, idempotent; chạy đợt N chỉ tham chiếu bảng của đợt ≤ N; mật khẩu seed đọc từ env + `password_hash` (cost ≥ 10), verify qua `password_verify()`, **không log/in ra tài liệu**; production (`CINEMA_APP_ENV=production`) từ chối chạy seed. |
| 3. Identity + quyền nền | 2 | Guest session server (dùng schema `user_sessions` đã có ở đợt 1); login/logout/password verify, roles, CSRF, rate limit; admin/staff middleware; Controller/View cho auth | Guest xem public; mutation thiếu CSRF bị chặn; customer không vào admin/staff; **guest→auth lúc login: giữ `user_sessions.id`, rotate `secret` + `sid_hash`, cập nhật `rotated_at`**; logout ghi `revoked_at`; đăng nhập độc lập sau revoke tạo `user_sessions.id` mới; không tin user/session trong JSON. Tương ứng `TASKS.md` 4.6. |
| 4. Danh mục, phòng, ghế, lịch, giá | 3 | Movie/cinema/room/seat CRUD; fixture phim nội bộ; publish showtime tạo inventory; mutex room; snapshot runtime/giá | Kiểm overlap + cross-midnight + request đồng thời; số inventory bằng số ghế; FK từ chối seat sai phòng; không sửa layout/giá đã mở bán |
| 5. Frontend khung và chọn ghế chỉ đọc | 4 | ADAPT có chọn lọc L: layout/card/CSS, viết PHP views; jQuery API; seat positions từ DB, keyboard/responsive | Không Java API; không login demo; dữ liệu lỗi hiện lỗi; mobile/keyboard hoạt động; selected local chưa báo đã giữ |
| 6. Giữ ghế + hết hạn | 4, 5 | HoldService, session ownership ổn định qua login, PUT thay tập ghế atomic không renew, transaction/idempotency/expiry/recovery; polling | Hai/many client tranh ghế chỉ một thắng, giữ tập atomic, hết hạn chủ cũ không mở khóa của chủ mới; restart worker vẫn đúng. **Mốc demo 1** |
| 7. Booking, định giá, quyền xem | 6 | Tạo từ hold, snapshots, thông tin khách/đồ ăn; unique hold; booking access policy; hủy pending | Giá bị sửa trên request không ảnh hưởng; một hold một booking; total đúng; user khác/guest khác không xem/hủy được |
| 8. Payment contract với adapter test | 7 | PaymentService, attempts + metadata query/lease, event dedupe, reviews/refunds ledger, transaction ngắn, verify create/IPN/query, confirmed_payment_id, outbox/ticket creation; fake chỉ test/dev | Các ca tiền/expiry/callback bên dưới đạt trên MySQL thật; production không có fake route hoặc gateway. **Mốc demo 2** |
| 9. VNPay sandbox | 8 | Implement PHP adapter theo docs merchant; create URL, IPN, return/read, query reconciliation | Golden vectors riêng PAY/IPN/query, amount ×100; lưu original CreateDate/ref để query; merchant/ref/amount mismatch không phát vé; thật sandbox có IPN đúng. VNPay hoàn thành trước khi nối payOS (bước 10) |
| 10. payOS (VietQR, `requirements.md` Q17) + MoMo sandbox (mở lại — Q18, 23/11/2026) | 8, 9 | Migration thêm `'payos'` vào `ck_payment_transactions_provider` + `ck_refunds_provider`; PHP adapter tạo link VietQR, webhook HMAC-SHA256, query trạng thái theo mã đơn; ánh xạ `orderCode` (số) ↔ `merchant_ref`; cấu hình webhook public HTTPS (tunnel, Q9) | Golden vectors chữ ký webhook/create theo tài liệu payOS chính thức; verify mã đơn/amount/chữ ký trước khi xác nhận; dùng cùng invariant booking/payment; smoke bằng tiền thật số nhỏ chỉ chuyển vào tài khoản của người làm đồ án, thiếu tài khoản/tunnel ⇒ ghi rõ "chưa RUN payOS". Trước khi code phải xác minh: môi trường test, API refund, điều kiện đăng ký. **MoMo sandbox** (mở lại theo Q18, làm sau payOS): adapter create/IPN/query, HMAC-SHA256 theo thứ tự field, timeout ≥30 giây ⇒ 202 + polling, verify PartnerCode/OrderId/Amount; golden vectors từ tài liệu MoMo; thiếu credential/tunnel ⇒ ghi rõ "chưa RUN MoMo sandbox" |
| 11. Vé, QR, email, lịch sử | 8; nối lại 9–10 | QR nội bộ, staff check-in, outbox worker; Mailpit dev trước SMTP; lịch sử + token view guest | Mail fail/retry không mất vé; callback lặp không thêm vé; scan hai máy chỉ một check-in; guest mở link đúng quyền; không gửi email thật trong test |
| 12. TMDB importer | 4 | PHP TMDB client, import preview → admin xác nhận; vi-VN fallback; cache/timeout/retry/rate limit; attribution | Mock metadata thiếu/429/timeout; không trùng tmdb_id; import lại không sửa snapshot/giá/lịch/đơn đã bán; nguồn key/asset hợp lệ |
| 13. Admin hoàn chỉnh và hardening | 9–12 | Quản lý đơn, manual review và UI hoàn tiền bù trừ có duyệt/chứng từ, ngân sách refund chống trùng; dashboard doanh thu trừ refunds đã hoàn; audit; upload policy; backup/restore; dependency/image audit | Các negative tests, restore, end-to-end dưới đây đạt. **Mốc nghiệm thu MVP** |
| 14. Mở rộng sau MVP | 13 | Coupon/loyalty/promotion, SSE, sweet box, OAuth, auto scheduling, API refund tự động hoặc hủy/đổi vé paid nếu có yêu cầu | Thiết kế/test riêng; không làm trước khi lõi payment/ghế ổn định |

Refund ledger/state/negative tests phải có ở bước 7 trước khi nối gateway; UI admin hoàn tiền ở bước 12 và là điều kiện trước bất kỳ tiền thật nào. TMDB chỉ phụ thuộc bước 3 về kỹ thuật, có thể kiểm riêng dù được xếp sau để ưu tiên lõi. TMDB để muộn có chủ ý: fixture nội bộ đủ test lịch/đặt ghế, lỗi metadata ngoài không chặn kiểm chứng nghiệp vụ. Email được test bằng outbox/provider giả từ bước 7; provider mail thật chỉ nối bước 10. VNPay, payOS và MoMo (Q17, Q18) dùng chung service, chỉ khác adapter/contract.

## 3. Bộ fixture tối thiểu

- Hai rạp, mỗi rạp ít nhất hai phòng; một phòng có hàng/ghế không đều và lối đi. Ghế standard/vip, một ghế blocked. Bố trí dữ liệu nhỏ để kiểm bằng mắt.
- Ba phim với thời lượng khác nhau; một suất qua nửa đêm, một suất gần sales_close_at, một suất cancelled, một suất đã đóng bán.
- Hai customer A/B, hai guest session khác nhau, một admin và một staff; không đưa mật khẩu seed production cố định vào repository.
- Giá mỗi loại ghế/suất được biết trước, một concession có sẵn và một item ngừng bán. Mỗi test tiền có expected total tính độc lập.
- Clock có thể điều khiển trong unit test; integration MySQL dùng mốc DB read sau khóa và fixture expiry ngắn/quá hạn, không mock PHP clock rồi tưởng thời gian DB đã đổi. Không dùng sleep dài để đợi TTL thật cho mọi test.
- Gateway/mailer/TMDB fakes là test double của interface PHP mới, không chạy repo cũ. Callback test có chữ ký hợp lệ trên payload fixture; thiếu/sai chữ ký là fixture âm tính riêng.

## 4. Ca kiểm thử bắt buộc

### Schema, lịch, auth và UI

| ID | Tình huống | Kết quả cần chứng minh |
| --- | --- | --- |
| A01 | Login rotate sau khi guest giữ ghế; rồi logout, replay cookie cũ | (tình huống 2) `user_sessions.id` giữ nguyên để `seat_holds` không đổi owner; `secret` + `sid_hash` đã rotate nên secret cũ vô hiệu; (tình huống 3) logout ghi `revoked_at`; không mở quyền bằng email |
| A02 | Customer gọi admin/check-in hoặc thay actor trong JSON | 403; không đổi dữ liệu; staff chỉ quyền được cấp |
| A03 | POST/DELETE cookie thiếu CSRF, guest hold không token | 403; IPN không dùng CSRF nhưng bắt signature |
| A04 | ID đơn của user khác, txnRef bị biết, token guest hết hạn | Không trả thông tin/QR; đổi ID không mở quyền |
| A05 | Movie title/TMDB overview chứa HTML/URL bất thường | Hiển thị an toàn; không thực thi script hay tải URL tùy ý |
| D01 | Hai admin tạo lịch trùng cùng phòng đồng thời | Chỉ một lịch được tạo; phòng khác có thể cùng giờ |
| D02 | Suất qua 00:00 + buffer; suất sát ranh occupied_until | Trùng bị chặn; tiếp giáp đúng ranh được phép |
| D03 | Chèn seat sai room/showtime hoặc duplicate tọa độ | FK/UQ chặn; rollback không để inventory thiếu |
| D04 | Sửa runtime phim/import TMDB sau khi có booking | occupied_until và snapshot đơn cũ không đổi |
| U01 | Chọn ghế bằng keyboard trên mobile | Focus/aria/status đúng, không phụ thuộc click div |
| U02 | AJAX lỗi/mạng ngắt | Hiện lỗi + retry; không coi dữ liệu [] là thành công, không tự báo ghế đã giữ |

### Ghế và booking — phải dùng nhiều connection MySQL

| ID | Tình huống | Kết quả cần chứng minh |
| --- | --- | --- |
| H01 | 20 request khác session cùng giữ một ghế | Đúng một chủ giữ, request còn lại conflict; đọc DB để kiểm, không chỉ HTTP |
| H02 | A giữ A1+A2, B giữ A2+A3 đồng thời | Một tập thắng hoàn toàn; không giữ một nửa hoặc mất A1/A3 do rollback sai |
| H03 | Ghế rỗng/trùng/ID không tồn tại/sai suất/quá 8 | 422 hoặc policy error; không tạo hold rác |
| H04 | Request lặp cùng idempotency key; key cũ đổi payload | Replay cùng resource; khác payload 409; TTL không kéo dài |
| H05 | Hold đã hết hạn, scheduler chưa chạy | Request mới vẫn thu hồi hợp lệ dưới mutex; không phải đợi cron |
| H06 | Stale job/release của A sau khi B đã giữ ghế | B không bị giải phóng; owner/hold/booking/version được đọc lại |
| H07 | Crash/restart worker, phục hồi hold cũ | DB làm nguồn sự thật; xử lý lại idempotent |
| H08 | Release một hold của session khác | 403/404; không ảnh hưởng ghế |
| H09 | PUT thay A1+A2 bằng A1+A3 khi A3 của B | Rollback toàn bộ thay đổi; A1+A2 vẫn của A, B không đổi |
| H10 | PUT thay tập hợp lệ; replay; hai PUT cùng lúc; hold hết hạn | Thay nguyên tử, hạn không tăng; chỉ kết quả tuần tự hợp lệ; hold expired không hồi sinh, replay không báo còn giữ |
| B01 | Hai POST booking đồng thời từ một hold | Một booking + một tập snapshot; replay cùng kết quả |
| B02 | Request sửa giá, total, ticket quantity | Không dùng giá client; số vé = số ghế; đúng total concession |
| B03 | Hold hết hạn/sai chủ hoặc ghế không còn thuộc hold | Không có booking/đồ ăn/attempt dở dang |
| B04 | Cancel pending tranh với callback confirm | Một state hợp lệ theo thứ tự khóa; không vừa sold vừa available |

### Payment — không được chỉ test happy path

| ID | Tình huống | Kết quả cần chứng minh |
| --- | --- | --- |
| P01 | Create gateway thành công nhưng callback tới trước HTTP response | Row attempt đã có; cuối cùng succeeded; response create không hạ trạng thái |
| P02 | Gateway nhận request nhưng timeout phía app | unknown; không tạo attempt mới mù; query recovery cùng ref |
| P03 | Crash sau ghi creating trước gọi gateway | Worker recovery có đường xử lý; không tạo trùng merchant_ref |
| P04 | Chữ ký sai/thiếu tới trước IPN thật | Không đổi pending thành failed; IPN thật vẫn xác nhận được |
| P05 | Chữ ký hợp lệ nhưng sai amount, merchant, ref/provider | Không confirmed; log/review theo policy; không bypass qua return |
| P06 | VNPay encoding ký tự space/Unicode và số tiền ×100; payOS chuỗi ký webhook/create (thứ tự field, HMAC-SHA256); MoMo field order, HMAC-SHA256 (Q18) | Khớp golden vectors từ contract chính thức, không chỉ test hàm tự với chính nó |
| P07 | Callback cùng giao dịch gửi lặp/đồng thời 10 lần | Một lần cấp vé, một confirmation outbox; DB amount và trạng thái nhất quán |
| P08 | Browser tự thêm success=true, khách đóng browser | Browser không xác nhận; IPN/query vẫn xử lý không cần quay về |
| P09 | Callback với ref của một cổng (VNPay/payOS/MoMo) đi vào endpoint của cổng khác hoặc fake | Không xác nhận; provider được bind từ DB; production không có fake route |
| P10 | Callback success/expiry cạnh tranh, request chờ khóa qua hạn | Chỉ đọc DB now sau lấy khóa mới quyết; lấy khóa trước nhưng đã quá hạn không confirmed |
| P11 | Booking hết hạn, ghế bán cho B, tiền của A mới tới | B giữ vé; ghi tiền A + late_capture; không phát vé A, có tác vụ đối soát |
| P12 | Retry tạo attempt thứ hai, cả hai thu tiền | Booking confirmed một lần; duplicate_capture review, không thêm vé |
| P13 | Callback failure/pending cũ sau success | Không hạ trạng thái succeeded/confirmed |
| P14 | IPN commit thất bại hoặc DB tạm lỗi | Không acknowledge thành công giả; provider retry hoặc query phục hồi được |
| P15 | Provider query sau unknown/expired cho biết đã thu tiền | Cùng invariant với IPN; không bỏ sót tiền chỉ vì local expired |
| P16 | Khách refresh/retry sát hạn | Không kéo dài hard expiry; một attempt active; không đổi cổng khi pending/unknown chưa đóng chắc ở provider |
| P17 | Capture đến sau hạn nhưng cron chưa expire | Đơn expired + release toàn bộ ghế còn thuộc A + capture succeeded/review trong cùng commit; không pending_payment bị kẹt |
| P18 | Đơn đã confirmed, callback lặp được nhận sau hạn | Replay bình thường, giữ confirmed_payment_id; không tự refund một payment thắng vì đọc lại muộn |
| P19 | Create response sai signature/ref/amount/URL host; IPN đến trước response | Không redirect URL không tin; query/unknown; response muộn không hạ succeeded |
| P20 | Query cần thời gian/ref/merchant đã gửi, mã API 00 nhưng transaction pending | Dựng request đúng metadata bền vững; không cấp vé chỉ vì API query trả thành công |
| P21 | Capture sai amount nhưng merchant/ref đúng, được provider xác minh | Lưu captured_amount thật khác expected, cancel pending/release đúng allocation và review; không bịa số tiền thu hoặc cấp vé |
| P22 | payOS: webhook chữ ký hợp lệ nhưng `orderCode` không ánh xạ được về `merchant_ref`/attempt của hệ thống, hoặc ánh xạ tới attempt của provider khác (Q17) | Không confirmed; ghi notification `transaction_not_found`/review theo policy; không suy attempt từ số tiền hay mô tả chuyển khoản |
| P23 | payOS: webhook kiểm thử/payload mẫu do payOS gửi khi đăng ký URL, hoặc giao dịch có trạng thái chưa thanh toán (Q17) | ACK đúng contract để payOS không retry vô hạn nhưng không đổi trạng thái booking/attempt, không cấp vé |


### Hoàn tiền bù trừ — phân biệt yêu cầu và tiền đã về

| ID | Tình huống | Kết quả cần chứng minh |
| --- | --- | --- |
| R01 | Tạo review/refunds.requested sau late/duplicate capture | Chưa coi là hoàn tiền, không giảm doanh thu bằng requested; không sửa vé của payment thắng |
| R02 | Hai admin approve đồng thời trên một capture | Tổng approved/processing/unknown/succeeded không vượt captured_amount_vnd; số tiền không sửa sau duyệt |
| R03 | Portal/API timeout hoặc crash sau khi cổng nhận refund | unknown tiếp tục reserve; query/chứng từ trước khi gửi lại, không hoàn hai lần |
| R04 | Request accepted/HTTP 200/pending so với kết quả hoàn cuối | Chỉ bằng chứng provider đúng payment/amount/currency mới succeeded; lưu mã hoàn và audit |
| R05 | Replay result, operator nhập lại cùng provider_refund_id | Idempotent/UQ chặn ghi hai lần; captured status vẫn succeeded, tổng hoàn không cộng đôi |
| R06 | Customer/staff scan gọi refund hoặc admin cố cancel vé paid | Bị chặn; chỉ permission refund cụ thể, paid cancellation ngoài MVP |
| R07 | Capture lỗi 100.000, hoàn thành 100.000; hoặc hoàn failed/unknown | Tiền còn giữ đúng; unknown vẫn cần xử lý; review chỉ resolved khi đủ bằng chứng cuối |
| R08 | Có refund ngoài app trên portal | Đối soát và nhập chứng từ vào cùng ledger trước approve mới; không bỏ qua khoản đã hoàn ngoài để hoàn vượt tiền |

### Email, ticket, vận hành

| ID | Tình huống | Kết quả cần chứng minh |
| --- | --- | --- |
| E01 | Mail provider lỗi 500/timeout, worker chết khi đang gửi | Booking/ticket không rollback; lease/backoff/dead queue; không hứa exactly-once email |
| E02 | Worker claim cùng outbox ở hai container | Lease có heartbeat/fencing để worker cũ không ghi đè sau hết lease; không hứa exactly-once gửi mail; token/QR không lộ log |
| E03 | Hai staff scan cùng QR; QR không hợp lệ | Một check-in; lần sau already_checked_in; QR sai từ chối |
| E04 | Guest dùng token view để gọi cancel/check-in | Bị chặn; token chỉ có mục đích đọc |
| T01 | TMDB 404/429/timeout, thiếu runtime/poster/video | Có lỗi/fallback hợp lý; không publish phim/suất thiếu dữ liệu bắt buộc |
| T02 | Hai admin import cùng tmdb_id hoặc import lại | Không tạo duplicate; không thay giá/lịch/snapshot cũ |
| O01 | Cold start, healthcheck, worker restart, backup rồi restore | App hoạt động với DB khôi phục; FK, allocation, outbox còn đúng |
| O02 | Truy cập /.env, /references, /app, backup/log trên web | Không truy cập; source không có trong document root/image build context |
| O03 | Secret/dependency/image scan | Không secret thật; xử lý finding có căn cứ; không gán CVE chỉ từ phỏng đoán version |
| O04 | Load nhiều suất và nhiều request cùng suất | Đo p95/thời gian chờ lock/409/timeout; nếu mutex là bottleneck thì đo và thiết kế tối ưu sau, không bỏ khóa |

Các test payment sandbox chỉ chứng minh môi trường sandbox/protocol được cấu hình, không tự chứng minh đủ điều kiện production hay hợp đồng kinh doanh.

## 5. Cách đối chiếu kết quả và tiêu chí nghiệm thu

Kết quả test phải ghi request ID, fixture/clock, trạng thái HTTP và truy vấn DB cuối; đặc biệt kiểm số hàng tickets, chủ showtime_seats, tổng booking và payment_transactions. Race test cần barrier bắt đầu đồng thời trên nhiều connection/process; không dùng một session PHP đang bị lock để vô tình tuần tự hóa rồi kết luận chống race.

Không dùng SQLite hay mock repository thay MySQL để nghiệm thu khóa/FK/unique/deadlock. Test unit tập trung giá, state transition, encoding payload, quyền. HTTP tests kiểm CSRF/owner/validation; browser kiểm luồng, responsive, accessibility. Dùng PHPUnit/Pest sau khi chốt dependency; bản này không cài hoặc sinh test code.

MVP đạt khi khách có thể chọn suất, giữ ghế, trả sandbox, nhận vé/email và staff scan, đồng thời toàn bộ ca auth/seat/payment quan trọng đạt. Không có runtime bị cấm trong image/runtime sản phẩm; MySQL là DB duy nhất cho dữ liệu nghiệp vụ; source references không được đóng gói. Có record license/notice và nguồn asset. Có cách xem payment_reviews, refunds theo trạng thái, mail dead queue và restore backup. Ledger capture/refund đối chiếu được theo provider; không gọi một review là tiền đã hoàn.

## 6. Rollback và ranh giới an toàn khi tích hợp

| Thay đổi | Cách quay lại có kiểm soát |
| --- | --- |
| UI | Revert commit/view/assets; không thay schema để sửa giao diện |
| Schema chưa có giao dịch thật | Kiểm down migration trên database dùng thử; backup trước đổi dữ liệu |
| Schema đã có đơn/payment | Ưu tiên forward fix/expand-contract; không drop cột/bảng chứng từ để rollback |
| Payment adapter lỗi | Tắt lựa chọn provider cho đơn mới; vẫn nhận IPN/query của attempt đã tạo; không xóa attempt pending/unknown |
| Email lỗi | Dừng worker (`queue:work`): job chờ còn trong `jobs`; sửa rồi khởi động lại worker. Job hết lượt nằm trong `failed_jobs`, gửi lại bằng `php artisan queue:retry <uuid>`; gửi là at-least-once; không đổi booking về pending *(từ P8)* |
| TMDB lỗi | Tắt import, dùng catalog đã lưu; không làm gián đoạn bán vé |
| Refund chưa rõ kết quả | Giữ unknown và ngân sách đã reserve; không gửi lệnh mới hoặc xóa ledger để rollback; đối soát trước |
| Scheduler lỗi | Cảnh báo, restart; service vẫn kiểm expiry khi nhận request. Không dọn dữ liệu bằng xóa hàng sold |

## 7. Các điều kiện cần trước triển khai thật

Các quyết định mặc định để không chặn thiết kế: PHP 8.4/MySQL 8.4, giao diện Việt, nhiều rạp nhưng fixture nhỏ, hold 5 phút, thanh toán 10 phút và hard cap 15 phút, tối đa 8 ghế, chỉ standard/vip và VND, có hoàn tiền bù trừ thủ công được theo dõi, chưa refund API tự động; không hủy vé paid. Đây là đề xuất cần chốt D1–D4 tại architecture.md, không phải quyết định đã phê duyệt. Nếu thay phải sửa test và các tài liệu còn lại cùng lúc.

Đến bước API ngoài cần credential sandbox của chính chủ, URL IPN HTTPS có thể nhận callback, domain/sender mail được xác minh và quyền dùng TMDB/asset phù hợp. Không yêu cầu cung cấp secret trong chat; dùng môi trường cấu hình khi triển khai. Không cần các credential này để hoàn tất phân tích hiện tại.

Source main-project hiện chưa được cung cấp nên không có đánh giá code cũ hoặc data migration từ hệ PHP có sẵn. Repo tham khảo chưa chạy; không có test pass report, CVE audit hay chứng minh live payment. Bốn tài liệu là đầu ra hoàn chỉnh của nhiệm vụ phân tích; **dừng tại đây, không tự bắt đầu bước 1 trong lượt này**.


## 8. Kết quả rà soát r2 và cổng phê duyệt

Đã rà toàn bộ bốn tài liệu hiện hành; source index cũ gồm 82 đường dẫn/SHA/khoảng dòng hợp lệ, sau đó bổ sung thành 93 vị trí bằng chứng gồm frontend/README/comment/interface payment và cấu hình Docker. Đã đọc lại luồng trọng yếu, quét source cho refund và xác nhận giấy phép snapshot. Không chạy ứng dụng, không chạy test repo, không cài dependency, không gửi email hay gọi giao dịch. Tính khả thi được kết luận ở mức thiết kế, RUN vẫn chưa có.

Trước lập trình, cần chủ dự án chốt D1 (sandbox trước), D2 (5/10/15 phút, max8, min120s để mở cổng và atomic replace), D3 (strict deadline + refund bù trừ admin thủ công, không paid cancellation), D4 (guest/account và UI Lumière). Chi tiết/ảnh hưởng ở architecture.md; không yêu cầu xin lại quyền dùng stack người dùng đã chỉ định. Cập nhật bốn tài liệu đã được yêu cầu và không phụ thuộc phê duyệt các chính sách này.

Trước nghiệm thu cần test chạy thật các ca liên quan; trước tiền thật cần quyền merchant/refund, người vận hành đối soát, bằng chứng khả năng query/hoàn, tài sản hợp lệ và backup/restore. Việc thiếu các đầu vào production không chặn phân tích hoặc tạo prototype sandbox sau khi được giao triển khai.

<!-- Pinned source references -->

