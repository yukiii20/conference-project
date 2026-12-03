<#
.SYNOPSIS
  Copies the project out of OneDrive so passwords, the Brevo key and uploads are not sent to the cloud.

.DESCRIPTION
      powershell -ExecutionPolicy Bypass -File scripts\move-out-of-onedrive.ps1 -CheckOnly
      powershell -ExecutionPolicy Bypass -File scripts\move-out-of-onedrive.ps1

  Default destination: %USERPROFILE%\Projects\conference-project (readable only by you, SYSTEM and
  Administrators). Quit OneDrive first (its icon near the clock > Pause or Quit).

  It stops the CMS, copies everything, checks the copy, points the XAMPP startup task at the new folder
  (Windows asks for permission) and starts the CMS from there. The old folder is NOT deleted: check the
  application first, then delete it yourself and empty the OneDrive recycle bin. The database is not touched.
  If anything fails before the startup task is changed, the CMS is started again from the old folder.
#>
[CmdletBinding()]
param([string]$Destination = (Join-Path $env:USERPROFILE 'Projects\conference-project'), [switch]$CheckOnly)

$ErrorActionPreference = 'Stop'
. (Join-Path $PSScriptRoot 'cms-common.ps1')
$source = $Cms.Root
$Destination = [IO.Path]::GetFullPath($Destination)

$problems = @()
if ($source -notmatch '[\\/]OneDrive[^\\/]*[\\/]') { $problems += 'This project is not inside OneDrive; there is nothing to move.' }
if ($Destination -match '[\\/]OneDrive[^\\/]*([\\/]|$)') { $problems += "The destination is inside OneDrive too: $Destination" }
if ("$Destination\".StartsWith("$source\", [StringComparison]::OrdinalIgnoreCase)) { $problems += 'The destination is inside the project itself.' }
if (Test-Path -LiteralPath $Destination) { $problems += "The destination already exists: $Destination" }
$online = @(Get-ChildItem -LiteralPath $source -Recurse -File -Force -ErrorAction SilentlyContinue | Where-Object { ([int]$_.Attributes -band 0x400000) -ne 0 })
if ($online.Count -gt 0) { $problems += "$($online.Count) file(s) exist only in the cloud (first: $($online[0].FullName)). Start OneDrive, right-click the folder > Always keep on this device, wait, then retry." }
$bytes = (Get-ChildItem -LiteralPath $source -Recurse -File -Force -ErrorAction SilentlyContinue | Measure-Object Length -Sum).Sum
$free = (Get-PSDrive ([IO.Path]::GetPathRoot($Destination).Substring(0, 1))).Free
if ($free -lt $bytes * 1.2) { $problems += 'Not enough free disk space.' }
$oneDrive = [bool](Get-Process OneDrive -ErrorAction SilentlyContinue)
if ($oneDrive -and -not $CheckOnly) { $problems += 'OneDrive is running. Quit it first so it does not upload files during the move.' }

Write-Host ("From: {0}`nTo:   {1}`nSize: {2:N1} GB; OneDrive running: {3}" -f $source, $Destination, ($bytes / 1GB), $oneDrive)
if ($problems) { $problems | ForEach-Object { Write-Host "  PROBLEM  $_" -ForegroundColor Red }; exit 1 }
if ($CheckOnly) { Write-Host 'Ready to move. Nothing was changed.' -ForegroundColor Green; exit 0 }

$switched = $false
try {
    Write-Host '==> Stopping the CMS'
    Set-Content -LiteralPath $Cms.MonitorStopFlag -Value 'move' -Encoding ascii
    for ($i = 0; $i -lt 60 -and (Get-ScheduledTask -TaskName $Cms.TaskName -ErrorAction SilentlyContinue).State -eq 'Running'; $i++) { Start-Sleep 1 }
    & powershell -NoProfile -ExecutionPolicy Bypass -File (Join-Path $source 'scripts\stop-cms.ps1') | Out-Host
    if ($LASTEXITCODE -ne 0) { throw 'The CMS could not be stopped.' }

    Write-Host '==> Copying (this can take several minutes)'
    # /COPY:DAT keeps file times: the database pin's creation time is the email worker's cutoff.
    & robocopy $source $Destination /E /COPY:DAT /DCOPY:T /XJ /R:2 /W:2 /MT:16 /NFL /NDL /NP /NJH | Out-Host
    if ($LASTEXITCODE -ge 8) { throw "robocopy reported an error ($LASTEXITCODE)." }
    foreach ($f in 'backend-php\.env', 'backend-php\.env.local-db', '.local-run\expected-database.txt', 'backend-php\vendor\autoload.php', '.git\HEAD') {
        $a = Join-Path $source $f; $b = Join-Path $Destination $f
        if ((Test-Path -LiteralPath $a) -and ((Get-FileHash -LiteralPath $a).Hash -ne (Get-FileHash -LiteralPath $b).Hash)) { throw "$f was not copied correctly." }
    }
    # Runtime state of the old location must not follow.
    foreach ($f in 'cms-state.json', 'cms-monitor.lock', 'cms-start.lock') { Remove-Item -LiteralPath (Join-Path $Destination ".local-run\$f") -Force -ErrorAction SilentlyContinue }

    Write-Host '==> Pointing the XAMPP startup task at the new folder (Windows asks for permission)'
    & powershell -NoProfile -ExecutionPolicy Bypass -File (Join-Path $Destination 'scripts\install-xampp-autostart.ps1') -Force -StartNow | Out-Host
    if ($LASTEXITCODE -ne 0) { throw 'The startup task was not changed.' }
    $switched = $true
    & powershell -NoProfile -ExecutionPolicy Bypass -File (Join-Path $Destination 'scripts\start-cms.ps1') | Out-Host
} finally {
    if (-not $switched) {
        Write-Host 'The move did not finish; starting the CMS from the old folder again.' -ForegroundColor Yellow
        Remove-Item -LiteralPath $Cms.MonitorStopFlag -Force -ErrorAction SilentlyContinue
        & powershell -NoProfile -ExecutionPolicy Bypass -File (Join-Path $source 'scripts\start-cms.ps1') | Out-Host
        Start-ScheduledTask -TaskName $Cms.TaskName -ErrorAction SilentlyContinue
    }
}
Write-Host ''
Write-Host "Done. The CMS now runs from $Destination" -ForegroundColor Green
Write-Host 'Next: check http://localhost, then delete the old folder and empty the OneDrive recycle bin (also at onedrive.com).'
Write-Host 'If OneDrive had already uploaded the old folder, replace the Brevo API key and the database passwords (SECURITY_AUDIT.md section 3).'
