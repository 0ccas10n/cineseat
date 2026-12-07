# Plan: đưa cinema_booking lên domain + hosting bằng GitHub Student Pack

Ngày: 2026-12-07 · Trạng thái: phần code (mục 3.2, 3.3) đã viết, chưa commit, Apache + `remoteip-prod.conf` đã thử trong container tạm (5/5 ca đúng), chưa thử Caddy thật; phần hạ tầng chưa làm.

## 1. Chọn gì trong Student Pack

Ưu đãi đọc từ `education.github.com/pack` ngày 2026-12-07. Pack đổi thường xuyên, nên kiểm lại số tiền và thời hạn trên trang trước khi kích hoạt.

| Nhu cầu | Chọn | Lý do |
|---|---|---|
| Hosting | **Azure for Students**: $100 credit, không cần thẻ, gia hạn mỗi năm khi còn là sinh viên (18+) | App là Docker Compose 3–4 tiến trình (`app`, `db`, `scheduler`, `worker`). Một VM Linux chạy y nguyên compose là cách ít sửa code nhất |
| Domain | **Name.com** (`.live`, `.studio`, `.app`, `.dev`…) hoặc **Namecheap `.me`** hoặc **`.tech`**, đều miễn phí năm đầu | Chọn cái nào cũng được. `.app`/`.dev` bắt buộc HTTPS (HSTS preload), không sao vì đằng nào cũng bật TLS |
| SSL | **Let's Encrypt qua Caddy** (miễn phí, tự gia hạn) | Không cần SSL Namecheap: chứng chỉ đó chỉ dùng được 1 năm và phải cài tay |
| Lỗi/giám sát | Sentry hoặc Honeybadger (đều có trong pack), không bắt buộc | Honeybadger có kiểm tra uptime và cron, hợp để canh `scheduler` |
| Gửi email thật | **Không có trong pack**: dùng Brevo (free 300 thư/ngày) hoặc Resend (free 3.000 thư/tháng) qua SMTP | Mailpit chỉ dùng cho dev |

Không chọn:
- **Heroku** ($13/tháng): không có MySQL sẵn, còn `worker` và `scheduler` mỗi cái tốn thêm một dyno, nên $13 không đủ.
- **GitHub Pages**: chỉ phục vụ trang tĩnh, không chạy được PHP.
- **DigitalOcean**: lần đọc pack này không thấy ưu đãi. Nếu tài khoản của bạn vẫn còn mã DO thì làm y như Azure (một droplet $6–12/tháng).

**Chú ý gia hạn domain:** năm thứ hai giá thường $10–40. Ghi lại ngày hết hạn và tắt auto-renew nếu không muốn bị trừ tiền.

## 2. Kiến trúc đích

```
Internet ──443/80──> caddy (container, IP cố định 172.30.250.10, tự lấy cert Let's Encrypt)
                       │ reverse_proxy app:80 (mạng nội bộ compose)
                       ▼
               app (Apache+PHP, không mở cổng ra host) · db (MySQL, không mở cổng)
               scheduler · worker
```

- VM: **Ubuntu 24.04**, size B2ats v2 hoặc B1s (nằm trong nhóm free 12 tháng của Azure for Students, xem lại trong portal). Máy chỉ có 1 GB RAM nên **phải tạo swap 2 GB**, nếu không MySQL 8.4 + PHP dễ bị OOM. Nếu vẫn chậm thì lên B2s (~$30/tháng, $100 credit dùng được khoảng 3 tháng).
- Network Security Group chỉ mở 22 (chỉ cho IP của bạn), 80 và 443.
- Region gần VN: Southeast Asia (Singapore).

## 3. Việc phải sửa trong repo trước khi deploy

Mấy chỗ dưới đây thấy được trong code hiện tại. Đây là các task code, cần test.

