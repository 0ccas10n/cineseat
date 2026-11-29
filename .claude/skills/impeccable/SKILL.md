---
name: impeccable
description: "Use when the user wants to design, redesign, shape, critique, audit, polish, simplify, harden, animate, or otherwise improve a frontend interface: websites, landing pages, dashboards, product UI, components, forms, settings, onboarding, empty states, and native iOS or Android screens. Handles UX review, hierarchy, layout, typography, color, motion, UX copy, accessibility, responsive behavior, edge cases, and capturing or documenting design systems (DESIGN.md, tokens). Also for making bland UI bolder, loud UI quieter, or ambitious visual effects. Not for backend-only or non-UI tasks."
---

<!-- Bản trỏ để Claude Code tự phát hiện skill; nội dung thật nằm ở .agents/skills/impeccable/ (nguồn duy nhất, không chép lại ở đây). -->

Đọc toàn bộ `.agents/skills/impeccable/SKILL.md` (đường dẫn tính từ root repo) và làm theo đúng nội dung đó. Thư mục gốc của skill (`<skill-base-dir>`) là `.agents/skills/impeccable/`; file `reference/` được nhắc tới nằm trong đó.

Giới hạn riêng của dự án (`docs/ai-tooling.md` mục 3.7):

- **Không cài thư mục `scripts/`** (launcher tải engine nhị phân từ mạng). Mọi bước `impeccable <verb>` (context, shot, hooks, pin, doctor, foundations, live, generate) coi như launcher không khả dụng: làm theo mục "Launcher unavailable" của skill, đọc trực tiếp context có sẵn. Không tự tải hoặc chạy engine.
- Không bật hook detector. Không tạo/ghi `PRODUCT.md`, `DESIGN.md` hay file cấu hình của Impeccable khi người dùng chưa yêu cầu.
- Xem kết quả hiển thị bằng browser pane (dev `http://localhost:8080`) thay cho `impeccable shot`.
- Ràng buộc thiết kế: Bootstrap 5.3.3 + Blade + jQuery, không thêm framework và không chép template ngoài (`docs/requirements.md` mục 7.3, Q5); giữ nguyên `id`/`data-*`/`aria-*` mà JS và jsdom test dùng; quy tắc chung ở `AGENTS.md`.
