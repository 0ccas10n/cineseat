# AI Tooling — bộ skill đã cài cho dự án

Tài liệu này ghi lại các skill AI mà dự án `cinema_booking` cài trong workspace, kèm nguồn, giấy phép và cách xác minh IDE nạp skill.

---

## 1. Tổng quan

| Mục | Giá trị |
|---|---|
| Workspace | `C:\Users\KhangNguyen\Downloads\cinema_booking` |
| Vị trí cài | `.agents/skills/<ten-skill>/` |
| Ngày cài | 16/10/2026 (phiên 2) |
| Số skill cài | 3 (bộ tối thiểu, chưa cài ECC) |
| Cursor (tài liệu) | Đã đọc https://cursor.com/docs/skills (16/10/2026) — xác nhận `.agents/skills/` là project-level hợp lệ |
| Antigravity (tài liệu) | Đã đọc https://www.antigravity.google/docs/skills?tab=ide (16/10/2026) — xác nhận `.agents/skills/` là workspace-specific cho cả App/CLI/IDE |
| **Trạng thái nạp skill bởi IDE** | **CHƯA xác minh bằng UI** — cần người dùng tự kiểm tra Customize (Cursor) hoặc Customizations (Antigravity) |

---

## 2. Nguồn skill

| Mục | Giá trị |
|---|---|
| Repository | https://github.com/mattpocock/skills |
| Commit đã sao chép | `49dd158d1076134a641b33efb035946536778336` (`49dd158`) |
| Branch | `main` |
| Ngày commit | 2026-10-09 11:56:49 +0100 |
| Phiên bản (theo `CHANGELOG.md`) | `1.3.1` |
| License | MIT — Copyright (c) 2026 Matt Pocock |
| Thông báo bản quyền | Giữ nguyên LICENSE của nguồn trong workspace tại `research/mattpocock-skills/LICENSE`; trong tài liệu này có trích điều khoản MIT. |

### Điều khoản MIT (trích)

> Permission is hereby granted, free of charge, to any person obtaining a copy of this software and associated documentation files (the "Software"), to deal in the Software without restriction, including without limitation the rights to use, copy, modify, merge, publish, distribute, sublicense, and/or sell copies of the Software, and to permit persons to whom the Software is furnished to do so, subject to the following conditions: The above copyright notice and this permission notice shall be included in all copies or substantial portions of the Software.

Thông báo bản quyền đã được giữ trong file `LICENSE` gốc của repo nguồn (xem mục 1 ở trên — repo nguồn nằm trong `research/mattpocock-skills/`, đã được gitignore).

---

## 3. Danh sách skill đã cài

Cài từ `research/mattpocock-skills/skills/engineering/<ten-skill>/` sang `.agents/skills/<ten-skill>/`.

### 3.1. `tdd` — Test-driven development

- **Đường dẫn cài:** `.agents/skills/tdd/`
- **Frontmatter:** `name: tdd`, `description: "Test-driven development. Use when the user wants to build features or fix bugs test-first, mentions \"red-green-refactor\", or wants integration tests."`
- **Loại:** model-invoked (agent có thể tự chạm tới khi ngữ cảnh phù hợp).
- **Tóm tắt nội dung:** vòng lặp red → green → refactor. Tập trung vào "seam" (ranh giới công khai cần test), vertical slice (một test → một implementation), tránh implementation-coupled, tautological, horizontal slicing.
- **File phụ thuộc đã cài:**
  - `tdd/SKILL.md` — chính.
  - `tdd/tests.md` — ví dụ test tốt/xấu (anti-pattern).
  - `tdd/mocking.md` — hướng dẫn khi nào mock và dependency injection.
  - `tdd/agents/openai.yaml` — metadata cho OpenAI/ChatGPT (`display_name`, `short_description`); không bắt buộc cho Cursor/Antigravity nhưng giữ nguyên từ nguồn.
- **Trường hợp sử dụng điển hình:** trước khi viết một Model/Service/Controller mới ở giai đoạn 2–7 (`docs/integration-plan.md`), đặc biệt khi áp dụng **bước 5 (giữ ghế + hết hạn)**, **bước 7 (payment contract)**, **bước 11 (TMDB importer)** — vì đây là các mốc có yêu cầu "điều kiện hoàn thành" cụ thể về concurrency, race, callback, v.v.
- **Khi nào KHÔNG dùng:** sửa typo, đổi tên biến, viết README — không có test value.

