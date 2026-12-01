<#
.SYNOPSIS
  Stops the Conference CMS servers (Laravel API and Vite) that these scripts started.

.DESCRIPTION
  A process is stopped only if its PID, creation time and command line all still match what was
  recorded when it started, so unrelated programs (including ones that reused a PID) are never
  touched. MySQL and Apache are never stopped.

  By default this also sets a "keep stopped" hold, so the XAMPP monitor does not start the servers
  again while Apache keeps running. The hold ends when you run start-cms or the next time Apache is
  started. CMS servers started by hand (e.g. "php artisan serve") are listed, and stopped only with
  -IncludeUntracked.

.PARAMETER NoHold
  Do not set the hold (the monitor may start the servers again while Apache runs).
.PARAMETER IncludeUntracked
  Also stop CMS servers on ports 4237/5276 that were started outside these scripts.
#>
[CmdletBinding()]
param(
    [switch]$NoHold,
    [switch]$IncludeUntracked,
    [string]$Caller = 'manual'
)

. (Join-Path $PSScriptRoot 'cms-common.ps1')
$logFile = Start-CmsLog 'stop'
Write-CmsLog 'STEP' "stop-cms (caller $Caller, log $logFile)"

$lock = Enter-CmsFileLock $Cms.LockFile 120
if ($null -eq $lock) { Write-CmsLog 'FAIL' 'Another start/stop operation is still running after 120 s; try again shortly.'; exit 1 }
try {
    if (-not $NoHold) {
        Set-Content -LiteralPath $Cms.HoldFlag -Value (Get-Date -Format o) -Encoding ascii
        Write-CmsLog 'INFO' 'Hold set: the XAMPP monitor will not restart the servers until start-cms runs or Apache is started again.'
    }
    Stop-CmsManaged

    foreach ($pair in @(@($Cms.BackendPort, ${function:Test-IsCmsBackend}, 'Laravel API'), @($Cms.FrontendPort, ${function:Test-IsCmsFrontend}, 'React (Vite)'))) {
        $owner = Get-PortOwner $pair[0]
        if ($null -eq $owner) { continue }
        if (& $pair[1] $owner) {
            if ($IncludeUntracked) {
                Stop-CmsProcessTree ([int]$owner.ProcessId)
                Write-CmsLog 'OK' ("{0} (started outside these scripts) stopped: {1}" -f $pair[2], (Format-ProcessForLog $owner))
            } else {
                Write-CmsLog 'WARN' ("{0} is still running but was not started by these scripts, so it was left alone (use -IncludeUntracked to stop it): {1}" -f $pair[2], (Format-ProcessForLog $owner))
            }
        } else {
            Write-CmsLog 'INFO' ("port {0} is used by an unrelated program, left alone: {1}" -f $pair[0], (Format-ProcessForLog $owner))
        }
    }
} finally {
    $lock.Dispose()
}
Write-CmsLog 'OK' 'stop-cms finished. MySQL and Apache were not touched.'
exit 0
