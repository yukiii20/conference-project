<#
.SYNOPSIS
  Makes the Conference CMS start automatically when you start Apache in the XAMPP Control Panel.

.DESCRIPTION
  Registers two scheduled tasks for the current Windows user. Nothing else on the system changes:
  no Windows service is created or reconfigured, and the XAMPP/Apache configuration is not modified.

  1. ConferenceCMS-XamppMonitor (not elevated, no stored password)
     Trigger : at your sign-in (+15 s).  Runs only while you are signed in, normal user rights.
     Action  : wscript.exe scripts\launch-hidden.vbs -> powershell (hidden) scripts\cms-monitor.ps1
     Settings: one instance, no time limit, restarted up to 3 times (1 min apart) if it fails.
     The monitor starts the CMS when Apache starts and stops it when Apache stops.

  2. ConferenceCMS-StartMySQL (elevated, on demand only; skipped with -NoMySqlHelper)
     Trigger : none. The monitor runs it only if the MySQL80 service is stopped.
     Action  : C:\Windows\System32\sc.exe start MySQL80   (fixed; it can do nothing else)
     Runs as you with highest privileges, without a stored password (S4U, no window).
     Needed because a non-elevated user may not start the MySQL80 service. Registering it needs
     administrator rights, so this script asks for elevation (UAC) when that task is requested.

  An export of each task's XML is written to logs\cms\backup\ for reference.
  Remove everything with scripts\uninstall-xampp-autostart.ps1.

.PARAMETER NoMySqlHelper
  Do not register the elevated MySQL helper task (no UAC prompt). A stopped MySQL80 must then be
  started by hand (services.msc).
.PARAMETER StartNow
  Start the monitor immediately instead of waiting for the next sign-in.
.PARAMETER Force
  Replace existing tasks with the same names.
#>
[CmdletBinding(SupportsShouldProcess = $true)]   # -WhatIf previews; running the script is the confirmation
param(
    [switch]$NoMySqlHelper,
    [switch]$StartNow,
    [switch]$Force,
    [string]$ForUser   # internal: the user the tasks are for, passed when re-launched elevated
)

. (Join-Path $PSScriptRoot 'cms-common.ps1')

$identity = [Security.Principal.WindowsIdentity]::GetCurrent()
$elevated = (New-Object Security.Principal.WindowsPrincipal $identity).IsInRole([Security.Principal.WindowsBuiltInRole]::Administrator)
$user = if ($ForUser) { $ForUser } else { $identity.Name }

