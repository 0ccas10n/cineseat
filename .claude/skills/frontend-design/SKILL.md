---
name: frontend-design
description: Guidance for distinctive, intentional visual design when building new UI or reshaping an existing one. Helps with aesthetic direction, typography, and making choices that don't read as templated defaults.
---

<!-- Bản trỏ để Claude Code tự phát hiện skill; nội dung thật nằm ở .agents/skills/frontend-design/ (nguồn duy nhất, không chép lại ở đây). -->

Đọc toàn bộ `.agents/skills/frontend-design/SKILL.md` (đường dẫn tính từ root repo) và làm theo đúng nội dung đó.

Áp dụng kèm ràng buộc của dự án, vốn là "brief" mà skill phải tôn trọng: Bootstrap 5.3.3 + Blade + jQuery, không thêm framework CSS/JS khác và không chép template ngoài (`docs/requirements.md` mục 7.3, Q5); giữ nguyên `id`/`data-*`/`aria-*` mà JS và jsdom test dùng; tương phản WCAG AA; quy tắc chung ở `AGENTS.md`. Plan UI hiện hành: `docs/plans/2026-11-29-ui-refresh-web-admin.md`.
