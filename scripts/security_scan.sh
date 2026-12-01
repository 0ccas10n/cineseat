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
SCAN_IMAGES=${SCAN_IMAGES:-"cinema_booking_app:dev mysql:8.4.11 axllent/mailpit@sha256:9b3a463be15354c0f0eba91697d80e3e0d8a5623ef0e627cacc836bc17fd5231"}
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
# $1 = tên bước, $2 = mã thoát; quy ước chung của composer audit và gitleaks: 1 = có finding.
record() {
    case "$2" in
        0) echo "[scan] $1: sạch" ;;
        1) echo "[scan] $1: CÓ FINDING"; findings=1 ;;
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
# Mã của `composer audit` là cờ bit: 1 có advisory, 2 có package bị bỏ.
case "$status" in 2 | 3) status=1 ;; esac
record "composer audit" "$status"

echo "[scan] 2/3 gitleaks"
rm -rf "$OUT/tree"
mkdir -p "$OUT/tree" || die "Không tạo được bản xuất mã nguồn."
# File đang theo dõi và file mới chưa bị ignore; file bị ignore như `.env` không được chép ra.
git ls-files -co --exclude-standard -z \
    | tar --null --ignore-failed-read -T - -cf - \
    | tar -xf - -C "$OUT/tree" || die "Xuất mã nguồn lỗi."
[ ! -e "$OUT/tree/.env" ] || die ".env lọt vào bản xuất: kiểm lại .gitignore."
# `.gitleaksignore` ghi fingerprint các finding đã kiểm là không phải secret.
ignore="$OUT/gitleaksignore"
cp .gitleaksignore "$ignore" 2>/dev/null || : >"$ignore"
gitleaks() {
    workdir=$1
    shift
    docker run --rm --pull never --network none \
        -v "$(host_path "$REPO/.git"):/repo/.git:ro" \
        -v "$(host_path "$OUT"):/out" \
        -w "$workdir" \
        "$GITLEAKS_IMAGE" "$@" --gitleaks-ignore-path /out/gitleaksignore \
        --redact --no-banner --report-format json --exit-code 1
}
gitleaks /repo git /repo --log-opts=--all --report-path /out/gitleaks-history.json >"$OUT/gitleaks-history.log" 2>&1
record "gitleaks lịch sử (mọi nhánh)" $?
# Quét `.` từ thư mục bản xuất để fingerprint dùng đường dẫn tương đối.
gitleaks /out/tree dir . --report-path /out/gitleaks-tree.json >"$OUT/gitleaks-tree.log" 2>&1
record "gitleaks file hiện tại" $?
rm -rf "$OUT/tree"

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
