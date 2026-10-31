# Bật môi trường dev: giữ WSL sống (nếu không WSL tự tắt khi rảnh và các container dừng theo)
# rồi khởi động các dịch vụ. Chạy từ bất kỳ đâu: powershell -File scripts\dev-up.ps1
$ErrorActionPreference = "Stop"
Set-Location (Split-Path $PSScriptRoot)

$keepAlive = Get-CimInstance Win32_Process -Filter "Name = 'wsl.exe'" | Where-Object { $_.CommandLine -match 'sleep\s+infinity' }
if (-not $keepAlive) {
  Start-Process -FilePath "wsl.exe" -ArgumentList "-d", "Ubuntu", "-u", "root", "--exec", "sleep", "infinity" -WindowStyle Hidden
  Write-Host "Đã bật tiến trình giữ WSL sống"
}

docker compose up -d --wait
docker compose ps --format "table {{.Service}}\t{{.Status}}\t{{.Ports}}"
