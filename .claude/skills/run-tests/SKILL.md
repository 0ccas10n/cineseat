---
name: run-tests
description: Run this repo's test harness (PHPUnit unit/integration in the Docker verify stack, jsdom JavaScript tests on the host) safely and report real results. Use when about to run tests, verify a change, check a regression, or when the user says "chạy test", "run tests", "kiểm tra lại".
---

<!-- Bản trỏ để Claude Code tự phát hiện skill; nội dung thật nằm ở .agents/skills/run-tests/ (nguồn duy nhất, không chép lại ở đây). -->

Đọc toàn bộ `.agents/skills/run-tests/SKILL.md` (đường dẫn tính từ root repo) và làm theo đúng nội dung đó.

Áp dụng kèm quy tắc của `AGENTS.md` mục 8: lệnh PHP/Composer/test chạy trong Docker và phải được người dùng duyệt trong lượt hiện tại; mọi kết quả kiểm tra ghi đúng output thật.
