<#
.SYNOPSIS
  Reports the state of the Conference CMS local stack. Changes nothing and prints no secrets.
  Exit code 0 when http://localhost is fully usable, 1 otherwise.
#>
[CmdletBinding()]
param()

. (Join-Path $PSScriptRoot 'cms-common.ps1')
$problems = 0
function Show([string]$label, [string]$state, [string]$detail, [string]$level = 'OK') {
    $color = switch ($level) { 'OK' { 'Green' } 'WARN' { 'Yellow' } 'FAIL' { 'Red' } default { 'Gray' } }
    Write-Host ('{0,-20}' -f $label) -NoNewline
    Write-Host ('{0,-12}' -f $state) -ForegroundColor $color -NoNewline
    Write-Host $detail
    if ($level -eq 'FAIL') { $script:problems++ }
}

Write-Host ''
Write-Host "Conference CMS status  $(Get-Date -Format 'yyyy-MM-dd HH:mm:ss')" -ForegroundColor Cyan
Write-Host ('-' * 78)

# Apache
$apache = Get-CmsApache
if ($apache) { Show 'Apache (XAMPP)' 'RUNNING' ("PID {0} on port {1}" -f $apache.ProcessId, $Cms.ApachePort) }
else {
    $p80 = Get-PortOwner $Cms.ApachePort
    if ($p80) { Show 'Apache (XAMPP)' 'CONFLICT' ("port {0} held by {1}" -f $Cms.ApachePort, (Format-ProcessForLog $p80)) 'FAIL' }
    else { Show 'Apache (XAMPP)' 'STOPPED' 'start it in the XAMPP Control Panel' 'FAIL' }
}

# MySQL
$m = Get-CmsMySqlState
if ($m.Xampp.Count -gt 0) { Show 'XAMPP MySQL' 'RUNNING' 'must not run: stop it in the XAMPP Control Panel' 'FAIL' }
if ($m.Status -eq 'Running' -and $m.Protocol) { Show "MySQL ($($Cms.MySqlService))" 'RUNNING' ("service running, accepting connections on {0}" -f $Cms.MySqlPort) }
elseif ($m.Status -eq 'Running') { Show "MySQL ($($Cms.MySqlService))" 'NOT READY' ("service running but port {0}: {1}" -f $Cms.MySqlPort, (Format-ProcessForLog $m.Owner)) 'FAIL' }
else { Show "MySQL ($($Cms.MySqlService))" $m.Status.ToUpper() 'the service is not running' 'FAIL' }

# Laravel / React
$php = Resolve-CmsTool 'php'; $node = Resolve-CmsTool 'node'
$hold = Test-Path $Cms.HoldFlag
foreach ($c in (Get-CmsComponents $php $node)) {
    $s = Get-CmsComponentState $c
    switch ($s.kind) {
        'tracked'   { Show $c.label 'RUNNING' ("PID {0} on 127.0.0.1:{1} (managed)" -f $s.owner.ProcessId, $c.port) }
        'untracked' { Show $c.label 'RUNNING' ("PID {0} on 127.0.0.1:{1} (started by hand, not managed)" -f $s.owner.ProcessId, $c.port) 'WARN' }
        'conflict'  { Show $c.label 'CONFLICT' ("port {0} held by {1}" -f $c.port, (Format-ProcessForLog $s.owner)) 'FAIL' }
        'free'      { Show $c.label 'STOPPED' $(if ($hold) { 'held stopped by stop-cms (run start-cms or restart Apache)' } else { "port $($c.port) free" }) 'FAIL' }
    }
}

# API health and database connectivity (through the application's own connection)
$h = Invoke-CmsHttp "$($Cms.ApiUrl)/api/health" 'GET' @{} $null 5
$json = $null; try { $json = $h.Body | ConvertFrom-Json } catch { }
if ($h.Status -eq 200 -and $json.ok) { Show 'API health' 'OK' "$($Cms.ApiUrl)/api/health" } else { Show 'API health' 'FAIL' ("HTTP {0}" -f $h.Status) 'FAIL' }
if ($json -and $json.database.ok) { Show 'Database' 'CONNECTED' ("via the API, {0} ms" -f $json.database.latency_ms) }
else { Show 'Database' 'UNKNOWN' 'the API did not report a database connection' 'FAIL' }
# Which database backend-php\.env names, and whether this machine is pinned to it (no secrets read).
$cfgDb = Read-DotEnvValue (Join-Path $Cms.Backend '.env') 'DB_NAME'
$pinDb = if (Test-Path -LiteralPath $Cms.ExpectedDbFile) { (Get-Content -LiteralPath $Cms.ExpectedDbFile -TotalCount 1).Trim() } else { $null }
if ($pinDb -and $pinDb -ne $cfgDb) { Show 'Database name' 'MISMATCH' ".env names $cfgDb but this machine is pinned to $pinDb" 'FAIL' }
elseif ($pinDb) { Show 'Database name' 'PINNED' "$cfgDb (working database)" }
else { Show 'Database name' 'NOT PINNED' "$cfgDb (see DATABASE_SETUP.md)" }

