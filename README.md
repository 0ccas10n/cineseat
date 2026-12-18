# Cinema Booking

Web app bán vé xem phim: Laravel 13 (PHP 8.4, Blade), MySQL 8.4, Apache, Bootstrap 5 và jQuery. Toàn bộ PHP, Composer
và MySQL chạy trong Docker.

## Đọc theo thứ tự nào

1. README này: cài, chạy, cấu hình, test.
2. `docs/requirements.md`: phạm vi và các quyết định (mục 7 là bản hiện hành).
3. `docs/architecture.md`: kiến trúc; `docs/database-design.md`: bảng và quan hệ.
4. `docs/feature-mapping.md`: tính năng nào nằm ở đâu trong code; `tests/`: hành vi cụ thể.

Các tài liệu có thể nhắc `docs/plans/...`, `TASKS.md`, `HANDOFF.md` hoặc `AGENTS.md`: đó là ghi chú làm việc nội bộ,
không có trong repo công khai. Khi cần, hỏi người phụ trách; nội dung chính đã nằm trong các tài liệu liệt kê ở trên.

## Yêu cầu

- Docker Desktop (Compose V2). Không cần PHP, Composer hay MySQL trên host.
- Cổng `8080` rảnh trên host; profile `dev` cần thêm cổng `8025` (Mailpit). Cả hai chỉ bind `127.0.0.1`.
- Node.js trên host chỉ để chạy test JavaScript.

## Cài lần đầu

1. Tạo `.env` rồi đổi hai mật khẩu mẫu:

   ```powershell
   Copy-Item .env.example .env
   ```

2. Dựng image, khởi động và cài dependency:

   ```powershell
   docker compose up -d --build
   ```

   ```powershell
   docker compose exec app composer install
   ```

3. Tạo hai khóa, dán vào `.env` (`APP_KEY` và `CINEMA_APP_KEYS`):

   ```powershell
   docker compose exec app php -r 'echo "base64:".base64_encode(random_bytes(32)), PHP_EOL;'
   ```

   ```powershell
   docker compose exec app php -r 'echo "k1:".base64_encode(random_bytes(32)), PHP_EOL;'
   ```

4. Nạp biến môi trường mới vào container:

   ```powershell
   docker compose --profile dev up -d
   ```

5. Chuẩn bị database theo đúng trường hợp ở mục dưới.
6. Mở <http://localhost:8080>. `GET /health` trả 200 khi đọc được database. Thư dev xem ở <http://localhost:8025>.

## Database

Xem lịch sử đã áp bằng `php artisan migrate:status` (chỉ đọc). Đừng dùng `migrate --pretend` để xem thử trên
database rỗng: lệnh vẫn tạo bảng `migrations`. Sao lưu database có dữ liệu trước khi chạy migrate.

### Database rỗng

```powershell
docker compose exec app php artisan migrate
```

Lệnh này nạp `database/schema/mysql-schema.sql` rồi chạy migration còn lại.

`php artisan db:seed` chỉ chạy được trên database test `cinema_booking_test`. Database dev bị từ chối, nên thêm ba vai
trò bằng tay (đăng ký tài khoản cần vai trò `customer`):

```sql
INSERT INTO roles (code, name, created_at, updated_at) VALUES
  ('admin', 'Quản trị viên', UTC_TIMESTAMP(6), UTC_TIMESTAMP(6)),
  ('staff', 'Nhân viên rạp', UTC_TIMESTAMP(6), UTC_TIMESTAMP(6)),
  ('customer', 'Khách hàng', UTC_TIMESTAMP(6), UTC_TIMESTAMP(6));
```

Gán quyền quản trị cho một tài khoản đã đăng ký (thay email):

```sql
INSERT INTO user_roles (user_id, role_id, created_at)
SELECT u.id, r.id, UTC_TIMESTAMP(6) FROM users u JOIN roles r ON r.code = 'admin'
WHERE u.email = 'ban@example.com';
```

