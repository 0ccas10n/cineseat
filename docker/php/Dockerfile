# Dockerfile cho service `app` — PHP 8.4 + Apache (mod_php), có pdo_mysql và Composer 2.
#
# Base: php:8.4.13-apache (Debian Trixie). Pin cứng tag — không dùng `latest`.
# Image chính thức: https://hub.docker.com/_/php/tags?name=8.4
#
# Thiết kế:
# - Cài extension pdo_mysql (PDO driver cho MySQL) — yêu cầu bắt buộc của dự án.
# - Tái sử dụng Composer 2 từ image chính thức composer:2.8.12 (pin cứng cả tag
#   lẫn digest) để copy binary, tránh tải về ngoài; tăng tính tái lập của build.
# - Apache DocumentRoot chuyển sang /var/www/html/public (xem 000-default.conf).
# - PHP chạy bằng mod_php (không dùng PHP-FPM); quyết định chốt trong HANDOFF.md
#   phiên 4: giữ Apache + mod_php theo docs/requirements.md mục 2 + AGENTS.md.
# - Không cài Xdebug/opcache gì thêm ở bước MVP này.
# - DocumentRoot mặc định của php:apache là /var/www/html; ta dùng 000-default.conf
#   ghi đè.

FROM php:8.4.13-apache

# Cài extension PDO MySQL + extension zip (Composer cần 1 trong 3 đường
# download dist: extension `zip`, lệnh `unzip` hoặc `git` để clone source).
# Thêm libssl-dev (build dep cho pdo_mysql), libzip-dev (build dep cho ext-zip),
# unzip và git để có 3 đường dự phòng độc lập.
#
# `default-mysql-client` — client SQL cho `bin/migrate.php`. Debian 13 (trixie)
# KHÔNG có gói `mysql-client` của Oracle; `default-mysql-client` (1.1.1) là
# metapackage trỏ tới **MariaDB client**. Executable `/usr/bin/mysql` là symlink
# → `/usr/bin/mariadb` (gói `mariadb-client-compat` 11.8.6-0+deb13u1),
# `mysql --version` = "mysql from 11.8.6-MariaDB, client 15.2 for
# debian-linux-gnu (x86_64) using EditLine wrapper".
# Nói rõ để không ai gọi nhầm đây là Oracle MySQL client: nó nói chung với
# MySQL/MariaDB server qua giao thức client-server, đủ cho chạy file SQL và
# hiểu directive `DELIMITER` (điều PDO::exec() không hiểu).
RUN apt-get update \
    && apt-get install -y --no-install-recommends \
        libssl-dev \
        libzip-dev \
        unzip \
        git \
        default-mysql-client \
    && docker-php-ext-install pdo_mysql zip \
    && apt-get clean \
    && rm -rf /var/lib/apt/lists/*

# Copy Composer 2 từ image chính thức. Pin cả tag (2.8.12, đã xác minh tồn tại
# trên Docker Hub) lẫn digest manifest index. Hai cách pin là dư thừa nhưng
# giúp tăng tính tái lập: nếu tag bị di chuyển/đổi tên, build vẫn từ chối nếu
# digest khác (và ngược lại).
# - Tag:        composer:2.8.12  (Docker Hub API: tag_status=active,
#                                last_pushed 2025-10-27, last_pulled 2026-10-16)
# - Digest:     sha256:5248900ab8b5f7f880c2d62180e40960cd87f60149ec9a1abfd62ac72a02577c
#                (manifest index multi-arch; khớp với digest đã pull ở phiên 3)
COPY --from=composer:2.8.12@sha256:5248900ab8b5f7f880c2d62180e40960cd87f60149ec9a1abfd62ac72a02577c /usr/bin/composer /usr/bin/composer

# Đặt DocumentRoot cho Apache virtual host mặc định.
# 000-default.conf được copy từ docker/apache/.
COPY docker/apache/000-default.conf /etc/apache2/sites-available/000-default.conf

# Bật mod_rewrite (cần cho URL rewrite sau này) và mod_headers.
RUN a2enmod rewrite headers

# Đặt working directory cho Composer/PHP CLI.
WORKDIR /var/www/html

# Khai báo cổng Apache (informational — docker-compose publish cổng thật).
EXPOSE 80
