<#
.SYNOPSIS
  What the daily task ConferenceCMS-LiveBackup runs (through wscript + launch-hidden.vbs, so no console window exists
  that Windows could close under it: the run of 2026-12-11 09:44, a missed run caught up five minutes after sign-in,
  ended 0xC000013A before writing a line, exactly like the auto-start task did before it got the same launcher).

  1. Appends "==== <time>" to %LOCALAPPDATA%\ConferenceCMS\live\backup-task.log.
  2. Waits up to 10 minutes for Docker and the live MySQL (a caught-up run can start right after sign-in, while the
     auto-start is still bringing the containers up).
  3. Runs scalable.ps1 -Live backup, with -CopyTo taken from live\backup-copy-to.txt when that file exists
     (written by install-live-backup-task.ps1 -CopyTo).
  Exit code: that of the backup (0 = OK), so Task Scheduler applies the task's restart settings to a failure.
  Run by hand: powershell -ExecutionPolicy Bypass -File scripts\live-backup-task.ps1
#>
$ErrorActionPreference = 'Continue'
$home_ = Join-Path $env:LOCALAPPDATA 'ConferenceCMS\live'
$log = Join-Path $home_ 'backup-task.log'
$docker = 'C:\Program Files\Docker\Docker\resources\bin\docker.exe'
'==== ' + (Get-Date -Format o) *>> $log

$deadline = (Get-Date).AddMinutes(10)
$ready = $false
while ((Get-Date) -lt $deadline) {
    if (Test-Path $docker) {
        $health = & $docker inspect -f '{{.State.Health.Status}}' cms-live-mysql-1 2>$null
        if ($LASTEXITCODE -eq 0 -and $health -eq 'healthy') { $ready = $true; break }
    }
    Start-Sleep -Seconds 15
}
if (-not $ready) { 'live-backup-task: Docker or the live MySQL was not ready after 10 minutes; the backup itself reports the failure.' *>> $log }

$copyFile = Join-Path $home_ 'backup-copy-to.txt'
$extra = @()
if (Test-Path -LiteralPath $copyFile) {
    $copyTo = (Get-Content -LiteralPath $copyFile -TotalCount 1).Trim()
    if ($copyTo) { $extra = @('-CopyTo', $copyTo) }
}
$started = Get-Date
& (Join-Path $PSScriptRoot 'scalable.ps1') -Live backup @extra *>> $log
# The verdict is the one the backup writes for status-live.bat: OK only when this run wrote "OK" there.
$last = Join-Path $home_ 'backups\LAST-RESULT.txt'
$rc = 1
if ((Test-Path -LiteralPath $last) -and (Get-Item -LiteralPath $last).LastWriteTime -ge $started -and
    ((Get-Content -LiteralPath $last -TotalCount 1) -match '^\S+ OK ')) { $rc = 0 }
"==== $(Get-Date -Format o) backup ended, exit code $rc" *>> $log
exit $rc
