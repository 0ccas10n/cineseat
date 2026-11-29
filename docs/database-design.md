# Thiết kế database MySQL thống nhất

Ngày rà soát: 16/10/2026. Bản r2. **Đặc tả thiết kế, chưa có migration/DDL và chưa tạo database.** Thiết kế này dùng cùng thuật ngữ và phạm vi trong architecture.md.

## 1. Quyết định nền tảng

MySQL 8.4, InnoDB, utf8mb4; ID nội bộ BIGINT UNSIGNED. ID công khai của hold/booking/ticket/attempt là chuỗi ngẫu nhiên đủ entropy, so sánh bằng collation ASCII binary; không coi ID khó đoán là thay thế authorization. Các khóa ngoại phải cùng kiểu dữ liệu và có index phù hợp.

Thời gian lưu DATETIME(6) theo UTC; connection MySQL đặt UTC, PHP đổi giờ hiển thị Asia/Ho_Chi_Minh. Session, hold, callback và scheduler dùng thời gian DB làm mốc quyết định; so với server_now trả từ API. Tiền là BIGINT số nguyên VND, không FLOAT/DOUBLE. Adapter VNPay chuyển amount_vnd × 100; MoMo dùng VND theo contract. Mức tiền tối đa và giới hạn số lượng phải kiểm trước nhân/cộng; PHP 64-bit và giới hạn nhỏ hơn tràn số.

Mọi bảng danh mục/nghiệp vụ có created_at, updated_at khi phù hợp. Trạng thái dùng VARCHAR ngắn + CHECK allowlist để dễ mở rộng migration; các quan hệ chéo không thể biểu đạt bằng CHECK phải dùng FK và transaction/service. Xóa danh mục đã có giao dịch bằng is_active/archived_at, không cascade xóa chứng từ. Không lưu số thẻ, OTP hay thông tin đăng nhập ví.

Nguồn ý tưởng: ViCinema có ghế/vé theo suất, booking aggregate, snapshot giá và nhiều payment attempt [V01] [V10] [V11]; Lumière có khoảng lịch phòng [L06]; Popcorn có metadata TMDB nhưng nhúng trong screening [P05] [P13]. Schema dưới đây được thiết kế mới, không đổi tên một schema của repo rồi import.

## 2. Quan hệ chính

