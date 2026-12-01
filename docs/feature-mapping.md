# Ma trận tính năng và bằng chứng mã nguồn

Ngày rà soát: 16/10/2026. Bản r2. Phân tích tĩnh trên commit cố định. Tất cả đường dẫn đích bên dưới là **đề xuất**, chưa phải file đã lập trình.

## 1. Danh tính nguồn và quy ước

| Alias | Source | Branch / SHA | Vai trò chính |
| --- | --- | --- | --- |
| V | [annghdev/vicinema](https://github.com/annghdev/vicinema) | dev / 5b29008362507399eaa9873377a2790779008ce3 | Nghiệp vụ, trạng thái, payment, admin, test scenario |
| L | [Nurek54/Cinema_Booking_System](https://github.com/Nurek54/Cinema_Booking_System) | main / f59f5eba2772db145b78626361909fc14b3d9d4a | Tên UI Lumière Cinema; HTML/CSS/JS, luồng và sơ đồ ghế |
| P | [louis-va/popcorn-palace](https://github.com/louis-va/popcorn-palace) | main / 692928b5ccdddf4f098ee8b2c89496b161573a47 | Luồng TMDB, checkout, email để hiểu yêu cầu |

Các label V01/L01/P01 là liên kết tới file nguồn có SHA và dòng cụ thể. Source nằm ở references/, không được đưa vào image production. main-project chưa có source cũ để so sánh; mọi ô đích là thiết kế mới.

Quy ước quyết định: **ADAPT** = có thể thích nghi phần mã cùng công nghệ khi đã đáp ứng license; **REWRITE** = tự xây bằng PHP/MySQL/JS theo đặc tả; **CONCEPT** = chỉ học luồng/yêu cầu, không chuyển mã; **DEFER** = ngoài MVP; “—” = chưa tìm thấy implementation phù hợp trong snapshot, không chỉ dựa vào README.

## 2. Mức bằng chứng và ma trận ánh xạ

SRC = đã đọc implementation và đường gọi ở source; TEST-SRC = có source test, chưa chạy; CLAIM = README/comment mô tả; RUN = có kết quả chạy kiểm chứng; NEW = thiết kế mới của PHP. **Không ô nào đạt RUN trong lần phân tích/rà soát này.** SRC không chứng minh concurrency, sandbox hoặc production hoạt động đúng. Manifest chỉ chứng minh dependency/công nghệ, không tự chứng minh tính năng UI/nghiệp vụ.

### 2a. Phân biệt mô tả và phần đã đối chiếu

| Repo / mô tả | Source thật đã kiểm | Mức bằng chứng và kết luận |
| --- | --- | --- |
| ViCinema: production-grade trong README [V45] | Fake anonymous + None gateway [V12] [V13], auth và timeout [V09] [V43] | CLAIM về mức sẵn sàng production; có SRC và TEST-SRC nhưng chưa RUN, không chấp nhận nhãn đó làm bảo đảm |
| ViCinema: realtime, lock/recovery | TicketLocker/LockTicket/TicketRepository [V05] [V06] [V07], hubs [V27] [V38], test race/timeout [V22] | SRC + TEST-SRC; cơ chế PostgreSQL/Redis phải viết lại MySQL; chưa có kết quả test |
| ViCinema: refund khi cancel | Chỉ comment tại BookingEvents/ShowTimeEvents [V46] [V47]; IPaymentService chỉ Create/Confirm [V48]; chưa tìm thấy implementation refund khi rà routes/services/handlers | CLAIM trong comment, không phải SRC hoàn tiền. CancelBooking là SRC hủy đơn/release ghế, không chứng minh hoàn tiền |
| Lumière: live seat map [L15] | app.js openReservation chỉ tải availability khi vào trang [L02] | SRC tải trạng thái một lần; live push/polling liên tục chưa được xác nhận |
| Lumière: không double-booking, atomic JSON write [L15] | ReservationService đọc rồi save [L05]; Repository dùng tmp + move, không ATOMIC_MOVE/critical section toàn giao dịch [L07] | SRC có validation/ghi file tạm; CLAIM về bảo đảm concurrency chưa được chứng minh, không tương đương transaction MySQL |
| Lumière: admin login riêng [L15] | adminLogged/hash browser [L02], backend login không tạo session bảo vệ CRUD [L08] [L09] [L10] | SRC có màn hình login; không phải server-side RBAC an toàn |
| Popcorn: lock 15 phút [P01] | verifyBooking + query screening dùng created_dt [P07] [P05] | SRC lọc theo thời gian; không có khóa atomically reserve ghế |
| Popcorn: TMDB và email [P01] | tmdb.services + controller mapping [P04] [P05]; Resend + status validation [P10] [P06] | SRC, không chỉ README; chưa RUN API thật, chưa có webhook/outbox bền vững |
| Popcorn: Stripe payment [P01] | server price IDs và checkout/status [P09] [P06] | SRC; không cho rằng client price trực tiếp quyết định Stripe amount; thiếu đối chiếu số vé–số ghế |
| Cả ba: refund/query recovery end-to-end | Source ViCinema chỉ Create/Confirm; P có Stripe status retrieve nhưng không worker reconcile/refund; L không payment | Chưa tìm thấy implementation đủ để tái dùng; PHP reconcile/refunds là NEW |

### 2b. Ma trận triển khai đối chiếu

| Tính năng | ViCinema: file thực tế | Lumière: file thực tế | Popcorn: file thực tế | Đích dự kiến trong main-project | Quyết định và điều kiện | Mức bằng chứng ở repo / đích PHP |
| --- | --- | --- | --- | --- | --- | --- |
| Layout, hero, lưới phim | WebApp/src/pages/Home.tsx [V49] | frontend/index.html [L01]; frontend/src/css/styles.css [L03] | client/src/pages/Home/HomePage.tsx [P25] | app/Views/layouts/, app/Views/movies/, public/assets/css/cinema.css | ADAPT từ L có MIT; tách view, Việt hóa, thay thương hiệu/asset | SRC trong các file chỉ dẫn; RUN chưa có |
| Điều hướng và API client | WebApp/src/apis/httpClient.ts [V50] | frontend/src/js/app.js: show/api/apiJson [L02] | client/src/main.tsx [P26] | public/assets/js/api.js, movie-list.js | REWRITE dùng jQuery AJAX; bỏ global app state lẫn admin; response chuẩn | SRC trong các file chỉ dẫn; RUN chưa có |
| Danh mục phim/admin | WebServer/Controllers/MovieController.cs [V35]; Views/Movie/Index.cshtml [V36] | MovieController.java [L09] | screening.controller.ts nhúng movie [P05] | CatalogService, MovieRepository, Admin/MovieController, movies | REWRITE PHP; tham khảo trường và thao tác; không dùng Razor/Java/Mongoose | SRC trong các file chỉ dẫn; RUN chưa có |
| Import TMDB detail | Chưa thấy importer API; có URL ảnh seed không đồng nghĩa importer | — | server/services/tmdb.services.ts [P04] | app/Infrastructure/Tmdb/TmdbClient.php, CatalogImportService | CONCEPT P, REWRITE từ docs TMDB chính thức; token server, vi-VN fallback | SRC trong các file chỉ dẫn; RUN chưa có |
| Cast, genre, trailer | Movie domain/admin quản lý nội dung | Giao diện dùng metadata mẫu trong app.js | tmdb.services + screening.controller [P04] [P05] | movies, genres/movie_genres, import preview | REWRITE mapping có validation; không copy template/code P | SRC trong các file chỉ dẫn; RUN chưa có |
| Phân tách phim và suất | ShowTimeSchedulingService [V18] | ScreeningService.java [L06] | screening.model.ts nhúng toàn bộ movie [P13] | movies → showtimes | REWRITE quan hệ MySQL; chỉ một movie cho nhiều suất, snapshot khi bán | SRC trong các file chỉ dẫn; RUN chưa có |
| Rạp/phòng/sơ đồ vật lý | Domain/Entities/Screen.cs [V20] | room chỉ có số ghế; drawSeatGrid tự chọn số cột [L02] | SeatSelection.tsx cố định A–K/1–9 [P17] | rooms, seats, seat_types, RoomService | REWRITE dữ liệu thật row/col/lối đi; không suy cột từ capacity | SRC trong các file chỉ dẫn; RUN chưa có |
| Chống trùng lịch phòng | ShowTimeSchedulingService [V18] | ScreeningService: overlap + 15 phút [L06] | verifyScreening chỉ so date bằng nhau [P22] | SchedulingService, ShowTimeRepository | REWRITE khóa room trong transaction; tính occupied_until qua nửa đêm | SRC trong các file chỉ dẫn; RUN chưa có |
| Render ghế/chọn nhiều | ShowtimeSeatSelection.tsx React [V37] | app.js drawSeatGrid/updateBookButton [L02]; styles [L03] | SeatSelection.tsx [P17] | app/Views/seats/show.php, public/assets/js/seat-map.js | ADAPT presentation L; REWRITE renderer theo tọa độ, button/keyboard, phân biệt local/held | SRC trong các file chỉ dẫn; RUN chưa có |
| Availability cập nhật | SignalR publisher/hub [V27] [V38] | GET availability khi mở reservation [L02] | getOneScreening lọc booking theo thời gian [P05] | AvailabilityService, GET seats, polling.js | REWRITE polling; không lộ owner/session, lỗi khác empty; không mang SignalR | SRC trong các file chỉ dẫn; RUN chưa có |
| Giữ ghế TTL | LockTicketCommand [V06], TicketLocker [V05], TicketRepository [V07] | Không có hold TTL | verifyBooking 15 phút [P07] | HoldService + seat_holds/showtime_seats | REWRITE MySQL; giữ cả tập atomic, chủ từ session server; không bê advisory lock/Redis Lua | SRC trong các file chỉ dẫn; RUN chưa có |
| Timeout và recovery | RecoverStaleTicketLocksCommand [V39]; ReleaseTicketPaymentByTimeoutCommand [V09] | — | Lọc created_dt khi query, không job recovery [P07] | ExpiryService, PHP scheduler | REWRITE; chưa đến hạn phải dừng; job kiểm tra đúng allocation và version | SRC trong các file chỉ dẫn; RUN chưa có |
| Quy tắc ghế nâng cao | SeatSelectionValidator + Rules [V30] | Chỉ kiểm phạm vi/duplicate/taken [L05] | Regex giới hạn ghế [P07] | Domain/SeatSelectionPolicy | MVP chỉ max 8/không trùng/thuộc suất; DEFER orphan/sweet box/so le | SRC trong các file chỉ dẫn; RUN chưa có |
| Tính giá và đồ ăn | BookingPricingService [V23]; Booking.AddConcession [V11] | Không có payment price pipeline | Booking nhận tickets/price [P06]; Stripe price IDs [P09] | PricingService, showtime_seats.price_vnd, booking_items, concessions | REWRITE giá server; một item vé/một ghế; không cho client đặt total | SRC trong các file chỉ dẫn; RUN chưa có |
| Tạo booking | CreateBookingCommand [V10] | ReservationService [L05] | booking.controller [P06] | BookingService, BookingRepository | REWRITE UQ(hold_id), snapshot, short transaction; không gọi gateway khi giữ khóa DB | SRC trong các file chỉ dẫn; RUN chưa có |
| MoMo create/sign | MomoPaymentService + MomoSigning [V31] [V32] | — | Stripe, không MoMo | Infrastructure/Payments/MomoGateway.php | REWRITE từ contract chính thức; tham khảo flow V, không port C# từng dòng | SRC trong các file chỉ dẫn; RUN chưa có |
| VNPay URL/sign | VnpayPaymentService + VnpayHashing [V33] [V34] | — | Stripe, không VNPay | Infrastructure/Payments/VnpayGateway.php | REWRITE; tiền ×100 ở adapter, encoding/sort đúng spec, hash_equals | SRC trong các file chỉ dẫn; RUN chưa có |
| IPN/return/status | PaymentEndpoints.cs [V12], VerifyPaymentCommand [V15] | Không có | GET status truy vấn Stripe [P06] [P09] | PaymentCallbackController, PaymentService, PaymentStatusController | REWRITE verify+amount+merchant+provider hợp nhất; return chỉ đọc; không fake production | SRC trong các file chỉ dẫn; RUN chưa có |
| Retry và tiền đến muộn | RetryPaymentCommand [V40] có source; cancelled guard [V15] chưa bảo toàn capture/refund đầy đủ | — | Chưa có luồng đầy đủ | PaymentService + payment_reviews | REWRITE; late/duplicate compensation là NEW, không nhận định đã có sẵn trong V | SRC retry; NEW late/refund; RUN chưa có |
| Email sau thanh toán | BookingConfirmedHandlers + template [V26] [V41] | — | email.services + confirmationEmail [P10] [P16] | Jobs/SendBookingConfirmation, Views/emails, outbox_messages | CONCEPT P; tự tạo email Việt; outbox transaction, retry; mail lỗi không mất vé | SRC trong các file chỉ dẫn; RUN chưa có |
| QR/vé/check-in | CheckinBookingCommand [V17]; Booking entity [V11] | Chỉ số reservation [L02] | QR endpoint ngoài trong booking.controller [P06] | TicketService, local QR library, Staff/CheckInController | REWRITE token không đoán được, scan cần staff; không gửi ID sang dịch vụ QR công cộng | SRC trong các file chỉ dẫn; RUN chưa có |
| Đăng ký/login/session | Identity/AuthDependencyInjection [V24] | Hash/adminLogged trong browser [L02] [L08] | verifyAuth + auth controller [P15] [P23] | IdentityService, user_sessions, AuthMiddleware | REWRITE PHP session + password_hash; không JWT trừ khi có yêu cầu client ngoài | SRC trong các file chỉ dẫn; RUN chưa có |
| Quyền xem đơn/lịch sử | GetBookingById + ownership [V25] | List reservations công khai [L10] | booking.routes thiếu owner [P11], user tickets có filter [P19] | BookingAccessPolicy, Account/BookingController | REWRITE user/session/token view; không chỉ ID hoặc txnRef | SRC trong các file chỉ dẫn; RUN chưa có |
| Admin tổng thể | Razor MovieController/Views + nhiều controller [V35] [V36] | Bốn tab movies/screenings/reservations/logs [L01] [L02] | isAdmin thêm screening [P14] [P15] | app/Views/admin/, Admin/*Controller | REWRITE auth/CRUD; ADAPT presentation L có giới hạn; tránh import UI phức tạp ngoài nhu cầu | SRC trong các file chỉ dẫn; RUN chưa có |
| Audit | Source admin/controllers và domain events | LoggingService.java [L14]; /api/logs [L08] | HTTP logs, chưa thấy business audit | AuditService, audit_logs | REWRITE append-only/redaction; không lộ log public | SRC trong các file chỉ dẫn; RUN chưa có |
| Coupon/promotion/loyalty | PricingService và feature directories [V23] | — | — | Thiết kế mở rộng sau MVP | DEFER; không mang hàng loạt bảng/pipeline chưa cần | SRC trong các file chỉ dẫn; RUN chưa có |
| Docker | docker-compose.yaml [V51]; WebServer/Dockerfile [V52] | Vite/Maven; chưa thấy Dockerfile của app | Node Dockerfile/compose [P12] [P24] | docker/, compose.yaml, cùng PHP image cho CLI | REWRITE Nginx/PHP-FPM/MySQL/worker/scheduler; không đóng gói source references | SRC cấu hình khác stack; đích PHP NEW |
| Kiểm thử | Race/timeout [V22], payment API [V28] | Chưa thấy test app | Chưa thấy test app | tests/Unit, Integration, Http, e2e scenarios | CONCEPT ca nghiệp vụ; tự viết test PHP/MySQL, không dịch test .NET | TEST-SRC V; L/P chưa thấy; RUN chưa có |
| Idempotency HTTP và đổi tập ghế atomic | CreateBooking [V10] không phải bằng chứng idempotency HTTP đầy đủ | — | — | idempotency_keys, HoldService PUT replace | NEW: key+payload hash, một hold/session/suất, replace atomic không tăng hạn | NEW; không suy từ CLAIM hay status retrieve |
| Query recovery bền vững | IPaymentService chỉ Create/Confirm [V48] | — | Stripe status retrieve [P09] chỉ khi gọi endpoint | PaymentGateway.query, PHP scheduler + reconcile lease | NEW từ docs provider, lưu thời gian tạo/ref/merchant, expired vẫn được đối soát | NEW; không suy từ CLAIM hay status retrieve |
| Hoàn tiền bù trừ | Comment refund [V46] [V47], chưa implementation | Không payment | Chưa tìm thấy refund flow | RefundService, refunds + payment_reviews, admin workflow | NEW, ledger + admin duyệt/thực hiện thủ công; không tự động refund hay hủy vé paid | NEW; không suy từ CLAIM hay status retrieve |

## 3. Các file cần đọc trước khi triển khai từng phần

**UI:** bắt đầu [L01], [L03], phần openReservation/drawSeatGrid/updateBookButton trong [L02]. Chỉ giữ markup/style đã chọn; bỏ adminLogged, code hash password, metadata giả và các endpoint Java. Thay div ghế bằng button có aria-label, disabled và trạng thái keyboard; hiển thị riêng ghế đã chọn trên browser và ghế giữ thành công.

**Giữ ghế/booking:** đọc Ticket state [V01], LockTicket [V06], persistence [V07] [V08], timeout [V09], creation [V10] và test race [V22]. Học invariant, không dùng SQL pg_try_advisory_xact_lock hay xmin cho MySQL. Tham khảo thêm [L05] để biết các validation đầu vào, nhưng không dùng cách check-then-save không transaction của L/P.

**Payment:** đọc [V31] [V32] [V33] [V34] để hiểu payload/chữ ký, sau đó [V12] [V15] để thấy khác biệt giữa IPN/return. Cần đọc cả [V13] [V14], không chỉ adapter thật, để tránh mang theo gateway giả. Cài mới theo docs chính thức, kiểm return URL, số tiền, merchant, provider từ DB và case chữ ký sai không làm hỏng đơn.

**TMDB/email:** [P04] [P05] [P10] chứng minh có implementation, không phải tính năng chỉ được quảng cáo. Do chưa có giấy phép dự án P, không lấy mã, template [P16], JSX, SVG hay ảnh của P. Đặc tả mới lấy từ public API docs; giao diện/email tự thiết kế. Hiện TMDB locale fr-FR trong P, sản phẩm mới cần vi-VN và fallback có kiểm soát.

**Admin:** [V35] [V36] có permission và flow quản lý phim thực tế; [L01] [L02] có UI gọn hơn. Tái tạo nghiệp vụ tối thiểu; không đặt menu ẩn thành cơ chế phân quyền. Đọc rủi ro trong architecture.md trước khi làm cancel/check-in/status.


### 3a. Phát hiện bổ sung khi đọc source

- ViCinema Home.tsx có getMockDistance và MOCK_CINEMA_DETAILS; khoảng cách/tiện ích trên UI không chứng minh có geolocation/cinema feature thật [V49]. Sản phẩm PHP chỉ hiển thị dữ liệu rạp đã quản trị, không mang mock làm dữ liệu thật.
- MoMo create response trong ViCinema kiểm resultCode/payUrl nhưng model không có signature để verify response [V31]. Adapter PHP phải kiểm response theo protocol và allowlist redirect host; create URL không phải bằng chứng payment thành công.
- Điều kiện refund/query phải lấy từ docs chính thức; comment nói “process refunds” hoặc cổng có API refund không chứng minh repo đã hiện thực. Không dịch source không được cấp phép để lấp khoảng trống này.

## 4. Quyết định tái sử dụng theo loại tài sản

| Loại | ViCinema | Lumière | Popcorn Palace |
| --- | --- | --- | --- |
| Backend source | Viết lại PHP; MIT notice có placeholder cần giữ nguyên/làm rõ nếu dùng đáng kể | Java viết lại PHP | Không copy/port, chưa có license |
| Frontend markup/CSS | React/Razor không đưa nguyên; có thể học bố cục | Có thể ADAPT phần HTML/CSS/JS với MIT notice | Không copy React/CSS/template/asset |
| Database/migrations | PostgreSQL/EF không import | JSON không import làm storage chính | MongoDB không import |
| Test | Học scenario, viết test mới | Không có app test tìm thấy | Không có app test tìm thấy |
| Payment secret/config | Không dùng secret/demo/fake/default | Không dùng admin demo | Không dùng Stripe price ID/provider domain cấu hình của tác giả |
| Ảnh/logo/font | Chưa xác minh quyền riêng từng asset | Chưa xác minh ảnh/phông bên thứ ba; MIT repo không thay quyền nội dung | Không lấy; thiếu license cấp dự án |
| Hoàn tiền/đối soát | Chỉ học chỗ thiếu/rủi ro, viết mới | Không có payment | Không copy; tự thiết kế từ docs |
| Docker/dependency | Không mang .NET/Redis/Postgres/Aspire | Không mang Maven/Java/node_modules | Không mang Node/Express/MongoDB |

Bất kỳ phần ADAPT thực sự nào ở giai đoạn sau phải ghi origin URL + SHA + file + phần sửa + license/notice trong hồ sơ nguồn bên thứ ba. Bước phân tích này chưa sao chép phần implementation nào vào main-project. Nội dung báo cáo là mô tả/đánh giá và thiết kế mới.

## 5. Cách xác minh các kết luận âm tính

- LICENSE: xét tracked file list của cả ba repo; loại license của node_modules/vendor khỏi kết luận giấy phép cấp dự án. V có LICENSE.txt; L có LICENSE; P không có file tương ứng và không có trường license trong client/server package.json.
- Công nghệ: đối chiếu manifest thực tế [V02] [V03] [L04] [L11] [P02] [P03], không suy từ tag GitHub.
- Test: V có thư mục tests với unit/integration/API; không thấy bộ test app trong tracked file L/P. Không tính file TestController.java là test tự động.
- TTL: P dùng điều kiện created_dt trong middleware/query; L không có hold TTL trong model/service/controller/app.js đã đọc. Không gọi cả hai là cơ chế giữ ghế nguyên tử.
- Completion: không báo tỷ lệ hoàn thiện tùy ý, không suy “production-grade” từ README. Tìm thấy route/service/UI/test được ghi riêng và chưa chạy ứng dụng.

## 6. Nguồn API và điều kiện sử dụng đã đối chiếu

| Nguồn chính thức | Nội dung dùng trong thiết kế |
| --- | --- |
| [GitHub — Licensing a repository](https://docs.github.com/en/repositories/managing-your-repositorys-settings-and-features/customizing-your-repository/licensing-a-repository) | Không mặc định code public được phép copy/redistribute |
| [TMDB — FAQ](https://developer.themoviedb.org/docs/faq) | Attribution, phi thương mại/thương mại và quyền dữ liệu/ảnh |
| [TMDB — Getting started](https://developer.themoviedb.org/docs/getting-started) | API metadata là integration riêng, không phải API lịch rạp |
| [MoMo — Payment Notification](https://developers.momo.vn/v3/docs/payment/api/result-handling/notification/) | Signature, đối chiếu PartnerCode/OrderId/Amount, acknowledgement |
| [VNPay — PAY](https://sandbox.vnpayment.vn/apis/docs/thanh-toan-pay/pay.html) | Tách IPN/ReturnURL, amount × 100 và checksum |
| [MoMo — Query](https://developers.momo.vn/v3/docs/payment/api/payment-api/query/) | API truy vấn riêng; cần request/ref/merchant chính xác |
| [MoMo — Reverse & Refund](https://developers.momo.vn/v3/docs/payment/api/payment-api/refund/) | Hoàn tiền là giao dịch riêng, không đồng nghĩa cancel đơn |
| [VNPay — QueryDR/Refund](https://sandbox.vnpayment.vn/apis/docs/truy-van-hoan-tien/querydr&refund.html) | Query/refund có contract/chữ ký riêng, không tái dùng mù canonical PAY |
| [MySQL — InnoDB Locking Reads](https://dev.mysql.com/doc/refman/8.4/en/innodb-locking-reads.html) | Locking read trong transaction cho allocation |
| [PHP — Supported Versions](https://www.php.net/supported-versions.php) | Lựa chọn nhánh PHP, kiểm bản vá khi triển khai |

Đối chiếu ngày 16/10/2026. Khi lập trình payment phải khóa phiên bản protocol theo tài khoản merchant; tài liệu và thỏa thuận được cấp khi đó là nguồn kiểm thử cuối cùng.

## 7. Chỉ mục file nguồn đã khảo sát

Các dòng bên dưới chỉ là vị trí bằng chứng; không nhúng lại implementation của repo. Liên kết đều dùng SHA đã clone, không trỏ branch có thể thay đổi.

| Mã | File nguồn tương đối với references/ | Dòng | Bằng chứng |
| --- | --- | --- | --- |
| [V01] | vicinema/src/CinemaTicketBooking.Domain/Entities/Ticket.cs | 10–169 | Trạng thái vé, chủ khóa và allocation |
| [V02] | vicinema/src/CinemaTicketBooking.WebApp/package.json | 1–42 | React/SignalR/TypeScript, không phải frontend PHP |
| [V03] | vicinema/src/CinemaTicketBooking.Infrastructure/CinemaTicketBooking.Infrastructure.csproj | 1–38 | .NET 10, EF, PostgreSQL và package hạ tầng |
| [V04] | vicinema/src/CinemaTicketBooking.WebServer/Extensions/WebApplicationBuilderExtensions.cs | 20–115 | Wolverine/EF transactions và PostgreSQL |
| [V05] | vicinema/src/CinemaTicketBooking.Infrastructure/Cache/TicketLocker.cs | 9–94 | Redis lock gate, DB fallback và safe release |
| [V06] | vicinema/src/CinemaTicketBooking.Application/Features/Tickets/Commands/LockTicketCommand.cs | 18–75 | LockTicket handler/validator |
| [V07] | vicinema/src/CinemaTicketBooking.Infrastructure/Persistence/Repositories/TicketRepository.cs | 6–21 | PostgreSQL advisory transaction lock |
| [V08] | vicinema/src/CinemaTicketBooking.Infrastructure/Persistence/Configurations/BaseEntityConfigurationExtensions.cs | 8–43 | xmin optimistic row version |
| [V09] | vicinema/src/CinemaTicketBooking.Application/Features/Tickets/Commands/ReleaseTicketPaymentByTimeoutCommand.cs | 24–44 | Schedule khi chưa hết hạn nhưng tiếp tục Release |
| [V10] | vicinema/src/CinemaTicketBooking.Application/Features/Bookings/Commands/CreateBookingCommand.cs | 97–255 | Tạo booking, định giá, gateway call trước commit |
| [V11] | vicinema/src/CinemaTicketBooking.Domain/Entities/Booking.cs | 91–258 | Đính vé, đồ ăn và confirm/cancel/check-in |
| [V12] | vicinema/src/CinemaTicketBooking.WebServer/ApiEndpoints/PaymentEndpoints.cs | 16–479 | Fake/IPN/return/result, amount guards và public lookup |
| [V13] | vicinema/src/CinemaTicketBooking.Infrastructure/Payments/NoPaymentGatewayService.cs | 52–98 | Fake gateway tự success khi thiếu chữ ký |
| [V14] | vicinema/src/CinemaTicketBooking.Infrastructure/DependencyInjection.cs | 83–106 | Đăng ký fake/real gateway và mail sender |
| [V15] | vicinema/src/CinemaTicketBooking.Application/Features/Payments/Commands/VerifyPaymentCommand.cs | 36–198 | Provider từ command, idempotency và nhánh failure có mutation |
| [V16] | vicinema/src/CinemaTicketBooking.Application/Features/Bookings/Commands/CancelBookingCommand.cs | 9–42 | Cancel handler không kiểm owner |
| [V17] | vicinema/src/CinemaTicketBooking.Application/Features/Bookings/Commands/CheckinBookingCommand.cs | 9–22 | Check-in handler không kiểm staff |
| [V18] | vicinema/src/CinemaTicketBooking.Domain/Services/ShowTimeSchedulingService.cs | 24–92 | Resolve giá và kiểm tra overlap suất chiếu |
| [V19] | vicinema/src/CinemaTicketBooking.WebServer/Controllers/ShowTimeController.cs | 1–100 | Admin quản lý suất chiếu |
| [V20] | vicinema/src/CinemaTicketBooking.Domain/Entities/Screen.cs | 34–66 | Phòng, seat map, format và ghế vật lý |
| [V21] | vicinema/src/CinemaTicketBooking.WebServer/ApiEndpoints/ShowTimeEndpoints.cs | 17–190 | Routes và LockBy/CustomerSessionId từ request |
| [V22] | vicinema/tests/CinemaTicketBooking.IntegrationTests/ApplicationTests/FeatureTests/TicketLockFeatureTests.cs | 9–196 | Source test race, Redis fallback, timeout, recovery |
| [V23] | vicinema/src/CinemaTicketBooking.Application/Features/Bookings/Services/BookingPricingService.cs | 13–170 | Pricing pipeline, coupon và ưu đãi |
| [V24] | vicinema/src/CinemaTicketBooking.Infrastructure/Auth/AuthDependencyInjection.cs | 29–148 | Identity, JWT, permission policies; không fallback policy |
| [V25] | vicinema/src/CinemaTicketBooking.Application/Features/Bookings/Queries/GetBookingByIdQuery.cs | 18–61 | Owner/session check khi đọc booking |
| [V26] | vicinema/src/CinemaTicketBooking.Application/EventHandling/BookingEventHandlers/BookingConfirmedHandlers.cs | 20–105 | Email sau xác nhận, nhánh nuốt exception |
| [V27] | vicinema/src/CinemaTicketBooking.WebServer/Hubs/SignalRTicketRealtimePublisher.cs | 9–18 | Phát nguyên event tới group suất |
| [V28] | vicinema/tests/CinemaTicketBooking.IntegrationTests/ApiTests/PaymentEndpointsTests.cs | 20–155 | Source test fake payment success/failure |
| [V29] | vicinema/LICENSE.txt | 1–21 | MIT có placeholder copyright |
| [V30] | vicinema/src/CinemaTicketBooking.Domain/Services/SeatSelection/SeatSelectionValidator.cs | 1–100 | Quy tắc chọn ghế và validator |
| [V31] | vicinema/src/CinemaTicketBooking.Infrastructure/Payments/Momo/MomoPaymentService.cs | 31–304 | MoMo create và verify signature/result |
| [V32] | vicinema/src/CinemaTicketBooking.Infrastructure/Payments/Momo/MomoSigning.cs | 14–49 | Canonical field order và HMAC SHA-256 |
| [V33] | vicinema/src/CinemaTicketBooking.Infrastructure/Payments/Vnpay/VnpayPaymentService.cs | 25–144 | VNPay amount, URL, signature/result |
| [V34] | vicinema/src/CinemaTicketBooking.Infrastructure/Payments/Vnpay/VnpayHashing.cs | 15–31 | Sorted URL encoding và HMAC SHA-512 |
| [V35] | vicinema/src/CinemaTicketBooking.WebServer/Controllers/MovieController.cs | 16–80 | Admin MVC có auth/permission |
| [V36] | vicinema/src/CinemaTicketBooking.WebServer/Views/Movie/Index.cshtml | 1–80 | Admin movie view Razor |
| [V37] | vicinema/src/CinemaTicketBooking.WebApp/src/pages/ShowtimeSeatSelection.tsx | 166–340 | React chọn ghế, API lock/release và realtime |
| [V38] | vicinema/src/CinemaTicketBooking.WebServer/Hubs/TicketStatusHub.cs | 9–36 | Anonymous subscription group suất chiếu |
| [V39] | vicinema/src/CinemaTicketBooking.Application/Features/Tickets/Commands/RecoverStaleTicketLocksCommand.cs | 25–72 | Recovery các khóa/đơn hết hạn |
| [V40] | vicinema/src/CinemaTicketBooking.Application/Features/Payments/Commands/RetryPaymentCommand.cs | 28–145 | Retry với payment transaction mới |
| [V41] | vicinema/src/CinemaTicketBooking.Application/EventHandling/BookingEventHandlers/BookingConfirmationTemplate.cs | 1–65 | Email template/model ViCinema |
| [V42] | vicinema/src/CinemaTicketBooking.Application/Abstractions/Realtime/ITicketRealtimePublisher.cs | 1–23 | Event chứa LockingBy |
| [V43] | vicinema/src/CinemaTicketBooking.WebServer/ApiEndpoints/BookingEndpoints.cs | 17–119 | Booking routes thiếu auth guard riêng cho cancel/check-in |
| [V44] | vicinema/src/CinemaTicketBooking.WebServer/Program.cs | 145–170 | Pipeline auth và map fake/booking/payment hubs |
| [L01] | lumiere-cinema/frontend/index.html | 1–274 | Tên Lumière, layout, ghế và admin markup |
| [L02] | lumiere-cinema/frontend/src/js/app.js | 1–640 | Luồng UI, availability, chọn ghế và admin login frontend |
| [L03] | lumiere-cinema/frontend/src/css/styles.css | 1–1100 | Design tokens, ghế, responsive, admin styles |
| [L04] | lumiere-cinema/backend/pom.xml | 1–54 | Java 17/Spring Boot 3.2, Jackson |
| [L05] | lumiere-cinema/backend/src/cinema/service/ReservationService.java | 31–115 | Validate phạm vi, duplicate và ghế đã đặt |
| [L06] | lumiere-cinema/backend/src/cinema/service/ScreeningService.java | 34–92 | Khoảng chiếu + 15 phút, overlap, ngày giờ |
| [L07] | lumiere-cinema/backend/src/cinema/repository/ReservationRepository.java | 16–75 | ArrayList, nextId, save JSON và lỗi chỉ log |
| [L08] | lumiere-cinema/backend/src/cinema/controller/LoginController.java | 13–63 | Login demo và logs không auth |
| [L09] | lumiere-cinema/backend/src/cinema/controller/MovieController.java | 11–59 | CRUD phim không auth server |
| [L10] | lumiere-cinema/backend/src/cinema/controller/ReservationController.java | 11–52 | Create/list/delete reservation không owner guard |
| [L11] | lumiere-cinema/frontend/package.json | 1–14 | Frontend Vite/vanilla, không React |
| [L12] | lumiere-cinema/LICENSE | 1–21 | MIT Copyright 2026 Nurek54 |
| [L13] | lumiere-cinema/backend/src/cinema/repository/ScreeningRepository.java | 16–73 | Storage JSON suất chiếu |
| [L14] | lumiere-cinema/backend/src/cinema/service/LoggingService.java | 1–26 | Business log file |
| [P01] | popcorn-palace/README.md | 1–100 | Tuyên bố tính năng, không LICENSE cấp dự án |
| [P02] | popcorn-palace/server/package.json | 1–41 | Express/Mongoose/Stripe/Resend, không trường license |
| [P03] | popcorn-palace/client/package.json | 1–39 | React frontend và dependency manifest |
| [P04] | popcorn-palace/server/services/tmdb.services.ts | 8–82 | Movie detail/credits/videos qua bearer token, fr-FR |
| [P05] | popcorn-palace/server/controllers/screening.controller.ts | 10–90 | Map TMDB vào screening và availability từ bookings |
| [P06] | popcorn-palace/server/controllers/booking.controller.ts | 9–84 | Giá từ body, checkout gán user, status và email |
| [P07] | popcorn-palace/server/middlewares/verifyBooking.ts | 7–79 | Regex, read-before-save và TTL 15 phút |
| [P08] | popcorn-palace/server/models/booking.model.ts | 23–50 | Booking schema không unique inventory |
| [P09] | popcorn-palace/server/services/stripe.services.ts | 9–59 | Stripe price IDs phía server, quantity, truy vấn paid |
| [P10] | popcorn-palace/server/services/email.services.ts | 16–49 | Resend/email data và failure không retry durable |
| [P11] | popcorn-palace/server/routes/booking.routes.ts | 9–39 | Public booking get, checkout/status có auth nhưng không owner |
| [P12] | popcorn-palace/server/Dockerfile | 1–15 | Node image, npm install/build |
| [P13] | popcorn-palace/server/models/screening.model.ts | 3–43 | Movie embedded trong screening |
| [P14] | popcorn-palace/server/routes/screening.routes.ts | 9–35 | Admin check khi thêm screening |
| [P15] | popcorn-palace/server/middlewares/verifyAuth.ts | 18–63 | JWT cookie và isAdmin |
| [P16] | popcorn-palace/server/templates/confirmationEmail.ts | 1–60 | Email template: chỉ xác nhận vị trí, không sao chép |
| [P17] | popcorn-palace/client/src/pages/Screening/SeatSelection.tsx | 65–161 | Grid A-K/1-9, số ghế theo vé |
| [P18] | popcorn-palace/client/src/pages/Payment/Countdown.tsx | 12–43 | Countdown phía client từ createdDate |
| [P19] | popcorn-palace/server/controllers/user.controller.ts | 8–16 | Lịch sử vé lọc user_id và payment_status |
| [P20] | popcorn-palace/server/index.ts | 26–81 | Helmet/CORS/cookie/session/routes |
| [P21] | popcorn-palace/client/src/pages/Confirmation/ConfirmationPage.tsx | 18–90 | Trang xác nhận phía React |
| [P22] | popcorn-palace/server/middlewares/verifyScreening.ts | 7–42 | So ngày bằng nhau, screening ID validation |
| [P23] | popcorn-palace/server/controllers/auth.controller.ts | 15–108 | Bcrypt signup, login và session token |
| [P24] | popcorn-palace/server/docker-compose.yaml | 1–11 | Compose chỉ server Node |
| [V45] | vicinema/README.md | 1–70 | CLAIM production-grade trong README |
| [V46] | vicinema/src/CinemaTicketBooking.Domain/Events/BookingEvents.cs | 30–43 | Comment nhắc refund, không refund handler |
| [V47] | vicinema/src/CinemaTicketBooking.Domain/Events/ShowTimeEvents.cs | 19–30 | Comment process refunds khi hủy suất |
| [V48] | vicinema/src/CinemaTicketBooking.Application/Abstractions/Payments/IPaymentService.cs | 9–35 | Payment interface chỉ Create/Confirm |
| [V49] | vicinema/src/CinemaTicketBooking.WebApp/src/pages/Home.tsx | 1–110 | Frontend Home, mock khoảng cách/tiện ích và tải API |
| [V50] | vicinema/src/CinemaTicketBooking.WebApp/src/apis/httpClient.ts | 1–110 | Axios client và token refresh |
| [V51] | vicinema/docker-compose.yaml | 1–100 | Docker Compose tham khảo, khác stack PHP |
| [V52] | vicinema/src/CinemaTicketBooking.WebServer/Dockerfile | 1–30 | Docker backend .NET, phải viết lại |
| [L15] | lumiere-cinema/README.md | 28–150 | README live seat/atomic writes/admin và giới hạn kiểm chứng |
| [P25] | popcorn-palace/client/src/pages/Home/HomePage.tsx | 1–24 | Frontend HomePage có component thật |
| [P26] | popcorn-palace/client/src/main.tsx | 1–31 | React router và route của frontend |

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
[L11]: https://github.com/Nurek54/Cinema_Booking_System/blob/f59f5eba2772db145b78626361909fc14b3d9d4a/frontend/package.json#L1-L14
[L12]: https://github.com/Nurek54/Cinema_Booking_System/blob/f59f5eba2772db145b78626361909fc14b3d9d4a/LICENSE#L1-L21
[L13]: https://github.com/Nurek54/Cinema_Booking_System/blob/f59f5eba2772db145b78626361909fc14b3d9d4a/backend/src/cinema/repository/ScreeningRepository.java#L16-L73
[L14]: https://github.com/Nurek54/Cinema_Booking_System/blob/f59f5eba2772db145b78626361909fc14b3d9d4a/backend/src/cinema/service/LoggingService.java#L1-L26
[L15]: https://github.com/Nurek54/Cinema_Booking_System/blob/f59f5eba2772db145b78626361909fc14b3d9d4a/README.md#L28-L150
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
[P13]: https://github.com/louis-va/popcorn-palace/blob/692928b5ccdddf4f098ee8b2c89496b161573a47/server/models/screening.model.ts#L3-L43
[P14]: https://github.com/louis-va/popcorn-palace/blob/692928b5ccdddf4f098ee8b2c89496b161573a47/server/routes/screening.routes.ts#L9-L35
[P15]: https://github.com/louis-va/popcorn-palace/blob/692928b5ccdddf4f098ee8b2c89496b161573a47/server/middlewares/verifyAuth.ts#L18-L63
[P16]: https://github.com/louis-va/popcorn-palace/blob/692928b5ccdddf4f098ee8b2c89496b161573a47/server/templates/confirmationEmail.ts#L1-L60
[P17]: https://github.com/louis-va/popcorn-palace/blob/692928b5ccdddf4f098ee8b2c89496b161573a47/client/src/pages/Screening/SeatSelection.tsx#L65-L161
[P18]: https://github.com/louis-va/popcorn-palace/blob/692928b5ccdddf4f098ee8b2c89496b161573a47/client/src/pages/Payment/Countdown.tsx#L12-L43
[P19]: https://github.com/louis-va/popcorn-palace/blob/692928b5ccdddf4f098ee8b2c89496b161573a47/server/controllers/user.controller.ts#L8-L16
[P20]: https://github.com/louis-va/popcorn-palace/blob/692928b5ccdddf4f098ee8b2c89496b161573a47/server/index.ts#L26-L81
[P21]: https://github.com/louis-va/popcorn-palace/blob/692928b5ccdddf4f098ee8b2c89496b161573a47/client/src/pages/Confirmation/ConfirmationPage.tsx#L18-L90
[P22]: https://github.com/louis-va/popcorn-palace/blob/692928b5ccdddf4f098ee8b2c89496b161573a47/server/middlewares/verifyScreening.ts#L7-L42
[P23]: https://github.com/louis-va/popcorn-palace/blob/692928b5ccdddf4f098ee8b2c89496b161573a47/server/controllers/auth.controller.ts#L15-L108
[P24]: https://github.com/louis-va/popcorn-palace/blob/692928b5ccdddf4f098ee8b2c89496b161573a47/server/docker-compose.yaml#L1-L11
[P25]: https://github.com/louis-va/popcorn-palace/blob/692928b5ccdddf4f098ee8b2c89496b161573a47/client/src/pages/Home/HomePage.tsx#L1-L24
[P26]: https://github.com/louis-va/popcorn-palace/blob/692928b5ccdddf4f098ee8b2c89496b161573a47/client/src/main.tsx#L1-L31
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
[V32]: https://github.com/annghdev/vicinema/blob/5b29008362507399eaa9873377a2790779008ce3/src/CinemaTicketBooking.Infrastructure/Payments/Momo/MomoSigning.cs#L14-L49
[V33]: https://github.com/annghdev/vicinema/blob/5b29008362507399eaa9873377a2790779008ce3/src/CinemaTicketBooking.Infrastructure/Payments/Vnpay/VnpayPaymentService.cs#L25-L144
[V34]: https://github.com/annghdev/vicinema/blob/5b29008362507399eaa9873377a2790779008ce3/src/CinemaTicketBooking.Infrastructure/Payments/Vnpay/VnpayHashing.cs#L15-L31
[V35]: https://github.com/annghdev/vicinema/blob/5b29008362507399eaa9873377a2790779008ce3/src/CinemaTicketBooking.WebServer/Controllers/MovieController.cs#L16-L80
[V36]: https://github.com/annghdev/vicinema/blob/5b29008362507399eaa9873377a2790779008ce3/src/CinemaTicketBooking.WebServer/Views/Movie/Index.cshtml#L1-L80
[V37]: https://github.com/annghdev/vicinema/blob/5b29008362507399eaa9873377a2790779008ce3/src/CinemaTicketBooking.WebApp/src/pages/ShowtimeSeatSelection.tsx#L166-L340
[V38]: https://github.com/annghdev/vicinema/blob/5b29008362507399eaa9873377a2790779008ce3/src/CinemaTicketBooking.WebServer/Hubs/TicketStatusHub.cs#L9-L36
[V39]: https://github.com/annghdev/vicinema/blob/5b29008362507399eaa9873377a2790779008ce3/src/CinemaTicketBooking.Application/Features/Tickets/Commands/RecoverStaleTicketLocksCommand.cs#L25-L72
[V40]: https://github.com/annghdev/vicinema/blob/5b29008362507399eaa9873377a2790779008ce3/src/CinemaTicketBooking.Application/Features/Payments/Commands/RetryPaymentCommand.cs#L28-L145
[V41]: https://github.com/annghdev/vicinema/blob/5b29008362507399eaa9873377a2790779008ce3/src/CinemaTicketBooking.Application/EventHandling/BookingEventHandlers/BookingConfirmationTemplate.cs#L1-L65
[V42]: https://github.com/annghdev/vicinema/blob/5b29008362507399eaa9873377a2790779008ce3/src/CinemaTicketBooking.Application/Abstractions/Realtime/ITicketRealtimePublisher.cs#L1-L23
[V43]: https://github.com/annghdev/vicinema/blob/5b29008362507399eaa9873377a2790779008ce3/src/CinemaTicketBooking.WebServer/ApiEndpoints/BookingEndpoints.cs#L17-L119
[V44]: https://github.com/annghdev/vicinema/blob/5b29008362507399eaa9873377a2790779008ce3/src/CinemaTicketBooking.WebServer/Program.cs#L145-L170
[V45]: https://github.com/annghdev/vicinema/blob/5b29008362507399eaa9873377a2790779008ce3/README.md#L1-L70
[V46]: https://github.com/annghdev/vicinema/blob/5b29008362507399eaa9873377a2790779008ce3/src/CinemaTicketBooking.Domain/Events/BookingEvents.cs#L30-L43
[V47]: https://github.com/annghdev/vicinema/blob/5b29008362507399eaa9873377a2790779008ce3/src/CinemaTicketBooking.Domain/Events/ShowTimeEvents.cs#L19-L30
[V48]: https://github.com/annghdev/vicinema/blob/5b29008362507399eaa9873377a2790779008ce3/src/CinemaTicketBooking.Application/Abstractions/Payments/IPaymentService.cs#L9-L35
[V49]: https://github.com/annghdev/vicinema/blob/5b29008362507399eaa9873377a2790779008ce3/src/CinemaTicketBooking.WebApp/src/pages/Home.tsx#L1-L110
[V50]: https://github.com/annghdev/vicinema/blob/5b29008362507399eaa9873377a2790779008ce3/src/CinemaTicketBooking.WebApp/src/apis/httpClient.ts#L1-L110
[V51]: https://github.com/annghdev/vicinema/blob/5b29008362507399eaa9873377a2790779008ce3/docker-compose.yaml#L1-L100
[V52]: https://github.com/annghdev/vicinema/blob/5b29008362507399eaa9873377a2790779008ce3/src/CinemaTicketBooking.WebServer/Dockerfile#L1-L30
