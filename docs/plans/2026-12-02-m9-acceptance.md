# M9: Nghiệm thu (TASKS 13.7–13.9) — Implementation Plan

> Trạng thái: **đã duyệt 02/12/2026** (D1–D10, P1–P7). Bắt đầu sau khi `feature/m8b-ops` đã vào `main`.

**Goal:** đạt định nghĩa hoàn thành ở `docs/requirements.md` mục 7.2, kết thúc bằng buổi người dùng nghiệm thu E2E.

## Hiện trạng (đọc source ngày 02/12/2026)

- Mở: 13.7, 13.8, 13.9, 7.1, 7.3, 7.4, 7.5, 7.6 (13.6 đóng cùng M8b).
- Seed chỉ có `RoleSeeder`, `DevCatalogSeeder`; `SeedGuard` từ chối database `cinema_booking`. Chưa có dữ liệu demo hay
  kịch bản demo. Roadmap M9 viết trước khi chuyển Laravel (`bin/*` không còn).
- `integration-plan.md` mục 4 có các ca A, D, U, H, B, P, R, E, T, O; nhiều mã không file test nào nhắc tên, nên chưa biết
  ca nào thật sự thiếu test.
- `README.md`, `THIRD-PARTY-NOTICES.md`, `.gitignore`, `docs/requirements.md`, `docs/architecture.md` có sửa đổi chưa
  commit của phiên đưa code lên GitHub (bỏ phần nói về công cụ AI).
- Script cũ không nơi nào gọi: `check_composer.php`, `db_check.php`, `setup_composer.php`, `strip_bom.php`,
  `write_file.ps1`. `db_test_prepare.php` còn được `compose.verify.yaml` nhắc tới. Ba script chưa theo dõi.
- 13.8 còn nợ: Lighthouse, zoom 200%, trình đọc màn hình, roving tabindex cho sơ đồ ghế.

## Quyết định cần duyệt

| # | Quyết định | Đề xuất |
|---|---|---|
| D1 | File đang sửa dở | Không commit, không bỏ phần của phiên kia. Viết phần M9 chồng lên, chỉ đưa vào commit phần của M9 |
| D2 | Dữ liệu demo | Lệnh `artisan cinema:demo-seed`: chỉ môi trường `development`/`test`, phải truyền đúng tên database, chỉ thêm, chạy lại không nhân đôi. Dữ liệu: 4 phim, 2 rạp × 2 phòng (có VIP, ghế khóa), suất 7 ngày publish qua service, giá, combo, tài khoản admin/staff/khách A/B. Mật khẩu lấy từ `CINEMA_DEMO_PASSWORD`, thiếu thì từ chối |
| D3 | Kịch bản demo | `artisan cinema:demo-scenarios` đi qua service và cổng giả: đơn đã trả có vé; thu tiền muộn sau khi hủy (review và yêu cầu hoàn); thư lỗi trong `failed_jobs`. Không ghi thẳng bảng đơn, thanh toán, vé |
| D4 | Ca nghiệm thu | Bảng truy vết `docs/acceptance/traceability.md`: mỗi mã ở mục 4 trỏ tới test hoặc mục checklist thủ công; chỉ viết thêm test cho ca thật sự thiếu |
| D5 | 7.1, 7.3, 7.4 | Rà bằng chứng, sửa lỗi nhỏ tìm thấy. 7.3: giao diện dùng thông báo tại chỗ qua AJAX, nên đánh ❌ có lý do, không thêm flash qua phiên |
| D6 | Trình duyệt, accessibility | Edge headless ở 1366 và 375 px, bàn phím, zoom 200%, đọc accessibility tree; Lighthouse ≥ 90 cho trang khách. Trình đọc màn hình thật ghi "chưa kiểm" trừ khi người dùng tự thử |
| D7 | Sơ đồ ghế | Thêm roving tabindex (phím mũi tên) kèm test jsdom |
| D8 | Thanh toán | Cổng giả kiểm tự động. VNPay sandbox và payOS (**tiền thật**) do người dùng tự thao tác theo checklist; MoMo hoãn (Q20) |
| D9 | Dọn dẹp | `git rm` năm script không dùng. Ba script chưa theo dõi: giữ nguyên. Dòng phim thử id 3981–3992: xác định đang ở database nào, chỉ xóa khi đúng là dữ liệu thử, sau khi sao lưu |
| D10 | Review và test | Codex chỉ đọc một lượt sau M9a, một lượt cuối, thêm một lượt cho bản sửa. Full suite hai lần ở cuối |

