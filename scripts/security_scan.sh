#!/bin/sh
# scripts/security_scan.sh — ca O03 (M8b): composer audit, quét secret (Gitleaks), quét image (Grype).
#
#   sh scripts/security_scan.sh <thư mục kết quả NGOÀI repo>          # chạy trên host, từ gốc repo (Git Bash/POSIX)
#
# Image phải có sẵn trên máy (tải là bước riêng, cần duyệt). Không gắn Docker socket: image được quét qua file
# `docker save`. Mã nguồn và image chỉ được quét trong container `--network none`; hai bước cần mạng (composer
# audit, cập nhật CSDL Grype) không thấy gì ngoài composer.json/composer.lock và volume CSDL.
# Gitleaks luôn chạy `--redact`: báo cáo có file, dòng, commit, không có giá trị secret.
#
# Mã thoát: 0 mọi bước chạy được và không có finding secret/advisory; 1 có finding; 2 một bước không chạy được.
# Grype chỉ liệt kê (không làm mã thoát khác 0): phân loại theo runbook của plan M8b.

set -u

# Gitleaks 8.30.1 và Grype 0.122.1, ghim theo digest.
GITLEAKS_IMAGE=${GITLEAKS_IMAGE:-ghcr.io/gitleaks/gitleaks@sha256:c00b6bd0aeb3071cbcb79009cb16a60dd9e0a7c60e2be9ab65d25e6bc8abbb7f}
GRYPE_IMAGE=${GRYPE_IMAGE:-anchore/grype@sha256:661583704a253c0448ed63998b5ea2cd9d5a76ee71eedc4aed439b8ce3e93a1c}
GRYPE_DB_VOLUME=${GRYPE_DB_VOLUME:-cbm8b_grype_db}
SCAN_IMAGES=${SCAN_IMAGES:-"cinema_booking_app:dev mysql:8.4.13 axllent/mailpit@sha256:1c0beb8db617aa61841cfcbb166529a6c246f606059038e3b0bf08d609fbfb3d"}
export MSYS_NO_PATHCONV=1

die() {
    echo "[scan] $1" >&2
    exit 2
}