### 3.2. `diagnosing-bugs` — Diagnosis loop cho bug khó và regression hiệu năng

- **Đường dẫn cài:** `.agents/skills/diagnosing-bugs/`
- **Frontmatter:** `name: diagnosing-bugs`, `description: "Diagnosis loop for hard bugs and performance regressions. Use when the user says \"diagnose\"/\"debug this\", or reports something broken/throwing/failing/slow."`
- **Loại:** model-invoked.
- **Tóm tắt nội dung:** quy trình 6 pha: (1) xây feedback loop tight, (2) reproduce + minimize, (3) đặt 3–5 giả thuyết xếp hạng, (4) instrument, (5) fix + regression test, (6) cleanup. Pha 1 là quan trọng nhất — phải có một lệnh chạy được mà "đỏ" trên bug.
- **File phụ thuộc đã cài:**
  - `diagnosing-bugs/SKILL.md` — chính.
  - `diagnosing-bugs/scripts/hitl-loop.template.sh` — bash template, dùng khi **không thể** tự động hóa repro và cần con người thao tác. **Template chỉ, agent copy rồi sửa, KHÔNG chạy nguyên bản.**
  - `diagnosing-bugs/agents/openai.yaml` — metadata OpenAI.
- **Trường hợp sử dụng điển hình:** dự án có các ca race condition (giữ ghế 2 client cùng lúc), callback payment trùng, IPN sai chữ ký, suất chiếu overlap qua nửa đêm, v.v. — đúng các ca test bắt buộc ở `docs/integration-plan.md` mục 4 (A01, D01, U02, P01…).
- **Quy tắc "Redact" trong skill:** skill yêu cầu che mọi secret khi hiển thị command/output. Tuân thủ triệt để — dự án có `payment secret/config` trong `docs/feature-mapping.md` ngay từ đầu đã ghi rõ "Không dùng secret/demo/fake/default".

### 3.3. `code-review` — Review theo hai trục (Standards + Spec)

- **Đường dẫn cài:** `.agents/skills/code-review/`
- **Frontmatter:** `name: code-review`, `description: "Review the changes since a fixed point (commit, branch, tag, or merge-base) along two axes: Standards (does the code follow this repo's documented coding standards?) and Spec (does the code match what the originating issue/spec asked for?). Runs both reviews in parallel sub-agents and reports them side by side. Use when the user wants to review a branch, a PR, work-in-progress changes, or asks to \"review since X\"."`
- **Loại:** model-invoked.
- **Tóm tắt nội dung:** hai sub-agent song song (Standards + Spec), rồi tổng hợp báo cáo tách biệt. Standards có "smell baseline" Fowler cố định (Mysterious Name, Duplicated Code, Feature Envy, Data Clumps, Primitive Obsession, Repeated Switches, Shotgun Surgery, Divergent Change, Speculative Generality, Message Chains, Middle Man, Refused Bequest) **kèm luật "repo overrides baseline"** — chuẩn dự án thắng baseline.
- **File phụ thuộc đã cài:**
  - `code-review/SKILL.md` — chính.
  - `code-review/agents/openai.yaml` — metadata OpenAI.
- **Trường hợp sử dụng điển hình:** trước khi merge nhánh `feature/<ten-tinh-nang>` vào `main` (theo `AGENTS.md` mục 3.5), hoặc khi người dùng nói "review branch này", "review PR", "review từ commit X". Đặc biệt hữu ích khi review triển khai bước 7–12 của `docs/integration-plan.md` vì các bước này có spec rõ từ `docs/architecture.md` + `docs/database-design.md`.
- **Lưu ý:** skill dùng sub-agent để song song hóa 2 trục. Cursor hiện tại có `Task` tool — sử dụng `subagent_type=generalPurpose` hoặc `explore` tùy nhu cầu.

### 3.4. Skill KHÔNG cài (và lý do)

