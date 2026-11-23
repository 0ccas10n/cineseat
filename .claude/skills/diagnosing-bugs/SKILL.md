---
name: diagnosing-bugs
description: Diagnosis loop for hard bugs and performance regressions. Use when the user says "diagnose"/"debug this", or reports something broken/throwing/failing/slow.
---

<!-- Bản trỏ để Claude Code tự phát hiện skill; nội dung thật nằm ở .agents/skills/diagnosing-bugs/ (nguồn duy nhất, không chép lại ở đây). -->

Đọc toàn bộ `.agents/skills/diagnosing-bugs/SKILL.md` (đường dẫn tính từ root repo) và làm theo đúng nội dung đó. File phụ được `SKILL.md` nhắc tới cũng nằm trong `.agents/skills/diagnosing-bugs/`.

Áp dụng kèm quy tắc của `AGENTS.md` mục 8: lệnh PHP/Composer/test chạy trong Docker và phải được người dùng duyệt trong lượt hiện tại; mọi kết quả kiểm tra ghi đúng output thật.