1. **Image production phải chứa source.** `docker/php/Dockerfile` và `.dockerignore` hiện chỉ COPY cấu hình Apache, còn source được bind mount vào. Production cần một trong hai cách:
   - (a) *Nhanh:* `git clone` repo lên VM rồi giữ bind mount như dev. Đơn giản nhưng code trên VM sửa tay được và `vendor/` phải cài trong volume.
   - (b) *Chuẩn:* thêm stage `prod` trong Dockerfile để COPY source, chạy `composer install --no-dev --optimize-autoloader` và `php artisan config:cache`, rồi viết `compose.prod.yaml` không bind mount.
   Khuyến nghị: làm (a) để lên mạng sớm, sau đó chuyển sang (b).
2. **ĐÃ LÀM — `compose.prod.yaml`:** dùng chồng lên `compose.yaml`. `CINEMA_APP_ENV: production` cố định, `app` bỏ cổng 8080 (`ports: !reset []`), `worker` chạy không cần profile, thêm service `caddy` (80/443) với Caddyfile `docker/caddy/Caddyfile`. Cần Docker Compose ≥ 2.24.4.
3. **ĐÃ LÀM — IP client sau proxy.** Đứng sau proxy, mọi request sẽ mang IP proxy, nên rate limit theo IP gom hết người dùng vào một bucket và audit ghi sai IP. Không bật lại TrustProxies: `VisitorApiGate`, `AuditActor`, `PaymentResponses` đọc thẳng `REMOTE_ADDR`, nên TrustProxies chỉ sửa được `$request->ip()`, không sửa được các chỗ đó. Thay vào đó `docker/apache/remoteip-prod.conf` (chỉ mount ở production) bật `mod_remoteip`, sửa `REMOTE_ADDR` từ `X-Forwarded-For` **chỉ khi** kết nối đến từ IP của caddy, và đặt `HTTPS=on` khi caddy báo `X-Forwarded-Proto: https`. App giữ nguyên nguyên tắc không tin forwarded header.
4. **Biến môi trường production** (đặt trong `.env` trên VM, không commit):
   - `APP_KEY`, `CINEMA_APP_KEYS` (production bắt buộc có; `public/index.php` trả 503 nếu thiếu hoặc dùng khóa toàn số 0)
   - `CINEMA_APP_URL=https://<domain>`
   - Mật khẩu DB/root mới, đủ mạnh
   - `CINEMA_MAIL_DSN=smtp://<user>:<pass>@smtp-relay.brevo.com:587`, `CINEMA_MAIL_FROM=no-reply@<domain>`
   - `CINEMA_PAYMENT_PROVIDERS` cùng khóa VNPay/payOS (production chặn cổng `fake`)
   - `CINEMA_GOOGLE_CLIENT_ID/SECRET`, `CINEMA_TMDB_READ_TOKEN`
   - **Không** đặt `CINEMA_DEMO_PASSWORD` (chỉ dùng cho dev)
5. **Đăng ký lại URL bên thứ ba:**
   - Google Cloud Console: thêm Authorized redirect URI `https://<domain>/auth/google/callback`. Nếu OAuth consent screen còn ở chế độ Testing thì chỉ test user đăng nhập được.
   - VNPay sandbox: Return URL/IPN URL trỏ về domain. payOS: webhook URL.
   - payOS chỉ có khóa thật, tiền thật: giữ `CINEMA_PAYOS_MAX_AMOUNT_VND` thấp.

## 4. Các bước thực hiện

### Bước 1: Kích hoạt ưu đãi (làm trên web, ~30 phút)
1. Vào `education.github.com/pack`, chọn Microsoft Azure, đăng ký *Azure for Students* bằng email trường.
2. Lấy domain: Name.com hoặc Namecheap (đăng nhập bằng GitHub qua link trong pack). Bật **WHOIS privacy**.

### Bước 2: Tạo VM
1. Azure Portal, *Create a virtual machine*: Ubuntu 24.04, size free-tier, xác thực bằng **SSH key** (không dùng mật khẩu), Public IP **Static**.
2. NSG: inbound 22 (chỉ IP của bạn), 80, 443.
3. Trên máy Windows: `ssh azureuser@<IP>`.

