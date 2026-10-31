# Kiểm tra môi trường dev (P1-00). Chạy từ thư mục gốc repo: powershell -File scripts\check-env.ps1
$ErrorActionPreference = "Stop"
$root = Split-Path $PSScriptRoot
Set-Location $root

$envMap = @{}
if (Test-Path .env) { Get-Content .env | Where-Object { $_ -match '^\s*[^#=]+=' } | ForEach-Object { $k, $v = $_ -split '=', 2; $envMap[$k.Trim()] = $v.Trim() } }
function Cfg($k, $d) { if ($envMap.ContainsKey($k) -and $envMap[$k]) { $envMap[$k] } else { $d } }

$script:fail = 0
function Check($name, [scriptblock]$test) {
  try { $r = & $test; Write-Host ("[OK]   {0}: {1}" -f $name, $r) }
  catch { $script:fail++; Write-Host ("[FAIL] {0}: {1}" -f $name, $_.Exception.Message) }
}

Check "PHP"      { (php -r 'echo PHP_VERSION;') }
Check "PHP extensions" {
  $need = 'pdo_pgsql', 'pgsql', 'mbstring', 'openssl', 'intl', 'sodium', 'zip', 'curl', 'fileinfo'
  $have = (php -m) -split "`n" | ForEach-Object { $_.Trim().ToLower() }
  $missing = $need | Where-Object { $have -notcontains $_ }
  if ($missing) { throw "thiếu: $($missing -join ', ')" }; "đủ $($need.Count)"
}
Check "Composer" { (composer --version) -replace ' \d{4}-.*$', '' }
Check "Node"     { (node -v) }
Check "Docker Engine + Compose" { "$(docker info --format '{{.ServerVersion}}') / $(docker compose version --short)" }
Check "Compose services healthy" {
  $rows = docker compose ps --format '{{.Service}}={{.Health}}'
  $bad = $rows | Where-Object { $_ -notmatch '=healthy$' }
  if ($bad) { throw ($bad -join ', ') }; ($rows -join ' ')
}

$pgUser = Cfg 'POSTGRES_USER' 'postgres'; $pgPass = Cfg 'POSTGRES_PASSWORD' ''; $pgDb = Cfg 'POSTGRES_DB' 'nexus'
$pgCheck = Join-Path $PSScriptRoot 'pg-check.php'

# Mật khẩu chỉ truyền qua biến môi trường PGPASSWORD (không đưa vào tham số dòng lệnh), và luôn được xoá sau khi dùng.
$env:PGPASSWORD = $pgPass
try {
  Check "PostgreSQL trực tiếp (Windows -> localhost)" { $v = php $pgCheck (Cfg 'POSTGRES_PORT' '5432') $pgDb $pgUser; if ($LASTEXITCODE) { throw "không kết nối được" }; ($v -split ' on ')[0] }
  Check "PostgreSQL qua PgBouncer"                   { $v = php $pgCheck (Cfg 'PGBOUNCER_PORT' '6432') $pgDb $pgUser; if ($LASTEXITCODE) { throw "không kết nối được" }; ($v -split ' on ')[0] }
}
finally {
  Remove-Item Env:PGPASSWORD -ErrorAction SilentlyContinue
}

Check "uuidv7() có sẵn" { $r = docker compose exec -T postgres psql -U $pgUser -d $pgDb -tAc "select length(uuidv7()::text)"; if ($r.Trim() -ne '36') { throw "uuidv7 không dùng được" }; "có (PostgreSQL 18)" }
Check "Redis PING" { $r = docker compose exec -T redis redis-cli ping; if ($r.Trim() -ne 'PONG') { throw $r }; $r.Trim() }
Check "Mailpit UI" { $s = (Invoke-WebRequest -UseBasicParsing "http://127.0.0.1:$(Cfg 'MAILPIT_UI_PORT' '8025')/").StatusCode; "HTTP $s" }

if ($script:fail) { Write-Host "`n$($script:fail) kiểm tra thất bại"; exit 1 } else { Write-Host "`nTất cả kiểm tra đạt" }
