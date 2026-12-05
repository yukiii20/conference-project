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
$script = Join-Path $PSScriptRoot 'scalable.ps1'
$log = Join-Path $env:LOCALAPPDATA 'ConferenceCMS\live\autostart.log'
$action = New-ScheduledTaskAction -Execute 'powershell.exe' -Argument ("-NoProfile -WindowStyle Hidden -ExecutionPolicy Bypass -Command `"& '{0}' -Live start -WaitForDocker *> '{1}'`"" -f $script, $log)
$trigger = New-ScheduledTaskTrigger -AtLogOn -User "$env:USERDOMAIN\$env:USERNAME"
$trigger.Delay = 'PT1M'   # let Windows finish signing in first
$settings = New-ScheduledTaskSettingsSet -AllowStartIfOnBatteries -DontStopIfGoingOnBatteries -ExecutionTimeLimit (New-TimeSpan -Minutes 15)
$principal = New-ScheduledTaskPrincipal -UserId "$env:USERDOMAIN\$env:USERNAME" -LogonType Interactive -RunLevel Limited
Register-ScheduledTask -TaskName $name -Action $action -Trigger $trigger -Settings $settings -Principal $principal -Force | Out-Null
Write-Host "The live copy will start one minute after you sign in. Log: $log"