### Bước 3: Chuẩn bị máy
```bash
sudo fallocate -l 2G /swapfile && sudo chmod 600 /swapfile && sudo mkswap /swapfile && sudo swapon /swapfile
echo '/swapfile none swap sw 0 0' | sudo tee -a /etc/fstab
curl -fsSL https://get.docker.com | sudo sh && sudo usermod -aG docker $USER   # đăng xuất/đăng nhập lại
sudo apt install -y ufw unattended-upgrades      # Caddy chạy trong compose, không cài trên host
sudo ufw allow OpenSSH && sudo ufw allow 80 && sudo ufw allow 443 && sudo ufw enable
```

### Bước 4: Trỏ domain
Tại trang DNS của registrar:
- `A  @    <IP tĩnh của VM>`
- `A  www  <IP tĩnh của VM>` (hoặc `CNAME www @`)
- Khi dùng email Brevo: thêm bản ghi SPF/DKIM/DMARC theo hướng dẫn của Brevo, nếu không thư sẽ vào spam.

Kiểm tra: `nslookup <domain>` phải ra IP của VM (thường vài phút, có khi tới vài giờ).

### Bước 5: Deploy app
```bash
git clone <repo> cinema_booking && cd cinema_booking
cp .env.example .env && nano .env           # điền theo mục 3.4, thêm CINEMA_DOMAIN=<domain> (không có https://)
docker compose -f compose.yaml -f compose.prod.yaml up -d --build
docker compose exec app composer install --no-dev --optimize-autoloader
docker compose exec app php artisan migrate --force      # theo docs/runbooks/migration.md
```
Repo private: dùng deploy key (SSH key chỉ đọc) của riêng repo, không dùng token cá nhân.

### Bước 6: HTTPS
Service `caddy` trong `compose.prod.yaml` tự xin chứng chỉ khi DNS đã trỏ đúng và cổng 80/443 mở. Xem log: `docker compose -f compose.yaml -f compose.prod.yaml logs caddy`. `www.<domain>` tự chuyển về `<domain>`.

Kiểm tra IP thật (chạy một lần sau deploy): `docker compose -f compose.yaml -f compose.prod.yaml logs app` phải cho thấy IP /24 của máy bạn, không phải `172.30.250.0`.

### Bước 7: Kiểm tra sau deploy
- `https://<domain>` có trang chủ và ổ khóa hợp lệ, còn `http://` tự chuyển sang `https://`.
- Đăng nhập Google, đặt vé, thanh toán sandbox VNPay, xem IPN có về không, email vé có tới hộp thư thật không.
- `docker compose ps`: `scheduler` và `worker` ở trạng thái healthy.
- Rate limit: đăng nhập sai nhiều lần từ hai mạng khác nhau, chỉ mạng thử sai bị chặn (xác nhận mục 3.3).
- Cookie có cờ `Secure` (DevTools → Application).

### Bước 8: Vận hành
- **Backup:** cron `mysqldump` hằng ngày theo `docs/runbooks/backup-restore.md`, chép ra ngoài VM (Azure Blob hoặc máy cá nhân). Bật thêm Azure VM backup nếu credit còn.
- **Cập nhật:** `git pull`, `up -d --build`, `migrate --force`.
- **Theo dõi credit:** Azure Portal → *Cost Management*, đặt budget alert $10/$50/$90. Hết $100 thì Azure tắt tài nguyên chứ không trừ tiền, nhưng app sẽ bị sập.
- Gắn Honeybadger/Sentry nếu cần cảnh báo lỗi.

## 5. Thứ tự ưu tiên đề xuất

1. Kích hoạt Azure và domain (bước 1, 2, 4), chưa động vào code.
2. ~~Task code: IP sau proxy (3.3) + `compose.prod.yaml` (3.2).~~ Đã viết và thử Apache. Còn lại: commit.
3. Deploy theo cách 3.1(a), rồi chạy kiểm tra ở bước 7.
4. Sau đó: image production 3.1(b), backup tự động, giám sát.
