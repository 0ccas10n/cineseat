---
name: run-tests
description: Run this repo's test harness (PHPUnit unit/integration in the Docker verify stack, jsdom JavaScript tests on the host) safely and report real results. Use when about to run tests, verify a change, check a regression, or when the user says "chạy test", "run tests", "kiểm tra lại".
---

# Run tests — test harness của cinema_booking

Skill riêng của dự án (không lấy từ nguồn ngoài). Mục tiêu: chạy đúng test, đúng môi trường, không chạm DB dev, và báo kết quả thật.

## 0. Quyền — đọc trước khi chạy bất cứ thứ gì

- **Docker exec / PHPUnit / mọi lệnh chạm DB cần người dùng duyệt trong lượt hiện tại** (`AGENTS.md` 6.2.3). Quyền lượt trước không kế thừa. Chưa được duyệt ⇒ đưa ra lệnh định chạy và hỏi, không tự chạy.
- **Không tự** `up`/`down`/`stop`/`restart`/`--build` stack, không `docker compose down -v`, không chạy `scripts/verify_run.sh` (nó chạy `migrate up` + `seed`) trừ khi người dùng duyệt rõ việc đó.
- Test JS chạy bằng Node trên host, không chạm Docker/DB; vẫn chỉ chạy trong phạm vi người dùng cho phép.

## 1. Chọn phạm vi (nhỏ trước, rộng sau)

1. Targeted: test của đúng file/class vừa đổi (vd sửa `app/Services/AdminRoomService.php` ⇒ `tests/Integration/Admin/AdminRoom*Test.php`).
2. Regression gần: các class cùng thư mục/cùng route guard bị ảnh hưởng.
3. Full suite: chỉ khi người dùng yêu cầu hoặc trước commit lớn — chậm (~860+ test).

## 2. Test JavaScript (jsdom, host)

```bash
NODE_PATH=storage/logs/jsdom/node_modules node tests/JavaScript/<TenTest>.mjs
```

- Exit `0` = mọi check đạt, `1` = có check sai, `2` = lỗi setup (vd `Cannot find module 'jsdom'` ⇒ thiếu `storage/logs/jsdom/node_modules`; báo người dùng, **không** tự `npm install`).
- Repo không có `package.json`; không thêm dependency/config.
- Harness phụ (gitignored) ở `storage/logs/jsdom/*.harness.mjs`; regression chính nằm ở `tests/JavaScript/`.
- jsdom không áp CSS — không phải bằng chứng trình duyệt thật.

## 3. PHPUnit (trong container `app` của stack verify)

Integration test **chỉ** chạy trên stack `compose.verify.yaml` (DB `cinema_booking_test`). Stack dev `compose.yaml` cũng có service `db` — chạy nhầm là ghi vào DB dev.

**Precheck chỉ đọc (cần duyệt vì là Docker):**

```bash
docker compose ls                       # tìm project verify đang chạy
docker compose -f compose.verify.yaml -p <project> ps
docker compose -f compose.verify.yaml -p <project> exec -T app printenv CINEMA_VERIFY_STACK CINEMA_APP_ENV CINEMA_DB_NAME
```

Phải thấy `1` / `test` / `cinema_booking_test`. Lệch ⇒ dừng, báo người dùng.

`CINEMA_VERIFY_SERVER_UUID` lấy từ **hồ sơ trong `HANDOFF.md`** (lần verify gần nhất), không lấy từ chính lần đọc `@@server_uuid` hiện tại — test so khớp hai giá trị này để chặn nhầm server.

**Chạy (mỗi class một process khi targeted):**

```bash
docker compose -f compose.verify.yaml -p <project> exec -T -e CINEMA_VERIFY_SERVER_UUID=<uuid> app \
  vendor/bin/phpunit --display-skipped --display-warnings --display-deprecations --display-incomplete <đường-dẫn-test>
```

- Unit: thay `<đường-dẫn-test>` bằng `--testsuite unit` hoặc file trong `tests/Unit/`.
- Lọc theo tên: `--filter <TenClass>`.
- PHPUnit 10.5 **không có** `--display-risky` (exit 2 trước khi chạy test); `phpunit.xml` đã bật `failOnRisky`/`failOnWarning`.
- Dòng `[admin.*] … failure` trong output thường là `error_log` của ca giả lập lỗi — không phải test hỏng; kết luận dựa trên dòng tổng kết + exit code.

## 4. Báo cáo

Với mỗi lệnh đã chạy, ghi: lệnh (rút gọn được), project/stack, **exit code**, dòng tổng kết nguyên văn (`OK (N tests, M assertions)` hoặc số fail/error).

- Skipped **không** tính là pass; nêu riêng skipped/warning/deprecation/incomplete.
- Không dùng kết quả của phiên/lượt trước làm bằng chứng mới.
- Test mới viết cho logic không tầm thường: nên chứng minh nó đỏ được (đột biến trên **bản sao** ở scratchpad, hoặc chạy trên code cũ), không sửa file production để thử.
- Nêu phần chưa chạy (vd full suite, trình duyệt thật) và lý do.
- Chạy xong mà là cuối task: cập nhật `HANDOFF.md` mục bằng chứng nếu được phép ghi.
