# Dừng với mã 1 nếu cấu hình stack diễn tập không cô lập khỏi dev. Chạy từ gốc repo, TRƯỚC mọi lệnh đổi trạng thái
# (`up`, `run`, `stop`, `down -v`…). Chỉ in tên tài nguyên, không in giá trị biến môi trường.
#
#   pwsh -File scripts/drill/check.ps1 -EnvFile ..\cinema_booking_backups\drill.env
param([Parameter(Mandatory)][string]$EnvFile)

$ErrorActionPreference = 'Stop'
$problems = [System.Collections.Generic.List[string]]::new()

if (-not (Test-Path -LiteralPath $EnvFile -PathType Leaf)) { "REFUSED: không thấy file env $EnvFile"; exit 1 }
# Biến của shell thắng --env-file và `name:` trong compose.
Get-ChildItem Env: | Where-Object { $_.Name -match '^(CINEMA_|MYSQL_|COMPOSE_)|^APP_KEY$' } |
    ForEach-Object { $problems.Add("shell đang đặt biến $($_.Name)") }

# Không truyền -p: tên project phải đến từ `name:` của compose.drill.yaml.
$raw = docker compose --env-file $EnvFile -f compose.yaml -f compose.drill.yaml --profile dev config --format json
if ($LASTEXITCODE -ne 0) { 'REFUSED: docker compose config lỗi'; exit 1 }
$config = $raw | ConvertFrom-Json -AsHashtable

if ($config.name -ne 'cbm8bdrill') { $problems.Add("project là $($config.name)") }
foreach ($volume in $config.volumes.Values) {
    $shared = $volume.name -eq 'cinema_booking_vendor' -and $volume.external
    if (-not $shared -and $volume.name -notlike 'cbm8bdrill_*') { $problems.Add("volume $($volume.name)") }
}
foreach ($network in $config.networks.Values) {
    if ($network.name -ne 'cbm8bdrill_net') { $problems.Add("network $($network.name)") }
}
$secrets = 'CINEMA_VNPAY_TMN_CODE', 'CINEMA_VNPAY_HASH_SECRET', 'CINEMA_PAYOS_CLIENT_ID', 'CINEMA_PAYOS_API_KEY',
    'CINEMA_PAYOS_CHECKSUM_KEY', 'CINEMA_TMDB_READ_TOKEN'
foreach ($name in $config.services.Keys) {
    $service = $config.services[$name]
    if ($service.container_name) { $problems.Add("$name đặt container_name") }
    if ($service.ports) { $problems.Add("$name publish cổng") }
    foreach ($mount in $service.volumes) {
        if ($mount.source -eq 'cinema_booking_vendor' -and -not $mount.read_only) { $problems.Add("$name ghi được vendor của dev") }
    }
    foreach ($key in $secrets) {
        if ($service.environment -and $service.environment[$key]) { $problems.Add("$name có giá trị $key") }
    }
    if ($service.environment -and $service.environment['CINEMA_PAYMENT_PROVIDERS'] -notin $null, '', 'fake') {
        $problems.Add("$name bật cổng thanh toán thật")
    }
    if ($name -in 'app', 'scheduler', 'worker') {
        $source = $service.volumes | Where-Object { $_.target -eq '/var/www/html' }
        if (-not $source.read_only) { $problems.Add("$name ghi được source") }
        $dotenv = $service.volumes | Where-Object { $_.target -eq '/var/www/html/.env' }
        if ($dotenv.source -ne '/dev/null') { $problems.Add("$name đọc được .env thật") }
        if ($service.environment['CINEMA_DRILL_STACK'] -ne '1') { $problems.Add("$name thiếu CINEMA_DRILL_STACK") }
    }
}

if ($problems.Count -gt 0) {
    $problems | ForEach-Object { "REFUSED: $_" }
    exit 1
}
"OK: project cbm8bdrill cô lập; volume $(($config.volumes.Values.name | Sort-Object) -join ', ')"