| Skill | Lý do chưa cài |
|---|---|
| `setup-matt-pocock-skills` | Dự án chưa dùng issue tracker; bước setup đòi cấu hình tracker (GitHub/GitLab) + triage labels — chưa cần. |
| `grill-me` / `grill-with-docs` | Dùng cho grilling session. Có thể cài sau khi vào giai đoạn 2–3 nếu cần interview spec. |
| `triage` | Phụ thuộc issue tracker. |
| `to-spec` / `to-tickets` | Tương tự — dùng khi có tracker. |
| `implement` / `implement-spec` | Phụ thuộc setup + ticket graph. |
| `improve-codebase-architecture` | Khi codebase đã đủ lớn để có "mud". |
| `codebase-design` / `domain-modeling` | Có thể cài ở giai đoạn 2 (thiết kế Core/Model) nếu cần. |
| `wayfinder` / `retro` / `pr` | Có thể cài khi cần. |
| `productivity/*` (grill-me, handoff, teach, v.v.) | Người dùng hiện tại đã viết HANDOFF.md/TASKS.md thủ công; bộ CLI này dùng khi cần workflow phức tạp hơn. |
| `affaan-m/ECC` (repo ngoài) | Người dùng yêu cầu **chưa cài ECC** ở phiên này. |

---

## 4. Cấu trúc file đã cài (9 file, tổng ~25.6 KB)

```
.agents/
└── skills/
    ├── code-review/
    │   ├── SKILL.md           (6 759 bytes)
    │   └── agents/
    │       └── openai.yaml    (103 bytes)
    ├── diagnosing-bugs/
    │   ├── SKILL.md           (8 802 bytes)
    │   ├── agents/
    │   │   └── openai.yaml    (106 bytes)
    │   └── scripts/
    │       └── hitl-loop.template.sh  (1 360 bytes)
    └── tdd/
        ├── SKILL.md           (3 667 bytes)
        ├── mocking.md         (1 540 bytes)
        ├── tests.md           (2 291 bytes)
        └── agents/
            └── openai.yaml    (90 bytes)
```

Tất cả 9 file đều được copy từ nguồn, **không sửa nội dung** (giữ nguyên frontmatter + body).

---

## 5. Quy tắc sử dụng trong dự án

1. **Bộ tối thiểu, chưa cài thêm** — phiên này chỉ cài 3 skill. Muốn cài thêm, người dùng phải yêu cầu rõ (theo `AGENTS.md` mục 6.6: "Không tự ý cài skill, hook, MCP mới").
2. **Mọi lệnh PHP/Composer/test phải chạy trong Docker** — `php` chưa cài trên host. Skill có dùng test command nào cũng phải qua `docker compose exec php …` (xem `AGENTS.md` mục 5.1–5.2). Hiện tại (16/10/2026) `docker compose` chưa dựng; cần chờ giai đoạn 1.
3. **Kết quả kiểm tra phải ghi đúng thực tế** — `AGENTS.md` mục 6.7: "Khi không chắc, hỏi người dùng trước khi đoán. Tuyệt đối không bịa kết quả kiểm tra." Điều này áp dụng cho mọi output của skill (đặc biệt `tdd` khi "watch it fail" — phải dán output thật).
4. **Cuối task, cập nhật `TASKS.md` + `HANDOFF.md`** — `AGENTS.md` mục 6.3 + 6.8. Skill `code-review` chạy xong phải kèm note vào HANDOFF.
5. **`AGENTS.md` gốc của repo nguồn KHÔNG được copy** — repo nguồn có `AGENTS.md` riêng (`research/mattpocock-skills/AGENTS.md`). Theo yêu cầu, file đó chỉ nằm trong `research/` (gitignore), không thay thế `AGENTS.md` của dự án này.
6. **Không tự ý chạy script** — `scripts/hitl-loop.template.sh` chỉ là template. Agent chỉ copy rồi sửa khi cần, không bao giờ chạy nguyên bản.

---

## 6. Cách Cursor/Antigravity phát hiện `.agents/skills/`

### 6.1. Cursor (đã xác minh qua tài liệu chính thức)