if (-not $NoMySqlHelper -and -not $elevated) {
    Write-Host 'The MySQL helper task needs administrator rights: Windows will ask for permission (UAC)...' -ForegroundColor Yellow
    $argList = @('-NoProfile', '-ExecutionPolicy', 'Bypass', '-File', "`"$PSCommandPath`"", '-ForUser', "`"$user`"")
    if ($StartNow) { $argList += '-StartNow' }
    if ($Force) { $argList += '-Force' }
    $p = Start-Process -FilePath (Join-Path $PSHOME 'powershell.exe') -ArgumentList $argList -Verb RunAs -Wait -PassThru
    exit $p.ExitCode
}

$logFile = Start-CmsLog 'install'
$backupDir = Join-Path $Cms.LogDir 'backup'
New-Item -ItemType Directory -Force -Path $backupDir | Out-Null
try {
    foreach ($name in @($Cms.TaskName) + $(if ($NoMySqlHelper) { @() } else { @($Cms.MySqlTaskName) })) {
        $existing = Get-ScheduledTask -TaskName $name -ErrorAction SilentlyContinue
        if ($existing -and -not $Force) { throw "Scheduled task '$name' already exists. Use -Force to replace it, or run uninstall-xampp-autostart.ps1 first." }
        if ($existing) { Export-ScheduledTask -TaskName $name | Set-Content -Encoding unicode (Join-Path $backupDir ("{0}-before-{1}.xml" -f $name, (Get-Date -Format 'yyyyMMdd-HHmmss'))) }
    }

    # Legacy sign-in task from an earlier version of these scripts (never registered unless you ran it).
    if (Get-ScheduledTask -TaskName 'ConferenceCMS-AutoStart' -ErrorAction SilentlyContinue) {
        throw "An older task 'ConferenceCMS-AutoStart' exists. Remove it first (Unregister-ScheduledTask ConferenceCMS-AutoStart) so the CMS is not started twice."
    }

    $wscript = Join-Path $env:WINDIR 'System32\wscript.exe'
    $vbs = Join-Path $PSScriptRoot 'launch-hidden.vbs'
    foreach ($path in @($wscript, $vbs, (Join-Path $PSScriptRoot 'cms-monitor.ps1'))) { if (-not (Test-Path -LiteralPath $path)) { throw "Required file not found: $path" } }

    # 1. Monitor task.
    $action = New-ScheduledTaskAction -Execute $wscript -Argument ('//B //NoLogo "{0}"' -f $vbs) -WorkingDirectory $Cms.Root
    $trigger = New-ScheduledTaskTrigger -AtLogOn -User $user
    $trigger.Delay = 'PT15S'
    $principal = New-ScheduledTaskPrincipal -UserId $user -LogonType Interactive -RunLevel Limited
    $settings = New-ScheduledTaskSettingsSet -MultipleInstances IgnoreNew -ExecutionTimeLimit ([TimeSpan]::Zero) `
        -RestartCount 3 -RestartInterval (New-TimeSpan -Minutes 1) -StartWhenAvailable `
        -AllowStartIfOnBatteries -DontStopIfGoingOnBatteries -DontStopOnIdleEnd -Hidden
    $desc = "Starts the Conference CMS (PHP API 127.0.0.1:$($Cms.BackendPort) + Vite 127.0.0.1:$($Cms.FrontendPort), http://localhost) when XAMPP Apache starts and stops it when Apache stops. Installed by scripts\install-xampp-autostart.ps1; remove with scripts\uninstall-xampp-autostart.ps1."
    if ($PSCmdlet.ShouldProcess($Cms.TaskName, 'Register scheduled task (not elevated)')) {
        Register-ScheduledTask -TaskName $Cms.TaskName -Description $desc -Action $action -Trigger $trigger -Principal $principal -Settings $settings -Force | Out-Null
        Export-ScheduledTask -TaskName $Cms.TaskName | Set-Content -Encoding unicode (Join-Path $backupDir "$($Cms.TaskName).xml")
        Write-CmsLog 'OK' "Registered $($Cms.TaskName) for $user (at sign-in, not elevated)."
    }

    # 2. MySQL helper task.
    if (-not $NoMySqlHelper) {
        $sc = Join-Path $env:WINDIR 'System32\sc.exe'
        $mAction = New-ScheduledTaskAction -Execute $sc -Argument "start $($Cms.MySqlService)"
        $mPrincipal = New-ScheduledTaskPrincipal -UserId $user -LogonType S4U -RunLevel Highest
        $mSettings = New-ScheduledTaskSettingsSet -MultipleInstances IgnoreNew -ExecutionTimeLimit (New-TimeSpan -Minutes 2) -AllowStartIfOnBatteries -DontStopIfGoingOnBatteries -Hidden
        $mDesc = "Starts the $($Cms.MySqlService) service on demand for the Conference CMS monitor (action fixed to: sc.exe start $($Cms.MySqlService)). Remove with scripts\uninstall-xampp-autostart.ps1."
        if ($PSCmdlet.ShouldProcess($Cms.MySqlTaskName, 'Register elevated on-demand task')) {
            Register-ScheduledTask -TaskName $Cms.MySqlTaskName -Description $mDesc -Action $mAction -Principal $mPrincipal -Settings $mSettings -Force | Out-Null
            Export-ScheduledTask -TaskName $Cms.MySqlTaskName | Set-Content -Encoding unicode (Join-Path $backupDir "$($Cms.MySqlTaskName).xml")
            Write-CmsLog 'OK' "Registered $($Cms.MySqlTaskName) (on demand, elevated, action: sc.exe start $($Cms.MySqlService))."
        }
    }

    if ($StartNow) {
        Start-ScheduledTask -TaskName $Cms.TaskName
        Write-CmsLog 'OK' "Started $($Cms.TaskName); the monitor now follows XAMPP Apache."
    }
    Write-CmsLog 'OK' "Done. Start Apache in the XAMPP Control Panel and open $($Cms.PrimaryOrigin). Log: $logFile"
    exit 0
} catch {
    Write-CmsLog 'FAIL' $_.Exception.Message
    if ($ForUser) { Start-Sleep -Seconds 8 }   # keep the elevated window readable
    exit 1
}
