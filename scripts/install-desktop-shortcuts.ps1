<#
.SYNOPSIS
  Creates the desktop folder "Conference CMS" with shortcuts for daily operation of the operational CMS
  (http://localhost:8080). Safe to run again; it only (re)writes the shortcuts in that folder.
      powershell -ExecutionPolicy Bypass -File scripts\install-desktop-shortcuts.ps1
#>
$root = Split-Path $PSScriptRoot -Parent
$folder = Join-Path ([Environment]::GetFolderPath('Desktop')) 'Conference CMS'
New-Item -ItemType Directory -Force -Path $folder | Out-Null
$shell = New-Object -ComObject WScript.Shell
$ps = Join-Path $env:SystemRoot 'System32\WindowsPowerShell\v1.0\powershell.exe'
$icons = Join-Path $env:SystemRoot 'System32\imageres.dll'

function New-Shortcut([string]$Name, [string]$Target, [string]$Arguments, [string]$Description, [int]$Icon) {
    $lnk = $shell.CreateShortcut((Join-Path $folder "$Name.lnk"))
    $lnk.TargetPath = $Target
    $lnk.Arguments = $Arguments
    $lnk.WorkingDirectory = $root
    $lnk.Description = $Description
    $lnk.IconLocation = "$icons,$Icon"
    $lnk.Save()
}
$file = { param($script) "-NoProfile -ExecutionPolicy Bypass -File `"$(Join-Path $root $script)`"" }

New-Shortcut 'Start CMS'   $ps (& $file 'scripts\start-and-open-cms.ps1') 'Checks Docker, starts the CMS, opens it when healthy' 101
New-Shortcut 'Stop CMS'    (Join-Path $root 'stop-live.bat')    '' 'Stops the CMS; data is kept (the email worker finishes its message)' 100
New-Shortcut 'Restart CMS' (Join-Path $root 'restart-live.bat') '' 'Restarts every part of the CMS' 228
New-Shortcut 'CMS Status'  (Join-Path $root 'status-live.bat')  '' 'Containers, memory, health and the last backup' 76
New-Shortcut 'Check Email' (Join-Path $root 'email-live.bat')   '' 'Brevo connection, recipient policy, queue and worker; sends nothing' 15
New-Shortcut 'Backup CMS'  (Join-Path $root 'backup-live.bat')  '' 'Backs up database and files now and proves the backup restores' 1010
New-Shortcut 'View Logs'   (Join-Path $root 'logs-live.bat')    '' 'Last 200 log lines of every part' 102
New-Shortcut 'Open Grafana' $ps (& $file 'scripts\open-grafana.ps1') 'Starts monitoring if needed and opens Grafana' 150
# "Open CMS" is a web link.
[IO.File]::WriteAllText((Join-Path $folder 'Open CMS.url'), "[InternetShortcut]`r`nURL=http://localhost:8080/`r`nIconFile=$icons`r`nIconIndex=1`r`n")
Get-ChildItem $folder | ForEach-Object { $_.Name }
Write-Host "Shortcuts are in: $folder" -ForegroundColor Green
