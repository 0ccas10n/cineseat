# HANDOFF.md

File này dùng để bàn giao giữa các phiên làm việc (cùng người dùng nhưng khác agent, hoặc cùng agent nhưng khác thời điểm). **Mỗi phiên kết thúc, agent cập nhật file này.**

---

## Công việc hiện tại (snapshot)

**Phiên đang thực hiện:** Phiên 2 — Khởi tạo tài liệu và nghiên cứu repo tham khảo.

**Trạng thái:** ✅ Hoàn tất bước 4–6 + cài skill. Sẵn sàng bước vào giai đoạn 1 (hạ tầng Docker).

---

## Kết quả kiểm tra gần nhất

### Docker

- `docker --version` → `29.8.0`
- `docker compose version` → `5.5.1` (v2 plugin)
- `docker info` → **Engine chạy OK** (xác minh cuối: cuối phiên 2, do người dùng chạy)
  - **Context:** `desktop-linux` (Linux trên WSL2)
  - **Server Version:** `29.8.0`
  - **Storage Driver:** `overlayfs`
  - **Kernel:** `6.6.87.2-microsoft-standard-WSL2`
  - **OS:** Docker Desktop
  - **CPUs:** 16
  - **Memory:** 15.28 GiB
  - **Containers:** 2 (1 running, 1 stopped)
- **Ghi chú:** 1 container đang chạy + 1 đã dừng từ trước. Cần xác định đó là gì trước khi dùng cổng 8080.

### Git

- `git init` thành công tại `C:\Users\KhangNguyen\Downloads\cinema_booking`.
- Chưa có commit nào.

### Công cụ khác

- Git: 2.46.0 (Windows)
- Node.js: 24.20.0
- npm: 11.19.0
- PHP: **chưa cài trên host** (sẽ chạy trong container)
- Composer: **chưa cài trên host** (sẽ chạy trong container)
- MySQL client: **chưa cài trên host** (sẽ dùng container hoặc phpMyAdmin trong container)

---

## Bước tiếp theo (dự kiến)

1. **Ngay trong phiên 2:**
   - ✅ Clone 3 repo tham khảo vào `repo_clone/` (do người dùng move từ zip).
   - ✅ Đọc code, kiểm tra LICENSE từng repo.
   - ✅ Tạo 4 file tài liệu do người dùng cung cấp (`architecture.md`, `database-design.md`, `feature-mapping.md`, `integration-plan.md` — bản r2) + `requirements.md` (agent viết).
   - ✅ Gộp 4 file từ `New folder/` vào `docs/`, xóa `New folder/`.
   - ✅ Báo cáo cuối phiên 2.

2. **Phiên 3 (dự kiến):** Dựng môi trường Docker tối thiểu (docker-compose, Dockerfile, cấu hình Apache), chạy thử `docker compose up`. Theo `docs/integration-plan.md` mục 2 bước 1. **Bước này sẽ chạy SAU khi người dùng xác minh 3 skill xuất hiện trong UI IDE** (xem "Lưu ý cho phiên sau").

3. **Phiên 4 (dự kiến):** Identity & phân quyền (login, session, CSRF, role) theo `docs/integration-plan.md` mục 2 bước 2.

---

## Quyết định kiến trúc đã chốt

| Hạng mục | Quyết định |
|---|---|
| Backend | PHP thuần, MVC tự viết |
| Database | MySQL |
| Web server | Apache (mod_php) |
| CSS framework | Bootstrap 5 |
| Frontend | jQuery + AJAX |
| Môi trường dev | Docker Compose (PHP + Apache + MySQL đều trong container) |
| Thanh toán | Mock (giả lập, không gọi cổng thật) |
| Phân quyền | User + Admin |
| Repo tham khảo | Phân tích cả 3 để học UI/luồng. Tự viết lại PHP thuần MVC. Tái sử dụng file cụ thể chỉ khi đã kiểm tra license. |
| Không cài trên host | PHP, Composer, XAMPP, Laragon |

---

## Lưu ý cho phiên sau

- **Container đang chạy + 1 stopped:** Trước khi `docker compose up`, kiểm tra `docker ps -a` để xem cổng 8080 có bị chiếm không. Nếu có, đổi port trong `docker-compose.yml`.
- **Tài liệu kỹ thuật (do người dùng cung cấp, bản r2, bắt buộc đọc trước khi code):**
  - `docs/requirements.md` — quyết định MVP (agent viết).
  - `docs/architecture.md` — kiến trúc web app bán vé + phân tích repo tham khảo, có dấu vết commit SHA cố định (vicinema `5b29008…`, Nurek54 `f59f5eba…`, popcorn `692928b5…`).
  - `docs/database-design.md` — thiết kế MySQL 8.4, có Mermaid ERD, 12 quan hệ chính, có `seat_holds`, `payment_transactions`, `refunds`, `outbox_messages`.
  - `docs/feature-mapping.md` — ma trận tính năng + bằng chứng mã nguồn (V/L/P), phân biệt SRC/TEST-SRC/CLAIM/RUN/NEW, quyết định ADAPT/REWRITE/CONCEPT/DEFER.
  - `docs/integration-plan.md` — 13 bước triển khai có điều kiện hoàn thành, 3 mốc demo, bộ fixture, bộ ca test bắt buộc.
