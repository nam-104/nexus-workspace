# Tạo role và cấp quyền CSDL (task P1-02) cho cả `nexus` và `nexus_test`. Chạy lại nhiều lần an toàn.
# Yêu cầu: dịch vụ postgres của docker compose đang chạy. Mật khẩu đi qua stdin, không nằm trong tham số dòng lệnh.
# Chạy: powershell -File scripts\provision-db.ps1 [-Databases nexus_perf] (mặc định `nexus` và `nexus_test`)
param([string[]]$Databases = @('nexus', 'nexus_test'))

$ErrorActionPreference = "Stop"
$root = Split-Path $PSScriptRoot
Set-Location $root

& (Join-Path $PSScriptRoot "ensure-env.ps1") | Out-Null

$cfg = @{}
[IO.File]::ReadAllLines((Join-Path $root ".env"), [Text.Encoding]::UTF8) | Where-Object { $_ -match '^\s*[A-Za-z_][A-Za-z0-9_]*=' } | ForEach-Object { $k, $v = $_ -split '=', 2; $cfg[$k.Trim()] = $v.Trim() }
$superuser = if ($cfg['POSTGRES_USER']) { $cfg['POSTGRES_USER'] } else { 'postgres' }
$sql = Get-Content (Join-Path $root "docker\postgres\provision-roles.sql") -Raw -Encoding UTF8

function Quote($s) { $s -replace "'", "''" }

foreach ($db in $Databases) {
  Write-Host "Provisioning roles in database '$db'"
  $script = @(
    "\set dbname '$(Quote $db)'",
    "\set owner_password '$(Quote $cfg['NEXUS_OWNER_PASSWORD'])'",
    "\set app_password '$(Quote $cfg['NEXUS_APP_PASSWORD'])'",
    "\set admin_password '$(Quote $cfg['NEXUS_ADMIN_PASSWORD'])'",
    "\set auth_password '$(Quote $cfg['PGBOUNCER_AUTH_PASSWORD'])'",
    $sql
  ) -join "`n"
  $script | docker compose exec -T postgres psql -X -q -v ON_ERROR_STOP=1 -U $superuser -d postgres -f -
  if ($LASTEXITCODE -ne 0) { throw "Provisioning failed for database '$db'" }
}
Write-Host "Done"
