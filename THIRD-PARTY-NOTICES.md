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

## anthropics/skills — `frontend-design`

- **Nội dung sao chép:** thư mục `skills/frontend-design/` (`SKILL.md`, `LICENSE.txt`), không sửa, tại `.agents/skills/frontend-design/`.
- **Nguồn:** https://github.com/anthropics/skills, commit `e4bb5d960d87126ff3b3a8af1a104b7db67560ba` (2026-11-16).
- **Bản quyền:** Anthropic (chủ repo); `LICENSE.txt` gốc không ghi dòng bản quyền riêng.
- **Giấy phép:** Apache License 2.0; văn bản đầy đủ đi kèm tại `.agents/skills/frontend-design/LICENSE.txt`.

## pbakaus/impeccable — skill `impeccable`

- **Nội dung sao chép:** `SKILL.md`, `agents/`, `reference/` của thư mục `.agents/skills/impeccable/` (57 file, không sửa), tại `.agents/skills/impeccable/`. Không sao chép `scripts/`.
- **Nguồn:** https://github.com/pbakaus/impeccable, commit `89dd7ea1627fa5a68fc528212293fa9e46ee8972` (2026-11-28), skill version 4.12.0.
- **Bản quyền:** Copyright 2025 Paul Bakaus (theo `LICENSE` gốc).
- **Giấy phép:** Apache License 2.0; `LICENSE` và `NOTICE.md` gốc lưu nguyên văn tại `.agents/skills/_licenses/impeccable/`. Theo `NOTICE.md`, `reference/ios.md` và `reference/android.md` được chắt lọc từ https://github.com/ehmo/platform-design-skills (MIT, tác giả ehmo).

## vercel-labs/skills — skill `find-skills`

- **Nội dung sao chép:** `skills/find-skills/SKILL.md` (1 file, không sửa), tại `.agents/skills/find-skills/`.
- **Nguồn:** https://github.com/vercel-labs/skills, commit `e7fd0e9e52f029fe87729d8185cb8caf7049f678` (2026-11-27).
- **Bản quyền:** Copyright (c) 2026 Vercel, Inc.
- **Giấy phép:** MIT; `LICENSE` gốc lưu nguyên văn tại `.agents/skills/_licenses/vercel-skills/LICENSE`.

## Composer dependencies (runtime)

Composer cài các thư viện dưới đây vào `vendor/`. Workspace không phân phối mã nguồn của các thư viện này. Bảng lấy từ `composer.lock` (76 gói runtime, không gồm gói dev); mỗi gói kèm file giấy phép trong thư mục của nó. Gói ghi "hoặc" cho chọn một trong các giấy phép.