~~~mermaid
erDiagram
    CINEMAS ||--o{ ROOMS : contains
    ROOMS ||--o{ SEATS : defines
    ROOMS ||--o{ SHOWTIMES : schedules
    MOVIES ||--o{ SHOWTIMES : plays
    SHOWTIMES ||--o{ SHOWTIME_SEATS : inventories
    SEATS ||--o{ SHOWTIME_SEATS : maps
    SEAT_HOLDS o|--o{ SHOWTIME_SEATS : holds
    BOOKINGS o|--o{ SHOWTIME_SEATS : allocates
    BOOKINGS ||--|{ BOOKING_ITEMS : snapshots
    BOOKINGS ||--o{ PAYMENT_TRANSACTIONS : attempts
    PAYMENT_TRANSACTIONS ||--o{ REFUNDS : compensates
    PAYMENT_TRANSACTIONS ||--o{ PAYMENT_REVIEWS : investigates
    BOOKING_ITEMS ||--o| TICKETS : issues
~~~

Sơ đồ chỉ thể hiện lõi, không thay thế dictionary bên dưới. seats mô tả ghế vật lý; showtime_seats mới là nơi quyết định có bán được ghế hay không. booking_items là lịch sử, tickets là vé đã phát; không trộn ba khái niệm thành một bảng.

## 3. Dictionary: identity và catalog

Ký hiệu: PK = khóa chính; FK = khóa ngoại; UQ = unique. Các trường là đặc tả, không phải SQL chạy được.

| Bảng | Cột chính | Ràng buộc/index |
| --- | --- | --- |
| roles | id PK; code VARCHAR(32); name VARCHAR(100) | UQ(code); seed customer/admin/staff. Permission cụ thể map trong cấu hình MVP, không cho client tự gửi role |
| users | id PK; email VARCHAR(254); password_hash VARCHAR(255); full_name VARCHAR(150); phone VARCHAR(20) NULL; status active/locked; email_verified_at NULL | UQ(email đã chuẩn hóa); không tái sử dụng email bằng soft delete một cách tùy ý |
| user_roles | user_id FK users; role_id FK roles | PK(user_id,role_id); chỉ cascade bảng nối khi thực sự xóa user chưa có chứng từ |
| user_sessions | id PK; sid_hash BINARY(32); user_id FK users NULL; payload BLOB; expires_at; revoked_at NULL; rotated_at NULL | UQ(sid_hash); index(expires_at), (user_id,revoked_at). Cookie chỉ giữ secret session ngẫu nhiên; payload server gồm CSRF. Không trả sid_hash cho browser; id nội bộ ổn định khi rotate cookie |
| cinemas | id PK; code VARCHAR(32); name VARCHAR(150); address VARCHAR(500); timezone VARCHAR(64); is_active | UQ(code); timezone mặc định Asia/Ho_Chi_Minh |
| rooms | id PK; cinema_id FK cinemas; code VARCHAR(32); name VARCHAR(100); row_count, col_count SMALLINT; layout_version INT; is_active | UQ(cinema_id,code); index(cinema_id,is_active); row/col > 0. Hàng room dùng làm mutex xếp lịch |
| seat_types | id PK; code standard/vip; name VARCHAR(50); is_active | UQ(code). Sweet box/ghế đôi chưa nằm trong MVP |
| seats | id PK; room_id FK rooms; seat_type_id FK seat_types; code VARCHAR(16); row_label VARCHAR(8); row_index, col_index SMALLINT; is_active | UQ(room_id,code), UQ(room_id,row_index,col_index), UQ(id,room_id). Tọa độ > 0 và trong layout do service kiểm |
| movies | id PK; tmdb_id INT NULL; slug VARCHAR(200); title/original_title; overview TEXT; duration_minutes SMALLINT; release_date DATE NULL; age_rating VARCHAR(16); poster_path/backdrop_path; trailer_key NULL; metadata_locale VARCHAR(10); metadata_synced_at NULL; status draft/published/archived | UQ(tmdb_id), UQ(slug); index(status,release_date). duration > 0 trước publish; TMDB thiếu runtime không tự mở bán |
| genres | id PK; tmdb_id INT NULL; name VARCHAR(80) | UQ(tmdb_id); không dùng tên tiếng Việt làm khóa bền vững |
| movie_genres | movie_id FK movies; genre_id FK genres | PK(movie_id,genre_id) |

Không lưu ghế “lối đi” như một ghế bán được; vị trí không có hàng seats tạo khoảng trống trên sơ đồ. Sơ đồ có thể xuất JSON từ seats và kích thước room nhưng JSON đó không làm nguồn tồn kho. Khi room đã có showtime công bố, không sửa/xóa tọa độ ghế; tạo phòng/layout mới hoặc quy trình đổi layout riêng. Không tự áp dữ liệu JSON/seed từ repo.

Phần cast/director có thể lưu metadata JSON đã chuẩn hóa trong movies ở MVP (chỉ hiển thị, không dùng FK); khi cần tìm kiếm theo người thì tách people/movie_credits ở giai đoạn sau. Chỉ cache trường cần dùng và tuân thủ điều khoản TMDB.

## 4. Dictionary: lịch, tồn ghế, giữ chỗ, booking

| Bảng | Cột chính | Ràng buộc/index |
| --- | --- | --- |
| showtimes | id PK; movie_id FK movies; room_id FK rooms; starts_at; ends_at; occupied_until; sales_open_at; sales_close_at; movie_title_snapshot; duration_minutes_snapshot; cleanup_minutes SMALLINT; layout_version; format VARCHAR(20); language VARCHAR(20); status draft/open/closed/cancelled/completed | UQ(id,room_id); index(room_id,status,starts_at,occupied_until), (movie_id,status,starts_at), (status,starts_at). starts_at < ends_at <= occupied_until; sales_open_at < sales_close_at <= starts_at |
| price_rules | id PK; cinema_id FK cinemas; seat_type_id FK seat_types; format; valid_from/valid_until; weekday_mask; local_start_time/local_end_time; price_vnd BIGINT; priority INT; is_active | price >= 0; index(cinema_id,is_active,valid_from,valid_until). Service reject hai rule cùng ưu tiên có khoảng áp dụng trùng. MVP có thể dùng một giá/loại ghế; giá được chốt khi publish suất. Hợp đồng chọn giá đã chốt — xem mục "Hợp đồng chọn giá" bên dưới |
| seat_holds | id PK; public_code VARCHAR(48); session_id FK user_sessions NULL; showtime_id FK showtimes; status active/consumed/released/expired; expires_at; hard_expires_at; created_at | UQ(public_code); UQ(id,showtime_id); index(status,expires_at), (session_id,status); active_session_id là generated = session_id khi active, ngược lại NULL; UQ(showtime_id,active_session_id). Active bắt buộc session_id khác NULL, session hợp lệ; expires_at <= hard_expires_at |
| showtime_seats | showtime_id, seat_id PK; room_id; seat_type_id FK seat_types; seat_code_snapshot; row/col_snapshot; row_index_snapshot SMALLINT UNSIGNED NULL; seat_type_snapshot; price_vnd; status available/held/pending_payment/sold/blocked; hold_id NULL; booking_id NULL; expires_at NULL; version BIGINT | FK(showtime_id,room_id) → showtimes(id,room_id); FK(seat_id,room_id) → seats(id,room_id); FK(hold_id,showtime_id) → seat_holds(id,showtime_id); FK(booking_id,showtime_id) → bookings(id,showtime_id); index(status,expires_at), (hold_id), (booking_id). Một hàng được tạo trước cho mỗi ghế khi publish. row_index_snapshot nullable + CHECK(NULL hoặc > 0): xem "Vị trí hàng vật lý" dưới |
| bookings | id PK; public_code VARCHAR(48); user_id FK users NULL; session_id FK user_sessions NULL; showtime_id FK showtimes; hold_id; customer_name/email/phone snapshots; subtotal_vnd; discount_vnd; total_vnd; currency CHAR(3); status pending_payment/confirmed/expired/cancelled; expires_at; confirmed_at NULL; confirmed_payment_id NULL; version BIGINT | UQ(public_code), UQ(hold_id), UQ(id,showtime_id); FK(hold_id,showtime_id) → seat_holds(id,showtime_id); index(user_id,created_at), (status,expires_at); FK(confirmed_payment_id,id) → payment_transactions(id,booking_id), thêm sau khi cả hai bảng có; total = subtotal - discount >= 0; currency = VND |
| booking_items | id PK; booking_id; showtime_id; seat_id; seat_code/seat_type/ticket_type snapshots; unit_price_vnd; discount_vnd; final_price_vnd | FK(booking_id,showtime_id) → bookings(id,showtime_id); FK(showtime_id,seat_id) → showtime_seats; UQ(booking_id,seat_id); UQ(id,booking_id,showtime_id,seat_id); final = unit - discount >= 0. Mỗi hàng là một ghế, không có quantity vé |
| concessions | id PK; sku VARCHAR(64); name VARCHAR(150); price_vnd; image_path NULL; is_active | UQ(sku); price >= 0. MVP chỉ bán item có sẵn, chưa làm quản lý kho nguyên liệu |
| booking_concessions | id PK; booking_id FK bookings; concession_id FK concessions; sku/name snapshots; quantity INT; unit_price_vnd; line_total_vnd | UQ(booking_id,concession_id); quantity 1..20 theo chính sách; line_total = qty × unit_price. Giới hạn tổng tiền trong service |

### Điều kiện hàng showtime_seats

- available/blocked: hold_id, booking_id, expires_at đều NULL.
- held: hold_id khác NULL; booking_id NULL; expires_at khác NULL, khớp hạn hold.
- pending_payment: hold_id và booking_id khác NULL; expires_at bằng hạn booking, cùng showtime. Hold chuyển consumed.
- sold: booking_id khác NULL; expires_at NULL; hold_id có thể giữ liên kết truy vết consumed, không cấp quyền giữ chỗ nữa.

Các điều kiện NULL/state thực hiện CHECK; việc trạng thái hold/booking có hợp lệ và thời gian đã qua hay chưa kiểm bên service trong transaction. Không dùng CHECK chứa NOW() làm cơ chế expiry.

Không đặt UQ(showtime_id,seat_id) trên booking_items xuyên tất cả đơn: một đơn hết hạn rồi người khác đặt phải giữ lại được cả hai lịch sử. PK tại showtime_seats ngăn tồn kho kép; chỉ hàng đó lưu allocation hiện hành. Không có FK vòng giữa bookings và showtime_seats: inventory tham chiếu bookings, còn bookings tham chiếu hold/suất; booking_items được tạo sau cả hai. Chỉ FK confirmed_payment_id của bookings tạo phụ thuộc ngược tới payment_transactions; thêm FK này sau cùng. Không tắt foreign_key_checks để che sai thứ tự.

### Vị trí hàng vật lý — `row_index_snapshot`

`row_label_snapshot` chỉ là **nhãn**, không phải vị trí: phòng có hành lang/lối đi thì thứ tự nhãn không khớp thứ tự hàng vật lý. `row_index_snapshot` chụp lại `seats.row_index` (SMALLINT UNSIGNED, CHECK `> 0`) tại đúng thời điểm inventory được tạo, để sơ đồ bán tái dựng đúng hình hạng giống lúc publish.

- **Nullable, không backfill.** Inventory đã tồn tại không có nguồn lịch sử đáng tin cậy; đọc `seats` hiện tại để điền vào dữ liệu quá khứ là sai về snapshot (layout có thể đã đổi sau lúc publish). Dữ liệu cũ giữ `NULL`.
- CHECK chỉ ràng buộc giá trị **có mặt**: `NULL` hoặc `> 0`.
- **Consumer chọn chế độ cho CẢ suất, không so từng cặp ghế.** Sắp xếp theo `row_index_snapshot` chỉ khi snapshot đầy đủ, hợp lệ và nhất quán:
  1. mọi ghế có giá trị và thuộc miền cột;
  2. mỗi nhóm hàng (theo quy tắc nhãn hiện tại) chỉ có **một** `row_index`;
  3. một `row_index` không đại diện cho **nhiều** nhóm hàng khác nhau.
  Trong suất thỏa cả ba, sắp xếp hàng theo `row_index_snapshot`. Mọi trường hợp còn lại — toàn NULL, trộn NULL/không-NULL, hay mâu thuẫn — **cả suất** sắp theo thứ tự tự nhiên của `row_label_snapshot` như trước. Không chuyển qua lại giữa hai cách theo từng cặp ghế, không gộp hai nhóm hàng chỉ vì cùng `row_index`, không tách một nhóm hàng vì thiếu snapshot ở vài ghế, và không chuẩn hoá nhãn theo cách âm thầm nhập các hàng khác nhau.
- Khi có `row_index_snapshot`, hàng vẫn được **nhận diện** bằng `row_label_snapshot` (đó là nhãn hiển thị); `row_index_snapshot` chỉ quyết định thứ tự. Tie-break vẫn giữ `col_index` rồi `seat_id`.
- Batch này **chỉ cải thiện thứ tự hàng**. Không dựng hàng trống cho hành lang, không lấy `rooms.row_count/col_count` hiện tại để tái dựng kích thước layout lịch sử. Khoảng trống **cột** vẫn do `col_index_snapshot` dựng lỗ hổng đúng chỗ.

Giá chốt trong showtime_seats khi mở bán; không sửa giá cho suất đang có hold/booking ở MVP. MVP discount = 0: subtotal_vnd = tổng booking_items.unit_price_vnd + booking_concessions.line_total_vnd; discount_vnd = 0; total_vnd = subtotal_vnd = tổng booking_items.final_price_vnd + đồ ăn. Sau này thêm discount phải quy định phân bổ để tránh trừ hai lần. Rule student/reduced/promotion cần tiêu chí xác minh riêng trước khi mở. Không nhận unit_price/total từ client.

## 5. Dictionary: tiền, vé, tác vụ, audit

| Bảng | Cột chính | Ràng buộc/index |
| --- | --- | --- |
| payment_transactions | id PK; public_code; booking_id FK bookings; provider momo/vnpay/fake/payos (fake chỉ dev/test — Q7, migration 009; payos — Q17, migration 2026_11_29_000004); merchant_account_code; protocol_version; merchant_ref; gateway_transaction_id NULL; amount_vnd (tiền yêu cầu); captured_amount_vnd NULL (tiền đã thu xác minh); currency; status creating/pending/unknown/succeeded/failed/expired; gateway_expires_at NULL; local_closed_at NULL; request_id; provider_created_at; provider_created_at_raw; payment_url_ciphertext NULL; encryption_key_id; provider_paid_at NULL; captured_observed_at NULL; last_queried_at NULL; next_reconcile_at NULL; reconciliation_state pending/settled/manual_review; reconcile_locked_until NULL; reconcile_locked_by NULL; failure_code NULL; version; active_booking_id GENERATED STORED NULL (booking_id khi status creating/pending/unknown, migration 009) | UQ(public_code), UQ(provider,merchant_account_code,merchant_ref), UQ(provider,merchant_account_code,gateway_transaction_id), UQ(request_id), UQ(id,booking_id), UQ(active_booking_id); index(booking_id,created_at), (reconciliation_state,next_reconcile_at). amount > 0; currency = VND; captured NULL hoặc > 0; status succeeded bắt buộc captured khác NULL, failure/expired không chứng minh capture bằng 0. Không gateway cho đơn 0đ trong MVP |
| payment_notifications | id PK; provider; event_key BINARY(32); merchant_ref; transaction_id FK payment_transactions NULL; source ipn/query; observed_amount_vnd NULL; signature_valid BOOL; payload_hash BINARY(32); safe_payload JSON; received_at; processed_at NULL; result_code | UQ(provider,event_key); index(transaction_id,received_at). event_key từ các field nghiệp vụ đã chuẩn hóa và trạng thái provider; không dedupe chỉ theo merchant_ref vì còn pending→success |
| payment_reviews | id PK; transaction_id FK payment_transactions; reason late_capture/duplicate_capture/amount_mismatch/unknown_outcome; status open/investigating/refund_required/resolved; resolution_code NULL; action_reference NULL; notes; resolved_by FK users NULL; resolved_at NULL | UQ(transaction_id,reason); index(status,created_at). Không tự đánh dấu đã refund khi chưa có refunds.succeeded và bằng chứng tài chính; review resolved cần resolution_code/bằng chứng |
| refunds | id PK; public_code; transaction_id FK payment_transactions; review_id FK payment_reviews; amount_vnd; currency; refund_ref; provider momo/vnpay/fake/payos; merchant_account_code; provider_refund_id NULL; execution_mode manual; reason; status requested/approved/processing/unknown/succeeded/failed/rejected/cancelled; requested_by FK users NULL; approved_by FK users NULL; executed_by FK users NULL; evidence_reference NULL; provider_result_code NULL; provider_refunded_at NULL; confirmed_at NULL; lease_until NULL; next_check_at NULL; version | UQ(public_code), UQ(refund_ref), UQ(provider,merchant_account_code,provider_refund_id); index(transaction_id,status), (status,next_check_at). amount > 0; currency VND; CHECK provider ∈ {momo,vnpay,fake} (`ck_refunds_provider`, thêm ở migration 009 — 004 chưa CHECK cột này). Transaction gốc, provider/merchant và review phải khớp do service kiểm. Số tiền đang cam kết/đã hoàn bị chặn ở tổng cấp transaction, không chỉ CHECK mỗi dòng |
| tickets | id PK; public_code; booking_item_id; booking_id; showtime_id; seat_id; qr_token_hash BINARY(32); qr_token_ciphertext BLOB; state issued/checked_in/void; qr_key_id; issued_at; checked_in_at NULL; checked_in_by FK users NULL | UQ(public_code), UQ(booking_item_id), UQ(showtime_id,seat_id), UQ(qr_token_hash); FK(booking_item_id,booking_id,showtime_id,seat_id) → booking_items tương ứng. MVP không hủy/resell vé paid; nếu mở rộng phải thay UQ bằng mô hình active entitlement có lịch sử |
| booking_access_tokens | id PK; booking_id FK bookings; token_hash BINARY(32); purpose view_booking; expires_at; revoked_at NULL | UQ(token_hash); index(booking_id,purpose). Dùng cho khách mở liên kết email trên thiết bị khác; không phải token hủy đơn hay check-in |
| outbox_messages | id PK; event_type; aggregate_type/id; dedupe_key; payload_ciphertext BLOB; key_id; status pending/processing/sent/dead; attempts; available_at; locked_until NULL; locked_by NULL; provider_message_id NULL; last_error NULL; created_at; sent_at NULL | UQ(dedupe_key), index(status,available_at), (status,locked_until). Payload có thể chứa token cần gửi nên mã hóa, TTL/retention ngắn |
| idempotency_keys | id PK; actor_scope_hash BINARY(32); route VARCHAR(100); key_hash BINARY(32); request_hash; status processing/completed/failed; resource_type/id NULL; lease_until NULL; lease_token BINARY(16) NULL (fencing token, đổi mỗi lần claim/takeover, NULL khi completed/failed); expires_at; http_status NULL | UQ(actor_scope_hash,route,key_hash). Same key khác payload → 409. Chỉ tham chiếu response/resource an toàn, không lưu nguyên secret response |
| audit_logs | id PK; actor_user_id FK users NULL; actor_kind guest/user/staff/system; action; entity_type/id; before_safe JSON NULL; after_safe JSON NULL; request_id; ip_truncated NULL; created_at | index(entity_type,entity_id,created_at), (actor_user_id,created_at). Append-only qua app (`AuditLogger` chỉ INSERT, trong transaction của caller), redaction PII/secret: allowlist field theo entity_type, denylist khoá nhạy cảm (password/token/signature/hash/csrf…) thắng allowlist, che email/điện thoại một phần. `actor_kind = staff` là nhóm back-office gồm cả admin và staff; role tại thời điểm hành động không được snapshot nên không phục dựng được sau khi `user_roles` thay đổi (bảng này không lưu lịch sử). `request_id` do server sinh (không nhận từ client); `ip_truncated` từ REMOTE_ADDR cắt IPv4 /24, IPv6 /48 (F1b) |

Tối đa một attempt đang xử lý mỗi booking: generated active_booking_id = booking_id khi status thuộc creating/pending/unknown, ngược lại NULL; UQ(active_booking_id). MySQL không dùng partial unique index của PostgreSQL. Khi attempt chuyển succeeded nó không nằm trong tập active, nên không cần đóng attempt khác để tránh lỗi unique; việc đóng cửa sổ attempt thừa là quy tắc chống thu hai lần và vẫn phải đối soát khả năng đã thu tiền. Giữ confirmed_payment_id của booking trỏ tới attempt thắng, không thay bằng một attempt đến muộn. Cột và UQ này được tạo ở migration `2026_11_16_009_payment_provider_fake` (004 chưa có).

MVP có sổ refunds và admin workflow bù trừ, **chưa có API refund tự động**. Payment.status succeeded mô tả đã thu tiền, giữ nguyên cả sau refund; số tiền còn giữ (gross, chưa trừ phí provider) = captured_amount_vnd − tổng refunds.succeeded.amount_vnd. Capture chưa xác minh là NULL/unknown, không tính như 0 cho đối soát. Trạng thái refund được tổng hợp riêng, không biến booking thành payment_review/refunded và không tự giải phóng ghế. Review là công việc điều tra, không phải chứng từ hoàn tiền.

Thông tin query phải lưu bền vững: merchant account/protocol, merchant_ref, request_id, thời gian tạo đã gửi provider ở UTC và chuỗi timezone gốc (VNPay query cần vnp_TransactionDate của lần tạo). Secret lấy từ cấu hình theo merchant, không lưu ở bảng. gateway_expires_at được phép NULL khi provider chưa trả hoặc contract chưa cho kiểm soát, không giả định bằng booking.expires_at.

Booking confirmed bắt buộc confirmed_payment_id khác NULL, còn pending_payment/expired/cancelled phải NULL bằng CHECK; succeeded/đúng amount/same booking được kiểm trong transaction, composite FK bảo vệ cùng booking.

Snapshot đơn/vé không đổi theo lần import TMDB sau. QR/token mã hóa có key_id để xoay khóa, raw token không log. Link guest chỉ đọc, không có quyền cancel/check-in/refund. Login rotate cookie secret nhưng giữ user_sessions.id ổn định; old secret vô hiệu. Khi logout/revoke không giữ quyền guest cũ, hold sẽ tự hết hạn; gắn guest booking vào user chỉ khi có bằng chứng chính session hợp lệ, không chỉ khớp email. Actor scope của idempotency dựa ID nội bộ ổn định, không dựa secret cookie thay đổi.

## 6. Chuẩn khóa và phạm vi transaction

Tham khảo [MySQL locking reads](https://dev.mysql.com/doc/refman/8.4/en/innodb-locking-reads.html): dùng locking read bên trong transaction với autocommit phù hợp. Không cho rằng một SELECT thông thường sẽ bảo vệ lần UPDATE sau. Chốt transaction isolation READ COMMITTED cho nghiệp vụ, kết hợp khóa tường minh và unique constraints; kiểm thử trên MySQL thật, không thay bằng SQLite.

**MVP chọn khóa hàng showtimes làm mutex cho toàn bộ thay đổi allocation của một suất.** Đây là lựa chọn đơn giản, dễ chứng minh chống trùng nhiều ghế và dễ bảo vệ hạn/booking. Các suất khác vẫn xử lý song song. Sau đó khóa hold/booking/attempt và các hàng showtime_seats cần đổi theo ID tăng dần. Khi cần nhiều booking (như đối soát), luôn cùng thứ tự ID; tránh thao tác nhiều suất trong một transaction.

Thứ tự chuẩn: room nếu thao tác lịch → showtime → hold → booking → payment attempt (ID tăng dần) → showtime_seats (seat_id tăng dần) → ticket/outbox. Những bước không liên quan được bỏ qua. Với endpoint chỉ biết merchant_ref/booking_code, tra ID trước bằng đọc không khóa, sau đó bắt đầu transaction và đọc/validate lại dưới khóa. Worker không khóa attempt trước rồi quay lại khóa showtime. Check-in theo showtime → booking → ticket, xác minh suất/đơn còn hợp lệ; không được khóa ticket trước rồi quay ngược thứ tự. Refund theo showtime → booking → payment transaction → review/refunds theo ID; không khóa refund trước rồi lấy khóa payment.

Sau khi lấy được khóa showtime, đọc DB UTC clock bằng một statement mới rồi dùng mốc đó để so hạn; không dùng timestamp đã lấy trước lúc chờ khóa. Khóa mutex không được giữ trong khi gửi HTTP/email/TMDB. Deadlock/lock timeout phải rollback toàn bộ, retry hữu hạn với jitter cho thao tác idempotent; không retry mù một lần gọi gateway. Phiên PHP phải giải phóng lock session sau khi đọc auth/CSRF để polling nhiều tab không chặn nhau.

### A. Công bố suất chiếu

**Hợp đồng chọn giá (`PriceRuleService::resolve`)** — đã chốt, hiện thực trong `app/Services/PriceRuleService.php`:

1. Mốc áp giá là `showtimes.starts_at`, KHÔNG phải thời điểm publish. Mọi mốc thời gian do caller truyền vào; service không đọc đồng hồ hệ thống và không dùng timezone mặc định của server. `cinemas.timezone` là tham số tường minh, caller chịu trách nhiệm truyền đúng timezone của rạp; timezone không hợp lệ thì báo lỗi, không fallback.
2. `valid_from`/`valid_until` lưu UTC ở độ chính xác DATETIME(6); khoảng hiệu lực là **nửa mở `[valid_from, valid_until)`**. Một cận NULL = không giới hạn về phía đó; hai cận có mặt phải thỏa `valid_from < valid_until`.
3. `format` so khớp **chính xác, phân biệt hoa/thường**, không tự trim/uppercase. Vì cột dùng collation `utf8mb4_0900_ai_ci` (không phân biệt hoa/thường), điều kiện `format` KHÔNG đưa vào SQL — service so trong PHP để không phụ thuộc collation và không cần `COLLATE`/`BINARY`.
4. Chọn ứng viên theo `cinema_id`, `seat_type_id`, `format` và `is_active = 1`. Ngày giờ địa phương lấy từ `starts_at` quy đổi sang `cinemas.timezone`.
5. `weekday_mask`: NULL = mọi ngày; 0 = không ngày nào; **bit 0 = Thứ Hai … bit 6 = Chủ Nhật**; miền hợp lệ 0..127.
6. Cặp giờ: hai đầu NULL = không lọc giờ; **chỉ một đầu NULL = cấu hình hỏng**; **hai đầu bằng nhau = cấu hình hỏng** (nên `00:00`→`00:00` KHÔNG dùng để nói "cả ngày"); `start < end` = `[start, end)`; `start > end` = giờ `>= start` HOẶC `< end` (khoảng qua nửa đêm). Giá trị không phải giờ trong ngày hợp lệ (vd `838:59:59` mà MySQL `TIME` vẫn nhận) là cấu hình hỏng, không được coi là NULL.
7. Với khoảng giờ qua nửa đêm, `weekday_mask` tính theo **ngày địa phương thực tế của `startsAt`**, không suy ra ngày lặp lại ở phần sau nửa đêm. Ví dụ mask Chủ Nhật + `22:00`→`02:00`: Chủ Nhật 23:00 khớp, Thứ Hai 01:00 không khớp.
8. Trong các rule khớp, `priority` **lớn nhất thắng**. Từ hai rule ở mức cao nhất trở lên → `IndeterminatePriceException` (`TIE`), kể cả chúng có cùng giá; KHÔNG tie-break bằng `valid_from`/`id`. Rule đồng hạng ở mức thấp hơn không làm mất hiệu lực của rule thắng duy nhất ở mức cao nhất.
9. Mọi ứng viên đã khớp chiều cơ bản được kiểm tra cấu hình **trước** khi xét khớp thời gian; ứng viên hỏng → `IndeterminatePriceException` (`BROKEN_RULE`) chứ KHÔNG âm thầm bị bỏ để rơi xuống giá khác. Rule `is_active = 0` hoặc thuộc chiều cơ bản khác không bao giờ chặn resolve. Ba nguyên nhân được phân biệt qua `IndeterminatePriceException::reason()`: `MISSING` (thiếu giá) / `TIE` (đồng hạng) / `BROKEN_RULE` (cấu hình hỏng).
10. Tiền trả về là `int` VND, không float. `price_vnd = 0` từ rule hợp lệ là một **giá hợp lệ**, khác với "thiếu giá" (`MISSING`). Giá trị phải là số nguyên không âm trong miền `int` PHP, kiểm trước khi cast để không cắt phần thập phân hay tràn im lặng.
11. Service KHÔNG begin/commit/rollback transaction của caller. `ShowtimePublisher` (đã hiện thực, xem A.2) sở hữu transaction và tự rollback khi gặp `IndeterminatePriceException`, **giữ nguyên** reason gốc của exception đó.
12. DB không có UNQ nào trên `price_rules` và không thêm trong giai đoạn này: việc chống hai rule chèn đồng thời cùng khoảng ở tầng admin là việc của batch quản trị, không phải của resolver.

**Quy trình công bố một suất** — sau khi đã chốt được giá ở hợp đồng trên:

1. Khóa room; tính ends_at và occupied_until từ duration snapshot + cleanup, không từ runtime metadata sẽ bị sửa sau này.
2. Query mọi lịch chưa cancelled trong cùng phòng: overlap nếu new_start < existing_occupied_until và new_occupied_until > existing_start. Xét cả lịch qua nửa đêm, cả hai ngày và lịch đã closed nhưng chưa chiếu xong.
3. Validate format, cửa sổ bán, thời gian tương lai, layout/seat active và giá đủ cho mỗi ghế. Hai request cùng phòng phải dùng cùng mutex room.
4. Tạo showtime và toàn bộ showtime_seats trong cùng transaction; chuyển open khi đủ inventory. Một số ghế inactive thành blocked hoặc không được đưa vào tồn bán theo chính sách đã chọn; MVP đưa vào blocked để hiển thị rõ.
5. Hủy/đổi lịch đã có confirmed booking hoặc vé issued/checked_in bị chặn ở MVP; chưa có quy trình refund thì không release ghế paid bằng một API admin thông thường.

#### A.1. Chốt giá nhiều loại ghế cùng lúc (`PriceRuleService::resolveForSeatTypes()`)

1. Đầu vào: `cinemaId`, danh sách `seatTypeIds`, `format`, `startsAt`, `cinemaTimezone`. Đầu ra: map `seat_type_id => price_vnd` (`int` VND). Danh sách ID chỉ nhận số nguyên dương; trùng bị loại, sắp tăng dần. Danh sách rỗng trả map rỗng mà **không** query.
2. Đọc candidate bằng **MỘT** `SELECT ... WHERE cinema_id = ? AND seat_type_id IN (...) AND is_active = 1` (`PriceRule::findActiveCandidatesForSeatTypes()`). KHÔNG lọc `format`/thời gian/weekday/giờ địa phương ở SQL — giữ nguyên nguyên tắc "không lọc mất rule hỏng". Chia nhóm theo `seat_type_id` **trong service**, không query lại từng loại ghế.
3. Thuật toán chọn giá được tách ra helper private `resolveFromCandidates()` để `resolve()` và API batch dùng **chung** — không nhân bản logic, không có public `resolveFromCandidates()`.
4. Loại ghế **không có candidate** vẫn phải ném `MISSING` (không bị âm thầm bỏ khỏi map). Bất kỳ loại ghế nào lỗi (`MISSING`/`TIE`/`BROKEN_RULE`) ⇒ **toàn lời gọi** ném exception, KHÔNG trả kết quả một phần. Nhiều loại ghế cùng lỗi ⇒ xử lý theo ID tăng dần nên lỗi báo ra là xác định.
5. **Mức nhất quán thực tế:** mọi loại ghế trong một lời gọi batch dùng chung read view của **một** statement đọc `price_rules`. Đây KHÔNG phải snapshot chung với `showtime_seats`/`movies`/`cinemas`/`rooms` hay với `price_rules` ngoài lời gọi đó. KHÔNG `FOR UPDATE`, KHÔNG đổi isolation của hệ thống, KHÔNG sở hữu transaction của caller (caller tự rollback).

#### A.2. Công bố suất chiếu (`ShowtimePublisher::publish()`) — đã hiện thực

Hiện thực trong `app/Services/ShowtimePublisher.php` + `app/Services/PublishException.php`. API: `publish(int $showtimeId): array` ⇒ `['outcome' => 'created'|'already_open', 'showtimeId' => int, 'totalSeats' => int]`. Không DTO/interface mới.

**Trình tự transaction và khóa (đúng thứ tự này):**

1. Kiểm tra `$pdo->inTransaction()` **trước mọi SQL** — đang có transaction của caller thì từ chối (`CALLER_TRANSACTION`) và **không** đụng transaction đó.
2. Pre-read `showtimes.room_id` **ngoài transaction** (không khóa). Không tồn tại ⇒ `NOT_FOUND`, xử lý **trước** `SET TRANSACTION` ⇒ không mở transaction cho suất không có.
3. `SET TRANSACTION ISOLATION LEVEL READ COMMITTED` **ngay trước** `BEGIN` — isolation của transaction này, **KHÔNG** đổi isolation toàn hệ thống (đã đo: `@@global.transaction_isolation` vẫn `REPEATABLE-READ` sau khi chạy).
4. Khóa **phòng** (`SELECT id, … FROM rooms WHERE id = ? FOR UPDATE`), rồi khóa **suất** (`SELECT … FROM showtimes WHERE id = ? FOR UPDATE`) — **hai truy vấn riêng**, không JOIN khóa cinema/movie ngoài ý muốn.
5. Đọc lại `room_id` **sau** khi khóa suất. Khác giá trị ban đầu ⇒ `ROOM_CHANGED` + rollback, **không** tiếp tục dưới khóa phòng cũ.

**Nhánh replay / state — PHẢI phân nhánh TRƯỚC mọi validation dành cho tạo mới:**

| `status` | inventory | Kết quả |
|---|---|---|
| `draft` | 0 | tạo mới ⇒ `created` |
| `draft` | > 0 | `INCONSISTENT_STATE` (lần publish trước đã chết giữa chừng — publisher **không** tự sửa, **không** xoá dòng cũ) |
| `open` | > 0 | `already_open` — commit transaction rỗng, ghi **0** dòng, giữ nguyên mọi dòng `held`/`sold` |
| `open` | 0 | `INCONSISTENT_STATE` |
| `closed` / `completed` / `cancelled` | bất kỳ | `INCONSISTENT_STATE` |

Replay phải phân nhánh trước vì lần publish đầu **đã chốt** những thứ đó rồi và inventory đã tồn tại là chân lý: phim `archived`, rạp/phòng `inactive`, suất đã bắt đầu, giá đã đổi hay layout đã đổi đều **KHÔNG** làm replay thất bại. Nếu validate nguồn trước, một lần publish lại sau khi phim bị archive sẽ hỏng suất đang bán.

`already_open` chỉ bảo đảm **"suất đang open và có ≥ 1 dòng inventory"** — **KHÔNG** bảo đảm inventory đầy đủ, **KHÔNG** so với layout vật lý hiện tại.

**Điều kiện cho lần publish đầu:** phim `published`; rạp + phòng `active`; `starts_at > DB now` (đọc bằng statement mới **sau** khi đã có khóa); `starts_at < ends_at <= occupied_until`; `sales_open_at < sales_close_at <= starts_at` (cột sales NULL ⇒ không đủ điều kiện); phòng có ghế và có **ít nhất một** ghế active; ánh xạ `row_label ⇄ row_index` nhất quán trên **TOÀN BỘ** tập ghế, gồm cả inactive (mỗi nhãn hàng chỉ có **một** `row_index`, và một `row_index` không đại diện cho nhiều nhãn hàng khác nhau) — vì ghế inactive vẫn hiện trên sơ đồ và làm hỏng chế độ sắp hàng của cả suất.

**Snapshot:** ghi **toàn bộ** ghế trong phòng. Ghế active ⇒ trạng thái ban đầu `available` + giá từ API batch. Ghế inactive ⇒ `blocked` + `price_vnd = 0` (MVP đưa vào `blocked` để hiển thị rõ). `row_index_snapshot` bắt buộc phải có. `seat_type_snapshot` lấy `seat_types.name` (chuỗi hiển thị tự do, schema không chốt phải là `code`).

**Snapshot phim (`movie_title_snapshot`, `duration_minutes_snapshot`) đã được ghi lúc TẠO suất** — publisher **KHÔNG** tính lại từ `movies.duration_minutes` hiện tại và **không** sửa hai cột đó. Tính lại sẽ phá đúng tính chất snapshot mà bán vé dựa vào.

**Overlap:** cùng phòng; mọi status trừ `cancelled`; loại chính showtime đang publish; khoảng chiếm **nửa mở**: `other.starts_at < current.occupied_until AND other.occupied_until > current.starts_at`. Hai khoảng **tiếp giáp được phép**; lấn 1 micro thì trùng. Query này là **plain consistent SELECT**, **KHÔNG phải locking read** — đọc dưới READ COMMITTED nên thấy trạng thái commit mới nhất tại thời điểm statement chạy. Tuần tự hoá đến từ X-lock trên `rooms` **trong protocol này**, **KHÔNG** phải từ constraint của DB: writer không khóa phòng vẫn có thể chen suất trùng giữa lần đọc và lúc commit. Publisher **không** đặt quy định cho writer khác.

**Mức bảo đảm nguồn (nói rõ, không nói quá):** mỗi tập nguồn (`rooms`/`showtimes`/`seats`/`cinemas`/`movies`/`price_rules`) được đọc **đúng một lần** và dùng lại. Dưới READ COMMITTED mỗi statement có read view riêng ⇒ các tập **KHÔNG phải** một snapshot chung; writer không tuân thủ protocol vẫn có thể đổi nguồn giữa các statement. Giá: `resolveForSeatTypes()` dùng chung read view của **một** statement đọc `price_rules` cho **mọi** loại ghế active (KHÔNG gọi `resolve()` trong vòng lặp từng ghế); **KHÔNG** `FOR UPDATE` `price_rules`.

**Lỗi:** `IndeterminatePriceException` **giữ nguyên** reason gốc (`MISSING`/`TIE`/`BROKEN_RULE`) — re-emit, **KHÔNG** blanket-wrap mọi lỗi thành một mã. Chỉ rollback transaction publisher **đã mở** và còn active; **không** commit/rollback transaction của caller. Phân biệt 4 tình huống: lỗi trước commit và rollback được xác nhận; **rollback thất bại**; lỗi tại commit khiến kết quả **chưa xác định** (`COMMIT_OUTCOME_UNKNOWN`); dữ liệu bất nhất **đã tồn tại từ trước** (`INCONSISTENT_STATE`). Không retry khi commit chưa rõ kết quả; không khuyên dùng lại connection đã hỏng để phân giải.

**Affected-row của `markOpen()` phải được kiểm:** `markOpen()` trả số dòng bị ảnh hưởng. 0 ⇒ dòng không còn ở `draft` ⇒ KHÔNG được commit: nếu commit thì suất vẫn `draft` **nhưng đã có inventory** ⇒ lần publish sau rơi vào nhánh `draft` + inventory > 0 và bị từ chối **vĩnh viễn**. Phải ném `INCONSISTENT_STATE` để rollback cả inventory.

**Lỗi commit phải báo là "chưa biết", không phải "chắc chắn chưa publish":** lỗi commit **không** cho biết server đã ghi WAL hay chưa (server có thể đã nhận và commit xong rồi mất xác nhận qua mạng ⇒ dữ liệu ĐÃ publish; hoặc chưa nhận gì ⇒ chưa publish). Vì vậy commit lỗi phải ném `COMMIT_OUTCOME_UNKNOWN` với thông điệp "chưa biết", **không** phải lỗi thường — nếu báo lỗi thường, caller dễ hiểu là "chưa publish" rồi publish lại, và nếu cơ chế lần lại không idempotent thì sẽ sinh trùng. **Không retry** commit. Với đường `already_open` (transaction rỗng, không có DML) thì dữ liệu suất không đổi, nhưng connection vẫn không còn tin được ⇒ vẫn `COMMIT_OUTCOME_UNKNOWN` và nói rõ là không có thay đổi dữ liệu nào.

**Lý do nghiệp vụ** (`PublishException::reason()`): `NOT_FOUND`, `INCONSISTENT_STATE`, `ROOM_CHANGED`, `CALLER_TRANSACTION`, `ROOM_BUSY`, `MOVIE_NOT_PUBLISHED`, `CINEMA_INACTIVE`, `ROOM_INACTIVE`, `STARTS_IN_PAST`, `INVALID_TIME_WINDOW`, `NO_SEATS`, `NO_ACTIVE_SEAT`, `INVALID_ROW_MAPPING`, `SEAT_TYPE_INACTIVE`, `COMMIT_OUTCOME_UNKNOWN`.

### A.3. Tạo suất chiếu (`ShowtimeCreator::createDraft()`) — đã hiện thực

Hiện thực trong `app/Services/ShowtimeCreator.php` + `app/Services/CreateShowtimeException.php`. Đây là **nửa đầu** của cặp tạo/công bố A.2, KHÔNG phải một lát dọc HTTP hoàn chỉnh — chưa có route/controller/UI nào gọi tới nó.

API: `createDraft(movieId, roomId, startsAt, salesOpenAt, salesCloseAt, format, language, cleanupMinutes): int` ⇒ `showtimes.id` mới. Không DTO/interface mới. Mọi mốc thời gian là `DateTimeImmutable`, **tường minh** (không có default ẩn cho cửa sổ bán); chuẩn hoá sang UTC `DATETIME(6)` khi bind, giữ microsecond, KHÔNG suy diễn từ `date_default_timezone_get()` và không đổi timezone toàn cục.

**Phạm vi:** chỉ ghi MỘT dòng `showtimes` ở trạng thái `draft` + snapshot `movie_title_snapshot`/`duration_minutes_snapshot`/`layout_version`. **KHÔNG** tạo `showtime_seats` — inventory là việc của publisher ở lời gọi kế tiếp.

**Trình tự transaction và khóa (đúng thứ tự này):**

1. Validate input (`movieId`/`roomId` > 0, `format`/`language` khác rỗng và vừa `VARCHAR(20)`, `0 <= cleanupMinutes <= 65535`) — chặn **trước mọi SQL**, kể cả trước kiểm tra `inTransaction()`; lỗi ở bước này không mở transaction.
2. Kiểm tra `$pdo->inTransaction()` ⇒ `CALLER_TRANSACTION`, **không** đụng transaction của caller.
3. `SET TRANSACTION ISOLATION LEVEL READ COMMITTED` ngay trước `BEGIN` — isolation của transaction này, **KHÔNG** đổi isolation toàn hệ thống.
4. **Khóa phòng** (`rooms.lockById()`, `FOR UPDATE`) — phòng là mutex xếp lịch. Khóa **trước** khi kiểm tra overlap và trước khi INSERT. Đây là bước duy nhất giữ khóa: creator **không** khóa `movies`/`cinemas` (publisher hiện cũng không khóa `movies`), nên **không** mô tả "room → movie" là lock order chung đã có của publisher.
5. Đọc `cinemas` bằng truy vấn rõ ràng, **không JOIN, không `FOR UPDATE`**; đọc `movies` **đúng một lần** (`Movie::findById()`) rồi dùng chính dữ liệu đó cho cả kiểm tra `published`, kiểm tra duration và chụp snapshot.
6. Tính `ends_at = starts_at + duration_minutes_snapshot`, rồi `occupied_until = ends_at + cleanup_minutes` — từ **snapshot**, không từ runtime metadata.
7. `starts_at > DB now`, đọc bằng statement **mới** sau khi đã có khóa.
8. Overlap bằng **cùng query** của publisher (`Showtime::findOverlapping()` với `$showtimeId = 0`, vì suất mới chưa có id nên không có dòng nào để loại trừ) — **KHÔNG** sao chép thuật toán overlap. Có xung đột ⇒ `ROOM_BUSY`, **không** INSERT.
9. INSERT một dòng `showtimes` rồi commit và trả id.

**Overlap:** cùng phòng; mọi status trừ `cancelled`; khoảng chiếm **nửa mở**; hai khoảng **tiếp giáp được phép**, lấn 1 micro thì trùng. **Không** thêm unique constraint thay thế việc kiểm tra khoảng thời gian.

**Giới hạn bảo đảm (nói đúng, không nói quá):** cơ chế này tuần tự hoá **giữa các writer tuân thủ protocol khóa phòng**. Nó **KHÔNG** chặn được writer ghi thẳng bảng `showtimes` mà không khóa phòng — writer đó có thể chen suất trùng giữa lần đọc overlap và lúc commit. Tương tự, việc đọc `movies`/`cinemas` là **plain SELECT dưới READ COMMITTED** nên mỗi statement có read view riêng: nguồn **KHÔNG** được bảo đảm bất biến tới commit, chỉ là ảnh chụp tại thời điểm đọc.

**Tách create và publish (có chủ đích, không phải sơ suất):** `createDraft()` **commit xong trả về** rồi caller mới gọi `publish()`. Creator **KHÔNG** gọi publisher bên trong transaction của mình (publisher từ chối chạy khi connection đang có transaction). Nếu `createDraft()` thành công mà `publish()` sau đó hỏng (thiếu giá, layout hỏng…), **draft hợp lệ vẫn tồn tại** và publish lại được. **KHÔNG** hứa rollback chung hai lời gọi và **KHÔNG** tự xoá draft. Lỗi trước commit của creator + rollback được xác nhận ⇒ không để lại draft nào.

**Lý do nghiệp vụ** (`CreateShowtimeException::reason()`): `CALLER_TRANSACTION`, `INVALID_INPUT`, `ROOM_NOT_FOUND`, `ROOM_INACTIVE`, `CINEMA_INACTIVE`, `MOVIE_NOT_FOUND`, `MOVIE_NOT_PUBLISHED`, `INVALID_DURATION`, `STARTS_IN_PAST`, `INVALID_TIME_WINDOW`, `ROOM_BUSY`, `COMMIT_OUTCOME_UNKNOWN`. Dùng exception riêng chứ không dùng `PublishException`: đây là hai quyết định nghiệp vụ khác nhau trên hai đối tượng khác nhau; gộp sẽ khiến caller phải đoán lý do từ chối thuộc bước nào. `COMMIT_OUTCOME_UNKNOWN` nghĩa là **chưa biết** draft đã được ghi hay chưa — không phải "chưa có draft"; không retry.

**Chưa làm trong batch này:** route/controller/UI quản trị, `RoleMiddleware`, seed admin, wire `AppContext`, `HoldService`/`active_session_id`/`ExpiryService`, migration/backfill. Các draft trùng lịch **đã tồn tại từ trước** vẫn do publisher xử lý theo hợp đồng cũ (mục A.2); creator **không** backfill và **không** tự sửa chúng.

### B. Giữ và thay một tập ghế nguyên tử

1. Session server còn hiệu lực, không lấy owner từ JSON. Giới hạn một hold active/session/suất, max 8 ghế; thêm rate limit. Nhiều guest session vẫn có thể được tạo nên quota không phải biện pháp chống bot hoàn chỉnh.
2. Khóa showtime; đọc DB now sau khóa, kiểm đang bán và chưa sales_close_at. Idempotency theo actor/route/key và hash payload; không tăng TTL khi replay. Replay của resource đã hết hạn trả trạng thái expired/410 thay vì báo đang giữ.
3. Chọn các hold/booking hết hạn trong suất, khóa theo thứ tự chuẩn rồi thu hồi toàn tập do ExpiryService. Nếu bước chọn mới thất bại và rollback cleanup thì trạng thái cũ vẫn hết hạn về mặt thời gian; request sau/cron phải tiếp tục xử lý được, không coi ghế đó là hold hợp lệ.
4. POST tạo hold khi chưa có hold active. Khóa đủ ghế, reject empty/duplicate/sai suất/quá giới hạn; tất cả available mới gán held cùng hold/expiry và commit. Một ghế conflict → rollback toàn bộ. UQ active_session_id bảo vệ thêm quy tắc một hold.
5. PUT /api/holds/{code} thay toàn bộ tập: kiểm owner/status active/chưa hết hạn; khóa hợp của ghế cũ và ghế mới theo seat_id. Mọi ghế mới phải available hoặc đã held bởi chính hold này. Nếu bất kỳ ghế mới bận thì giữ nguyên toàn bộ tập cũ; nếu hợp lệ, gán ghế thêm và release ghế bỏ trong cùng transaction. Giữ nguyên expires_at/hard_expires_at; không có khoảng thả rồi mua lại. Tập rỗng dùng DELETE release riêng.
6. DELETE chỉ giải phóng held đúng hold active/chủ; không release pending_payment/sold. Hold expired không được hồi sinh; chọn mới là một lần giữ mới có key mới, chịu quota/rate limit. Browser chỉ báo held sau phản hồi commit; selected local là trạng thái khác.

### C. Tạo booking từ hold

Khóa showtime → hold; kiểm chủ, status active và expires_at > DB now. Khóa các hàng ghế của hold, xác minh held đúng ID và toàn bộ tập ghế. Tính giá từ showtime_seats, kiểm concession/qty. Tạo booking + booking_items + booking_concessions; hold consumed; mọi ghế sang pending_payment cùng booking_id.

booking.expires_at = min(DB now + 10 phút, hold.hard_expires_at, sales_close_at). hard_expires_at = min(hold.created_at + 15 phút, sales_close_at). Thời gian còn lại để mở gateway đề xuất tối thiểu 120 giây, cũng kiểm lại khi tạo attempt; phải điều chỉnh theo contract/độ trễ provider. Nếu không đủ thì từ chối trước commit hoặc không cho mở phương thức đó. Hạn giữ ban đầu mặc định 5 phút; chuyển thanh toán chỉ được làm một lần, không renew qua refresh/retry. UQ(hold_id) ngăn tạo hai đơn từ một hold.

### D. Khởi tạo payment ngoài transaction ghế

Transaction ngắn: khóa cùng thứ tự, kiểm booking pending chưa hết hạn, giá > 0; tạo attempt creating với merchant_ref/request_id cố định trước HTTP, commit. Retry cùng idempotency key dùng lại attempt đó.

Gọi gateway ngoài transaction với amount/currency/ref/return URL từ server. Thành công: transaction ngắn cập nhật pending/payment URL nếu attempt chưa được callback xử lý. Timeout/5xx không xác định: unknown, không tạo ngay attempt mới vì gateway có thể đã nhận tiền. Response create về sau IPN succeeded không được hạ thành pending. Xác minh signature response create khi protocol có, đối chiếu merchant/ref/request/amount và allowlist HTTPS host của payUrl trước khi redirect; response không tin cậy chuyển unknown/query, không xác nhận vé. Worker query provider theo merchant_ref; nếu provider không hỗ trợ retry idempotent thì query trước, không gọi create mù. Ưu tiên đặt hạn gateway không muộn hơn booking nếu contract cho phép, nhưng không giả định provider nào cũng hỗ trợ. Local expiry luôn giải phóng ghế đúng hạn. Cổng vẫn có thể thu sau hạn thì áp dụng late_capture + hoàn bù trừ; chỉ bật cổng khi đã kiểm thử query và có quy trình bù trừ chịu trách nhiệm. Đây là điều kiện go-live, không kéo dài hold âm thầm.

### E. Xác nhận payment và bảo toàn tiền đã thu

1. Parse/giới hạn payload, verify signature đúng provider/merchant bằng so sánh constant-time trước mutation. Caller không chọn được provider khác với attempt trong DB. Merchant/ref/request không khớp thì không cập nhật đơn hay capture, chỉ security log an toàn và query đúng merchant nếu cần.
2. Chỉ trạng thái provider xác nhận **đã thu tiền** mới là succeeded; authorized/pending/timeout không đủ cấp vé. Tách mã HTTP/API request thành công khỏi trạng thái tiền thực tế. expected amount_vnd là giá đã yêu cầu; captured_amount_vnd là tiền provider xác minh đã thu, không tự gán bằng expected khi chưa có bằng chứng.
3. Khóa showtime → hold → booking → attempts → ghế; đọc lại DB now sau khóa; canonicalize/dedupe notification. Không dedupe chỉ theo merchant_ref vì trạng thái còn tiến triển. Invalid signature không đổi pending thành failed. Acknowledge sau commit, không gửi email trong IPN.
4. Điều kiện cấp vé: booking pending_payment; now < expires_at và < sales_close_at; provider/merchant/currency/ref hợp lệ; captured amount đúng total; chưa có confirmed_payment_id; **toàn bộ** ghế vẫn pending_payment đúng đơn. Khi đạt: attempt succeeded/captured_amount; booking confirmed + confirmed_payment_id; ghế sold; một ticket/item và outbox/token trong cùng commit.
5. Tiền tới sau hạn khi cron chưa chạy: trước tiên expire booking pending_payment và release tất cả allocation pending_payment vẫn thuộc đúng đơn; sau đó lưu capture succeeded và late_capture review trong **cùng transaction**. Booking giữ expired/cancelled, không đổi thành payment_review. Không release ghế đã thuộc đơn khác và không phát vé. Nếu đơn đã confirmed bằng attempt thắng thì callback lặp chỉ replay, không bị coi late vì lúc đọc lại đã qua hạn.
6. Attempt khác thu tiền sau khi đơn confirmed → lưu captured_amount thật và duplicate_capture review; confirmed_payment_id/vé/ghế của attempt thắng giữ nguyên. Callback lặp cùng capture không thêm refund/review/outbox.
7. Callback có signature, merchant/ref hợp lệ nhưng amount sai: lưu observed amount; query xác nhận nếu cần. Nếu provider xác minh đã thu khoản sai, ghi succeeded với captured_amount thực tế và amount_mismatch review, không phát vé. Booking còn pending được cancel và release đúng allocation vì không tiếp tục bán trên một đơn đang có tiền sai; attempt khác được local close và tiếp tục đối soát. Chưa xác minh được đã thu thì không bịa captured_amount, giữ pending/unknown tới kết quả hoặc expiry.
8. Failure terminal đã verify → failed; giữ booking pending đến hạn cho retry nếu còn đủ thời gian. Pending/authorized không thành failed chỉ vì khác mã success. Failure cũ không hạ succeeded; attempt đã local expired/failed nhưng nhận bằng chứng capture mới phải ghi nhận và áp dụng cùng quy tắc late/duplicate/đối soát, không bỏ qua vì nhãn terminal cũ.

Chính sách deadline đề xuất D3: acceptance time là DB now khi xử lý dưới khóa, không phải thời gian khách bấm trả hay provider_paid_at. Đúng thời điểm bằng hạn coi hết hạn. Kể cả provider_paid_at trước hạn nhưng IPN/query xử lý sau hạn cũng đi bù trừ; nếu muốn grace period cần phê duyệt và sửa allocation/test, không tự nới hạn. Khi có lỗi integrity ghế dù chưa hết hạn, không cấp vé một phần; lưu capture và review, giải phóng chỉ ghế còn thuộc đơn.

IPN và query reconciliation dùng cùng service. Browser return chỉ đọc trạng thái; không tin tham số success, cũng không có đường bypass guard amount/merchant. Kiểm protocol và response theo phiên bản merchant được cấp, không copy acknowledgement của ViCinema. Tài liệu MoMo hiện nêu HTTP 204 trong 15 giây; ViCinema đang trả JSON HTTP 200. VNPay có mã RspCode riêng. Xem [MoMo IPN](https://developers.momo.vn/v3/docs/payment/api/result-handling/notification/) và [VNPay PAY](https://sandbox.vnpayment.vn/apis/docs/thanh-toan-pay/pay.html). Đây là khác biệt cần contract test trước tích hợp.

### F. Hết hạn, hủy pending và stale job

Scheduler chọn ứng viên hết hạn, sau đó khóa theo thứ tự chuẩn và đọc lại thời gian/chủ/booking. Active hold hết hạn → expired và ghế held đúng hold → available. Booking pending hết hạn → expired; giải phóng toàn bộ ghế pending_payment đúng đơn; attempt creating/pending/unknown chuyển expired nhưng vẫn được đưa vào lịch đối soát các kết quả chưa rõ.

Thứ tự lấy khóa chưa đủ quyết định: chỉ callback đã verify và còn trước hạn ở lần đọc DB clock sau khóa mới được confirmed. Callback lấy khóa trước nhưng đã quá hạn cũng tự expire/release rồi tạo late_capture review; job sau không giải phóng sold. Nếu expiry thắng trước thì callback cũng đi nhánh bù trừ. Job cũ thấy expiry mới ở tương lai phải dừng, không vừa schedule lại vừa release như rủi ro [V09]. Hủy do khách chỉ cho pending và đúng chủ; ghi cancelled, đóng attempt đang active và giải phóng ghế trong cùng transaction. Tiền tới sau hủy vẫn vào review.

Dọn định kỳ không phải điều kiện duy nhất của tính đúng: HoldService/BookingService phải kiểm thời gian và xử lý trạng thái cũ ngay trong transaction. Không dùng TTL xóa hàng inventory. Job sau restart vẫn phục hồi từ DB.

### G. Vé, email và check-in

Worker claim outbox với FOR UPDATE SKIP LOCKED chỉ để lấy việc hàng đợi, không dùng SKIP LOCKED để bỏ qua ghế đang bận rồi báo đủ ghế. Claim có lease, commit trước khi gửi mail; worker chết thì lease hết và retry. Dedupe_key dạng booking-confirmed + booking_id + version sự kiện. Retry có backoff, tối đa lần, dead queue và resend có quyền.

Gửi email ít nhất một lần; không hứa exactly-once tới hộp thư: provider đã nhận nhưng app crash trước mark sent có thể gây gửi lặp. Dùng idempotency/provider message key nếu nhà cung cấp hỗ trợ. Email hỏng không đảo payment/booking. QR tạo nội bộ từ token random ≥ 128 bit (đề xuất 256 bit), hash để tra DB, ciphertext chỉ cho resend.

Check-in staff theo thứ tự khóa chuẩn, xác minh vé issued, booking confirmed, suất chưa cancelled và đúng cửa sổ; update sang checked_in có điều kiện trong transaction. Hai máy scan đồng thời chỉ một máy thành công, lần sau trả already_checked_in. Không gửi toàn bộ booking/token tới dịch vụ QR công cộng.


### H. Hoàn tiền bù trừ: đề xuất MVP, cần chốt D3

Phạm vi: late_capture, duplicate_capture, amount_mismatch đã xác minh có tiền mà không cấp vé tương ứng. Không mở khách tự hủy/đổi vé paid; không hủy suất đã có vé paid. Refund bù trừ không hủy booking/vé của capture thắng. API refund tự động ở giai đoạn sau; MVP tạo/duyệt/ghi nhận việc hoàn qua cổng merchant bằng admin có permission.

1. Mở payment_review sau capture, tạo refunds.requested với ref riêng, amount/currency và lý do; actor system được tạo yêu cầu nhưng không tự chuyển tiền. Chỉ admin có quyền refunds.approve/execution mới duyệt/ghi kết quả, staff check-in không có quyền này. Duyệt số tiền/đối tượng/lý do một lần trong audit; thay amount sau duyệt phải hủy yêu cầu chưa gửi và tạo lại.
2. Khóa theo thứ tự chuẩn và khóa payment gốc; tiền đã xác minh captured_amount > 0. Tổng refund ở approved/processing/unknown/succeeded cộng yêu cầu mới không vượt capture, trừ các khoản đã hoàn bên ngoài được đối soát và ghi vào sổ. Các yêu cầu requested chưa reserve ngân sách; lúc approve mới kiểm/trừ hạn mức. MVP yêu cầu bù toàn bộ capture lỗi còn chưa hoàn; partial refund thương mại ngoài phạm vi.
3. Ghi processing **trước** thao tác hoàn trên merchant portal; nhà vận hành dùng refund_ref này để đối chiếu theo khả năng provider. Không giữ DB transaction khi thao tác portal/API. Nếu nhà vận hành không biết cổng đã hoàn hay chưa thì unknown, **không gửi lại một lệnh hoàn mới**; kiểm portal/query/settlement trước.
4. Chỉ mark succeeded khi có provider refund ID/chứng từ cuối xác nhận chuyển tiền hoàn, đúng payment, amount, currency; lưu evidence_reference, người xác nhận, provider_refunded_at và confirmed_at. “Đã gửi yêu cầu”/HTTP 200/request accepted/pending không đồng nghĩa đã hoàn. failed terminal có bằng chứng cho phép xử lý lại theo ref mới sau khi xác nhận không có tiền hoàn; unknown vẫn reserve hạn mức.
5. Tổng số hoàn và tiền còn giữ được tính từ ledger; succeeded bất biến, correction cần audit/chứng từ bổ sung. Review chỉ resolved khi refund thực sự đủ và không còn dòng unknown, hoặc resolution_code có lý do/bằng chứng khác được admin ghi nhận. Không xoá capture để cân số. Ràng buộc tổng nhiều hàng được service bảo vệ dưới khóa payment, không giả định CHECK làm được.
6. Email “đã nhận yêu cầu hoàn” tách với “đã hoàn tiền”; chỉ gửi thông báo hoàn tất sau ledger succeeded qua outbox riêng. Chính sách thời gian xử lý/phí và người chịu trách nhiệm phải chốt trước tiền thật; tài liệu không hứa SLA chưa được cung cấp.

payOS (đọc và đo 29/11/2026): [API](https://payos.vn/docs/api/), [chữ ký](https://payos.vn/docs/tich-hop-webhook/kiem-tra-du-lieu-voi-signature/); không có sandbox và không thấy API hoàn tiền cho khoản đã thu.

Provider có API refund không có nghĩa repo đã triển khai. Tham khảo [MoMo Reverse & Refund](https://developers.momo.vn/v3/docs/payment/api/payment-api/refund/) và [VNPay QueryDR/Refund](https://sandbox.vnpayment.vn/apis/docs/truy-van-hoan-tien/querydr&refund.html). Canonical/signature query/refund có thể khác create/IPN, phải contract-test riêng. Local cancel hoặc từ chối IPN **không tự hoàn tiền**.

### I. Khả thi provider và khôi phục tác vụ

[MoMo One-Time](https://developers.momo.vn/v3/docs/payment/api/wallet/onetime/) nêu timeout create tối thiểu 30 giây; cấu hình PHP/Nginx/HTTP phải đủ, có thể trả 202 và worker xử lý để tránh request dài. Trang contract đã đọc không cung cấp một trường expiry tùy ý để cam kết bằng hạn local; việc có hỗ trợ đóng cửa sổ phải được xác minh với merchant. [MoMo Query](https://developers.momo.vn/v3/docs/payment/api/payment-api/query/) và query/refund VNPay là cơ sở triển khai mới, không suy từ adapter Create/Confirm trong ViCinema.

Worker query chọn theo reconciliation_state/next_reconcile_at và lease, không chỉ payment.status. Attempt expired/unknown/local_closed vẫn cần query đến khi có kết luận provider/settlement; “not found” ngay sau create không tự chứng minh chưa gửi tiền. Đóng local attempt chỉ ngăn khách mở tiếp cửa sổ cũ, không đảo giao dịch ở gateway. Nếu không thể đóng chắc chắn, không cho đổi cổng khi pending/unknown; chỉ retry sau failure terminal đã verify, đồng thời vẫn giữ đối soát khả năng callback muộn.

Outbox worker lease phải có heartbeat hoặc thời lượng vượt HTTP timeout và fencing owner/version khi mark sent. Một worker cũ hết lease không được cập nhật kết quả thay worker mới; vẫn có khả năng email gửi lặp ở provider, nên không tuyên bố exactly-once. Token/QR trong email được mã hóa/không log.

Các thời hạn 5/10/15 phút và giới hạn 8 ghế là đề xuất D2, không lấy từ repo. Hủy paid/refund API tự động chưa được ngầm bật chỉ vì schema có tickets.void; void dành cho thiết kế mở rộng, MVP không chuyển issued/checked_in sang void bằng một CRUD thông thường.

## 7. Index, vận hành và migration dự kiến

- Search phim theo title cần phân trang; chỉ thêm FULLTEXT khi đã có yêu cầu ngôn ngữ và đo kế hoạch truy vấn. Không dùng leading-wildcard trên mọi request lớn.
- Availability đọc index PK prefix showtime_id; tránh N+1 với seat metadata. GET không mutate: held/pending_payment đã hết hạn có thể hiển thị available hiệu lực theo DB clock, nhưng lần reserve phải cleanup/revalidate dưới mutex; sold/blocked không suy thành available. Response public không chứa hold_id/session/PII người khác.
- Worker đối soát có index reconciliation_state/next_reconcile_at và lease, giới hạn batch và retry. Giữ mapping expired attempt đủ lâu theo lịch quyết toán provider, không bỏ qua unknown vì local timeout.
- Session/token có index expiry, revoke khi logout; không xóa bản ghi đang được FK sử dụng. Đơn cũ session_id có thể SET NULL sau khi có token view/user ownership; hold active không được mất owner. Quy trình purge phải chạy theo thứ tự phụ thuộc.
- Index bổ sung cho lịch phải đo EXPLAIN; overlap không được bảo vệ chỉ bằng UQ(room_id,starts_at). Mutex room là phần bắt buộc.
- Migration dự kiến: identity/catalog → room/seats → showtimes → holds/bookings (confirmed_payment_id chưa FK) → inventory → items/concessions → payment/reviews/refunds → FK confirmed_payment_id → tickets/tokens → outbox/idempotency/audit. Không trộn dữ liệu seed demo với dữ liệu production.
- Backup volume MySQL và kiểm restore; retention/audit được chủ dự án chốt trước production. Secret mã hóa QR/outbox phải được backup/quản lý tách DB để có thể khôi phục, có key_id cho xoay khóa.

## 8. Ví dụ kiểm chứng thiết kế

| Tình huống | Kết quả bắt buộc |
| --- | --- |
| A/B đồng thời giữ A1, A giữ A1+A2 | Một bên thắng; không có hold chỉ nửa tập; một hàng A1/suất |
| Thanh toán 2 ghế, client gửi quantity vé = 1 hoặc total = 1 | Không dùng các field đó; server tính đủ hai booking_items, không tạo checkout rẻ hơn |
| Browser báo success nhưng chưa có IPN | Pending/đang đối soát, chưa vé |
| IPN hợp lệ gửi 10 lần hoặc đồng thời | Một confirmation, số ticket bằng số ghế, một outbox dedupe key |
| IPN sai chữ ký tới trước IPN thật | Attempt vẫn nguyên; IPN thật vẫn được xử lý |
| Timeout đã giải phóng A1 cho B, tiền A đến muộn | B giữ nguyên; đơn A expired, capture succeeded + review/refunds, không có vé A |
| Tiền đến sau hạn nhưng cron chưa chạy | Callback tự expire toàn đơn A và release đúng ghế A trước khi ghi review; không ghế bị kẹt |
| Hai admin duyệt/ghi hoàn cùng capture | Tổng approved/processing/unknown/succeeded không quá captured amount; chỉ chứng từ cuối mới mark succeeded |
| DB commit xong, app chết trước HTTP create payment | Attempt creating được recovery, không có đơn/attempt mới vô hạn |
| Admin nhập lịch phim qua nửa đêm, hai request cùng phòng | Kiểm occupied_until dưới mutex, không chồng lịch |

Chi tiết ca kiểm thử và điểm dừng độc lập nằm trong integration-plan.md. Không có kết luận các ca trên đã chạy ở giai đoạn phân tích.

<!-- Pinned source references -->
[L06]: https://github.com/Nurek54/Cinema_Booking_System/blob/f59f5eba2772db145b78626361909fc14b3d9d4a/backend/src/cinema/service/ScreeningService.java#L34-L92
[P05]: https://github.com/louis-va/popcorn-palace/blob/692928b5ccdddf4f098ee8b2c89496b161573a47/server/controllers/screening.controller.ts#L10-L90
[P13]: https://github.com/louis-va/popcorn-palace/blob/692928b5ccdddf4f098ee8b2c89496b161573a47/server/models/screening.model.ts#L3-L43
[V01]: https://github.com/annghdev/vicinema/blob/5b29008362507399eaa9873377a2790779008ce3/src/CinemaTicketBooking.Domain/Entities/Ticket.cs#L10-L169
[V09]: https://github.com/annghdev/vicinema/blob/5b29008362507399eaa9873377a2790779008ce3/src/CinemaTicketBooking.Application/Features/Tickets/Commands/ReleaseTicketPaymentByTimeoutCommand.cs#L24-L44
[V10]: https://github.com/annghdev/vicinema/blob/5b29008362507399eaa9873377a2790779008ce3/src/CinemaTicketBooking.Application/Features/Bookings/Commands/CreateBookingCommand.cs#L97-L255
[V11]: https://github.com/annghdev/vicinema/blob/5b29008362507399eaa9873377a2790779008ce3/src/CinemaTicketBooking.Domain/Entities/Booking.cs#L91-L258
