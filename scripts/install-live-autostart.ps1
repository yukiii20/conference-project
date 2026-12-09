<#
.SYNOPSIS
  Starts the live Docker copy (http://localhost:8080) when you sign in to Windows. Only for your account; no
  administrator rights. Remove it again with -Remove.

      powershell -ExecutionPolicy Bypass -File scripts\install-live-autostart.ps1 [-Remove]
#>
param([switch]$Remove)
$name = 'ConferenceCMS-DockerLive'
if ($Remove) {
    Unregister-ScheduledTask -TaskName $name -Confirm:$false -ErrorAction SilentlyContinue
    Write-Host 'Automatic start removed.'; exit 0
}
$log = Join-Path $env:LOCALAPPDATA 'ConferenceCMS\live\autostart.log'
# wscript + launch-hidden.vbs -> live-autostart.ps1 (hidden). The exit code reaches Task Scheduler: an attempt that
# fails, or is cut off as on 2026-12-09 (0xC000013A one second after sign-in), is retried 3 times, 2 minutes apart.
# The attempt is only a success when http://localhost:8080/api/health answers 200.
$vbs = Join-Path $PSScriptRoot 'launch-hidden.vbs'
$action = New-ScheduledTaskAction -Execute "$env:SystemRoot\System32\wscript.exe" -Argument ('//B //NoLogo "{0}" live-autostart.ps1' -f $vbs) -WorkingDirectory (Split-Path $PSScriptRoot -Parent)
$trigger = New-ScheduledTaskTrigger -AtLogOn -User "$env:USERDOMAIN\$env:USERNAME"
$trigger.Delay = 'PT1M'   # let Windows finish signing in first
$settings = New-ScheduledTaskSettingsSet -AllowStartIfOnBatteries -DontStopIfGoingOnBatteries -MultipleInstances IgnoreNew `
    -ExecutionTimeLimit (New-TimeSpan -Minutes 15) -RestartCount 3 -RestartInterval (New-TimeSpan -Minutes 2)
$principal = New-ScheduledTaskPrincipal -UserId "$env:USERDOMAIN\$env:USERNAME" -LogonType Interactive -RunLevel Limited
Register-ScheduledTask -TaskName $name -Action $action -Trigger $trigger -Settings $settings -Principal $principal -Force | Out-Null
Write-Host "The live copy will start one minute after you sign in (retried up to 3 times). Log: $log"