Chạy SQL bằng lệnh dưới đây (dùng đúng tài khoản và database cấu hình cho service `db`). Trước khi ghi, gõ
`SELECT DATABASE();` và kiểm đó là database bạn muốn sửa:

```powershell
docker compose exec db sh -c 'MYSQL_PWD="$MYSQL_PASSWORD" mysql -u"$MYSQL_USER" "$MYSQL_DATABASE"'
```

Muốn xem bằng giao diện web, bật Adminer (profile `dbadmin`, cần cổng `8081` rảnh). Nó không khởi động lại `db`:

```powershell
docker compose --profile dbadmin up -d --no-deps adminer
```

Mở <http://localhost:8081>, chọn hệ MySQL, server `db`, đăng nhập bằng `CINEMA_DB_USER`/`CINEMA_DB_PASSWORD`
trong `.env`. Sửa dữ liệu tay sẽ bỏ qua ràng buộc của ứng dụng (khóa ghế, trạng thái booking, soft delete), nên
chủ yếu dùng để xem. Tắt bằng `docker compose --profile dbadmin stop adminer`.

### Database cũ đã đủ migration 001–009

Database do công cụ `bin/migrate.php` cũ tạo, chưa có bảng `migrations`:

```powershell
docker compose exec app php artisan cinema:baseline-mark
```

```powershell
docker compose exec app php artisan migrate
```

`cinema:baseline-mark` chỉ ghi dấu mốc sau khi `schema_migrations` đủ đúng chín bản và checksum khớp.

### Database cũ thiếu migration hoặc lệch checksum

`cinema:baseline-mark` báo một trong hai lỗi dưới đây thì dừng lại, không sửa tay bảng lịch sử.

**`checksum mismatch`:** file SQL đã áp khác file trong repo. Không chạy lệnh ghi nào; đối chiếu SQL đã áp với
`database/migrations/*.up.sql` trước (công cụ cũ bỏ qua bản đã áp nên chạy lại `up` không sửa được).

**`Missing legacy migration`:** database chưa đủ 001–009. Sao lưu, xác nhận đúng database, rồi dùng công cụ cũ ở bản
code trước khi gỡ (commit `d4e105e`, giữ nguyên `.env` có `CINEMA_APP_ENV=development`):

```powershell
git switch --detach d4e105e
```

```powershell
docker compose exec app composer dump-autoload
```

Trước khi ghi, xem trạng thái (chỉ đọc) và toàn bộ lịch sử đã áp:

```powershell
docker compose exec app php bin/migrate.php status --allow-dev-db
```

```powershell
docker compose exec db sh -c 'MYSQL_PWD="$MYSQL_PASSWORD" mysql -u"$MYSQL_USER" "$MYSQL_DATABASE" -e "SELECT DATABASE(); SELECT version FROM schema_migrations ORDER BY version"'
```

Cả hai lệnh phải đọc cùng một database: tên ở dòng `Database name` của `status` trùng kết quả `SELECT DATABASE()`, và
là database bạn muốn nâng. Dừng, không chạy `up`, nếu một trong hai lệnh lỗi. `status` vẫn thoát mã 0 khi phát hiện
lệch checksum, nên phải đọc output: dừng nếu có dòng `MISMATCH`, nếu một bản `pending` đứng trước một bản `applied`
(lịch sử đứt đoạn), hoặc nếu danh sách từ bảng có tên không trùng nguyên văn một dòng `applied` của `status` (bản
ngoài 001–009 không được `status` liệt kê). `cinema:baseline-mark` chỉ báo lỗi đầu tiên, nên thiếu migration vẫn có thể che một lỗi lệch checksum phía
sau. Chỉ khi các bản `applied` liền nhau từ 001, không lệch và phần còn lại `pending` thì chạy:

```powershell
docker compose exec app php bin/migrate.php up --allow-dev-db
```