| Gói | Phiên bản | Giấy phép |
|---|---|---|
| [`brick/math`](https://github.com/brick/math) | `1.0.0` | MIT |
| [`carbonphp/carbon-doctrine-types`](https://github.com/CarbonPHP/carbon-doctrine-types) | `3.2.1` | MIT |
| [`chillerlan/php-qrcode`](https://github.com/chillerlan/php-qrcode) | `6.0.1` | MIT và Apache-2.0 |
| [`chillerlan/php-settings-container`](https://github.com/chillerlan/php-settings-container) | `3.3.0` | MIT |
| [`dflydev/dot-access-data`](https://github.com/dflydev/dflydev-dot-access-data) | `v3.0.3` | MIT |
| [`doctrine/inflector`](https://github.com/doctrine/inflector) | `2.1.1` | MIT |
| [`doctrine/lexer`](https://github.com/doctrine/lexer) | `3.0.3` | MIT |
| [`dragonmantank/cron-expression`](https://github.com/dragonmantank/cron-expression) | `v3.6.1` | MIT |
| [`egulias/email-validator`](https://github.com/egulias/EmailValidator) | `4.0.4` | MIT |
| [`fruitcake/php-cors`](https://github.com/fruitcake/php-cors) | `v1.4.0` | MIT |
| [`graham-campbell/result-type`](https://github.com/GrahamCampbell/Result-Type) | `v1.2.0` | MIT |
| [`guzzlehttp/guzzle`](https://github.com/guzzle/guzzle) | `8.6.0` | MIT |
| [`guzzlehttp/promises`](https://github.com/guzzle/promises) | `3.2.0` | MIT |
| [`guzzlehttp/psr7`](https://github.com/guzzle/psr7) | `3.6.0` | MIT |
| [`guzzlehttp/uri-template`](https://github.com/guzzle/uri-template) | `v2.0.1` | MIT |
| [`laravel/framework`](https://github.com/laravel/framework) | `v13.43.0` | MIT |
| [`laravel/prompts`](https://github.com/laravel/prompts) | `v0.3.27` | MIT |
| [`laravel/serializable-closure`](https://github.com/laravel/serializable-closure) | `v2.2.0` | MIT |
| [`league/commonmark`](https://github.com/thephpleague/commonmark) | `2.10.7` | BSD-3-Clause |
| [`league/config`](https://github.com/thephpleague/config) | `v1.2.0` | BSD-3-Clause |
| [`league/flysystem`](https://github.com/thephpleague/flysystem) | `3.36.0` | MIT |
| [`league/flysystem-local`](https://github.com/thephpleague/flysystem-local) | `3.35.3` | MIT |
| [`league/mime-type-detection`](https://github.com/thephpleague/mime-type-detection) | `1.17.0` | MIT |
| [`league/uri`](https://github.com/thephpleague/uri) | `7.10.0` | MIT |
| [`league/uri-interfaces`](https://github.com/thephpleague/uri-interfaces) | `7.10.0` | MIT |
| [`monolog/monolog`](https://github.com/Seldaek/monolog) | `3.13.0` | MIT |
| [`nesbot/carbon`](https://github.com/CarbonPHP/carbon) | `3.15.1` | MIT |
| [`nette/schema`](https://github.com/nette/schema) | `v1.4.0` | BSD-3-Clause hoặc GPL-2.0-only hoặc GPL-3.0-only |
| [`nette/utils`](https://github.com/nette/utils) | `v4.1.6` | BSD-3-Clause hoặc GPL-2.0-only hoặc GPL-3.0-only |
| [`nunomaduro/termwind`](https://github.com/nunomaduro/termwind) | `v2.4.1` | MIT |
| [`phpoption/phpoption`](https://github.com/schmittjoh/php-option) | `1.10.0` | Apache-2.0 |
| [`psr/clock`](https://github.com/php-fig/clock) | `1.0.0` | MIT |
| [`psr/container`](https://github.com/php-fig/container) | `2.0.2` | MIT |
| [`psr/event-dispatcher`](https://github.com/php-fig/event-dispatcher) | `1.0.0` | MIT |
| [`psr/http-client`](https://github.com/php-fig/http-client) | `1.0.3` | MIT |
| [`psr/http-factory`](https://github.com/php-fig/http-factory) | `1.1.0` | MIT |
| [`psr/http-message`](https://github.com/php-fig/http-message) | `2.0` | MIT |
| [`psr/log`](https://github.com/php-fig/log) | `3.0.2` | MIT |
| [`psr/simple-cache`](https://github.com/php-fig/simple-cache) | `3.0.0` | MIT |
| [`ramsey/collection`](https://github.com/ramsey/collection) | `2.1.1` | MIT |
| [`ramsey/uuid`](https://github.com/ramsey/uuid) | `4.10.0` | MIT |
| [`symfony/clock`](https://github.com/symfony/clock) | `v8.1.9` | MIT |
| [`symfony/console`](https://github.com/symfony/console) | `v8.1.11` | MIT |
| [`symfony/css-selector`](https://github.com/symfony/css-selector) | `v8.1.10` | MIT |
| [`symfony/deprecation-contracts`](https://github.com/symfony/deprecation-contracts) | `v3.8.1` | MIT |
| [`symfony/error-handler`](https://github.com/symfony/error-handler) | `v8.1.10` | MIT |
| [`symfony/event-dispatcher`](https://github.com/symfony/event-dispatcher) | `v8.1.5` | MIT |
| [`symfony/event-dispatcher-contracts`](https://github.com/symfony/event-dispatcher-contracts) | `v3.8.1` | MIT |
| [`symfony/finder`](https://github.com/symfony/finder) | `v8.1.11` | MIT |
| [`symfony/http-foundation`](https://github.com/symfony/http-foundation) | `v8.1.13` | MIT |
| [`symfony/http-kernel`](https://github.com/symfony/http-kernel) | `v8.1.13` | MIT |
| [`symfony/mailer`](https://github.com/symfony/mailer) | `v7.4.24` | MIT |
| [`symfony/mime`](https://github.com/symfony/mime) | `v8.1.10` | MIT |
| [`symfony/polyfill-ctype`](https://github.com/symfony/polyfill-ctype) | `v1.37.0` | MIT |
| [`symfony/polyfill-intl-grapheme`](https://github.com/symfony/polyfill-intl-grapheme) | `v1.43.3` | MIT |
| [`symfony/polyfill-intl-idn`](https://github.com/symfony/polyfill-intl-idn) | `v1.43.0` | MIT |
| [`symfony/polyfill-intl-normalizer`](https://github.com/symfony/polyfill-intl-normalizer) | `v1.43.0` | MIT |
| [`symfony/polyfill-mbstring`](https://github.com/symfony/polyfill-mbstring) | `v1.43.3` | MIT |
| [`symfony/polyfill-php80`](https://github.com/symfony/polyfill-php80) | `v1.43.0` | MIT |
| [`symfony/polyfill-php82`](https://github.com/symfony/polyfill-php82) | `v1.43.0` | MIT |
| [`symfony/polyfill-php84`](https://github.com/symfony/polyfill-php84) | `v1.43.0` | MIT |
| [`symfony/polyfill-php85`](https://github.com/symfony/polyfill-php85) | `v1.44.0` | MIT |
| [`symfony/polyfill-php86`](https://github.com/symfony/polyfill-php86) | `v1.43.0` | MIT |
| [`symfony/polyfill-time`](https://github.com/symfony/polyfill-time) | `v1.42.0` | MIT |
| [`symfony/polyfill-uuid`](https://github.com/symfony/polyfill-uuid) | `v1.43.0` | MIT |
| [`symfony/process`](https://github.com/symfony/process) | `v8.1.10` | MIT |
| [`symfony/routing`](https://github.com/symfony/routing) | `v8.1.12` | MIT |
| [`symfony/service-contracts`](https://github.com/symfony/service-contracts) | `v3.8.1` | MIT |
| [`symfony/string`](https://github.com/symfony/string) | `v8.1.10` | MIT |
| [`symfony/translation`](https://github.com/symfony/translation) | `v8.1.11` | MIT |
| [`symfony/translation-contracts`](https://github.com/symfony/translation-contracts) | `v3.8.1` | MIT |
| [`symfony/uid`](https://github.com/symfony/uid) | `v8.1.9` | MIT |
| [`symfony/var-dumper`](https://github.com/symfony/var-dumper) | `v8.1.10` | MIT |
| [`tijsverkoyen/css-to-inline-styles`](https://github.com/tijsverkoyen/CssToInlineStyles) | `v2.4.0` | BSD-3-Clause |
| [`vlucas/phpdotenv`](https://github.com/phpdotenv/phpdotenv) | `v5.8.1` | BSD-3-Clause |
| [`voku/portable-ascii`](https://github.com/voku/portable-ascii) | `2.1.1` | MIT |

`chillerlan/php-qrcode` ghi nhận mã chuyển từ ZXing và Ashot Khanamiryan trong [NOTICE của bản 6.0.1](https://github.com/chillerlan/php-qrcode/blob/6.0.1/NOTICE), đi kèm `LICENSE-MIT` và `LICENSE-ASL-2.0` của gói.

## laravel/framework — stub migration

- **Nội dung sao chép:** ba migration bảng framework trong `database/migrations/`, chép từ stub của `laravel/framework` `v13.43.0` đã cài trong `vendor/` (P2 Task 2).
  - `2026_11_24_000001_create_sessions_table.php`: từ `src/Illuminate/Session/Console/stubs/database.stub`.
  - `2026_11_24_000002_create_cache_table.php`: từ `src/Illuminate/Cache/Console/stubs/cache.stub`.
  - `2026_11_24_000003_create_jobs_table.php`: gộp `jobs.stub`, `batches.stub` và `failed_jobs.stub` trong `src/Illuminate/Queue/Console/stubs/`.
- **Nguồn:** https://github.com/laravel/framework
- **Bản quyền:** Copyright (c) Taylor Otwell.
- **Giấy phép:** MIT. Văn bản đầy đủ nằm ở `vendor/laravel/framework/LICENSE.md`; điều khoản giống văn bản MIT ở mục `mattpocock/skills`, chỉ khác dòng bản quyền.

## TMDB — logo và dữ liệu phim

- **Nội dung sao chép:** một file logo "Primary short (blue)", không sửa, tại `public/assets/img/tmdb/tmdb-primary-short-blue.svg`.
- **Nguồn:** https://www.themoviedb.org/about/logos-attribution, file `https://www.themoviedb.org/assets/v4/logos/v2/blue_square_1-5bdc75aaebeb75dc7ae79426ddd9be3b2be1e342510f8202baf6bffa71d7f5c4.svg`.
- **Tải ngày:** 01/12/2026; 2232 byte; SHA-256 `5bdc75aaebeb75dc7ae79426ddd9be3b2be1e342510f8202baf6bffa71d7f5c4`.
- **Quyền sở hữu:** logo và nhãn hiệu thuộc TMDB; không phải mã nguồn mở. Dùng theo [Điều khoản API](https://www.themoviedb.org/api-terms-of-use) và [FAQ](https://developer.themoviedb.org/docs/faq): chỉ để ghi nguồn, không đổi màu, tỉ lệ hay hướng, kém nổi bật hơn nhãn của ứng dụng.
- **Dữ liệu và ảnh phim** nhập qua API TMDB (ảnh hotlink, không tải về) cũng theo Điều khoản trên: chỉ phi thương mại, không giữ quá 6 tháng, ghi công ở trang `/about`.

## Docker image

Image chỉ được kéo về khi dựng stack; repo không phân phối nội dung của chúng.

- [`php:8.4.28-apache`](https://hub.docker.com/_/php) (nền của image `app`): PHP theo [PHP License 3.01](https://www.php.net/license/3_01.txt), Apache HTTP Server theo Apache-2.0, cùng các gói Debian với giấy phép riêng của từng gói.
- [`composer:2.10.3`](https://hub.docker.com/_/composer): chỉ chép binary `composer` vào image `app`; [MIT](https://github.com/composer/composer/blob/2.10.3/LICENSE).
- [`mysql:8.4.13`](https://hub.docker.com/_/mysql): MySQL Community Server, GPL-2.0.
- [`axllent/mailpit:v1.34.1`](https://github.com/axllent/mailpit/releases/tag/v1.34.1), [MIT](https://github.com/axllent/mailpit/blob/v1.34.1/LICENSE).

## Tài nguyên tải từ CDN khi chạy

Trình duyệt tải trực tiếp từ CDN; repo không chứa các file này.

- [Bootstrap 5.3.3](https://github.com/twbs/bootstrap/blob/v5.3.3/LICENSE) (CSS và JS bundle, qua jsDelivr): MIT.
- [Bootstrap Icons 1.11.3](https://github.com/twbs/icons/blob/v1.11.3/LICENSE) (CSS và font, qua jsDelivr): MIT.
- Google Fonts `Be Vietnam Pro` và `Barlow Condensed`: [SIL Open Font License 1.1](https://openfontlicense.org/).

---

## Lịch sử cập nhật

- **02/12/2026 (M9):** cập nhật phiên bản `symfony/*` sau nâng cấp bảo mật, thêm image php, composer, mysql và Mailpit v1.34.1, thêm tài nguyên CDN.

- **01/12/2026 (M6):** thêm logo TMDB và điều kiện dùng dữ liệu TMDB.

- **30/11/2026:** thêm `vercel-labs/skills` (skill `find-skills`), MIT.

- **29/11/2026:** thêm `anthropics/skills` (`frontend-design`) và `pbakaus/impeccable` (skill `impeccable`), Apache-2.0.

- **29/11/2026 (P11):** sinh lại bảng Composer runtime từ `composer.lock` (thêm `laravel/framework` và dependency đi kèm).

- **25/11/2026 (P2):** thêm mục stub migration của `laravel/framework` v13.43.0 (sessions, cache, jobs), theo review toàn branch P2.

- **16/10/2026 (phiên 2):** tạo file này, ghi nhận nguồn
  `mattpocock/skills` 1.3.1 (commit `49dd158`) cho 3 skill
  (`tdd`, `diagnosing-bugs`, `code-review`) đã sao chép vào
  `.agents/skills/`.
