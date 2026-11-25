# Third-Party Notices

Workspace này chứa nội dung được sao chép từ các dự án bên thứ ba, dưới
giấy phép gốc của từng dự án. Thông báo này ghi nhận nguồn và giấy phép
theo yêu cầu của từng giấy phép tương ứng.

---

## mattpocock/skills

- **Nội dung sao chép:** toàn bộ thư mục `skills/engineering/tdd/`,
  `skills/engineering/diagnosing-bugs/`, `skills/engineering/code-review/`
  (tổng 9 file, ~25 KB) trong workspace tại `.agents/skills/<ten-skill>/`.
- **Nguồn:** https://github.com/mattpocock/skills
- **Commit đã sao chép:** `49dd158d1076134a641b33efb035946536778336`
  (branch `main`, ngày 2026-10-09, phiên bản 1.3.1).
- **Bản quyền:** Copyright (c) 2026 Matt Pocock.
- **Giấy phép:** MIT License — văn bản đầy đủ dưới đây.

Theo điều khoản MIT, thông báo bản quyền này phải đi kèm mọi bản sao
"substantial portions of the Software". Vì workspace sao chép thư mục
con (không phải toàn bộ repo), thông báo được tập trung tại file này
và tại `docs/ai-tooling.md`. File `LICENSE` gốc của dự án nguồn nằm
tại `research/mattpocock-skills/LICENSE` (gitignore).

### MIT License — văn bản đầy đủ

```
MIT License

Copyright (c) 2026 Matt Pocock

Permission is hereby granted, free of charge, to any person obtaining a copy
of this software and associated documentation files (the "Software"), to deal
in the Software without restriction, including without limitation the rights
to use, copy, modify, merge, publish, distribute, sublicense, and/or sell
copies of the Software, and to permit persons to whom the Software is
furnished to do so, subject to the following conditions:

The above copyright notice and this permission notice shall be included in all
copies or substantial portions of the Software.

THE SOFTWARE IS PROVIDED "AS IS", WITHOUT WARRANTY OF ANY KIND, EXPRESS OR
IMPLIED, INCLUDING BUT NOT LIMITED TO THE WARRANTIES OF MERCHANTABILITY,
FITNESS FOR A PARTICULAR PURPOSE AND NONINFRINGEMENT. IN NO EVENT SHALL THE
AUTHORS OR COPYRIGHT HOLDERS BE LIABLE FOR ANY CLAIM, DAMAGES OR OTHER
LIABILITY, WHETHER IN AN ACTION OF CONTRACT, TORT OR OTHERWISE, ARISING FROM,
OUT OF OR IN CONNECTION WITH THE SOFTWARE OR THE USE OR OTHER DEALINGS IN THE
SOFTWARE.
```

---

## Composer dependencies (runtime)

Composer cài các thư viện dưới đây vào `vendor/`. Workspace không phân phối mã nguồn của các thư viện này.

| Gói | Phiên bản | Giấy phép |
|---|---|---|
| [`chillerlan/php-qrcode`](https://github.com/chillerlan/php-qrcode) | `6.0.1` | MIT và Apache-2.0 |
| [`chillerlan/php-settings-container`](https://github.com/chillerlan/php-settings-container) | `3.3.0` | MIT |
| [`doctrine/lexer`](https://github.com/doctrine/lexer) | `3.0.3` | MIT |
| [`egulias/email-validator`](https://github.com/egulias/EmailValidator) | `4.0.4` | MIT |
| [`psr/container`](https://github.com/php-fig/container) | `2.0.2` | MIT |
| [`psr/event-dispatcher`](https://github.com/php-fig/event-dispatcher) | `1.0.0` | MIT |
| [`psr/log`](https://github.com/php-fig/log) | `3.0.2` | MIT |
| [`symfony/deprecation-contracts`](https://github.com/symfony/deprecation-contracts) | `v3.8.1` | MIT |
| [`symfony/event-dispatcher`](https://github.com/symfony/event-dispatcher) | `v8.1.5` | MIT |
| [`symfony/event-dispatcher-contracts`](https://github.com/symfony/event-dispatcher-contracts) | `v3.8.1` | MIT |
| [`symfony/mailer`](https://github.com/symfony/mailer) | `v7.4.22` | MIT |
| [`symfony/mime`](https://github.com/symfony/mime) | `v8.1.10` | MIT |
| [`symfony/polyfill-intl-idn`](https://github.com/symfony/polyfill-intl-idn) | `v1.43.0` | MIT |
| [`symfony/polyfill-intl-normalizer`](https://github.com/symfony/polyfill-intl-normalizer) | `v1.43.0` | MIT |
| [`symfony/polyfill-mbstring`](https://github.com/symfony/polyfill-mbstring) | `v1.43.3` | MIT |
| [`symfony/service-contracts`](https://github.com/symfony/service-contracts) | `v3.8.1` | MIT |

`chillerlan/php-qrcode` ghi nhận mã chuyển từ ZXing và Ashot Khanamiryan trong [NOTICE của bản 6.0.1](https://github.com/chillerlan/php-qrcode/blob/6.0.1/NOTICE), đi kèm `LICENSE-MIT` và `LICENSE-ASL-2.0` của gói.

## laravel/framework — stub migration

- **Nội dung sao chép:** ba migration bảng framework trong `database/migrations/`, chép từ stub của `laravel/framework` `v13.43.0` đã cài trong `vendor/` (P2 Task 2).
  - `2026_11_24_000001_create_sessions_table.php`: từ `src/Illuminate/Session/Console/stubs/database.stub`.
  - `2026_11_24_000002_create_cache_table.php`: từ `src/Illuminate/Cache/Console/stubs/cache.stub`.
  - `2026_11_24_000003_create_jobs_table.php`: gộp `jobs.stub`, `batches.stub` và `failed_jobs.stub` trong `src/Illuminate/Queue/Console/stubs/`.
- **Nguồn:** https://github.com/laravel/framework
- **Bản quyền:** Copyright (c) Taylor Otwell.
- **Giấy phép:** MIT. Văn bản đầy đủ nằm ở `vendor/laravel/framework/LICENSE.md`; điều khoản giống văn bản MIT ở mục `mattpocock/skills`, chỉ khác dòng bản quyền.

## Docker image

- [`axllent/mailpit:v1.33.0`](https://github.com/axllent/mailpit/releases/tag/v1.33.0), [MIT](https://github.com/axllent/mailpit/blob/v1.33.0/LICENSE).

---

## Lịch sử cập nhật

- **25/11/2026 (P2):** thêm mục stub migration của `laravel/framework` v13.43.0 (sessions, cache, jobs), theo review toàn branch P2.

- **16/10/2026 (phiên 2):** tạo file này, ghi nhận nguồn
  `mattpocock/skills` 1.3.1 (commit `49dd158`) cho 3 skill
  (`tdd`, `diagnosing-bugs`, `code-review`) đã sao chép vào
  `.agents/skills/`.
