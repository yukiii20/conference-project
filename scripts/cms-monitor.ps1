<#
.SYNOPSIS
  Follows XAMPP Apache: starts the Conference CMS when Apache starts, supervises it while Apache
  runs, and stops the CMS servers it manages when Apache stops.

.DESCRIPTION
  Started hidden at sign-in by the scheduled task ConferenceCMS-XamppMonitor
  (install-xampp-autostart.ps1). One instance per user (lock file). It polls cheaply (is httpd.exe
  running?) every few seconds and:
  - Apache starts  -> clears any stop-cms hold and runs start-cms.ps1 (MySQL80 check/start, Laravel
                      API, Vite, health and origin checks). A failed start is retried with backoff
                      (30 s .. 10 min, at most 6 attempts, then it waits for the next Apache start).
  - Apache running -> every 15 s checks that the managed servers answer; a server that stopped or
                      stops answering 3 checks in a row is restarted (at most 5 times per 30 min per
                      server, with 5 s .. 2 min backoff). A stopped MySQL80 is started (with backoff).
                      Servers started by hand or unrelated programs are never touched.
  - Apache stopped for ~9 s (debounced, so an Apache restart is not a stop) -> runs
                      stop-cms.ps1 -NoHold: stops only the servers these scripts started. MySQL keeps
                      running.
  Log: logs\cms\monitor-*.log (errors also in logs\cms\errors.log).
  To stop the monitor: uninstall-xampp-autostart.ps1, or create .local-run\cms-monitor-stop.flag.
#>
[CmdletBinding()]
param(
    [ValidateRange(1, 60)][int]$PollSeconds = 3,
    [ValidateRange(1, 20)][int]$DownPolls = 3,
    [ValidateRange(5, 300)][int]$SuperviseSeconds = 15
)

. (Join-Path $PSScriptRoot 'cms-common.ps1')
$ErrorActionPreference = 'Continue'   # a monitor must survive transient errors
$logFile = Start-CmsLog 'monitor'

$monitorLock = Enter-CmsFileLock $Cms.MonitorLockFile 0
if ($null -eq $monitorLock) { Write-CmsLog 'INFO' 'Another monitor is already running for this project; exiting.'; Remove-Item $logFile -ErrorAction SilentlyContinue; exit 0 }
Remove-Item -LiteralPath $Cms.MonitorStopFlag -Force -ErrorAction SilentlyContinue
Write-CmsLog 'STEP' ("XAMPP monitor started (PID {0}, user {1}); polling Apache every {2} s." -f $PID, [Environment]::UserName, $PollSeconds)

$ps = Join-Path $env:WINDIR 'System32\WindowsPowerShell\v1.0\powershell.exe'
function Invoke-CmsScript([string]$name, [string[]]$extra) {
    $args2 = @('-NoProfile', '-NonInteractive', '-ExecutionPolicy', 'Bypass', '-File', (Join-Path $PSScriptRoot $name)) + $extra
    & $ps @args2 *> $null
    return $LASTEXITCODE
}

$php = Resolve-CmsTool 'php'; $node = Resolve-CmsTool 'node'
$components = Get-CmsComponents $php $node

$apacheUp = $false; $downCount = 0
$needStart = $false; $startFailures = 0; $nextStart = [datetime]::MinValue
$startBackoff = @(30, 60, 120, 300, 600, 600)
$restartBackoff = @(5, 15, 30, 60, 120)
$nextSupervise = [datetime]::MinValue
$nextMySql = [datetime]::MinValue
$misses = @{}; $restarts = @{}; $nextRestart = @{}; $lastKind = @{}
foreach ($c in $components) { $misses[$c.name] = 0; $restarts[$c.name] = New-Object System.Collections.Generic.List[datetime]; $nextRestart[$c.name] = [datetime]::MinValue; $lastKind[$c.name] = '' }
$jobStarts = New-Object System.Collections.Generic.List[datetime]; $jobsGaveUp = $false
$lastBeat = Get-Date

