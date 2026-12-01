#!/bin/sh
# scripts/verify_run.sh — chạy trọn vòng kiểm chứng trên môi trường verify
# (MySQL MỚI, cô lập) theo đúng thứ tự kiểm đích → migrate → seed → test.
#
# DÙNG TRONG container `app` của compose.verify.yaml:
#
#   docker compose -f compose.verify.yaml -p <project> up -d --build
#   docker compose -f compose.verify.yaml -p <project> exec -T app sh scripts/verify_run.sh
#   docker compose -f compose.verify.yaml -p <project> exec -T app sh scripts/verify_run.sh --filter Pricing
#
# TỪ CHỐI CHẠY NGOÀI MÔI TRƯỜNG VERIFY
# -------------------------------------
# `CINEMA_DB_HOST=db` KHÔNG phải bằng chứng cô lập: stack dev (`compose.yaml`)
# cũng tên service là `db` và cũng nhận `CINEMA_DB_PASSWORD` từ `.env`. Nếu
# chạy nhầm trong container của stack dev, migrate và seed sẽ ghi vào DB
# `cinema_booking` thật. Vì vậy script TỪ CHỐI chạy trước MỌI lệnh DB trừ khi
# cả hai điều kiện sau đúng:
#   1. `CINEMA_VERIFY_STACK=1` — chỉ compose.verify.yaml đặt cờ này.
#   2. `CINEMA_APP_ENV` = `test` hoặc `dev` (được guardrail seed/migrate chấp nhận).
# Thêm: `CINEMA_DB_NAME` phải là `cinema_booking_test` — tên DB mà test chốt sẵn.
#
# MẬT KHẨU
# --------
# Container `app` đã có sẵn `CINEMA_DB_PASSWORD` từ compose. `.env` trong repo là
# nguồn DUY NHẤT khi chạy ngoài compose. Cách đọc: grep ĐÚNG MỘT dòng, KHÔNG
# `source`/`.` toàn bộ file — `.env` khai `CINEMA_DB_NAME=cinema_booking` và
# `CINEMA_APP_ENV=development`, nên `source .env` sẽ ghi đè env verify và làm
# seed exit 4 (CINEMA_APP_ENV sai) hoặc exit 3 (Refusing to seed against
# forbidden database). Giá trị KHÔNG bọc dấu nháy, không có khoảng trắng, không
# có ký tự `#`/newline (kiểm tra bằng `verify_password_is_sane`) nên `cut -d= -f2-`
# giữ nguyên mật khẩu, kể cả khi có ký tự đặc biệt kiểu `-`, `@`, `_`.
#
# AN TOÀN
#   - KHÔNG in giá trị mật khẩu ra stdout/stderr (chỉ in độ dài).
#   - KHÔNG sửa `.env`, KHÔNG sửa stack dev.
#   - Dừng ngay khi 1 bước fail (exit code = exit code của bước đó).

set -e

cd /var/www/html

fail() {
    echo "[verify] REFUSED: $1" >&2
    exit 2
}

# --- 1. Từ chối cấu hình ngoài môi trường verify, TRƯỚC mọi lệnh DB --------
# Config cache, bootstrap thay thế hoặc dotenv có thể đổi cấu hình Artisan sau khi kiểm tra PDO.
# Lấy đường dẫn config cache (kể cả APP_CONFIG_CACHE) và dotenv từ chính Laravel.
# Chỉ dựng app, không bootstrap và không kết nối DB.
if ! laravel_overrides=$(php <<'PHP'
<?php
declare(strict_types=1);

use App\Support\LaravelOverrideProbe;

require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
echo implode(' ', LaravelOverrideProbe::forApplication($app));
PHP
); then
    fail "Cannot inspect Laravel config cache, alternate bootstrap and dotenv paths."
fi
[ -z "$laravel_overrides" ] \
    || fail "Laravel config cache, alternate bootstrap directory or dotenv override is forbidden (P1 F3, Q-P1-3): $laravel_overrides. Clear the reported override before retrying."

[ "${CINEMA_VERIFY_STACK:-}" = "1" ] \
    || fail "CINEMA_VERIFY_STACK is not 1. Run this inside the app container of
    compose.verify.yaml, NOT the dev stack (compose.yaml also uses host 'db')."

case "${CINEMA_APP_ENV:-}" in
    dev|test) ;;
    *) fail "CINEMA_APP_ENV must be 'dev' or 'test'; got '${CINEMA_APP_ENV:-<empty>}'." ;;
esac

[ "${CINEMA_DB_NAME:-}" = "cinema_booking_test" ] \
    || fail "CINEMA_DB_NAME must be 'cinema_booking_test'; got '${CINEMA_DB_NAME:-<empty>}'."

[ -n "${CINEMA_VERIFY_SERVER_UUID:-}" ] \
    || fail "CINEMA_VERIFY_SERVER_UUID must be explicitly set."

case "$CINEMA_VERIFY_SERVER_UUID" in
    *[!0-9a-f-]*)
        fail "CINEMA_VERIFY_SERVER_UUID must be a canonical lowercase UUID."
        ;;
esac

printf '%s\n' "$CINEMA_VERIFY_SERVER_UUID" \
    | grep -Eq '^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$' \
    || fail "CINEMA_VERIFY_SERVER_UUID must be a canonical lowercase UUID."

