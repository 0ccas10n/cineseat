#!/bin/sh
# scripts/verify_run.sh — chạy trọn vòng kiểm chứng trên môi trường verify
# (MySQL MỚI, cô lập) theo đúng thứ tự prepare → migrate → seed → test.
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
# chạy nhầm trong container của stack dev, `migrate up` + `seed` sẽ ghi vào DB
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
# Config cache hoặc file dotenv khiến Artisan dùng kết nối khác với PDO đã kiểm tra. Hỏi chính Laravel
# (APP_CONFIG_CACHE, thư mục .laravel/, biến thể dotenv theo env) thay vì liệt kê từng đường dẫn.
# Chỉ dựng app, không bootstrap và không kết nối DB.
if ! laravel_overrides=$(php <<'PHP'
<?php
declare(strict_types=1);
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$found = [];
// Cùng điều kiện file_exists() mà LoadConfiguration dùng trước khi require cache.
if (file_exists($app->getCachedConfigPath())) {
    $found[] = $app->getCachedConfigPath();
}
$envFile = $app->environmentFilePath();
$candidates = array_merge([$envFile], glob($envFile . '.*') ?: []);
// LoadEnvironmentVariables nối nguyên APP_ENV (có thể chứa '/') vào tên dotenv.
$appEnv = \Illuminate\Support\Env::get('APP_ENV');
if (is_string($appEnv) && $appEnv !== '') {
    $candidates[] = $envFile . '.' . $appEnv;
}
foreach (array_unique($candidates) as $file) {
    if (file_exists($file)) {
        $found[] = $file;
    }
}
echo implode(' ', $found);
PHP
); then
    fail "Cannot inspect Laravel config cache and dotenv paths."
fi
[ -z "$laravel_overrides" ] \
    || fail "Laravel config cache or dotenv file is forbidden (P1 F3, Q-P1-3): $laravel_overrides. Run 'php artisan config:clear' and remove the file, then retry."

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

# --- 3. Xác nhận identity trên đúng connection của migrate/seed (chỉ đọc) ---
if ! identity=$(php <<'PHP'
<?php

declare(strict_types=1);

require 'vendor/autoload.php';

try {
    $config = require 'config/cinema/database.php';
    $database = new \App\Core\Database($config);
    $identity = $database->pdo()->query(
        'SELECT DATABASE() AS database_name,
                CURRENT_USER() AS `current_user`,
                VERSION() AS version,
                @@server_uuid AS server_uuid'
    )->fetch(PDO::FETCH_ASSOC);

    if (!is_array($identity)) {
        exit(3);
    }

    foreach (['database_name', 'current_user', 'version', 'server_uuid'] as $field) {
        if (!isset($identity[$field]) || !is_string($identity[$field])) {
            exit(3);
        }
    }

    echo implode('|', [
        $identity['database_name'],
        $identity['current_user'],
        $identity['version'],
        $identity['server_uuid'],
    ]);
} catch (Throwable $exception) {
    exit(3);
}
PHP
); then
    echo "[verify] REFUSED: database identity connection/query failed." >&2
    exit 3
fi

previous_ifs=$IFS
IFS='|'
read -r actual_database actual_user actual_version actual_server_uuid <<EOF
$identity
EOF
IFS=$previous_ifs

[ "$actual_database" = "cinema_booking_test" ] \
    || fail "Connected database identity does not match cinema_booking_test."
[ "$actual_user" = "cinema_app@%" ] \
    || fail "Authenticated database account does not match cinema_app@%."
[ "$actual_version" = "8.4.11" ] \
    || fail "Database server version does not match 8.4.11."
[ "$actual_server_uuid" = "$CINEMA_VERIFY_SERVER_UUID" ] \
    || fail "Database server UUID does not match CINEMA_VERIFY_SERVER_UUID."

echo "[verify] ok: database identity matched explicit verify target"

# --- 4. Trạng thái schema (chỉ đọc) ---------------------------------
echo "[verify] === migrate status ==="
php bin/migrate.php status

# --- 5. Migrate up ----------------------------------------------------
echo "[verify] === migrate up ==="
php bin/migrate.php up

# Đánh dấu DB do bin/migrate.php tạo trước, nếu không guard sẽ từ chối artisan migrate.
php artisan cinema:baseline-mark --no-interaction
php artisan migrate --no-interaction

# --- 6. Seed ----------------------------------------------------------
echo "[verify] === seed ==="
php bin/seed.php seed

# --- 7. Test ----------------------------------------------------------
echo "[verify] === phpunit ==="
if [ "$#" -gt 0 ]; then
    vendor/bin/phpunit --display-skipped "$@"
else
    vendor/bin/phpunit --display-skipped
fi

echo "[verify] done."