[ -f compose.yaml ] && [ -d .git ] || die "Chạy từ thư mục gốc của repo."
[ $# -eq 1 ] || die "Cần đúng một tham số: thư mục kết quả ngoài repo."
mkdir -p "$1" || die "Không tạo được thư mục kết quả."
OUT=$(cd "$1" && pwd) || die "Không vào được thư mục kết quả."
REPO=$(pwd)
case "$OUT/" in
    "$REPO"/*) die "Thư mục kết quả phải nằm ngoài repo." ;;
esac
# Docker trên Windows cần đường dẫn kiểu Windows cho bind mount.
host_path() {
    if command -v cygpath >/dev/null 2>&1; then cygpath -w "$1"; else printf '%s' "$1"; fi
}
for image in "$GITLEAKS_IMAGE" "$GRYPE_IMAGE" cinema_booking_app:dev; do
    docker image inspect "$image" >/dev/null 2>&1 || echo "[scan] thiếu image: $image" >&2
done

findings=0
broken=0
# $1 = tên bước, $2 = mã thoát, $3 = mã mang nghĩa "có finding"; mọi mã khác 0 còn lại là bước không chạy được.
record() {
    case "$2" in
        0) echo "[scan] $1: sạch" ;;
        "$3") echo "[scan] $1: CÓ FINDING"; findings=1 ;;
        *) echo "[scan] $1: KHÔNG CHẠY ĐƯỢC (exit $2)"; broken=1 ;;
    esac
}

echo "[scan] 1/3 composer audit"
docker run --rm --pull never \
    -v "$(host_path "$REPO/composer.json"):/work/composer.json:ro" \
    -v "$(host_path "$REPO/composer.lock"):/work/composer.lock:ro" \
    -w /work cinema_booking_app:dev composer audit --locked --no-interaction --format=plain \
    >"$OUT/composer-audit.txt" 2>&1
status=$?
# Mã của `composer audit` là cờ bit (1 advisory, 2 package bị bỏ), nhưng lỗi mạng hay lỗi chạy cũng có thể trả 1:
# chỉ coi là finding khi output thật sự liệt kê.
if [ "$status" -ne 0 ]; then
    if grep -qE 'Found [0-9]+ (security vulnerability|abandoned)' "$OUT/composer-audit.txt"; then
        status=1
    else
        status=2
    fi
fi
record "composer audit" "$status" 1

echo "[scan] 2/3 gitleaks"
work=$(mktemp -d "$OUT/work.XXXXXX") || die "Không tạo được thư mục tạm."
# Bản xuất mã nguồn không được nằm lại, kể cả khi lỗi hoặc bị ngắt.
trap 'rm -rf "$work"' EXIT
trap 'exit 2' INT TERM
mkdir "$work/tree" || die "Không tạo được bản xuất mã nguồn."

# File đang theo dõi và file mới chưa bị ignore, trừ file đã xóa và mọi file env (không đọc, không chép).
git ls-files -z -co --exclude-standard >"$work/all" || die "git ls-files lỗi."
git ls-files -z -d >"$work/deleted" || die "git ls-files -d lỗi."
env_files=$(tr '\0' '\n' <"$work/all" | grep -E '(^|/)\.env(\.|$)' | grep -vE '(^|/)\.env\.example$')
if [ -n "$env_files" ]; then
    echo "[scan] Git thấy file env chưa bị ignore (không chép): $env_files"
    findings=1
fi
awk 'BEGIN { RS = "\0"; ORS = "\0" }
     FILENAME == ARGV[1] { gone[$0] = 1; next }
     $0 in gone { next }
     /(^|\/)\.env(\.|$)/ && !/(^|\/)\.env\.example$/ { next }
     { print }' "$work/deleted" "$work/all" >"$work/list" || die "Lọc danh sách file lỗi."
[ -s "$work/list" ] || die "Danh sách file rỗng."
tar --null -T "$work/list" -cf "$work/source.tar" || die "Đóng gói mã nguồn lỗi (file không đọc được?)."
tar -xf "$work/source.tar" -C "$work/tree" || die "Giải mã nguồn lỗi."

# Golden vector chứa khóa mẫu đã kiểm là không phải secret. Chỉ bỏ khỏi bản quét khi nội dung đúng y bản đã kiểm;
# sửa một byte là file được quét lại.
while read -r digest path; do
    if [ -f "$work/tree/$path" ] && [ "$(sha256sum "$work/tree/$path" | cut -d' ' -f1)" = "$digest" ]; then
        rm -f "$work/tree/$path"
    fi
done <<'VERIFIED'
f8abedb4363f5591b939fbbc301a0dded1a248fa2efd5a5d01c70ffa6f07f5d5 tests/Support/Fixtures/payos/golden-vectors.json
be3f64dc58d6b964ae2ce73abaa006f86682f4d7768a736dbc475f19780fbdeb tests/Support/Fixtures/vnpay/golden-vectors.json
VERIFIED

# `.gitleaksignore` chỉ có fingerprint gắn commit, nên chỉ tác dụng khi quét lịch sử.
cp .gitleaksignore "$work/gitleaksignore" 2>/dev/null || : >"$work/gitleaksignore"
# $1 = thư mục làm việc, $2 = tên bước. Exit 42 = có finding; mã khác 0 hoặc dòng ERR trong log = không chạy được.
gitleaks() {
    workdir=$1
    name=$2
    shift 2
    docker run --rm --pull never --network none \
        -v "$(host_path "$REPO/.git"):/repo/.git:ro" \
        -v "$(host_path "$work"):/work:ro" \
        -v "$(host_path "$OUT"):/out" \
        -w "$workdir" \
        "$GITLEAKS_IMAGE" "$@" --gitleaks-ignore-path /work/gitleaksignore \
        --redact --no-banner --no-color --report-format json --report-path "/out/$name.json" --exit-code 42 \
        >"$OUT/$name.log" 2>&1
    status=$?
    grep -qE ' ERR ' "$OUT/$name.log" && status=2
    record "$name" "$status" 42
}
# `--diff-merges=separate`: nội dung chỉ xuất hiện lúc giải quyết xung đột merge cũng được quét.
gitleaks /repo gitleaks-history git /repo "--log-opts=--all --diff-merges=separate"
# Quét `.` từ thư mục bản xuất để đường dẫn trong báo cáo là tương đối.
gitleaks /work/tree gitleaks-tree dir .

echo "[scan] 3/3 grype"
grype() {
    docker run --rm --pull never -v "$GRYPE_DB_VOLUME:/db" -e GRYPE_DB_CACHE_DIR=/db -e GRYPE_CHECK_FOR_APP_UPDATE=false "$@"
}
# GRYPE_DB_ARCHIVE=<file .tar.zst đã tải và đối chiếu checksum>: nạp offline, dùng khi `db update` trong container
# quá chậm. Danh sách và checksum: https://grype.anchore.io/databases/v6/latest.json
if [ -n "${GRYPE_DB_ARCHIVE:-}" ]; then
    grype --network none -v "$(host_path "$GRYPE_DB_ARCHIVE"):/in/db.tar.zst:ro" \
        "$GRYPE_IMAGE" db import /in/db.tar.zst >"$OUT/grype-db.log" 2>&1
else
    grype "$GRYPE_IMAGE" db update >"$OUT/grype-db.log" 2>&1
fi || { echo "[scan] cập nhật CSDL Grype lỗi"; broken=1; }
mkdir -p "$OUT/images"
for image in $SCAN_IMAGES; do
    name=$(printf '%s' "${image%%[:@]*}" | tr '/' '_')
    if docker save -o "$(host_path "$OUT/images/$name.tar")" "$image" 2>"$OUT/grype-$name.log"; then
        grype --network none -e GRYPE_DB_AUTO_UPDATE=false \
            -v "$(host_path "$OUT"):/out" \
            "$GRYPE_IMAGE" "docker-archive:/out/images/$name.tar" -o "json=/out/grype-$name.json" -q \
            >>"$OUT/grype-$name.log" 2>&1
        status=$?
    else
        status=2
    fi
    if [ "$status" -eq 0 ]; then
        echo "[scan] grype $image: xong"
    else
        echo "[scan] grype $image: KHÔNG CHẠY ĐƯỢC (exit $status)"
        broken=1
    fi
    rm -f "$OUT/images/$name.tar"
done

[ "$broken" -eq 0 ] || exit 2
exit "$findings"
