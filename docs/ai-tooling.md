# AI Tooling — hướng dẫn chung, skill và harness

Tài liệu này ghi lại lớp hướng dẫn dùng chung, sáu skill trong workspace, nguồn/giấy phép và cách xác minh từng công cụ thực sự nhận diện chúng.

## 0. Ba lớp cần phân biệt

| Lớp | Nguồn trong repo | Ý nghĩa |
|---|---|---|
| Hướng dẫn chung | `AGENTS.md` | Nguồn quy tắc duy nhất cho Cursor, Codex, Claude Code và agent tương đương. `.cursor/rules/ponytail.mdc` và `CLAUDE.md` chỉ trỏ về đây, không giữ bản sao. |
| Skill discovery | `.agents/skills/<name>/SKILL.md` | Sáu workflow theo tình huống. Agent chỉ đọc skill phù hợp, không nạp cả sáu mỗi lượt. Có file trên disk hoặc đọc được `SKILL.md` không đồng nghĩa runtime đã tự discovery/invoke skill. |
| Harness/cơ chế thực thi | Tool/sub-agent/hook/script do runtime cung cấp | Ví dụ sub-agent của `code-review` hoặc template HITL của `diagnosing-bugs`. Skill chỉ mô tả workflow; nếu runtime thiếu tool/hook tương ứng thì phải làm phần được hỗ trợ và báo giới hạn, không tuyên bố harness đã chạy. |

### Bảng chọn đúng sáu skill

| Khi nào cần | Đọc file |
|---|---|
| Test-first, integration test, red–green | `.agents/skills/tdd/SKILL.md` |
| Failure/bug khó chưa rõ nguyên nhân, performance regression | `.agents/skills/diagnosing-bugs/SKILL.md` |
| Review branch/PR/WIP hoặc diff từ một mốc Git | `.agents/skills/code-review/SKILL.md` |
| Xử lý feedback review trước khi sửa | `.agents/skills/receiving-code-review/SKILL.md` |
| Trước khi báo completed/fixed/passing | `.agents/skills/verification-before-completion/SKILL.md` |
| Lập kế hoạch cho spec nhiều bước trước khi code | `.agents/skills/writing-plans/SKILL.md` |

Không cài plugin/hook bootstrap chung. Không có cơ sở để giả định Cursor, Codex và Claude Code tự nạp hoặc tự invoke skill theo cùng một cách; phần discovery phải được kiểm tra trong phiên mới của từng công cụ.

---

## 1. Tổng quan

| Mục | Giá trị |
|---|---|
| Workspace | `C:\Users\KhangNguyen\Downloads\cinema_booking` |
| Vị trí cài | `.agents/skills/<ten-skill>/` |
| Ngày cài | 16/10/2026 (phiên 2, 3 skill từ `mattpocock/skills`) + 18/10/2026 (phiên 10, 3 skill từ `obra/superpowers`) |
| Số skill cài | 6 (3 + 3, đã chốt **không cài ECC** phiên 9) |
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

### 2.1. Nguồn `obra/superpowers` (bổ sung ở phiên 10)