- **Repo tham khảo (đã gitignore `repo_clone/`):**
  - vicinema (.NET) và Nurek54 (Java) — học pattern, viết lại bằng PHP thuần. Cả hai đều MIT.
  - popcorn-palace (MERN) — **KHÔNG có LICENSE**, không được tái sử dụng code, chỉ tham khảo UI/UX.
- **Đường dẫn repo_clone/:** các repo được extract lồng 2 cấp (ví dụ `repo_clone/vicinema-dev/vicinema-dev/`). Khi cần đọc file, nhớ thêm một cấp.
- **Tài liệu `AGENTS.md`:** đã ghi rõ quy tắc cho agent. Phiên sau KHÔNG ĐƯỢC tự ý cài skill/hook/MCP mới.
- **Tài liệu `TASKS.md`:** đã chia 7 giai đoạn. Cập nhật trạng thái khi xong việc.
- **Bộ skill AI đã cài (3 skill, 9 file trong `.agents/skills/`):**
  - `tdd` (test-driven red → green, có `tests.md` + `mocking.md`)
  - `diagnosing-bugs` (6-pha diagnosis loop, có `scripts/hitl-loop.template.sh`)
  - `code-review` (2 trục Standards + Spec, song song sub-agent)
  - Nguồn: `mattpocock/skills` commit `49dd158` v1.3.1, license MIT. Ghi đầy đủ trong `docs/ai-tooling.md`.
  - **Trạng thái IDE tự phát hiện skill: CHƯA xác minh bằng UI.** Trước khi phiên sau chạy skill, người dùng cần mở:
    - Cursor: sidebar phải → **Customize** → **Skills** (tab Project) → kiểm 3 skill.
    - Antigravity: side panel → **Customizations** → kiểm 3 skill.
    - Nếu không thấy: reload window (`Ctrl+Shift+P` → "Developer: Reload Window" trên Cursor), hoặc đóng/mở lại IDE.

---

## Lịch sử phiên

### Phiên 1 (15:50, ngày 16/10/2026)
- Kiểm tra công cụ: có Git, Docker, Node, npm. Thiếu PHP, Composer, MySQL client trên host.
- Chốt phạm vi MVP: PHP thuần + MVC, Bootstrap 5, mock payment, User + Admin.
- Phân tích sơ bộ 3 repo tham khảo: phát hiện vicinema = .NET, Nurek54 = Spring, popcorn-palace chưa rõ.
- Phân tích sơ bộ 2 repo AI skills: mattpocock/skills và affaan-m/ECC là tài liệu AI, không phải code đặt vé.
- Quyết định phương án A: toàn bộ PHP + Apache + MySQL chạy trong Docker.

### Phiên 2 (17:00, ngày 16/10/2026)
- Hướng dẫn người dùng mở Docker Desktop, xác minh Engine chạy OK (16 CPUs, 15.28 GiB).
- `git init` thư mục dự án, đổi branch `master` → `main`.
- Tạo file tài liệu `AGENTS.md`, `TASKS.md`, `HANDOFF.md`, `docs/requirements.md`, `.gitignore`.
- Dọn `research/` rỗng (do clone bị kill giữa chừng); người dùng tự move 3 repo từ file zip vào `repo_clone/`.
- Phân tích sơ bộ code 3 repo:
  - vicinema (.NET 10 + React 19 + PostgreSQL + Redis + SignalR): Clean Architecture, 110+ file .cs trong Domain, MIT (template chưa thay year/author).
  - Nurek54 (Java 17 + Spring Boot 3.2 + Vanilla JS + Vite + JSON file): 23 file .java, REST layered, MIT 2026 Nurek54.
  - popcorn-palace (MERN + Tailwind + Stripe + Resend + TMDB + MongoDB): không có LICENSE — chỉ tham khảo UI/UX.
- Viết `docs/feature-mapping.md` + `docs/reference-repositories.md` (bản r1 của agent).
- **Người dùng cung cấp 4 file tài liệu kỹ thuật (bản r2) trong thư mục `New folder/`:** `architecture.md`, `database-design.md`, `feature-mapping.md`, `integration-plan.md` — chất lượng cao hơn nhiều so với bản r1, có dấu vết commit SHA, ma trận SRC/TEST-SRC/CLAIM/RUN, ERD, 13 bước triển khai.
- Di chuyển 4 file từ `New folder/` → `docs/`, xóa `New folder/`, xóa 2 file r1 cũ (`docs/feature-mapping.md` + `docs/reference-repositories.md` của agent).
- `repo_clone/` đã được thêm vào `.gitignore`.
- Cập nhật `HANDOFF.md` (ghi Docker context `desktop-linux`, 16 CPUs, 15.28 GiB).
- Cài 3 skill AI từ `mattpocock/skills` v1.3.1 (commit `49dd158`) vào `.agents/skills/`: `tdd`, `diagnosing-bugs`, `code-review`. Giữ nguyên license MIT, ghi nguồn trong `docs/ai-tooling.md`. **Trạng thái IDE tự phát hiện skill: chưa xác minh bằng UI** — người dùng cần mở Customize (Cursor) / Customizations (Antigravity) để kiểm.
- Xác minh tài liệu chính thức: `cursor.com/docs/skills` và `antigravity.google/docs/skills?tab=ide` đều dùng `.agents/skills/` làm workspace skill dir.