# --- 2. Lấy mật khẩu, KHÔNG source toàn bộ .env --------------------------
read_app_password() {
    # Ưu tiên env của container; không có thì đọc đúng 1 dòng từ .env.
    if [ -n "${CINEMA_DB_PASSWORD:-}" ]; then
        return 0
    fi

    [ -f /var/www/html/.env ] \
        || fail "CINEMA_DB_PASSWORD unset and /var/www/html/.env not found."

    # `grep -m1` dừng ở dòng khớp đầu tiên; `cut -d= -f2-` giữ phần sau dấu
    # '=' kể cả khi mật khẩu có '='. KHÔNG dùng `.`/`source`: sẽ nạp cả
    # CINEMA_DB_NAME/CINEMA_APP_ENV của dev và phá guardrail ở bước 1.
    CINEMA_DB_PASSWORD=$(grep -m1 '^CINEMA_DB_PASSWORD=' /var/www/html/.env | cut -d= -f2-)

    [ -n "$CINEMA_DB_PASSWORD" ] || fail "CINEMA_DB_PASSWORD not found in .env"
}

# Chỉ nhận mật khẩu dạng "thuần" (không quote, không whitespace, không #).
# Nếu không thỏa thì KHÔNG âm thầm cắt bớt ⇒ báo lỗi thay vì dùng sai mật khẩu.
verify_password_is_sane() {
    case "$1" in
        *[\ \'\"#]*|*[![:print:]]*)
            fail "CINEMA_DB_PASSWORD trong .env chứa ký tự cần quote
    (khoảng trắng, dấu nháy hoặc #). KHÔNG đoán — hãy export
    CINEMA_DB_PASSWORD trực tiếp rồi chạy lại script này."
            ;;
    esac
}

read_app_password
verify_password_is_sane "$CINEMA_DB_PASSWORD"
export CINEMA_DB_PASSWORD

echo "[verify] ok: db=$CINEMA_DB_NAME host=$CINEMA_DB_HOST port=$CINEMA_DB_PORT app_env=$CINEMA_APP_ENV password_len=${#CINEMA_DB_PASSWORD}"

# --- 3. Xác nhận identity trên kết nối ghi của Laravel (chỉ đọc) ----------
# Cùng kết nối mà `artisan migrate` và `db:seed` sẽ ghi; override cấu hình đã bị chặn ở bước 1.
status=0
report=$(php <<'PHP'
<?php

declare(strict_types=1);

use App\Support\VerifyTarget;
use Illuminate\Contracts\Console\Kernel;

require 'vendor/autoload.php';

try {
    $app = require 'bootstrap/app.php';
    $app->make(Kernel::class)->bootstrap();
    $identity = $app['db']->connection()->getPdo()->query(VerifyTarget::QUERY)->fetch(PDO::FETCH_ASSOC);
    $reason = VerifyTarget::mismatch(
        is_array($identity) ? $identity : [],
        (string) getenv('CINEMA_VERIFY_SERVER_UUID')
    );
} catch (Throwable) {
    exit(3);
}

if ($reason !== null) {
    echo $reason;
    exit(2);
}

// Đúng đích: in danh tính để so với client `mysql` ở bước sau.
echo implode('|', [$identity['database_name'], $identity['account'], $identity['version'], $identity['server_uuid']]);
PHP
) || status=$?

case "$status" in
    0) ;;
    2) fail "$report" ;;
    *)
        echo "[verify] REFUSED: database identity connection/query failed." >&2
        exit 3
        ;;
esac

# `artisan migrate` nạp dump vào DB rỗng bằng client `mysql` ở tiến trình riêng, đọc thêm option file của
# client. Gọi cùng client với cùng host/port/user như Laravel: schema, tài khoản, phiên bản và UUID phải trùng
# với kết nối vừa kiểm.
# shortcut: không kiểm trên chính phiên nạp (lệnh do framework dựng), nâng cấp khi cho phép option file lạ.
client_identity=$(MYSQL_PWD="$CINEMA_DB_PASSWORD" mysql \
    --user="${CINEMA_DB_USER:-}" --host="${CINEMA_DB_HOST:-db}" --port="${CINEMA_DB_PORT:-3306}" --ssl=off \
    --batch --skip-column-names --database="$CINEMA_DB_NAME" \
    --execute='SELECT CONCAT_WS(0x7c, DATABASE(), CURRENT_USER(), VERSION(), @@server_uuid)') || {
    echo "[verify] REFUSED: mysql client identity query failed." >&2
    exit 3
}
[ "$client_identity" = "$report" ] \
    || fail "The mysql client reaches a different target than the verified connection."

echo "[verify] ok: database identity matched explicit verify target"

# --- 4. Migrate ------------------------------------------------------
echo "[verify] === migrate ==="
php artisan migrate --no-interaction

# --- 5. Seed ----------------------------------------------------------
echo "[verify] === seed ==="
php artisan db:seed --force --no-interaction

# --- 6. Test ----------------------------------------------------------
echo "[verify] === phpunit ==="
if [ "$#" -gt 0 ]; then
    vendor/bin/phpunit --display-skipped "$@"
else
    vendor/bin/phpunit --display-skipped
fi

echo "[verify] done."