## Quyền cần cấp (duyệt một lần)

| # | Quyền |
|---|---|
| P1 | Nhánh `feature/m9-acceptance` từ `main`, commit sau mỗi task, stage đúng phần của mình |
| P2 | Stack verify: PHPUnit, seed và kịch bản demo trên DB test, dọn dòng do test tạo; jsdom; `graphify update .` |
| P3 | Dev: sao lưu DB; chạy seed và kịch bản demo (**ghi dữ liệu demo vào DB dev**); sửa `compose.yaml` để truyền `CINEMA_DEMO_PASSWORD` và tạo lại `app`, `worker`, `scheduler`; kiểm trình duyệt; xóa dữ liệu do việc kiểm tạo ra, theo id |
| P4 | Tải Lighthouse từ registry npm vào `storage/logs/` (ước lượng dưới 150 MB) |
| P5 | `git rm` năm script ở D9; xóa dòng 3981–3992 theo điều kiện D9 |
| P6 | Codex CLI chỉ đọc, tắt fast (D10) |
| P7 | (Tùy chọn) Merge M9 vào `main` trên máy nếu hai lượt full suite đạt và nghiệm thu xong |

Không xin: đọc `.env`, push, thao tác thanh toán, xóa ba script chưa theo dõi, `down -v` stack dev hay verify.

## Việc chỉ người dùng làm được

1. Thêm `CINEMA_DEMO_PASSWORD` vào `.env` (không gửi giá trị cho agent).
2. Thanh toán thử VNPay sandbox và payOS theo `docs/acceptance/e2e-demo.md`.
3. Nghiệm thu E2E; thử trình đọc màn hình nếu muốn tính mục đó.

## Task

### M9a (13.7, 7.6)
- [ ] Task 1: `cinema:demo-seed` và test (từ chối production, sai tên database, chạy hai lần không đổi số dòng).
- [ ] Task 2: `cinema:demo-scenarios` và test (chạy lại không tạo thêm; vé bằng số ghế; trạng thái review và refund).
- [ ] Task 3: README từ máy trắng, tài khoản demo, tunnel và sandbox, sao lưu/khôi phục, giới hạn đã biết;
  `THIRD-PARTY-NOTICES.md` đủ dependency, CDN, TMDB, image. Review Codex.

### M9b (13.8, 7.1, 7.3, 7.4)
- [ ] Task 4: roving tabindex cho sơ đồ ghế, test jsdom.
- [ ] Task 5: checklist `docs/acceptance/browser-checklist.md` chạy thật, Lighthouse ghi số, sửa lỗi tìm thấy.
- [ ] Task 6: rà 7.1, 7.3, 7.4.

### M9c (13.9, 7.5)
- [ ] Task 7: bảng truy vết ca nghiệm thu, bổ sung test thiếu.
- [ ] Task 8: checklist bảo mật (mỗi dòng: biện pháp và test chứng minh), kịch bản `e2e-demo.md`.
- [ ] Task 9: dọn script, test residue, `TASKS.md` không còn ⬜/🟡 thiếu lý do.
- [ ] Task 10: review Codex cuối, full suite hai lần, so số dòng DB, `HANDOFF.md` bản cuối. Dừng cho người dùng nghiệm thu.

## Rủi ro

- Lighthouse trên Docker Windows chậm; điểm hiệu năng không đại diện production (chỉ chấm accessibility).
- Dữ liệu demo nằm chung DB dev với dữ liệu cũ.
- Hai lượt full suite mất khoảng hai giờ.

## Không làm

Voucher (M10), MoMo, tiền thật ngoài lượt payOS người dùng tự làm, triển khai VPS, push GitHub.