Tài liệu chính thức của Cursor (https://cursor.com/docs/skills, đọc 16/10/2026) nêu rõ:

> "Skills are automatically loaded from these locations: `.agents/skills/`, `.cursor/skills/`, `~/.agents/skills/`, `~/.cursor/skills/`. For compatibility, Cursor also loads skills from Claude and Codex directories: `.claude/skills/`, `.codex/skills/`, `~/.claude/skills/`, and `~/.codex/skills/`."

Vậy `.agents/skills/` là vị trí project-level **hợp lệ**, song song với `.cursor/skills/`. Khi Cursor khởi động, nó tự động quét các thư mục này và liệt kê skill trong **Customize → Skills** (sidebar).

**Cách kiểm tra skill đã xuất hiện trong Cursor** (thực hiện trong UI, KHÔNG cần shell):

1. Mở panel **Customize** ở sidebar phải của Cursor.
2. Mở mục **Skills** (nằm cùng nhóm với Rules).
3. Trong tab **Project**, tìm 3 skill: `tdd`, `diagnosing-bugs`, `code-review`.
4. Bật toggle cho từng skill nếu chưa bật (mặc định project skill thường tự bật).

**Reload Cursor để IDE nạp lại skill** (nếu đã mở trước khi cài):

- **Cách 1 (nhanh nhất):** đóng và mở lại cửa sổ Cursor.
- **Cách 2:** dùng lệnh **Developer: Reload Window** trong Command Palette (`Ctrl+Shift+P` trên Windows).
- **Cách 3:** khởi động lại Cursor hoàn toàn (đóng toàn bộ cửa sổ).

### 6.2. Antigravity (đã xác minh qua tài liệu chính thức)

Tài liệu chính thức của Antigravity (https://www.antigravity.google/docs/skills?tab=ide, đọc 16/10/2026) nêu rõ:

> "Antigravity defaults to `.agents/skills`, but still maintains backward compatibility for `.agent/skills`."

**Vị trí Antigravity nạp skill** (cả 3 surface: App, CLI, IDE đều dùng chung):

| Surface | Workspace-specific | Global |
|---|---|---|
| Antigravity App | `./.agents/skills/` | `~/.gemini/config/skills/` |
| Antigravity CLI | `./.agents/skills/` | `~/.gemini/antigravity-cli/skills/` (cộng `~/.gemini/antigravity-cli/plugins/*/skills/` cho plugin) |
| Antigravity IDE | `./.agents/skills/` | `~/.gemini/config/skills/` (legacy `~/.gemini/antigravity/skills/`) |

Vậy dự án này dùng `./.agents/skills/` là workspace-specific cho **cả 3 surface của Antigravity** — đúng cùng vị trí đã cài.

**Cách kiểm tra trong Antigravity IDE** (theo tài liệu): mở menu **Customizations** ở side panel của agent, sẽ thấy tất cả skill đang active. Ngoài ra Antigravity CLI còn có tính năng **slash command conversion**: tên skill tự thành lệnh `/` — ví dụ `/tdd`, `/diagnosing-bugs`, `/code-review` có thể gõ trực tiếp trong prompt panel.

**Cấu trúc con Antigravity vs Cursor** (khác biệt nhỏ):

| Mục đích | Cursor | Antigravity |
|---|---|---|
| Skill chính | `SKILL.md` | `SKILL.md` |
| Script chạy được | `scripts/` | `scripts/` |
| Tài liệu tham chiếu | `references/` | `examples/` |
| Tài nguyên tĩnh | `assets/` | `resources/` |

Trong 3 skill đã cài: `tdd` dùng file phụ ở root (`mocking.md`, `tests.md`) — vẫn hợp lệ với cả hai vì đều là file markdown tham chiếu từ `SKILL.md`. `diagnosing-bugs` có `scripts/hitl-loop.template.sh` — hợp lệ với cả hai. **Không cần đổi tên** bất kỳ file nào.

### 6.3. Phân biệt rõ hai trạng thái

- **File đã cài** = file đã được tạo/sao chép trong workspace (đã làm, 9 file).
- **Đã xác minh IDE nạp skill** = IDE thực sự liệt kê skill trong UI Customize/Customizations (chưa xác minh bằng thao tác UI; cần người dùng tự kiểm tra theo mục 6.1 hoặc 6.2).

Việc **đọc file SKILL.md** chỉ chứng minh nội dung file đúng, **không chứng minh** IDE tự phát hiện.

---

## 7. Lịch sử cập nhật

- **16/10/2026 (phiên 2):**
  - Tạo file này, cài 3 skill (`tdd`, `diagnosing-bugs`, `code-review`) từ `mattpocock/skills` commit `49dd158` (v1.3.1).
  - Bổ sung mục 6.2: xác minh tài liệu Antigravity — `.agents/skills/` là workspace-specific cho cả 3 surface (App, CLI, IDE).
  - **Trạng thái nạp skill bởi IDE: chưa xác minh bằng UI.** Người dùng cần mở Customize (Cursor) hoặc Customizations (Antigravity) để xác nhận 3 skill xuất hiện.
  - Bước tiếp theo (theo yêu cầu người dùng): dựng môi trường Docker tối thiểu (xem `TASKS.md` giai đoạn 1 + `HANDOFF.md`).
