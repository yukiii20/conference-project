<#
.SYNOPSIS
  Stops the PHP API and Vite processes started by start-php.ps1 / start-cms (and nothing else).
  Kept for compatibility: it runs scripts\stop-cms.ps1. Each process is stopped only if its PID,
  creation time and command line still match, so a reused PID is never killed.
#>
$ErrorActionPreference = 'Stop'

# Processes recorded by the earlier version of start-php.ps1 (.local-run\pids.json), if any.
$pidFile = Join-Path $PSScriptRoot '.local-run\pids.json'
if (Test-Path $pidFile) {
    foreach ($e in @(Get-Content $pidFile -Raw | ConvertFrom-Json | ForEach-Object { $_ })) {
        $p = Get-CimInstance Win32_Process -Filter ("ProcessId=" + [int]$e.pid) -ErrorAction SilentlyContinue
        if ($p -and [string]$p.CommandLine -like "*$($e.match)*") {
            & cmd.exe /d /c "taskkill /PID $([int]$e.pid) /T /F >nul 2>&1"
            Write-Host "  $($e.name): stopped (PID $($e.pid), started by the earlier start-php.ps1)" -ForegroundColor Green
        }
    }
    Remove-Item $pidFile -Force
}

& (Join-Path $PSScriptRoot 'scripts\stop-cms.ps1') -Caller 'stop-php' @args
exit $LASTEXITCODE