function Invoke-Supervise {
    # MySQL first: the API cannot work without it.
    $m = Get-CmsMySqlState
    if (-not ($m.Status -eq 'Running' -and $m.Protocol)) {
        if ((Get-Date) -ge $script:nextMySql) {
            Write-CmsLog 'WARN' "MySQL $($Cms.MySqlService) is $($m.Status) / not accepting connections; trying to start it."
            if (-not (Start-CmsMySql 60)) { $script:nextMySql = (Get-Date).AddSeconds(120) }
        }
    }
    $lock = Enter-CmsFileLock $Cms.LockFile 0
    if ($null -eq $lock) { return }   # a start/stop script is working; check again next round
    try {
        foreach ($c in $components) {
            $s = Get-CmsComponentState $c
            if ($s.kind -ne $lastKind[$c.name] -and $s.kind -in @('untracked', 'conflict')) {
                Write-CmsLog 'WARN' ("{0}: port {1} is held by a process these scripts did not start ({2}); it is left alone." -f $c.label, $c.port, (Format-ProcessForLog $s.owner))
            }
            $lastKind[$c.name] = $s.kind
            if ($s.kind -in @('untracked', 'conflict')) { $misses[$c.name] = 0; continue }
            if ($s.kind -eq 'tracked') {
                $r = Invoke-CmsHttp $c.healthUrl 'GET' @{} $null 10
                # Liveness only: any HTTP answer from the API (it reports database problems itself).
                $alive = if ($c.name -eq 'backend') { $r.Status -gt 0 } else { $r.Status -eq 200 }
                if ($alive) { $misses[$c.name] = 0; continue }
                $misses[$c.name]++
                Write-CmsLog 'WARN' ("{0} (PID {1}) did not answer; consecutive misses: {2}/3" -f $c.label, $s.owner.ProcessId, $misses[$c.name])
                if ($misses[$c.name] -lt 3) { continue }
            } else {
                Write-CmsLog 'WARN' ("{0} is not running (port {1} free)." -f $c.label, $c.port)
            }
            # Restart, bounded.
            $now = Get-Date
            $recent = @($restarts[$c.name] | Where-Object { $_ -gt $now.AddMinutes(-30) })
            if ($recent.Count -ge 5) {
                if ($nextRestart[$c.name] -ne [datetime]::MaxValue) { Write-CmsLog 'FAIL' ("{0}: 5 restarts in 30 min; giving up until Apache is restarted or start-cms is run. See the {1}-*.log files." -f $c.label, $c.logPrefix) }
                $nextRestart[$c.name] = [datetime]::MaxValue
                continue
            }
            if ($now -lt $nextRestart[$c.name]) { continue }
            $tracked = @(Read-CmsState | Where-Object { $_.name -eq $c.name }) | Select-Object -First 1
            if ($tracked) { [void](Stop-TrackedEntry $tracked) }
            Start-Sleep -Milliseconds 500
            if ($null -ne (Get-PortOwner $c.port)) { Write-CmsLog 'WARN' "$($c.label): port $($c.port) is still in use; restart postponed."; continue }
            Write-CmsLog 'INFO' ("Restarting {0} (attempt {1} in the last 30 min)." -f $c.label, ($recent.Count + 1))
            $restarts[$c.name].Add($now)
            $ok = Start-CmsComponent $c
            $misses[$c.name] = 0
            $nextRestart[$c.name] = if ($ok) { [datetime]::MinValue } else { $now.AddSeconds($restartBackoff[[Math]::Min($recent.Count, $restartBackoff.Count - 1)]) }
        }
        # Background jobs: restart one that exited (at most 5 starts per 30 min), stop disabled ones.
        $plan = Get-CmsJobPlan
        $missing = @($plan.jobs | Where-Object { -not (Get-CmsJobProcess $_) })
        $stale = @(Read-CmsState | Where-Object { $Cms.JobNames -contains $_.name -and $plan.jobs -notcontains $_.name })
        if ($missing.Count -gt 0 -or $stale.Count -gt 0) {
            $recentJobs = @($script:jobStarts | Where-Object { $_ -gt (Get-Date).AddMinutes(-30) })
            if ($missing.Count -gt 0 -and $recentJobs.Count -ge 5) {
                if (-not $script:jobsGaveUp) { Write-CmsLog 'FAIL' ("Background job(s) {0} keep stopping; giving up until Apache is restarted or start-cms is run. See logs\cms\scheduler-*.log / email-worker-*.log." -f ($missing -join ', ')); $script:jobsGaveUp = $true }
            } else {
                if ($missing.Count -gt 0) { Write-CmsLog 'WARN' ("Background job(s) not running: {0}; starting." -f ($missing -join ', ')); $script:jobStarts.Add((Get-Date)) }
                [void](Sync-CmsJobs $php -Quiet)
            }
        }
    } finally { $lock.Dispose() }
}

