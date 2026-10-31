# Tắt các dịch vụ dev (giữ dữ liệu) và bỏ tiến trình giữ WSL sống.
# Thêm tham số -Volumes để xoá luôn dữ liệu PostgreSQL: powershell -File scripts\dev-down.ps1 -Volumes
param([switch]$Volumes)
Set-Location (Split-Path $PSScriptRoot)

if ($Volumes) { docker compose down -v } else { docker compose down }

Get-CimInstance Win32_Process -Filter "Name = 'wsl.exe'" | Where-Object { $_.CommandLine -match 'sleep\s+infinity' } | ForEach-Object { Stop-Process -Id $_.ProcessId -Force }
Write-Host "Đã tắt dịch vụ dev"
