# Bảo đảm file .env gốc có đủ biến, tự sinh mật khẩu ngẫu nhiên cho biến còn trống (không in mật khẩu ra màn hình),
# và đồng bộ thông tin kết nối vào backend\.env cho Laravel.
# Chạy lại nhiều lần an toàn: mật khẩu đã có thì giữ nguyên.
$ErrorActionPreference = "Stop"
$root = Split-Path $PSScriptRoot
$utf8 = New-Object Text.UTF8Encoding($false)

function New-Secret { $b = New-Object byte[] 24; [Security.Cryptography.RandomNumberGenerator]::Create().GetBytes($b); ($b | ForEach-Object { $_.ToString("x2") }) -join "" }

function Read-EnvFile($path) {
  $map = [ordered]@{}
  if (Test-Path $path) { [IO.File]::ReadAllLines($path, [Text.Encoding]::UTF8) | Where-Object { $_ -match '^\s*[A-Za-z_][A-Za-z0-9_]*=' } | ForEach-Object { $k, $v = $_ -split '=', 2; $map[$k.Trim()] = $v.Trim() } }
  $map
}

function Set-EnvValue($path, $key, $value) {
  # Đọc UTF-8 tường minh: Get-Content mặc định đọc ANSI và làm hỏng ký tự tiếng Việt trong chú thích, mỗi lần ghi lại sẽ phình ra.
  $lines = if (Test-Path $path) { @([IO.File]::ReadAllLines($path, [Text.Encoding]::UTF8)) } else { @() }
  $pattern = '^\s*' + [regex]::Escape($key) + '='
  $found = $false
  for ($i = 0; $i -lt $lines.Count; $i++) { if ($lines[$i] -match $pattern) { $lines[$i] = "$key=$value"; $found = $true } }
  if (-not $found) { $lines += "$key=$value" }
  [IO.File]::WriteAllText($path, (($lines -join "`n") + "`n"), $utf8)
}

# 1. .env gốc
$rootEnv = Join-Path $root ".env"
if (-not (Test-Path $rootEnv)) { Copy-Item (Join-Path $root ".env.example") $rootEnv }
$cfg = Read-EnvFile $rootEnv
$generated = @()
foreach ($key in 'POSTGRES_PASSWORD', 'NEXUS_OWNER_PASSWORD', 'NEXUS_APP_PASSWORD', 'NEXUS_ADMIN_PASSWORD', 'PGBOUNCER_AUTH_PASSWORD') {
  if (-not $cfg.Contains($key) -or -not $cfg[$key]) { $cfg[$key] = New-Secret; Set-EnvValue $rootEnv $key $cfg[$key]; $generated += $key }
}

# 2. backend\.env cho Laravel (ba kết nối: app, migrate, admin; mật khẩu lấy từ .env gốc)
$backendEnv = Join-Path $root "backend\.env"
if (-not (Test-Path $backendEnv)) { Copy-Item (Join-Path $root "backend\.env.example") $backendEnv; $generated += "backend\.env (cần chạy: php artisan key:generate)" }
$map = [ordered]@{
  DB_HOST = '127.0.0.1'; DB_PORT = $(if ($cfg['POSTGRES_PORT']) { $cfg['POSTGRES_PORT'] } else { '5432' })
  DB_DATABASE = $(if ($cfg['POSTGRES_DB']) { $cfg['POSTGRES_DB'] } else { 'nexus' })
  DB_USERNAME = 'nexus_app'; DB_PASSWORD = $cfg['NEXUS_APP_PASSWORD']
  DB_MIGRATE_USERNAME = 'nexus_owner'; DB_MIGRATE_PASSWORD = $cfg['NEXUS_OWNER_PASSWORD']
  DB_ADMIN_USERNAME = 'nexus_rls_bypass'; DB_ADMIN_PASSWORD = $cfg['NEXUS_ADMIN_PASSWORD']
  DB_POOL_PORT = $(if ($cfg['PGBOUNCER_PORT']) { $cfg['PGBOUNCER_PORT'] } else { '6432' })
  REVERB_PORT = $(if ($cfg['REVERB_PORT']) { $cfg['REVERB_PORT'] } else { '8080' })
}
foreach ($k in $map.Keys) { Set-EnvValue $backendEnv $k $map[$k] }

# 3. Khoá dữ liệu nhạy cảm của backend (config/security.php): base64 của 32 byte ngẫu nhiên, chỉ sinh khi còn trống
# (sinh lại sẽ làm dữ liệu đã mã hoá không đọc được nữa), không in ra màn hình.
function New-DataKey { $b = New-Object byte[] 32; [Security.Cryptography.RandomNumberGenerator]::Create().GetBytes($b); [Convert]::ToBase64String($b) }
$backendCfg = Read-EnvFile $backendEnv
foreach ($key in 'DATA_KEY_V1', 'BLIND_INDEX_KEY_V1') {
  if (-not $backendCfg.Contains($key) -or -not $backendCfg[$key]) { Set-EnvValue $backendEnv $key (New-DataKey); $generated += $key }
}
foreach ($key in 'DATA_KEY_CURRENT', 'BLIND_INDEX_KEY_CURRENT') {
  if (-not $backendCfg.Contains($key) -or -not $backendCfg[$key]) { Set-EnvValue $backendEnv $key '1' }
}

# 4. Khoá của máy chủ realtime (config/reverb.php). KEY gửi cho trình duyệt, SECRET thì không; sinh lại chỉ làm client phải kết nối lại.
if (-not $backendCfg.Contains('REVERB_APP_ID') -or -not $backendCfg['REVERB_APP_ID']) { Set-EnvValue $backendEnv 'REVERB_APP_ID' 'nexus' }
foreach ($key in 'REVERB_APP_KEY', 'REVERB_APP_SECRET') {
  if (-not $backendCfg.Contains($key) -or -not $backendCfg[$key]) { Set-EnvValue $backendEnv $key (New-Secret); $generated += $key }
}

if ($generated.Count) { Write-Host ("Đã tạo/ghi: " + ($generated -join ', ')) } else { Write-Host "Môi trường đã đủ, không đổi gì" }