function Reset-Supervision {
    foreach ($c in $components) { $misses[$c.name] = 0; $restarts[$c.name].Clear(); $nextRestart[$c.name] = [datetime]::MinValue; $lastKind[$c.name] = '' }
    $script:jobStarts.Clear(); $script:jobsGaveUp = $false
}

while ($true) {
    try {
        if (Test-Path -LiteralPath $Cms.MonitorStopFlag) {
            Remove-Item -LiteralPath $Cms.MonitorStopFlag -Force -ErrorAction SilentlyContinue
            Write-CmsLog 'INFO' 'Stop flag found; monitor exiting (the CMS servers are left as they are).'
            break
        }

        $apache = Get-CmsApache
        if ($apache) {
            $downCount = 0
            if (-not $apacheUp) {
                $apacheUp = $true
                Write-CmsLog 'STEP' ("Apache is running (PID {0}): starting the Conference CMS." -f $apache.ProcessId)
                Remove-Item -LiteralPath $Cms.HoldFlag -Force -ErrorAction SilentlyContinue
                $needStart = $true; $startFailures = 0; $nextStart = Get-Date
                Reset-Supervision
            }
        } elseif ($apacheUp) {
            $downCount++
            if ($downCount -ge $DownPolls) {
                $apacheUp = $false; $needStart = $false
                Write-CmsLog 'STEP' 'Apache stopped: stopping the CMS servers this mechanism manages (MySQL keeps running).'
                $rc = Invoke-CmsScript 'stop-cms.ps1' @('-NoHold', '-Caller', 'monitor')
                Write-CmsLog $(if ($rc -eq 0) { 'OK' } else { 'FAIL' }) ("stop-cms finished (exit {0}). Waiting for Apache to start again." -f $rc)
            }
        }

        $held = Test-Path -LiteralPath $Cms.HoldFlag
        if ($apacheUp -and -not $held) {
            $now = Get-Date
            if ($needStart) {
                if ($now -ge $nextStart) {
                    $rc = Invoke-CmsScript 'start-cms.ps1' @('-Caller', 'monitor')
                    if ($rc -eq 0) {
                        $needStart = $false; $startFailures = 0
                        Write-CmsLog 'OK' "Conference CMS is running: $($Cms.PrimaryOrigin)"
                        $nextSupervise = $now.AddSeconds($SuperviseSeconds)
                    } else {
                        $startFailures++
                        if ($startFailures -ge $startBackoff.Count) {
                            $needStart = $false
                            Write-CmsLog 'FAIL' "start-cms failed $startFailures times; giving up until Apache is started again. See the start-*.log files."
                        } else {
                            $delay = $startBackoff[$startFailures - 1]
                            $nextStart = $now.AddSeconds($delay)
                            Write-CmsLog 'WARN' "start-cms failed (exit $rc, attempt $startFailures); retrying in $delay s. See the newest start-*.log."
                        }
                    }
                }
            } elseif ($startFailures -eq 0 -and $now -ge $nextSupervise) {
                Invoke-Supervise
                $nextSupervise = (Get-Date).AddSeconds($SuperviseSeconds)
            }
        }

        if (((Get-Date) - $lastBeat).TotalMinutes -ge 30) {
            Write-CmsLog 'INFO' ("heartbeat: Apache {0}, hold {1}" -f $(if ($apacheUp) { 'running' } else { 'stopped' }), $held)
            $lastBeat = Get-Date
        }
    } catch {
        Write-CmsLog 'WARN' ("monitor loop error (continuing): {0}" -f $_.Exception.Message)
    }
    Start-Sleep -Seconds $PollSeconds
}

$monitorLock.Dispose()
exit 0
