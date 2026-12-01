<#
.SYNOPSIS
  Turns off automatic startup: stops the XAMPP monitor, stops the CMS servers it manages and removes
  both scheduled tasks (ConferenceCMS-XamppMonitor, ConferenceCMS-StartMySQL).

.DESCRIPTION
  Nothing else changes: MySQL, Apache, backend-php\.env and the logs are left as they are.
  Removing the elevated MySQL helper task needs administrator rights; if this session is not
  elevated, Windows asks for permission (UAC) for that step only.

.PARAMETER KeepRunning
  Leave the CMS servers running (only the automation is removed).
#>
[CmdletBinding(SupportsShouldProcess = $true)]   # -WhatIf previews; running the script is the confirmation
param([switch]$KeepRunning, [switch]$HelperOnly)

. (Join-Path $PSScriptRoot 'cms-common.ps1')
$elevated = (New-Object Security.Principal.WindowsPrincipal ([Security.Principal.WindowsIdentity]::GetCurrent())).IsInRole([Security.Principal.WindowsBuiltInRole]::Administrator)

if (-not $HelperOnly) {
    # 1. Ask the monitor to exit, then remove its task.
    if (Get-ScheduledTask -TaskName $Cms.TaskName -ErrorAction SilentlyContinue) {
        if ($PSCmdlet.ShouldProcess($Cms.TaskName, 'Stop the monitor and unregister the task')) {
            New-Item -ItemType Directory -Force -Path $Cms.StateDir | Out-Null
            Set-Content -LiteralPath $Cms.MonitorStopFlag -Value (Get-Date -Format o) -Encoding ascii
            $deadline = (Get-Date).AddSeconds(20)
            do { Start-Sleep -Seconds 1; $probe = Enter-CmsFileLock $Cms.MonitorLockFile 0 } until ($probe -or (Get-Date) -gt $deadline)
            if ($probe) { $probe.Dispose() } else { Stop-ScheduledTask -TaskName $Cms.TaskName -ErrorAction SilentlyContinue }
            Unregister-ScheduledTask -TaskName $Cms.TaskName -Confirm:$false
            Remove-Item -LiteralPath $Cms.MonitorStopFlag -Force -ErrorAction SilentlyContinue
            Write-Host "Removed scheduled task '$($Cms.TaskName)'. Automatic startup with Apache is off." -ForegroundColor Green
        }
    } else { Write-Host "Scheduled task '$($Cms.TaskName)' is not installed." }

    if (-not $KeepRunning) { & (Join-Path $PSScriptRoot 'stop-cms.ps1') -NoHold -Caller 'uninstall' | Out-Host }
}

# 2. The elevated MySQL helper task.
if (Get-ScheduledTask -TaskName $Cms.MySqlTaskName -ErrorAction SilentlyContinue) {
    if ($elevated) {
        if ($PSCmdlet.ShouldProcess($Cms.MySqlTaskName, 'Unregister the elevated helper task')) {
            Unregister-ScheduledTask -TaskName $Cms.MySqlTaskName -Confirm:$false
            Write-Host "Removed scheduled task '$($Cms.MySqlTaskName)'." -ForegroundColor Green
        }
    } else {
        Write-Host "Removing '$($Cms.MySqlTaskName)' needs administrator rights: Windows will ask for permission (UAC)..." -ForegroundColor Yellow
        $p = Start-Process -FilePath (Join-Path $PSHOME 'powershell.exe') -Verb RunAs -Wait -PassThru `
            -ArgumentList @('-NoProfile', '-ExecutionPolicy', 'Bypass', '-File', "`"$PSCommandPath`"", '-HelperOnly')
        if ($p.ExitCode -ne 0) { Write-Host "Could not remove '$($Cms.MySqlTaskName)' (exit $($p.ExitCode))." -ForegroundColor Red; exit 1 }
    }
} elseif (-not $HelperOnly) { Write-Host "Scheduled task '$($Cms.MySqlTaskName)' is not installed." }

$left = @($Cms.TaskName, $Cms.MySqlTaskName) | Where-Object { Get-ScheduledTask -TaskName $_ -ErrorAction SilentlyContinue }
if ($left) { Write-Host "Still registered: $($left -join ', ')" -ForegroundColor Red; exit 1 }
exit 0
