<#
.SYNOPSIS
  Run by the scheduled task ConferenceCMS-DockerLive (through launch-hidden.vbs) after you sign in: starts Docker
  Desktop if needed and the live copy (scripts\scalable.ps1 -Live start -WaitForDocker).

  The log is appended to (one header per attempt), so a failed attempt and the retry that follows can both be read.
  The exit code is passed on: a failure, or an attempt that is cut off, makes Task Scheduler try again (install-
  live-autostart.ps1 sets 3 restarts, 2 minutes apart). On 2026-12-09 the attempt after sign-in was killed within a
  second (0xC000013A) and, without a retry, the live copy stayed down.
#>
$ErrorActionPreference = 'Continue'
# Windows PowerShell 5.1 writes redirected output (*>>) as UTF-16 unless told otherwise; keep the whole log UTF-8.
$PSDefaultParameterValues['Out-File:Encoding'] = 'utf8'
$dir = Join-Path $env:LOCALAPPDATA 'ConferenceCMS\live'
$log = Join-Path $dir 'autostart.log'
New-Item -ItemType Directory -Force -Path $dir | Out-Null
# Keep the log small: the last 400 lines are enough for several attempts.
if ((Test-Path $log) -and (Get-Item $log).Length -gt 200KB) { Set-Content $log (Get-Content $log -Tail 400) }
"==== $(Get-Date -Format o) attempt started" | Out-File $log -Append -Encoding utf8
$global:LASTEXITCODE = 0
& (Join-Path $PSScriptRoot 'scalable.ps1') -Live start -WaitForDocker *>> $log
$rc = [int]$LASTEXITCODE   # scalable.ps1 exits 1 on any problem
if ($rc -eq 0) {
    # Success means the live site answers, not merely that the script got to its end.
    $rc = 1
    for ($i = 0; $i -lt 12 -and $rc -ne 0; $i++) {
        try { if ((Invoke-WebRequest 'http://localhost:8080/api/health' -UseBasicParsing -TimeoutSec 10).StatusCode -eq 200) { $rc = 0 } } catch { }
        if ($rc -ne 0) { Start-Sleep 5 }
    }
    if ($rc -ne 0) { 'PROBLEM  http://localhost:8080/api/health did not answer 200 within a minute after start.' | Out-File $log -Append -Encoding utf8 }
}
"==== $(Get-Date -Format o) attempt ended, exit code $rc" | Out-File $log -Append -Encoding utf8
exit $rc
