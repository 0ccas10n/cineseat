---
name: repo-code-review
description: "Review the changes since a fixed point (commit, branch, tag, or merge-base) along two axes: Standards (does the code follow this repo's documented coding standards?) and Spec (does the code match what the originating issue/spec asked for?). Runs both reviews in parallel sub-agents and reports them side by side. Use when the user wants to review a branch, a PR, work-in-progress changes, or asks to \"review since X\"."
---

<!-- Bản trỏ để Claude Code tự phát hiện skill; nội dung thật nằm ở .agents/skills/code-review/ (nguồn duy nhất, không chép lại ở đây). -->

Đọc toàn bộ `.agents/skills/code-review/SKILL.md` (đường dẫn tính từ root repo) và làm theo đúng nội dung đó. File phụ được `SKILL.md` nhắc tới cũng nằm trong `.agents/skills/code-review/`.

Áp dụng kèm quy tắc của `AGENTS.md` mục 8: lệnh PHP/Composer/test chạy trong Docker và phải được người dùng duyệt trong lượt hiện tại; mọi kết quả kiểm tra ghi đúng output thật.
