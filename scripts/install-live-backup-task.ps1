<#
.SYNOPSIS
  Daily automatic backup of the operational CMS (live Docker copy). NOT installed until you run this script.
  Only for your account; no administrator rights. Remove it again with -Remove.

      powershell -ExecutionPolicy Bypass -File scripts\install-live-backup-task.ps1 [-At 13:00] [-CopyTo E:\cms-backups]
      powershell -ExecutionPolicy Bypass -File scripts\install-live-backup-task.ps1 -Remove

  Each run: database dump and file archive with checksums, restored into a separate MySQL and compared with the live
  database (scalable.ps1 -Live backup); the newest 14 complete ones are kept (KEEP.txt never removed) in %LOCALAPPDATA%\ConferenceCMS\live\backups.
  -CopyTo: also copies that backup to another place (an external disk or a folder your cloud backup uploads); if the
  place is missing at that moment, the copy is skipped and the log says so. Copies there are never deleted by this task.
  A missed run (computer off) runs at the next opportunity.
#>
param([string]$At = '13:00', [string]$CopyTo, [switch]$Remove)
$name = 'ConferenceCMS-LiveBackup'
if ($Remove) {
    Unregister-ScheduledTask -TaskName $name -Confirm:$false -ErrorAction SilentlyContinue
    Write-Host 'Automatic backup removed.'; exit 0
}
$log = Join-Path $env:LOCALAPPDATA 'ConferenceCMS\live\backup-task.log'
# -CopyTo is kept in a file the task's script reads (launch-hidden.vbs passes no arguments besides the script name).
$copyFile = Join-Path $env:LOCALAPPDATA 'ConferenceCMS\live\backup-copy-to.txt'
if ($CopyTo) { Set-Content -LiteralPath $copyFile -Value $CopyTo -Encoding UTF8 } else { Remove-Item -LiteralPath $copyFile -ErrorAction SilentlyContinue }
# wscript + launch-hidden.vbs -> live-backup-task.ps1 (hidden, no console window that Windows can close under it;
# a plain powershell.exe action ended 0xC000013A with an empty log on 2026-12-11). Each run appends to the log with
# its start time; the outcome (OK / FAILED and why) is also written to live\backups\LAST-RESULT.txt, which
# status-live.bat shows. A failed run is retried twice, 15 minutes apart.
$vbs = Join-Path $PSScriptRoot 'launch-hidden.vbs'
$action = New-ScheduledTaskAction -Execute "$env:SystemRoot\System32\wscript.exe" -Argument ('//B //NoLogo "{0}" live-backup-task.ps1' -f $vbs) -WorkingDirectory (Split-Path $PSScriptRoot -Parent)
$trigger = New-ScheduledTaskTrigger -Daily -At $At
$settings = New-ScheduledTaskSettingsSet -StartWhenAvailable -AllowStartIfOnBatteries -DontStopIfGoingOnBatteries -MultipleInstances IgnoreNew `
    -ExecutionTimeLimit (New-TimeSpan -Minutes 45) -RestartCount 2 -RestartInterval (New-TimeSpan -Minutes 15)
$principal = New-ScheduledTaskPrincipal -UserId "$env:USERDOMAIN\$env:USERNAME" -LogonType Interactive -RunLevel Limited
Register-ScheduledTask -TaskName $name -Action $action -Trigger $trigger -Settings $settings -Principal $principal -Force | Out-Null
Write-Host "Daily backup at $At$(if ($CopyTo) { ", copied to $CopyTo" }). Log: $log"
