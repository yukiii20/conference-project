<#
.SYNOPSIS
  Stops the PHP API and Vite processes started by start-php.ps1 (and nothing else).
  Each recorded PID is stopped only if it still belongs to the same command, so a reused PID is never killed.
#>
$ErrorActionPreference = 'Stop'
$pidFile = Join-Path $PSScriptRoot '.local-run\pids.json'
if (-not (Test-Path $pidFile)) { Write-Host 'Nothing to stop: .local-run\pids.json not found.'; exit 0 }

# Windows PowerShell 5.1 returns a JSON array as one object; enumerate it explicitly.
$entries = Get-Content $pidFile -Raw | ConvertFrom-Json
foreach ($e in @($entries | ForEach-Object { $_ })) {
    $p = Get-CimInstance Win32_Process -Filter ("ProcessId=" + [int]$e.pid) -ErrorAction SilentlyContinue
    if ($null -eq $p) { Write-Host "  $($e.name): already stopped"; continue }
    if ([string]$p.CommandLine -notlike "*$($e.match)*") {
        Write-Host "  $($e.name): PID $($e.pid) now belongs to another program; left alone" -ForegroundColor Yellow
        continue
    }
    # The recorded PID is the cmd.exe wrapper; /T also stops the php or node server it runs.
    & taskkill.exe /PID ([int]$e.pid) /T /F 2>&1 | Out-Null
    Write-Host "  $($e.name): stopped (PID $($e.pid))" -ForegroundColor Green
}
Remove-Item $pidFile -Force