| Mục | Giá trị |
|---|---|
| Repository | https://github.com/obra/superpowers |
| Commit đã sao chép | `bb92a77741419a4ab5f06e711a283343f1ada0c3` (`bb92a777`) |
| Branch | `main` |
| Phiên bản (theo `.cursor-plugin/plugin.json`) | `7.0.0` |
| License | MIT — Copyright (c) 2025 Jesse Vincent (đã đọc `LICENSE` gốc ở https://raw.githubusercontent.com/obra/superpowers/main/LICENSE 18/10/2026) |
| Thông báo bản quyền | Theo MIT, thông báo phải kèm "in all copies or substantial portions of the Software". File `LICENSE` gốc đã được lưu nguyên văn trong workspace tại `.agents/skills/_licenses/superpowers/LICENSE` (nguồn: `obra/superpowers` commit `bb92a777`); đồng thời thông báo cũng được ghi ở mục 2.1 này + đầu mỗi mục con 3.4.1–3.4.3 để đáp ứng điều kiện MIT. |

**Điều khoản MIT (trích, áp dụng cho cả 3 skill Superpowers):**

> Permission is hereby granted, free of charge, to any person obtaining a copy of this software and associated documentation files (the "Software"), to deal in the Software without restriction, including without limitation the rights to use, copy, modify, merge, publish, distribute, sublicense, and/or sell copies of the Software, and to permit persons to whom the Software is furnished to do so, subject to the following conditions: The above copyright notice and this permission notice shall be included in all copies or substantial portions of the Software.

**Cách đáp ứng MIT:** file `LICENSE` gốc (đầy đủ) lưu tại `.agents/skills/_licenses/superpowers/LICENSE` (xem mục 4 để biết vị trí trong cây file); thông báo bản quyền ngắn gọn ghi ở đầu mỗi mục con 3.4.1–3.4.3. Mỗi bản sao `SKILL.md` đi kèm file LICENSE trong cùng nhánh `.agents/skills/`, đáp ứng điều kiện "shall be included in all copies".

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
- **Lưu ý harness:** skill yêu cầu hai sub-agent để song song hóa hai trục. Chỉ tuyên bố đã chạy đúng workflow khi runtime hiện tại thật sự cung cấp và đã gọi cơ chế sub-agent; nếu không, phải báo giới hạn thay vì suy ra từ `SKILL.md`.

### 3.4. Bộ 3 skill bổ sung từ `obra/superpowers` (phiên 10)

Cài từ `https://github.com/obra/superpowers` commit `bb92a77741419a4ab5f06e711a283343f1ada0c3` (`bb92a777`), branch `main`, license MIT — Copyright (c) Jesse Vincent / Prime Radiant. Không có file phụ thuộc (`references/`, `scripts/`, `assets/`) đi kèm từng skill trong source — chỉ copy `SKILL.md`.

**Frontmatter chung** — `name`, `description` giữ nguyên upstream; `description` có dạng "Use when ... - ..." để IDE/agent tự quyết định invoke khi ngữ cảnh phù hợp.

#### 3.4.1. `verification-before-completion`

- **Đường dẫn cài:** `.agents/skills/verification-before-completion/`
- **Nguồn:** `obra/superpowers` commit `bb92a777` — MIT, Copyright (c) 2025 Jesse Vincent (xem mục 2.1).
- **Frontmatter:** `name: verification-before-completion`, `description: "Use when about to claim work is complete, fixed, or passing, before committing or creating PRs - requires running verification commands and confirming output before making any success claims; evidence before assertions always"`
- **Loại:** model-invoked.
- **Tóm tắt:** "Iron Law": không có bằng chứng xác minh tươi → không được phát biểu thành công. Mọi claim ("Tests pass", "Build OK", "Bug fixed", "Agent xong") đều phải kèm output lệnh vừa chạy + exit code.
- **Điều kiện kích hoạt điển hình:** trước khi nói "Done", "All tests pass", "Phase complete"; trước khi commit/Push/PR; trước khi chuyển task kế tiếp. **Đặc biệt quan trọng** với skill `tdd` (khi "watch it fail" phải dán output thật, không diễn tả suông) và skill `code-review` (khi review thấy issue, phải cite file:dòng cụ thể).
- **Tương tác với skill hiện có:**
  - `tdd` (cũ) — bổ sung trực tiếp: `tdd` đòi "Verify RED" và "Verify GREEN" (xem `tdd/SKILL.md`); `verification-before-completion` củng cố nguyên tắc "evidence before claim" ở mức toàn bộ phiên làm việc.
  - `diagnosing-bugs` (cũ) — không trùng, không mâu thuẫn; cùng tinh thần "tìm loop thật chứ không đoán".
  - `code-review` (cũ) — review sub-agent vẫn phải chạy lệnh diff/grep/test thật trước khi phát biểu finding.

#### 3.4.2. `writing-plans`

- **Đường dẫn cài:** `.agents/skills/writing-plans/`
- **Nguồn:** `obra/superpowers` commit `bb92a777` — MIT, Copyright (c) 2025 Jesse Vincent (xem mục 2.1).
- **Frontmatter:** `name: writing-plans`, `description: "Use when you have a spec or requirements for a multi-step task, before touching code"`
- **Loại:** model-invoked.
- **Tóm tắt:** viết implementation plan cho engineer "chưa thấy codebase/spec này". Plan = bite-sized tasks (2–5 phút), mỗi task có file paths chính xác, signatures, values từ spec, test chứng minh. Header bắt buộc gồm Goal/Architecture/TechStack/Spec/Global Constraints/Review Focus. Mỗi task có block `Files` / `Interfaces` / `Step 1: write failing test` / `Step 2: run it to verify fail` / `Step 3: implement` / `Step 4: run test to verify pass` / `Step 5: commit`. Self-review 5 bước trước khi đưa plan cho người dùng.
- **Điều kiện kích hoạt điển hình:** khi có spec/requirements cho multi-step task, **trước khi đụng code**. Trong dự án này, các task ≥3 bước trong `TASKS.md` (ví dụ 3.1.x đợt 1–4, 4.x user feature, 5.x admin feature) nên được viết plan trước khi code.
- **Phụ thuộc nội bộ trong nội dung skill** (rà soát thực tế 18/10/2026, tìm thấy 4 tham chiếu trong `SKILL.md` upstream):
  - Dòng 14: `If working in an isolated worktree, it should have been created via the superpowers:using-git-worktrees skill at execution time.` — **không áp dụng** vì dự án không dùng worktree (xem `AGENTS.md` 3.5). Bỏ qua.
  - Dòng 21: `If the spec covers multiple independent subsystems, it should have been broken into sub-project specs during brainstorming. If it wasn't, suggest breaking this into separate plans...` — gợi ý (không bắt buộc) đề xuất tách subsystem; chỉ áp dụng khi spec thật sự cover >1 hệ con. Phạm vi công việc hiện tại đã có thiết kế được duyệt; chỉ làm rõ thêm khi có yêu cầu mới hoặc điểm chưa rõ. Với dự án này, bỏ qua.
  - Dòng 59 (trong template header): `REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task.` — đây là mẫu trong `SKILL.md` upstream. Theo quy tắc dự án, **plan sinh ra phải phù hợp quy tắc project**: bỏ/sửa dòng `REQUIRED SUB-SKILL` trong plan khi viết (không bắt buộc sao chép nguyên văn nếu dòng đó trỏ đến skill chưa cài); thay bằng ghi chú phương án thực thi của dự án (xem mục dưới).
  - Dòng 201/204: `If Subagent-driven chosen: REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development` / `If Native chosen: REQUIRED SUB-SKILL: Use superpowers:executing-plans` — lệnh cứng trong file upstream. Theo quy tắc dự án, phần này được **chuyển thành mô tả phương án thực thi nội bộ** (xem mục dưới), không tuyên bố đã dùng workflow Superpowers chưa được cài.
  - **Cách xử lý theo quy tắc project** (xem yêu cầu phiên 10 "không tự cài thêm skill", "không tự tạo worktree hoặc chạy subagent", "không tuyên bố dùng workflow chưa cài"):
    1. **Không tự ý cài** `subagent-driven-development` / `executing-plans` / `using-git-worktrees` / `brainstorming` (xem mục 3.5).
    2. Khi viết plan, **giữ nguyên 3 file `SKILL.md` upstream** nhưng plan đầu ra (do agent viết ra) được phép **bỏ/sửa dòng `REQUIRED SUB-SKILL`** trỏ đến skill chưa cài. Thay bằng ghi chú "phương án thực thi: agent chính làm trực tiếp từng bước theo từng task; người dùng kiểm tra sau mỗi bước (tương ứng với 'Native' trong skill, nhưng KHÔNG tuyên bố đã dùng `superpowers:executing-plans` vì skill đó chưa cài)".
    3. Khi chốt phương án thực thi trong plan, **mặc định chọn Native** (agent chính, không sub-agent) + ghi rõ lý do: "`subagent-driven-development` chưa cài theo `AGENTS.md` 6.6; phạm vi task vừa và nhỏ nên một agent chính xử lý đủ". Người dùng có thể đổi sang Subagent-driven bằng cách cài thêm skill trước.
    4. **Không** thực hiện tạo worktree (dự án dùng nhánh `feature/*`).
- **Lưu ý quan trọng cho dự án này:**
  - Dự án **đã có sẵn** 4 file spec do người dùng duyệt ở `docs/` (`requirements.md`, `architecture.md`, `database-design.md`, `feature-mapping.md`, `integration-plan.md`). Khi viết plan, **chỉ cần tham chiếu** path tới file spec đó làm `Spec:` trong header.
  - Thiết kế đã duyệt là đầu vào — **không** tự ý thiết kế lại.
  - `integration-plan.md` đã có cấu trúc 13 bước + ca test bắt buộc; `writing-plans` có thể dùng để **chia nhỏ** từng bước của `integration-plan.md` thành bite-sized tasks khi triển khai.
  - Không đẩy plan vào `docs/superpowers/plans/` trừ khi người dùng yêu cầu; mặc định giữ cùng `TASKS.md` để tích hợp với HANDOFF.
- **Tương tác với skill hiện có:** bổ sung trực tiếp — `TASKS.md` đang ở dạng danh sách task lớn; `writing-plans` giúp **chia nhỏ từng task thành các step có checkable result**. Không trùng với `tdd` (TDD chỉ trong coding phase), `diagnosing-bugs` (chỉ khi đã có bug), `code-review` (chỉ sau khi code xong).

#### 3.4.3. `receiving-code-review`

- **Đường dẫn cài:** `.agents/skills/receiving-code-review/`
- **Nguồn:** `obra/superpowers` commit `bb92a777` — MIT, Copyright (c) 2025 Jesse Vincent (xem mục 2.1).
- **Frontmatter:** `name: receiving-code-review`, `description: "Use when receiving code review feedback, before implementing suggestions, especially if feedback seems unclear or technically questionable - requires technical rigor and verification, not performative agreement or blind implementation"`
- **Loại:** model-invoked.
- **Tóm tắt:** pattern 6 bước khi nhận feedback review — READ → UNDERSTAND → VERIFY → EVALUATE → RESPOND → IMPLEMENT. **Cấm** các câu performative ("You're absolutely right!", "Great point!", "Thanks for catching that!"). YAGNI check cho mọi gợi ý "implement properly": grep codebase xem có thật sự dùng không.
- **Điều kiện kích hoạt điển hình:** khi người dùng đưa feedback review (sau khi `code-review` chạy, hoặc từ bất kỳ nguồn nào), khi gặp feedback mơ hồ / có thể sai về mặt kỹ thuật.
- **Tương tác với skill hiện có:**
  - `code-review` (cũ) — `code-review` sinh findings; `receiving-code-review` quy định cách xử lý findings đó. Hai skill **nối tiếp**: chạy `code-review` → nhận findings → chạy `receiving-code-review` để xử lý.
  - Trục Standards của `code-review` (Fowler smell baseline) là **input**; `receiving-code-review` giúp **verify và push back** findings không hợp lệ.

### 3.5. Skill KHÔNG cài (và lý do)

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
| `affaan-m/ECC` (repo ngoài) | Đã chốt **không cài ECC** trong MVP — README đã đọc 18/10/2026 (xem HĐ6). Cursor chỉ có adapter capability-limited; bộ 311 skills của ECC không có use case thực trong giai đoạn này. Xét lại khi có gap cụ thể mà 3 skill hiện tại không cover. |
| `obra/superpowers/brainstorming` | Đã đánh giá phiên 10: dự án đã có 4 file spec do người dùng duyệt ở `docs/` (`requirements.md`, `architecture.md`, `database-design.md`, `feature-mapping.md`, `integration-plan.md`); quy trình hiện không qua bước interview spec. **Hiện chưa cần bổ sung.** Cài khi có sub-project mới cần thu thập ý tưởng trước khi viết spec, hoặc khi người dùng yêu cầu. |
| `obra/superpowers/using-git-worktrees` | Dự án dùng nhánh `feature/<ten-tinh-nang>` (AGENTS.md mục 3.5) nhưng chưa có worktree workflow chính thức; chưa cần. Cài khi người dùng yêu cầu review parallel branches. |
| `obra/superpowers/subagent-driven-development` / `executing-plans` | Phụ thuộc `writing-plans` đã sinh plan với header + review focus và cần harness dispatch riêng. **Chưa cài** ở phiên 10 — task chính của dự án vẫn là người dùng trực tiếp chỉ đạo agent chính. Cài khi người dùng yêu cầu cụ thể. |
| `obra/superpowers/systematic-debugging` | Có chỗ **trùng ý** với `diagnosing-bugs` (cũ) — cả hai đều yêu cầu "build feedback loop trước khi hypothesize". `diagnosing-bugs` đã được dùng ở phiên 5 (Composer zip extension), chứng minh đủ. **Chưa cài** ở phiên 10 để tránh hai skill cùng kích hoạt. Cài khi có case mà `diagnosing-bugs` chưa cover (vd: bug có tương quan với quy trình phối hợp). |
| `obra/superpowers/requesting-code-review` | Dùng kèm subagent-driven-development; **chưa cài** vì chưa dùng sub-agent trong dự án. |
| `obra/superpowers/finishing-a-development-branch` | Có giá trị nhưng dự án hiện không dùng nhánh `feature/*` cho mỗi task (chỉ `main` + các phiên theo HANDOFF); **chưa cần**. |
| `obra/superpowers/writing-skills` / `using-superpowers` | `using-superpowers` được thiết kế cho plugin Superpowers đầy đủ với hook `sessionStart`; vẫn có thể đọc nội dung nếu copy lẻ vào `.agents/skills/` nhưng **chưa xác minh** hành vi auto-invoke có hoạt động hay không khi không có hook. **Chưa cài** ở phiên 10 vì dự án chọn phương án A (copy 3 skill chọn lọc); người dùng chưa yêu cầu cài. |
| Plugin Superpowers đầy đủ (`/add-plugin superpowers`) | Đã đánh giá phiên 10: plugin cài qua Cursor Marketplace; inject `using-superpowers` qua hook `sessionStart`. **Chưa cài** vì (a) người dùng chọn phương án A; (b) chưa cần auto-invoke `brainstorming` trước mọi câu; (c) `using-git-worktrees` có thể xung đột với quy trình nhánh hiện tại. Xét lại khi cần workflow có structured plan + subagent dispatch + worktree. |

### 3.6. Công cụ cài ở mức user (ngoài workspace) — `graphify`

Người dùng duyệt cài ngày 16/11/2026, phạm vi **mức user, không hook**. Skill này **không** nằm trong `.agents/skills/`, không tính vào bộ skill của workspace và không thuộc nguồn quy tắc dự án; ghi lại ở đây để agent/người dùng biết nó có mặt trên máy.

| Mục | Giá trị |
|---|---|
| Package | `graphifyy` 0.9.111 trên PyPI (tên tạm có hai chữ "y"; CLI và skill vẫn tên `graphify`) |
| Trang chủ / nguồn | https://graphify.com — repo GitHub `Graphify-Labs/graphify` (trước đây `safishamsi/graphify`) |
| License | Apache-2.0 (theo `License-Expression` trong metadata package) |
| Cách cài | `pip install --user graphifyy` (Python 3.12 trên host), rồi `graphify install --platform claude` chạy từ thư mục home |
| File được tạo | `~/.claude/skills/graphify/SKILL.md` + `references/*.md` (8 file) + `.graphify_version`; `~/.claude/CLAUDE.md` mới tạo, chỉ chứa 3 dòng đăng ký `/graphify` (áp dụng cho mọi dự án trên máy) |
| Hook | **Không cài.** Đã so hash trước/sau: `~/.claude/settings.json`, `.claude/settings.json`, `.claude/settings.local.json`, `CLAUDE.md` của repo không đổi. **Không** chạy `graphify claude install` (hook PreToolUse trước Glob/Grep) hay `graphify install --project` |
| Thay đổi trong repo | Chỉ thêm `graphify-out/` vào `.gitignore` (output sinh tự động, không commit) |
| CLI | `graphify.exe` nằm ở `%LOCALAPPDATA%\Packages\PythonSoftwareFoundation.Python.3.12_qbz5n2kfra8p0\LocalCache\local-packages\Python312\Scripts\` — **chưa có trong PATH**; trong Claude Code dùng `/graphify .` |

- **Phạm vi graph hiện tại (16/11/2026):** chỉ code (AST, 0 token LLM), gốc quét là project root, gồm `app/`, `tests/`, `routes/`, `config/`, `public/` (279 file → 4526 node). Loại trừ lưu trong `graphify-out/.graphify_build.json`: `docs/`, `research/`, `repo_clone/`, `vendor/`, `storage/`, `docker/`, `scripts/`, `bin/`, `database/` và file `*.md`/`*.yaml`/`*.json`/`*.xml`/`*.log` ở root — để không phát sinh semantic extraction tốn token. Cập nhật sau khi sửa code: `python -m graphify update .` (chỉ AST, không LLM).
- **Chức năng:** quét thư mục (code, tài liệu, ảnh…) thành knowledge graph trong `graphify-out/` gồm `graph.html` (xem tương tác), `GRAPH_REPORT.md` (tóm tắt) và `graph.json` (truy vấn được).
- **Lưu ý kích hoạt:** `description` của skill rất rộng ("any question about a codebase… especially when `graphify-out/` exists"), nên model có thể tự gọi khi đã có `graphify-out/`. Graph chỉ là bản chụp — **không thay thế** việc đọc file liên quan trước khi sửa (`AGENTS.md` mục 6.1). Sau khi code đổi, phải chạy lại hoặc xóa `graphify-out/` để tránh dùng graph cũ.
- **Codex (16/11/2026):** người dùng duyệt cài thêm cho Codex bằng `graphify install --platform codex`, chạy từ thư mục home. Lệnh này chỉ chép skill vào `~/.codex/skills/graphify/` (`SKILL.md` + `references/`). Đã so hash: `~/.codex/config.toml`, `~/.codex/AGENTS.md`, `AGENTS.md` của repo và `~/.claude/CLAUDE.md` không đổi; không có `hooks.json` nào được tạo. **Không** chạy `graphify codex install` (lệnh đó ghi một mục `## graphify` vào `AGENTS.md`). Chưa xác minh trong phiên Codex mới rằng catalog có `graphify`. Codex dùng chung `graphify-out/` ở project root.
- **Công cụ khác:** theo mục 6.1, Cursor cũng nạp `~/.claude/skills/`, nên skill này có thể xuất hiện trong Cursor. Chưa xác minh.
- **Gỡ cài:** `pip uninstall graphifyy`, xóa `~/.claude/skills/graphify/`, `~/.codex/skills/graphify/` và `~/.claude/CLAUDE.md` (nếu file đó vẫn chỉ chứa phần graphify).

### 3.7. Hai skill thiết kế giao diện (29/11/2026) — `frontend-design`, `impeccable`

Người dùng duyệt ngày 29/11/2026 để phục vụ plan `docs/plans/2026-11-29-ui-refresh-web-admin.md`, sau khi xem bảng so sánh sáu skill UI (UI UX Pro Max, Taste Skill, Hallmark, Emil Design Engineering bị loại: nặng, trùng ý hoặc thiên React/Tailwind). Bộ workspace thành **9 skill**.

| Mục | `frontend-design` | `impeccable` |
|---|---|---|
| Nguồn | https://github.com/anthropics/skills, thư mục `skills/frontend-design/` | https://github.com/pbakaus/impeccable, thư mục `.agents/skills/impeccable/` (bản dựng sẵn cho runtime đọc `.agents/skills/`) |
| Commit | `e4bb5d960d87126ff3b3a8af1a104b7db67560ba` (2026-11-16) | `89dd7ea1627fa5a68fc528212293fa9e46ee8972` (2026-11-28), skill `version: 4.12.0` |
| License | Apache-2.0, `LICENSE.txt` đi kèm trong thư mục skill | Apache-2.0; `LICENSE` và `NOTICE.md` gốc lưu ở `.agents/skills/_licenses/impeccable/` |
| Đã chép | `SKILL.md`, `LICENSE.txt` (2 file, ~20 KB) | `SKILL.md`, `agents/` (6 file), `reference/` (50 file): 57 file, ~666 KB |
| **Không chép** | — | `scripts/` (~1,8 MB): launcher `impeccable`/`impeccable.cmd` tải và chạy engine nhị phân từ mạng ở lần đầu, kèm `live-browser.js`, `font-index.json`. Thiếu launcher thì skill tự đi nhánh "Launcher unavailable" (đọc context trực tiếp) |
| Dùng khi | Chọn hướng thẩm mỹ, font, bảng màu, bố cục cho UI mới hoặc làm lại | Rà và chỉnh UI có sẵn: `critique`, `audit`, `polish`, `typeset`, `layout`, `colorize`, `adapt`, `harden`, `clarify` |

- **Byte-identity:** xuất bằng `git archive` với `core.autocrlf=false` (LF, không BOM), so `git hash-object --no-filters` với blob upstream: 2/2 và 57/57 file khớp; `LICENSE`, `NOTICE.md` khớp. Repo nguồn để ở `research/anthropic-skills/` (sparse) và `research/impeccable/` (gitignore).
- **Bản trỏ Claude Code:** `.claude/skills/frontend-design/SKILL.md`, `.claude/skills/impeccable/SKILL.md`, giữ `description` gốc và thêm ràng buộc dự án (Bootstrap 5 + Q5, giữ hook JS, tương phản AA).
- **Giới hạn `impeccable` trong dự án:** không chạy hoặc tải launcher/engine, không bật hook detector (`impeccable hooks`), không tạo `PRODUCT.md`/`DESIGN.md`/cấu hình Impeccable khi người dùng chưa yêu cầu; xem kết quả bằng browser pane thay cho `impeccable shot`. Các lệnh `live`, `generate`, `pin`, `doctor`, `foundations` phụ thuộc launcher nên coi như không có.
- **Lưu ý nội dung:** `frontend-design` liệt kê "nền gần đen + một màu nhấn đỏ son/xanh acid" là kiểu mặc định nên tránh khi brief không yêu cầu. D1 của plan UI (nền `#0f1115` + đỏ `#e50914`) rơi đúng vào đó, cần xem lại trước khi làm Task 1.
- **Xác minh discovery:** ngay sau khi tạo bản trỏ (29/11/2026), danh sách skill khả dụng của chính phiên Claude Code đang chạy đã liệt kê `frontend-design` và `impeccable`. **Chưa xác minh:** Codex/Cursor/Antigravity; chưa gọi thử skill nào.

### 3.8. `find-skills` — tìm skill mới có kiểm duyệt (30/11/2026)

Người dùng duyệt ngày 30/11/2026, với điều kiện mọi skill tìm được phải qua kiểm duyệt trước khi cài. Bộ workspace thành **10 skill**.

| Mục | Giá trị |
|---|---|
| Nguồn | https://github.com/vercel-labs/skills, thư mục `skills/find-skills/` |
| Commit | `e7fd0e9e52f029fe87729d8185cb8caf7049f678` (2026-11-27) |
| License | MIT, Copyright (c) 2026 Vercel, Inc.; `LICENSE` gốc ở `.agents/skills/_licenses/vercel-skills/` |
| Đã chép | `SKILL.md` (1 file, 5 613 byte, chỉ là hướng dẫn, không có script) |
| Byte-identity | Xuất bằng `git cat-file blob`, so `git hash-object --no-filters`: `SKILL.md` = `a41bdd074bb587afd861332cf2f473f3154de4d7`, `LICENSE` = `eabe3008f6c0275929faa8b07d406e82717648cc`, khớp upstream. Repo nguồn ở `research/vercel-skills/` (sparse, gitignore) |

**Kết quả kiểm duyệt bản gốc:**

- Step 6 "Offer to Install" bảo agent chạy `npx skills add <owner/repo@skill> -g -y`: cài toàn cục và bỏ qua xác nhận, không có bước đọc nội dung skill. **Không áp dụng trong dự án.**
- Step 3 dùng `npx skills find`, tức tải và chạy gói npm `skills` mỗi lần.
- Description gốc kích hoạt với mọi câu "how do I do X", quá rộng.

**Chốt duyệt của dự án** (đặt ở bản trỏ `.claude/skills/find-skills/SKILL.md` và dòng bảng `AGENTS.md` mục 8; file gốc giữ nguyên):

1. Chỉ tìm và đề xuất, chỉ khi người dùng hỏi rõ về skill. Ưu tiên đọc skills.sh/GitHub; `npx skills find` cần người dùng đồng ý trong lượt.
2. Không chạy `npx skills add`/`update`/`init`.
3. Kiểm duyệt: sparse clone vào `research/`, đọc toàn bộ file (nhất là `scripts/`, hook, lệnh tải từ mạng), báo nguồn/commit/license/rủi ro/mức trùng với skill sẵn có.
4. Người dùng duyệt từng skill rồi mới chép thủ công byte-identical và cập nhật đủ tài liệu (như mục 3.7, 3.8).

**Xác minh discovery:** chưa xác minh. Phiên Claude Code mới cần thấy `find-skills` trong danh sách skill; Codex đọc `.agents/skills/` trực tiếp nên không áp bản trỏ, chốt duyệt với Codex dựa vào dòng bảng `AGENTS.md` mục 8.

---

## 4. Cấu trúc file đã cài (13 file, tổng ~46.5 KB)

```
.agents/
└── skills/
    ├── code-review/                              # Matt Pocock, phiên 2
    │   ├── SKILL.md           (6 759 bytes)
    │   └── agents/
    │       └── openai.yaml    (103 bytes)
    ├── diagnosing-bugs/                          # Matt Pocock, phiên 2
    │   ├── SKILL.md           (8 802 bytes)
    │   ├── agents/
    │   │   └── openai.yaml    (106 bytes)
    │   └── scripts/
    │       └── hitl-loop.template.sh  (1 360 bytes)
    ├── tdd/                                      # Matt Pocock, phiên 2
    │   ├── SKILL.md           (3 667 bytes)
    │   ├── mocking.md         (1 540 bytes)
    │   ├── tests.md           (2 291 bytes)
    │   └── agents/
    │       └── openai.yaml    (90 bytes)
    ├── receiving-code-review/                    # Superpowers, phiên 10
    │   └── SKILL.md           (6 203 bytes)
    ├── verification-before-completion/           # Superpowers, phiên 10
    │   └── SKILL.md           (3 646 bytes)
    ├── writing-plans/                            # Superpowers, phiên 10
    │   └── SKILL.md           (10 335 bytes)
    └── _licenses/                                # LICENSE nguồn theo MIT (phiên 10)
        └── superpowers/
            └── LICENSE        (MIT — Copyright (c) 2025 Jesse Vincent)
```

Mười hai file nội dung skill/metadata được copy từ nguồn, **không sửa nội dung** (giữ nguyên frontmatter + body); artifact thứ 13 là LICENSE của Superpowers. Chín file đầu giữ nguyên từ phiên 2 (mattpocock/skills), ba file `SKILL.md` bổ sung ở phiên 10 (obra/superpowers).

**Xác minh byte-identity đối với upstream (Superpowers HEAD `bb92a777`, branch `main`):**

| Skill | Source blob SHA1 | Local blob SHA1 |
|---|---|---|
| `verification-before-completion` | `7d45333cc4a49c57a80df6c1fe2fa777a207afbc` | `7d45333cc4a49c57a80df6c1fe2fa777a207afbc` |
| `writing-plans` | `4cf0275d88d67aa4ef09f4bbca9970ed6ff74a00` | `4cf0275d88d67aa4ef09f4bbca9970ed6ff74a00` |
| `receiving-code-review` | `950da7b74bf6dbed6b8726d12ddadd65a9f5fda7` | `950da7b74bf6dbed6b8726d12ddadd65a9f5fda7` |

Verify bằng `git hash-object` ở cả 2 phía (sparse clone `obra/superpowers` HEAD + local working tree). File local = file upstream, line endings LF (không CRLF, không BOM). **Không có điều chỉnh nội dung nào so với bản gốc** (xem mục 8.4 đánh giá phiên 10 về quá trình đạt byte-identity).

---

## 5. Quy tắc sử dụng trong dự án

1. **Bộ tối thiểu theo từng đợt** — phiên 2 cài 3 skill (`mattpocock/skills`), phiên 10 cài thêm 3 skill (`obra/superpowers`). Đến phiên 10: tổng 6 skill. Muốn cài thêm, người dùng phải yêu cầu rõ (theo `AGENTS.md` mục 6.6: "Không tự ý cài skill, hook, MCP mới").
2. **Mọi lệnh PHP/Composer/test phải chạy trong Docker** — `php` chưa cài trên host. Skill có dùng test command nào (ví dụ `tdd` "watch it fail", `verification-before-completion` "verify" bằng `docker compose exec app vendor/bin/phpunit`, hoặc `writing-plans` "run plan") cũng phải qua `docker compose exec app …` (xem `AGENTS.md` mục 5.1–5.2).
3. **Kết quả kiểm tra phải ghi đúng thực tế** — `AGENTS.md` mục 6.7: "Khi không chắc, hỏi người dùng trước khi đoán. Tuyệt đối không bịa kết quả kiểm tra." Điều này áp dụng cho mọi output của skill — `tdd` (khi "watch it fail" phải dán output thật), `verification-before-completion` (khi "verify" phải dán output thật), `code-review` (khi cite finding phải trỏ file:dòng), `writing-plans` (khi viết plan, dùng spec/requirements thật của dự án chứ không bịa).
4. **Cuối task, cập nhật `TASKS.md` + `HANDOFF.md`** — `AGENTS.md` mục 6.3 + 6.8. Skill `code-review` chạy xong phải kèm note vào HANDOFF.
5. **`AGENTS.md` gốc của repo nguồn KHÔNG được copy** — repo nguồn có `AGENTS.md` riêng (`research/mattpocock-skills/AGENTS.md`). Theo yêu cầu, file đó chỉ nằm trong `research/` (gitignore), không thay thế `AGENTS.md` của dự án này. Tương tự: `obra/superpowers` repo có `AGENTS.md` riêng — KHÔNG copy.
6. **Không tự ý chạy script** — `scripts/hitl-loop.template.sh` (Matt Pocock) chỉ là template. Agent chỉ copy rồi sửa khi cần, không bao giờ chạy nguyên bản.
7. **Skill Superpowers thiết kế cho plugin** — `using-superpowers`, `using-git-worktrees`, các skill đi kèm `bash scripts/...` được thiết kế cho plugin đầy đủ với hook `sessionStart`. Khi copy chọn lọc vào `.agents/skills/`, chỉ dùng 3 skill phiên 10 đã chọn (`verification-before-completion`, `writing-plans`, `receiving-code-review`); **không** tham chiếu `bash scripts/start-server.sh` (visual-companion của `brainstorming`) hoặc `superpowers:subagent-driven-development` (chưa cài). **Không tự ý cài thêm skill** vì lý do thiếu khả năng (xem mục 6.6 AGENTS.md).

---

## 6. Skill discovery theo từng công cụ

### 6.1. Cursor (đã xác minh qua tài liệu chính thức)

Tài liệu chính thức của Cursor (https://cursor.com/docs/skills, đọc 16/10/2026) nêu rõ:

> "Skills are automatically loaded from these locations: `.agents/skills/`, `.cursor/skills/`, `~/.agents/skills/`, `~/.cursor/skills/`. For compatibility, Cursor also loads skills from Claude and Codex directories: `.claude/skills/`, `.codex/skills/`, `~/.claude/skills/`, and `~/.codex/skills/`."

Vậy `.agents/skills/` là vị trí project-level được tài liệu Cursor hỗ trợ, song song với `.cursor/skills/`. Đây là khả năng theo tài liệu; dự án vẫn phải mở một phiên Cursor mới và kiểm tra **Customize → Skills** trước khi khẳng định runtime đã nhận diện.

**Cách kiểm tra skill đã xuất hiện trong Cursor** (thực hiện trong UI, KHÔNG cần shell):

1. Mở panel **Customize** ở sidebar phải của Cursor.
2. Mở mục **Skills** (nằm cùng nhóm với Rules).
3. Trong tab **Project**, tìm 6 skill: `tdd`, `diagnosing-bugs`, `code-review` (Matt Pocock) + `verification-before-completion`, `writing-plans`, `receiving-code-review` (Superpowers).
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

Trong ba skill nguồn Matt Pocock: `tdd` dùng file phụ ở root (`mocking.md`, `tests.md`) — vẫn hợp lệ với cả hai vì đều là file markdown tham chiếu từ `SKILL.md`. `diagnosing-bugs` có `scripts/hitl-loop.template.sh` — hợp lệ với cả hai. **Không cần đổi tên** bất kỳ file nào.

### 6.3. Codex

Phiên Codex ngày 24/10/2026 đã liệt kê đúng sáu skill project từ `.agents/skills/`, nhưng đây chỉ là bằng chứng cho runtime của phiên đó. Trong phiên Codex mới cần kiểm tra catalog skill hiện tại và xác nhận `AGENTS.md` đã được nạp trước khi dựa vào auto-discovery. Nếu catalog không có skill cần dùng, agent vẫn có thể đọc trực tiếp `SKILL.md` và làm theo trong phạm vi tool hiện có.

### 6.4. Claude Code

`CLAUDE.md` ở root dùng một dòng `@AGENTS.md` để import nguồn quy tắc chung, không import ngược từ `AGENTS.md` nên không có vòng.

Claude Code **không** quét `.agents/skills/`; nó chỉ tự phát hiện skill trong `.claude/skills/<tên>/SKILL.md`. Từ 04/11/2026 (phiên 50) có sáu bản trỏ trong `.claude/skills/`: mỗi file giữ `description` gốc và chỉ yêu cầu đọc `.agents/skills/<tên>/SKILL.md` — `.agents/skills/` vẫn là nguồn duy nhất. Riêng `code-review` được đặt tên `repo-code-review` để không trùng skill built-in `/code-review` của Claude Code. Khi sửa `description` một skill gốc, sửa luôn bản trỏ tương ứng. Cùng phiên, người dùng duyệt thêm skill thứ bảy `run-tests` (viết riêng cho dự án, không nguồn ngoài, không hook tự chạy): `.agents/skills/run-tests/SKILL.md` + bản trỏ `.claude/skills/run-tests/SKILL.md` — ghi lệnh test JS (jsdom) và PHPUnit trên stack verify, precheck chỉ đọc, quy tắc xin duyệt Docker/PHPUnit theo `AGENTS.md` 6.2.3 và cách báo kết quả. Đã xác minh ở Phiên 77 (23/11/2026): danh sách skill khả dụng của phiên Claude Code liệt kê đủ bảy skill (`code-review` hiện là `repo-code-review`); gọi thử `verification-before-completion` thì bản trỏ dẫn đúng tới `.agents/skills/verification-before-completion/SKILL.md`.

Ngoài skill trong repo, Claude Code còn nạp skill mức user `graphify` từ `~/.claude/skills/graphify/` (xem mục 3.6). Ngay sau khi cài ngày 16/11/2026, chính phiên Claude Code đang chạy đã liệt kê `graphify` trong danh sách skill khả dụng. Đây chỉ là bằng chứng discovery của phiên đó; chưa chạy thử `/graphify .` trên repo.

### 6.5. Phân biệt rõ các trạng thái

- **File đã cài** = artifact đã có trong workspace (hiện có 13 file dưới `.agents/skills/`: 12 file skill/metadata và 1 LICENSE).
- **Agent đọc được skill** = agent mở đúng `SKILL.md` và có thể làm theo nội dung trong phạm vi tool hiện có.
- **Đã xác minh runtime nạp skill** = IDE/CLI thực sự liệt kê skill trong catalog/UI của phiên hiện tại. Cursor, Claude Code và phiên Codex mới vẫn cần kiểm chứng riêng; không suy rộng kết quả giữa các công cụ.
- **Harness đã chạy** = hook, sub-agent, script hoặc tool riêng thực sự được gọi và có output. Không suy ra trạng thái này chỉ từ việc thấy thư mục cấu hình.

Việc **đọc file SKILL.md** chỉ chứng minh agent có thể làm theo tài liệu, **không chứng minh** IDE tự phát hiện hoặc harness đã thực thi.

---

## 7. Lịch sử cập nhật

- **30/11/2026:** người dùng duyệt thêm `find-skills` (vercel-labs/skills `e7fd0e9`, MIT) có chốt kiểm duyệt; thêm mục 3.8, bản trỏ `.claude/skills/find-skills/`, LICENSE ở `_licenses/vercel-skills/`, dòng bảng `AGENTS.md` mục 8 (thành 10 skill), mục mới trong `THIRD-PARTY-NOTICES.md`.
- **29/11/2026:** người dùng duyệt thêm `frontend-design` (anthropics/skills `e4bb5d9`) và `impeccable` (pbakaus/impeccable `89dd7ea`, không gồm `scripts/`), Apache-2.0; thêm mục 3.7, bản trỏ `.claude/skills/`, dòng bảng ở `AGENTS.md` mục 8, mục mới trong `THIRD-PARTY-NOTICES.md`. Các mục 0, 1, 4, 5 (số skill, cây file) chưa viết lại theo số 9; mục 3.7 là nguồn đúng cho hai skill này.
- **16/11/2026:** cài skill `graphify` ở mức user (không hook) theo yêu cầu người dùng; thêm mục 3.6, một đoạn ở mục 6.4 và dòng `graphify-out/` trong `.gitignore`. Không đổi bộ skill workspace. Cùng ngày: cài thêm cho Codex (`~/.codex/skills/graphify/`), mở rộng graph sang `tests`/`routes`/`config`/`public`, và theo yêu cầu người dùng thêm quy ước dùng graphify ở `AGENTS.md` mục 8.2.
- **18/10/2026 (phiên 9):** cập nhật `docs/ai-tooling.md` (chỉ phần bảng "Skill KHÔNG cài" — thêm 1 dòng `affaan-m/ECC`), `HANDOFF.md` (ghi nhận phiên 9). **Phạm vi phiên 9: 1 dòng trong bảng mục 3.5, không động đến phần còn lại của file.**
- **18/10/2026 (phiên 10):**
  - **Cài file mới:** 3 file `SKILL.md` trong `.agents/skills/{verification-before-completion,writing-plans,receiving-code-review}/` — byte-identical với `obra/superpowers` commit `bb92a777`, LF, không BOM.
  - **Cập nhật `docs/ai-tooling.md`** (phạm vi phiên 10, **không bao gồm** dòng ECC đã sửa ở phiên 9):
    - Sửa bảng tổng quan mục 1: thêm dòng "18/10/2026 (phiên 10, 3 skill từ `obra/superpowers`)" + cập nhật "Số skill cài" lên 6.
    - Thêm **mục 2.1** (nguồn `obra/superpowers`): repo, commit, branch, phiên bản, license, cách đáp ứng MIT.
    - Thêm **mục 3.4** (gồm 3.4.1, 3.4.2, 3.4.3) — mô tả 3 skill mới.
    - Cập nhật **mục 3.5** (bảng "Skill KHÔNG cài"): thêm 6 dòng (`brainstorming`, `using-git-worktrees`, `subagent-driven-development` + `executing-plans`, `systematic-debugging`, `requesting-code-review`, `finishing-a-development-branch`, `writing-skills` + `using-superpowers`, "Plugin Superpowers đầy đủ").
    - Cập nhật **mục 4** (cấu trúc file): thêm 3 thư mục Superpowers.
    - Thêm **mục 5.7** (quy tắc Superpowers).
    - Thêm **mục 6.3** (phân biệt "file đã cài" vs "IDE đã nạp").
    - Thêm **mục 8** (đánh giá phiên 10): 8.1 (bảng đối chiếu), 8.2 (so sánh phương án A/B), 8.3 (file phụ thuộc), 8.4 (điều chỉnh so với bản gốc), 8.5 (cách gọi từng skill).
    - Cập nhật dòng lịch sử mục 7 (chính mục này).
  - **KHÔNG cập nhật** ở phiên 10: mục 1 (trừ dòng ngày), mục 3.1–3.3 (3 skill cũ), mục 4.1 trở đi, mục 5.1–5.6, mục 6.1–6.2, mục 2 (bảng mattpocock). Khi stage/đề xuất commit, **gộp** cả diff phiên 9 + phiên 10 nhưng trong commit message và HANDOFF vẫn phân biệt 2 phiên.
- **16/10/2026 (phiên 2):**
  - Tạo file này, cài 3 skill (`tdd`, `diagnosing-bugs`, `code-review`) từ `mattpocock/skills` commit `49dd158` (v1.3.1).
  - Bổ sung mục 6.2: xác minh tài liệu Antigravity — `.agents/skills/` là workspace-specific cho cả 3 surface (App, CLI, IDE).
  - **Trạng thái nạp skill bởi IDE: chưa xác minh bằng UI.** Người dùng cần mở Customize (Cursor) hoặc Customizations (Antigravity) để xác nhận 6 skill xuất hiện.
  - Bước tiếp theo (theo yêu cầu người dùng): dựng môi trường Docker tối thiểu (xem `TASKS.md` giai đoạn 1 + `HANDOFF.md`).

---

## 8. Đánh giá phiên 10 — bổ sung Superpowers

Người dùng yêu cầu đánh giá repo `obra/superpowers` (xem README + hướng dẫn Cursor + nội dung skill) và đối chiếu với cấu hình hiện có (Ponytail + 3 skill Matt Pocock) trước khi cài. Agent đã đọc:

- `https://github.com/obra/superpowers/README.md` — phương pháp phát triển + bảng skill Library + hướng dẫn cài theo harness (Cursor, Claude Code, Antigravity, Codex App/CLI, Gemini CLI, Muse, v.v.).
- `https://raw.githubusercontent.com/obra/superpowers/main/.cursor-plugin/plugin.json` — manifest plugin Cursor: name=`superpowers`, version=`7.0.0`, skills=`./skills/`, hooks=`./hooks/hooks-cursor.json`.
- `https://raw.githubusercontent.com/obra/superpowers/main/hooks/hooks-cursor.json` — duy nhất hook `sessionStart` chạy `./hooks/run-hook.cmd session-start`.
- `https://raw.githubusercontent.com/obra/superpowers/main/hooks/session-start` — bash script đọc `skills/using-superpowers/SKILL.md`, embed vào JSON output với `additional_context` (Cursor) / `hookSpecificOutput.additionalContext` (Claude Code) / `additionalContext` (Copilot CLI). Khi `CURSOR_PLUGIN_ROOT` được set → xuất `{"additional_context": "<escaped-skill-content>"}`.
- `https://cursor.com/docs/skills` — Cursor nạp skill từ `.agents/skills/`, `.cursor/skills/`, `~/.agents/skills/`, `~/.cursor/skills/`. Để cài từ GitHub repo: "Skills aren't imported on their own. To bring skills in from a GitHub repository, package them in a plugin and publish that plugin through a marketplace".
- `https://cursor.com/docs/plugins` — Cursor Plugin = thư mục có `.cursor-plugin/plugin.json` + skills + rules + agents + commands + hooks + variables. Cài qua Customize → Skills → Marketplace.
- `https://cursor.com/docs/hooks` — Cursor **hỗ trợ** hook `sessionStart` với output field `additional_context` (snake_case). Tuy nhiên hook chạy **fire-and-forget**: "the agent loop does not wait for or enforce a blocking response". Khi plugin Superpowers `sessionStart` chạy, nó emit `{"additional_context": "<full using-superpowers content>"}` — Cursor inject vào system context ban đầu.
- 3 SKILL.md ưu tiên (`verification-before-completion`, `writing-plans`, `receiving-code-review`) — toàn văn.

### 8.1. Bảng đối chiếu Superpowers ↔ rule/skill hiện có

| Hạng mục | Ponytail `.cursor/rules/ponytail.mdc` | `tdd` (cũ) | `diagnosing-bugs` (cũ) | `code-review` (cũ) | Superpowers ưu tiên | Quan hệ |
|---|---|---|---|---|---|---|
| Triết lý "lười tối đa / diff nhỏ nhất" | ✅ "smallest complete change", "lazy about solution, never about change" | — | — | — | — | **Không xung đột.** Superpowers DRY/YAGNI cùng tinh thần Ponytail. |
| Trước-sau khi viết code: bằng chứng thật | Mục "lazy code without its check is unfinished" — yêu cầu 1 small test/assert cho non-trivial | RED-GREEN cycle, "watch it fail" | Phase 1 "Build a feedback loop", "watch it go red" | "Aggregate reports verbatim, no reranking" | `verification-before-completion`: "Iron Law — NO COMPLETION CLAIMS WITHOUT FRESH VERIFICATION EVIDENCE" | **Bổ sung.** Văn hóa chung: cả Ponytail + `tdd` + `diagnosing-bugs` + skill mới cùng yêu cầu bằng chứng thật. |
| TDD cycle | — | ✅ Red → Green → Refactor | — | — | `obra/superpowers/test-driven-development`: Red-Green-Refactor + Iron Law "NO PRODUCTION CODE WITHOUT A FAILING TEST FIRST" | **Trùng ý.** Không cần cài thêm — `tdd` (Matt Pocock) đã đủ. |
| Debug bug | — | — | ✅ 6-pha loop | — | `systematic-debugging` (Superpowers): 4 pha (Root Cause → Pattern → Hypothesis → Implementation). `verification-before-completion` (skill ưu tiên) bổ sung cho cả "bug fixed" | **Bổ sung chọn lọc.** `diagnosing-bugs` đã dùng thật ở phiên 5. `verification-before-completion` thêm Iron Law ở mức toàn phiên. Không cài `systematic-debugging` để tránh 2 skill cùng invoke. |
| Plan trước khi code | — | — | — | — | `writing-plans`: bite-sized tasks, header bắt buộc (Goal/Architecture/TechStack/Spec/Global Constraints/Review Focus), mỗi task có Files/Interfaces/Step 1 test → Step 5 commit, self-review 5 bước | **Bổ sung.** Dự án đã có `TASKS.md` + `docs/integration-plan.md`. `writing-plans` giúp **chia nhỏ từng task** thành các step có checkable result khi triển khai thật. |
| Review code | — | — | — | ✅ Hai trục Standards (Fowler smell baseline + repo overrides) + Spec | `requesting-code-review` (chưa cài, plugin-only); `receiving-code-review` ưu tiên cho phần nhận feedback | **Nối tiếp.** `code-review` sinh findings → `receiving-code-review` xử lý findings. |
| Brainstorming spec | — | — | — | — | `brainstorming`: agent step back, hỏi trước khi viết code | **Hiện chưa cần bổ sung.** Dự án đã có 4 file spec do người dùng duyệt ở `docs/`; quy trình hiện không qua bước interview spec. Có thể dùng trong tương lai khi có sub-project mới cần thu thập yêu cầu. |
| Worktree flow | — | — | — | — | `using-git-worktrees`: worktree cho mỗi task song song | **Hiện chưa cần bổ sung.** Dự án dùng nhánh `feature/<ten-tinh-nang>` (AGENTS.md 3.5) chứ không dùng worktree. Có thể cài khi cần review song song nhiều nhánh. |
| Bootstrap auto-invoke | — | — | — | — | `using-superpowers`: thiết kế inject qua hook `sessionStart` của plugin → agent phải invoke skill trước mọi response | **Chưa cài.** Plugin đầy đủ cần hook `sessionStart` của Cursor; copy lẻ `using-superpowers` vào `.agents/skills/` có thể vẫn hoạt động (IDE đọc `description` → invoke), nhưng **chưa xác minh** tự thân đảm bảo auto-invoke trước mọi response. |

### 8.2. So sánh 2 phương án

| Phương án | Mô tả | Cơ chế kích hoạt | Thay đổi hành vi của agent |
|---|---|---|---|
| **A. Bổ sung chọn lọc (đã chốt)** | Copy 3 skill vào `.agents/skills/`: `verification-before-completion`, `writing-plans`, `receiving-code-review`. Mỗi skill chỉ có 1 file `SKILL.md`. | `description` của frontmatter có dạng "Use when ..." → theo tài liệu Cursor, IDE/agent có thể tự quyết định invoke khi ngữ cảnh phù hợp. **CHƯA xác minh** thực tế trên Cursor của dự án (cần reload IDE + kiểm tra Customize). **KHÔNG có hook** tự inject bootstrap trước phiên (vì plugin Superpowers chưa cài). | Khi IDE nhận diện, agent có thêm 3 skill để model tự chọn khi cần: (a) trước khi nói "Done", agent tự kiểm tra bằng chứng xác minh; (b) trước khi code multi-step task, agent có hướng dẫn viết plan có structure; (c) khi nhận feedback review, agent có pattern 6 bước thay vì cảm tính. **KHÔNG có** auto-invoke qua hook khi bắt đầu phiên. |
| **B. Plugin Superpowers đầy đủ** | Cài plugin qua Cursor Marketplace (`/add-plugin superpowers` trong Agent chat, hoặc search "superpowers"). Plugin đem theo: (a) toàn bộ `skills/` (~13 skill); (b) hook `hooks-cursor.json` chạy `hooks/session-start`. | Cursor nạp plugin vào Customize → Skills. **Hook `sessionStart` của plugin chạy fire-and-forget** mỗi khi mở composer conversation mới: script `session-start` đọc `skills/using-superpowers/SKILL.md`, JSON-escape, ghi `{"additional_context": "<content>"}` → Cursor inject vào system context ban đầu. Sau đó agent tuân theo rule "Invoke relevant or requested skills BEFORE any response or action" của `using-superpowers`. | (a) Mọi response bắt đầu bằng việc kiểm tra skill; (b) `brainstorming` tự trigger khi người dùng nói "let's build X" — agent dừng code và hỏi; (c) `using-git-worktrees` tự trigger khi có design approved — agent muốn tạo worktree (có thể xung đột với quy trình nhánh hiện tại); (d) `systematic-debugging` và `verification-before-completion` tự trigger khi có bug; (e) `writing-plans` tự trigger khi spec đã rõ. **Thay đổi rất lớn** về hành vi mặc định của agent. |

**Phương án chốt: A** (theo lệnh người dùng phiên 10). Lý do:

1. **Quy trình đã có spec duyệt + HANDOFF/TASKS thủ công.** Plugin `brainstorming` tự động (nếu cài) sẽ dừng code và hỏi — không phù hợp khi người dùng muốn "code theo spec đã duyệt". Hiện tại quy trình không qua bước interview spec.
2. **`using-git-worktrees` có thể xung đột với AGENTS.md 3.5** (nhánh `feature/<ten-tinh-nang>`). Plugin đầy đủ (nếu cài) sẽ tự trigger `using-git-worktrees` khi có design approved — có thể phá vỡ quy trình snapshot HANDOFF.
3. **Ponytail yêu cầu "smallest complete change"**; plugin đầy đủ có 13 skill tự trigger có thể dẫn đến over-engineer (vd `subagent-driven-development` thêm một lớp process).
4. **Plugin `sessionStart` chạy fire-and-forget** trong Cursor (theo tài liệu hooks: "the agent loop does not wait for or enforce a blocking response"). Tức là dù plugin Superpowers có inject `using-superpowers` content vào system context ban đầu, model vẫn có thể bỏ qua. Đây là lý do docs Superpowers phải dùng ngôn ngữ rất cứng ("1% chance", "ABSOLUTELY MUST invoke") — vẫn dựa vào model tuân thủ.
5. **Hạn chế về CLI test + Docker**: một số skill (vd `systematic-debugging` "Hypotheses tested in Docker container") không cần plugin để hoạt động, nhưng khả năng tích hợp với Docker là như nhau giữa phương án A và B — agent vẫn phải chạy lệnh qua `docker compose exec app ...`.

### 8.3. Skill phụ thuộc cần thiết — kiểm tra trước khi cài

Mỗi skill Superpowers chỉ cần kiểm tra xem có file phụ thuộc (`references/`, `scripts/`, `assets/`) đi kèm trong source repo hay không. Xác minh qua `https://github.com/obra/superpowers/tree/main/skills/<ten-skill>/`:

| Skill | File phụ thuộc trong source | Cần copy thêm? |
|---|---|---|
| `verification-before-completion` | (chỉ `SKILL.md`) | **Không** |
| `writing-plans` | (chỉ `SKILL.md`) | **Không** |
| `receiving-code-review` | (chỉ `SKILL.md`) | **Không** |

3 skill đều chỉ có 1 file — không cần copy thêm.

### 8.4. Điều chỉnh so với bản gốc (ghi rõ theo yêu cầu người dùng phiên 10)

- **Không có điều chỉnh nội dung nào đối với 3 file `SKILL.md`.**
- File local = file upstream: xác minh bằng `git hash-object` ở cả 2 phía (sparse clone `obra/superpowers` HEAD + local working tree). Blob SHA1 trùng khớp cho cả 3 file (xem bảng ở mục 4).
- Line ending LF, không BOM, không CRLF.
- Frontmatter (`name`, `description`) giữ nguyên upstream; **không** thêm `paths`, `disable-model-invocation`, `icon`, `color` (skill chưa cần scope cụ thể hoặc custom mode).

**Lưu ý quá trình (ghi lại để truy vết):** Trong lần copy đầu (dùng `Write` tool rồi so sánh `WebFetch` output), phát hiện nội dung trong local **khác** upstream — `writing-plans` local thiếu các placeholder gốc `<filename>`, `<feature-name>`, `<one of the two>` (do `WebFetch` đã escape thành zero-width space khiến agent copy thiếu), và dòng `existing.py:123-145` bị đổi thành `existing.php:123-145` (sai — dự án dùng PHP nhưng skill gốc dùng Python làm ví dụ, **không được thay đổi ngôn ngữ vì lý do dự án**). Sau khi phát hiện sai, đã thay thế bằng `git show` từ sparse clone — file local mới = file upstream byte-for-byte.

### 8.5. Cách gọi từng skill

| Skill | Cách gọi trong Cursor / Antigravity |
|---|---|
| `verification-before-completion` | Theo tài liệu Cursor, IDE có thể tự invoke khi prompt khớp `description` (vd: "xong rồi", "đã test", "đã fix"). **Chưa xác minh** thực tế trong IDE của dự án. Người dùng có thể chủ động gõ tên skill trong prompt để chắc chắn agent chạm tới. |
| `writing-plans` | Theo tài liệu Cursor, IDE có thể tự invoke khi prompt có spec/requirements cho multi-step task. **Chưa xác minh** thực tế. Người dùng có thể chủ động gõ tên skill. |
| `receiving-code-review` | Theo tài liệu Cursor, IDE có thể tự invoke khi nhận feedback review. **Chưa xác minh** thực tế. Người dùng có thể chủ động gõ tên skill. |

**Phân biệt rõ 2 trạng thái** (theo mục 6.3):
- **File đã lưu** = 3 file `SKILL.md` trong `.agents/skills/` đã được tạo, nội dung byte-identical với upstream, line ending LF. ✅ Xác minh bằng `git hash-object` (xem mục 4).
- **Đã được Cursor nhận diện** = theo tài liệu, IDE liệt kê 6 skill trong **Customize → Skills → Project** (gồm 3 skill Matt Pocock + 3 skill Superpowers mới) sau khi reload. **CHƯA xác minh bằng UI** — cần người dùng reload Cursor (đóng/mở hoặc **Developer: Reload Window**) rồi mở Customize và kiểm tra theo mục 6.1. Sau khi xác minh, nếu 6 skill xuất hiện thì mới có cơ sở khẳng định "skill đã được Cursor nhận diện"; nếu thiếu, cần xem lại đường dẫn `.agents/skills/` hoặc reload lại.