Cờ `--allow-dev-db` chỉ mở ngoại lệ cho tên mặc định `cinema_booking` (khi `CINEMA_APP_ENV=development`). Database
đặt tên khác, không thuộc danh sách cấm của công cụ cũ, được ghi dù có cờ hay không, nên bước đối chiếu tên ở trên là
bắt buộc. Công cụ cũ từ chối `up` khi `CINEMA_APP_ENV=production`. Xong thì quay lại nhánh hiện hành (`git switch -`), chạy lại `composer dump-autoload` và làm như mục trên.

## Tiến trình nền

| Service | Lệnh | Việc |
|---|---|---|
| `scheduler` | `php artisan schedule:work` | Mỗi 30 giây: `cinema:expire-holds`, `cinema:expire-bookings`, `cinema:reconcile-payments` |
| `worker` (profile `dev`) | `php artisan queue:work database` | Gửi email xác nhận đặt vé |

Cả hai đọc code một lần lúc khởi động. Sau khi đổi code, khởi động lại:

```powershell
docker compose --profile dev restart worker scheduler
```

Kiểm tra trạng thái và log (phải `healthy` sau khoảng 1–2 phút):

```powershell
docker compose --profile dev ps
```

```powershell
docker compose logs --tail 40 scheduler worker
```

Thư gửi lỗi nằm trong `failed_jobs`. Nên gửi lại từ trang **Mail lỗi** của quản trị (`/admin/failed-mails`): trang
chỉ đưa lại job mail đúng dạng hệ thống tạo ra (job khác dạng hiện "không đọc được", kể cả job cũ sau khi đổi mã job
hoặc nâng Laravel) và cảnh báo khả năng khách nhận thư thứ hai. Dòng lệnh (`queue:retry all` đưa lại mọi job, không
kiểm gì):

```powershell
docker compose exec app php artisan queue:failed
```

```powershell
docker compose exec app php artisan queue:retry all
```

## Trang quản trị

Tài khoản quản trị bấm **Quản trị** trên thanh điều hướng để mở `/admin`: số liệu của một rạp trong một ngày (giờ
rạp) và menu tới các trang. Tiền thu tính theo lúc hệ thống ghi nhận, tiền hoàn theo giờ đã hoàn, yêu cầu chưa hoàn
không trừ; cổng `fake` và sandbox vẫn tính. Review mở, lượt cần xử lý và mail lỗi là số hiện tại của toàn hệ thống.

