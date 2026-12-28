# Kiểm tra môi trường dev (P1-00). Chạy từ thư mục gốc repo: powershell -File scripts\check-env.ps1
$ErrorActionPreference = "Stop"
$root = Split-Path $PSScriptRoot
Set-Location $root

$envMap = @{}
if (Test-Path .env) { [IO.File]::ReadAllLines((Join-Path (Get-Location) ".env"), [Text.Encoding]::UTF8) | Where-Object { $_ -match '^\s*[^#=]+=' } | ForEach-Object { $k, $v = $_ -split '=', 2; $envMap[$k.Trim()] = $v.Trim() } }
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
Check "Composer" { (cmd /c "composer --version 2>nul") -replace ' \d{4}-.*$', '' }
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
try {
  $env:PGPASSWORD = $pgPass
  Check "PostgreSQL trực tiếp (Windows -> localhost, superuser)" { $v = php $pgCheck (Cfg 'POSTGRES_PORT' '5432') $pgDb $pgUser; if ($LASTEXITCODE) { throw "không kết nối được" }; ($v -split ' on ')[0] }

  # Ứng dụng đi qua PgBouncer bằng role nexus_app (PgBouncer không nhận superuser, xem docs/database/provisioning.md).
  $env:PGPASSWORD = Cfg 'NEXUS_APP_PASSWORD' ''
  Check "PostgreSQL qua PgBouncer (role nexus_app)" { $v = php $pgCheck (Cfg 'PGBOUNCER_PORT' '6432') $pgDb 'nexus_app'; if ($LASTEXITCODE) { throw "không kết nối được (đã chạy scripts\provision-db.ps1 chưa?)" }; ($v -split ' on ')[0] }
}
finally {
  Remove-Item Env:PGPASSWORD -ErrorAction SilentlyContinue
}

Check "Role CSDL đúng thiết kế" {
  $q = "select string_agg(rolname || ':' || rolsuper::int || rolbypassrls::int, ' ' order by rolname) from pg_roles where rolname in ('nexus_owner','nexus_app','nexus_rls_bypass')"
  $r = (docker compose exec -T postgres psql -U $pgUser -d $pgDb -tAc $q).Trim()
  # định dạng: <role>:<superuser><bypassrls>
  if ($r -ne 'nexus_app:00 nexus_owner:00 nexus_rls_bypass:01') { throw "role sai hoặc thiếu: $r" }
  "nexus_app, nexus_owner (không bypass), nexus_rls_bypass (BYPASSRLS), không ai là superuser"
}

Check "uuidv7() có sẵn" { $r = docker compose exec -T postgres psql -U $pgUser -d $pgDb -tAc "select length(uuidv7()::text)"; if ($r.Trim() -ne '36') { throw "uuidv7 không dùng được" }; "có (PostgreSQL 18)" }
Check "Redis PING" { $r = docker compose exec -T redis redis-cli ping; if ($r.Trim() -ne 'PONG') { throw $r }; $r.Trim() }
Check "Mailpit UI" { $s = (Invoke-WebRequest -UseBasicParsing "http://127.0.0.1:$(Cfg 'MAILPIT_UI_PORT' '8025')/").StatusCode; "HTTP $s" }
Check "Reverb (WebSocket)" { $s = (Invoke-WebRequest -UseBasicParsing "http://127.0.0.1:$(Cfg 'REVERB_PORT' '8080')/up").StatusCode; "HTTP $s" }
Check "Khoá dữ liệu nhạy cảm (backend\.env)" {
  $beEnv = @{}
  [IO.File]::ReadAllLines((Join-Path $root "backend\.env"), [Text.Encoding]::UTF8) | Where-Object { $_ -match '^\s*[^#=]+=' } | ForEach-Object { $k, $v = $_ -split '=', 2; $beEnv[$k.Trim()] = $v.Trim() }
  foreach ($k in 'DATA_KEY_V1', 'BLIND_INDEX_KEY_V1') {
    try { $n = [Convert]::FromBase64String($beEnv[$k]).Length } catch { $n = 0 }
    if ($n -ne 32) { throw "$k thiếu hoặc không phải base64 của 32 byte (chạy scripts\ensure-env.ps1)" }
  }
  "đủ 2 khoá (không in ra)"
}

if ($script:fail) { Write-Host "`n$($script:fail) kiểm tra thất bại"; exit 1 } else { Write-Host "`nTất cả kiểm tra đạt" }