# Through Apache
if ($apache) {
    $page = Invoke-CmsHttp "$($Cms.PrimaryOrigin)/" 'GET' @{} $null 5
    $api = Invoke-CmsHttp "$($Cms.PrimaryOrigin)/api/health" 'GET' @{} $null 5
    if ($page.Status -eq 200 -and $page.Body -match 'id="root"' -and $api.Status -eq 200) { Show 'http://localhost' 'OK' 'app and API reachable through Apache' }
    else { Show 'http://localhost' 'FAIL' ("page HTTP {0}, API HTTP {1}" -f $page.Status, $api.Status) 'FAIL' }
}

# Things that must not run
$forbidden = @(Get-CmsForbiddenProcesses)
if ($forbidden.Count -eq 0) { Show 'Unmanaged workers' 'NONE' 'no unmanaged email worker/scheduler and no Node reference backend running' }
else { foreach ($f in $forbidden) { Show 'Must not run' 'RUNNING' (Format-ProcessForLog $f) 'FAIL' } }

# Managed background jobs (scheduler, email worker): only on the pinned working database
$plan = Get-CmsJobPlan
if (-not $plan.eligible) { Show 'Background jobs' 'OFF' $plan.reason }
else {
    foreach ($j in $Cms.JobNames) {
        $p = Get-CmsJobProcess $j
        if ($plan.jobs -contains $j) {
            $detail = if ($j -eq 'email-worker') { "only email queued at or after $($plan.cutoff)" } else { 'announcements, reminders, cleanup' }
            if ($p) { Show $j 'RUNNING' ("PID {0}; {1}" -f $p.ProcessId, $detail) } else { Show $j 'STOPPED' "enabled but not running ($detail)" 'FAIL' }
        } else { Show $j 'OFF' (($plan.notes | Where-Object { $_ -like "*$($j -replace '-', ' ')*" -or $_ -like "*$j*" }) -join '; ') }
    }
}

# Automatic startup
$task = Get-ScheduledTask -TaskName $Cms.TaskName -ErrorAction SilentlyContinue
$monitorAlive = $false
$probe = Enter-CmsFileLock $Cms.MonitorLockFile 0
if ($probe) { $probe.Dispose() } else { $monitorAlive = $true }
if ($null -eq $task) { Show 'Auto-start' 'NOT SET' 'run install-xampp-autostart.ps1 to start the CMS with Apache' 'WARN' }
elseif ($monitorAlive) { Show 'Auto-start' 'ACTIVE' ("task {0}: monitor is watching Apache" -f $Cms.TaskName) }
else { Show 'Auto-start' 'IDLE' ("task {0} is {1} but the monitor is not running (sign out/in, or Start-ScheduledTask {0})" -f $Cms.TaskName, $task.State) 'WARN' }
$mysqlTask = Get-ScheduledTask -TaskName $Cms.MySqlTaskName -ErrorAction SilentlyContinue
Show 'MySQL helper task' $(if ($mysqlTask) { 'INSTALLED' } else { 'NOT SET' }) $(if ($mysqlTask) { "$($Cms.MySqlTaskName) can start $($Cms.MySqlService) if it is stopped" } else { 'a stopped MySQL80 must be started by hand' }) $(if ($mysqlTask) { 'OK' } else { 'INFO' })

Write-Host ('-' * 78)
Write-Host "Application : $($Cms.PrimaryOrigin)   (also $($Cms.ExtraOrigins -join ', '))"
Write-Host "Logs        : $($Cms.LogDir)  (monitor-*, start-*, stop-*, php-*, vite-*, errors.log)"
$lastErr = Get-Content -LiteralPath $Cms.ErrorLog -Tail 1 -ErrorAction SilentlyContinue
if ($lastErr) { Write-Host "Last error  : $lastErr" -ForegroundColor DarkYellow }
Write-Host ''
if ($problems -gt 0) { Write-Host "$problems problem(s) found." -ForegroundColor Red; exit 1 }
Write-Host 'Everything is running.' -ForegroundColor Green
exit 0