| Trang | Việc làm được |
|---|---|
| `/admin/bookings` | Lọc theo trạng thái, suất; tra đúng mã đơn hoặc email; xem chi tiết và sang trang Thanh toán. Không hiện token, QR, link thanh toán |
| `/admin/price-rules` | Tạo và ngừng giá vé; không sửa. Rule chồng lấn cùng priority bị từ chối. Chỉ ảnh hưởng suất publish sau đó |
| `/admin/concessions` | Thêm bắp nước, sửa tên và giá, bật/tắt bán; SKU không đổi được; không xóa |
| `/admin/audit-logs` | Xem nhật ký thao tác, lọc theo loại và id đối tượng |
| `/admin/failed-mails` | Xem mail xác nhận gửi lỗi và gửi lại đúng job cũ |
| `/admin/payments` | Đối soát và ghi sổ hoàn tiền, xem mục [Trang "Thanh toán" của quản trị](#trang-thanh-toán-của-quản-trị) |

Phim, phòng và suất chiếu cũng mở từ menu này. Nhập phim từ TMDB mở từ trang Phim, xem mục dưới.

## Thanh toán VNPay sandbox (tùy chọn)

Mặc định chỉ bật cổng giả lập `fake`. VNPay chỉ chạy sandbox, không dùng được ở production.

1. Trong `.env`, đặt `CINEMA_VNPAY_TMN_CODE`, `CINEMA_VNPAY_HASH_SECRET` (VNPay cấp khi đăng ký sandbox) và
   `CINEMA_PAYMENT_PROVIDERS`: `fake,vnpay` nếu **không** mở tunnel, chỉ `vnpay` nếu sẽ mở tunnel (xem cảnh báo
   dưới). `CINEMA_APP_URL` là địa chỉ khách dùng để mở ứng dụng (VNPay đưa khách về đó; để trống là
   `http://localhost:8080`).
2. Tạo lại hai service để nhận biến mới (không đụng database). Sửa `.env` thôi chưa đổi gì trong container đang
   chạy, nên bước này phải xong **trước khi** mở tunnel:

   ```powershell
   docker compose --profile dev up -d --no-deps app scheduler
   ```

Thiếu hoặc sai định dạng mã merchant (8 ký tự chữ và số), secret rỗng, `CINEMA_APP_URL` không hợp lệ, hoặc bật ở
production thì cả ứng dụng trả 503. Secret sai nhưng có giá trị **không** bị phát hiện lúc khởi động: VNPay sẽ báo sai
chữ ký khi khách sang cổng.

Kết quả thanh toán chỉ được ghi qua IPN `GET /api/payments/vnpay/ipn`. VNPay gọi từ Internet và đòi HTTPS, nên máy dev
cần tunnel HTTPS trỏ tới `127.0.0.1:8080`, rồi đăng ký `https://<tên-miền-tunnel>/api/payments/vnpay/ipn` với VNPay
(cấu hình phía merchant). Trang khách quay về chỉ đọc database.

**Mở tunnel thì đặt `CINEMA_PAYMENT_PROVIDERS=vnpay` (tắt `fake`) và đóng tunnel ngay sau khi thử.** Secret mặc định
của cổng giả lập nằm trong repo, còn tunnel đưa cả ứng dụng dev (kể cả trang lỗi chi tiết) ra Internet.

### Đối soát khi mất IPN (QueryDR)

`scheduler` chạy `cinema:reconcile-payments` mỗi 30 giây. Lượt VNPay được hỏi lần đầu sau 180 giây, sau đó cách 300
giây (VNPay coi hỏi lại trong 5 phút là request trùng); đơn bị hủy hoặc hết hạn thì hỏi ngay. Lượt đã có kết quả
qua IPN không bị hỏi nữa; quá 24 giờ chưa ngã ngũ thì chuyển sang đối soát tay (trang **Thanh toán** của quản trị).

**Chưa xác minh được với sandbox:** ngày 29/11/2026 API `querydr` trả `99 Unexpected error` cho mọi request, nên
thuật toán ký response, đơn vị `vnp_Amount` và nghĩa của `vnp_TransactionStatus` mới theo tài liệu. Vì vậy:

- query báo đã thu mà số tiền khác số phải thu thì chỉ chờ người đối soát, không hủy đơn, không tạo yêu cầu hoàn;
- mã `02` chỉ đóng lượt sau khi link thanh toán hết hạn;
- IPN không tới và query lỗi thì đơn hết hạn dù khách đã trả; đối chiếu tay trên trang quản trị của VNPay.

Mỗi lần query hỏng, log của `scheduler` có một dòng
`[reconcile-payments] query_failed provider=vnpay attempt=<id> reason=<mã>` (`api_99`, `http_403`, `transport`,
`signature`…) và dòng bộ đếm có `failed` khác 0.

Bỏ một cổng khỏi `CINEMA_PAYMENT_PROVIDERS` khi còn lượt chờ thì các lượt đó nằm chờ tới khi bật lại, dòng bộ đếm
hiện `skipped=<số lượt>`; cổng khác vẫn được đối soát.

### Trang "Thanh toán" của quản trị

Tài khoản quản trị mở `/admin/payments`: ba nhóm cần xử lý (review chưa đóng, lượt chờ người, lượt cổng không hỏi
được), chi tiết từng lượt, và chỉ những nút mà trạng thái cho phép:

- đối soát: hỏi lại cổng, kết luận không thu, ghi nhận khoản thu đã đối chiếu (chỉ khi đơn không còn chờ trả; không
  xác nhận đơn, không phát vé), đánh dấu đang kiểm tra, đóng review;
- hoàn tiền: tạo yêu cầu → duyệt → **bấm "Bắt đầu chuyển tiền" trước khi chuyển** → ghi kết quả kèm mã giao dịch,
  chứng từ, giờ hoàn; khoản đã trả ngoài hệ thống ghi bằng "Ghi khoản đã hoàn ngoài".

**Tiền luôn chuyển tay ngoài hệ thống; trang chỉ ghi sổ.** Số đã chuyển khác số yêu cầu thì ghi "thất bại" và nhập
đúng số đã chuyển kèm mã giao dịch, chứng từ, giờ (ghi trong một bước), rồi tạo yêu cầu cho phần còn lại. Chỉ admin đã
bấm "Bắt đầu chuyển tiền" được ghi "thất bại"; chưa rõ thì ghi "Chưa rõ kết quả". Một mã chứng từ thu chỉ ghi được một
lần; cổng báo thu bằng mã đã ghi tay cho lượt khác (cùng tài khoản cổng) thì lượt đó không được phát vé mà chờ đối
soát. Giờ hoàn không được sớm hơn giờ khách trả. Số tiền và kết quả đã ghi không sửa được trong app. Không nhập số tài khoản, tên khách hay mật khẩu vào ô chứng
từ. Báo "Không rõ thao tác đã được lưu chưa" thì đọc lại chi tiết trước khi làm tiếp.

### Đóng review khi cổng không thu tiền (dòng lệnh)

Lượt bị nghi ngờ hoặc lệch tiền tạo một dòng `payment_reviews` và chặn khách mở lượt mới cho tới khi review
`resolved`. Sau khi đã đối chiếu trên trang quản trị của VNPay rằng lượt đó **đã chốt và không thu tiền**:

```powershell
docker compose exec app php artisan cinema:resolve-payment-review 12 --reference="VNPay portal 29/11, ho so 123"
```

`--reference` chỉ ghi mã hồ sơ đối soát (được lưu vào review và audit), không dán bí mật hay dữ liệu khách. Lệnh từ
chối review đã đóng, review thuộc khoản đã thu (xử lý bằng luồng hoàn tiền ở trang Thanh toán) và lượt đang được hỏi
cổng (chạy lại sau một phút). Cổng báo tin mới về lượt đó thì review tự mở lại.

Khi thư mục `docker/` đổi, build lại image rồi tạo lại service:

```powershell
docker compose --profile dev build app
```

## Thanh toán payOS VietQR (tùy chọn, TIỀN THẬT)

payOS **không có sandbox**: mọi giao dịch là chuyển khoản thật vào tài khoản đã liên kết với kênh thanh toán. Chỉ dùng
để demo với số tiền nhỏ vào tài khoản của chính bạn; **tắt khi demo công khai hoặc cho người ngoài dùng**.
Production chỉ bật được khi đặt thêm `CINEMA_PAYOS_ALLOW_PRODUCTION=1` (Q22); thiếu công tắc mà vẫn khai `payos` thì cả
ứng dụng trả 503. Trang thanh toán báo trước cho khách rằng đây là tiền thật và không có rạp thật. Tắt nhanh: để
`CINEMA_PAYMENT_PROVIDERS=` rỗng rồi tạo lại `app` và `scheduler`.

1. Trên my.payos.vn tạo kênh thanh toán, rồi tự ghi vào `.env`: `CINEMA_PAYOS_CLIENT_ID`, `CINEMA_PAYOS_API_KEY`,
   `CINEMA_PAYOS_CHECKSUM_KEY`. Không commit, không gửi qua chat; khóa lộ thì tạo lại.
2. `CINEMA_PAYOS_MAX_AMOUNT_VND` là trần mỗi lượt (mặc định 10000). Đơn lớn hơn trần bị từ chối, không gọi payOS; muốn
   thử thì tạo suất giá nhỏ.
3. Chạy migration (database đang có dữ liệu thì sao lưu trước), thêm `payos` vào `CINEMA_PAYMENT_PROVIDERS`, rồi tạo
   lại hai service và khởi động lại `worker`:

   ```powershell
   docker compose exec app php artisan migrate
   ```

   ```powershell
   docker compose --profile dev up -d --no-deps app scheduler
   ```

Xác nhận thanh toán đến theo hai đường:

- **Đối soát:** `scheduler` hỏi payOS sau 30 giây, rồi mỗi 30 giây. Đường này chạy được trên máy dev không có tunnel.
  Link bị hủy hoặc hết hạn mà chưa thu tiền thì lượt đóng ngay, khách trả lại được nếu đơn còn hạn.
- **Hủy link:** query còn "đang chờ" mà đơn không còn chờ trả (hủy, hết hạn, đã trả bằng lượt khác) thì `scheduler`
  xin payOS hủy link; lượt hỏi sau thấy link đã đóng mới chốt. Lỗi thì log
  `[reconcile-payments] cancel_failed provider=payos attempt=<id> reason=<mã>` và thử lại ở lượt sau.
- **Webhook:** mở tunnel HTTPS trỏ tới `127.0.0.1:8080`, đăng ký `https://<tên-miền-tunnel>/api/payments/payos/webhook`
  trên my.payos.vn (payOS gửi thử một dữ liệu mẫu, phải trả 200). Mở tunnel thì **tắt `fake`** và đóng tunnel ngay sau
  khi thử, như phần VNPay.

Giới hạn: không có webhook thì khoản tiền tới sau khi lượt đã đóng không được ghi nhận (đối chiếu trên my.payos.vn
rồi ghi ở trang Thanh toán); link bị hủy trễ tối đa một nhịp đối soát, khách trả trong khoảng đó thì thành khoản tới
muộn cần hoàn. Khách chuyển lệch số tiền: webhook báo về thì đơn bị
hủy và tạo yêu cầu hoàn; chỉ đối soát thấy (`UNDERPAID`) thì lượt chờ người đối soát, đơn giữ nguyên, chưa có yêu cầu
hoàn. **Hoàn tiền làm thủ công**, ghi sổ ở trang Thanh toán.

## Nhập phim từ TMDB (tùy chọn)

Chỉ dùng cho mục đích **phi thương mại**. Bán vé thật cho khách thì phải xin phép TMDB hoặc bỏ dữ liệu TMDB.

1. Tạo tài khoản TMDB, mở trang cài đặt API, lấy **API Read Access Token** (không phải "API Key").
2. Ghi vào `.env`: `CINEMA_TMDB_READ_TOKEN=<token>`. Không commit, không gửi qua chat.
3. Nạp biến vào container web (chỉ tạo lại `app`):

   ```powershell
   docker compose up -d --no-deps app
   ```

4. Đăng nhập admin, mở **Phim → Nhập từ TMDB** (`/admin/movies/import`): tìm, **Xem trước**, rồi **Xác nhận nhập**.

- Phim mới ở trạng thái nháp; công bố ở trang Phim. TMDB thiếu thời lượng thì phải nhập số phút.
- **Đồng bộ lại** ghi đè các trường TMDB có giá trị, kể cả chỗ đã sửa tay (bản xem trước hiện cũ và mới); trường
  TMDB để trống thì giữ nguyên. Trạng thái, đường dẫn phim, suất chiếu, giá và đơn không đổi.
- Điều khoản TMDB không cho giữ dữ liệu quá 6 tháng. Hệ thống **không tự làm mới hay xóa**: trang nhập đánh dấu
  "Cần đồng bộ" sau 150 ngày, admin đồng bộ lại bằng tay.
- Poster hiển thị thẳng từ máy chủ ảnh TMDB (không tải về). Trang `/about` (link ở chân trang) ghi công TMDB.
- Không cấu hình token thì chỉ trang nhập báo lỗi; phần còn lại của ứng dụng chạy bình thường.

## Đăng nhập bằng Google (tùy chọn)

Khách bấm **Đăng nhập với Google** ở `/login` hoặc `/register`. Lần đầu hệ thống tự tạo tài khoản khách hàng (không
mật khẩu); các lần sau nhận ra tài khoản theo định danh Google, kể cả khi email Google đổi.

1. Vào [Google Cloud Console](https://console.cloud.google.com/), tạo project, cấu hình **OAuth consent screen**
   (loại External; khi còn ở chế độ Testing thì thêm Gmail của người thử vào **Test users**).
2. **Credentials → Create credentials → OAuth client ID**, loại **Web application**. Ở **Authorized redirect URIs**
   ghi đúng `CINEMA_APP_URL` + `/auth/google/callback`; dev: `http://localhost:8080/auth/google/callback`.
3. Ghi vào `.env`: `CINEMA_GOOGLE_CLIENT_ID=<client id>`, `CINEMA_GOOGLE_CLIENT_SECRET=<client secret>`. Không commit,
   không gửi qua chat.
4. Chạy migration thêm cột `users.google_sub` (một lần) và nạp biến vào container web:

   ```powershell
   docker compose exec app php artisan migrate
   ```

   ```powershell
   docker compose up -d --no-deps app
   ```

- Email Google trùng một tài khoản đã đăng ký bằng mật khẩu thì **không** tự liên kết: khách được báo đăng nhập bằng
  mật khẩu (đăng ký không xác minh email nên tự liên kết có thể bị lợi dụng chiếm tài khoản).
- Chỉ nhận email Google đã xác minh. Tài khoản tạo qua Google luôn là khách hàng; admin/staff vẫn dùng mật khẩu.
- Tài khoản tạo qua Google không đăng nhập được bằng form mật khẩu (báo "Email hoặc mật khẩu không đúng").
- Không cấu hình thì nút ẩn và `/auth/google` trả 404; phần còn lại chạy bình thường.

## Dữ liệu demo

Lệnh `cinema:demo-seed` và `cinema:demo-scenarios` nạp phim, rạp, suất 7 ngày, tài khoản và vài đơn mẫu cho buổi demo
(chỉ dev/test, phải truyền đúng tên database). Cần `CINEMA_DEMO_PASSWORD` trong `.env`. Tài khoản demo
và mật khẩu lấy từ các lệnh này cùng `CINEMA_DEMO_PASSWORD`.

## Lấy code mới

```powershell
docker compose exec app composer install
```

```powershell
docker compose exec app composer dump-autoload
```

```powershell
docker compose exec app php artisan route:clear
```

`route:clear` bỏ route cache cũ nếu môi trường từng chạy `route:cache`. Sau đó chạy migrate nếu có migration mới và khởi động lại `worker`, `scheduler`. Khi `compose.yaml` đổi lệnh của một
service, dừng service đó trước khi lấy code, rồi tạo lại bằng `docker compose up -d --no-deps <service>` (`restart`
giữ lệnh cũ).

## Test

Test chạy trên stack verify tách biệt (`compose.verify.yaml`, MySQL riêng, không publish cổng), không chạy trên stack
dev. Đặt `<project>` là tên project verify. Stack lấy mật khẩu từ `.env`. Test và `verify_run.sh` đòi đúng tài khoản
mặc định `cinema_app` (không đổi `CINEMA_DB_USER`).

```powershell
docker compose -f compose.verify.yaml -p <project> --profile mail up -d --build --wait db app mailpit
```

Test gửi thư cần `mailpit`. Với server mới, cài dependency một lần nếu thư mục `vendor/` chưa có:

```powershell
docker compose -f compose.verify.yaml -p <project> exec app composer install
```

Với server mới, tạo một lần database phụ và quyền đọc cho race test:

```powershell
Get-Content scripts/verify_guard_db.sql | docker compose -f compose.verify.yaml -p <project> exec -T db sh -c 'MYSQL_PWD="$MYSQL_ROOT_PASSWORD" mysql -uroot'
```

Lấy UUID của server vừa tạo (ghi lại để các lần sau so với giá trị đã ghi):

```powershell
docker compose -f compose.verify.yaml -p <project> exec -T db sh -c 'MYSQL_PWD="$MYSQL_PASSWORD" mysql -N -u"$MYSQL_USER" -e "SELECT @@server_uuid"'
```

Kiểm đích, migrate, seed rồi chạy test (thêm `--filter <Tên>` để thu hẹp):

```powershell
docker compose -f compose.verify.yaml -p <project> exec -T -e CINEMA_VERIFY_SERVER_UUID=<uuid> app sh scripts/verify_run.sh
```

Chạy từng bộ, không chạy hai bộ cùng lúc (`unit`, `feature`, `integration`):

```powershell
docker compose -f compose.verify.yaml -p <project> exec -T -e CINEMA_VERIFY_SERVER_UUID=<uuid> app vendor/bin/phpunit --testsuite feature
```

Test destructive xóa bảng, chỉ chạy trên một project verify mới có database rỗng:

```powershell
docker compose -f compose.verify.yaml -p <project-moi> exec -T -e CINEMA_VERIFY_SERVER_UUID=<uuid> -e CINEMA_DESTRUCTIVE_DB_OK=1 app vendor/bin/phpunit -c phpunit.destructive.xml
```

Test JavaScript chạy trên host bằng jsdom; cần Node `^22.22.2`, `^24.15.0`
hoặc từ `26.0.0`. Cài jsdom một lần vào thư mục không được Git theo dõi:

```powershell
npm install --prefix storage/logs/jsdom jsdom@30.1.3
```

```powershell
$env:NODE_PATH = "storage/logs/jsdom/node_modules"; node tests/JavaScript/CheckoutPageTest.mjs
```

Trong bash:

```bash
NODE_PATH=storage/logs/jsdom/node_modules node tests/JavaScript/CheckoutPageTest.mjs
```

## Cấu trúc

```
cinema_booking/
├── public/            # DocumentRoot; index.php kiểm khóa và cấu hình rồi boot Laravel
├── artisan
├── bootstrap/app.php  # Route, middleware, xử lý lỗi
├── routes/            # web, public, admin, staff, account, booking, payment, fallback, console
├── app/
│   ├── Http/          # Controllers, Middleware, Requests, Responses, Routing
│   ├── Services/      # Nghiệp vụ: giữ ghế, đặt vé, thanh toán, vé, check-in
│   ├── Models/ Enums/ Jobs/ Mail/ Queue/ Console/ Contracts/ Database/ Support/ Providers/
├── config/            # Cấu hình Laravel; config/cinema/ là cấu hình nghiệp vụ
├── database/          # schema/ (dump), migrations/, seeders/
├── resources/views/   # Blade
├── tests/             # Unit, Feature, Integration, JavaScript, Support
├── scripts/           # verify_run.sh và script phụ
├── docker/ compose.yaml compose.verify.yaml
└── docs/
```

Request không khớp route nào do `App\Http\Controllers\UnmatchedController` trả lời (guard theo vùng rồi 404/405).
Thêm route mới thì khai báo thêm trong `App\Http\Routing\AllowedMethods`; route quản trị và staff cần thêm quyền
trong `config/cinema/permissions.php`.

## Cổng và bí mật

- Web bind `127.0.0.1:8080`; MySQL không publish ra host.
- Mật khẩu và khóa nằm trong `.env` (đã gitignore). Không commit `.env`.
- `APP_ENV` của ứng dụng là `CINEMA_APP_ENV`. Production bắt buộc có `APP_KEY`, `CINEMA_APP_KEYS`, và không được bật
  cổng thanh toán `fake` hay `vnpay`. Không đặt `CINEMA_PAYMENT_PROVIDERS` thì dev bật `fake`, production không bật
  cổng nào.
- Production bắt buộc HTTPS: kết thúc TLS ở reverse proxy hoặc trên Apache.
- Không chạy `docker compose down -v`: lệnh này xóa volume dữ liệu.

## Tài liệu liên quan

- `docs/requirements.md`, `docs/architecture.md`, `docs/database-design.md`: quyết định và thiết kế.
- `THIRD-PARTY-NOTICES.md`: giấy phép của phần mềm bên thứ ba.
