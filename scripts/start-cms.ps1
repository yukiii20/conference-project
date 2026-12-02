<#
.SYNOPSIS
  Starts the Conference CMS local stack: Laravel/PHP API on 127.0.0.1:4237 and the React/Vite
  frontend on 127.0.0.1:5276, served at http://localhost through the existing XAMPP Apache proxy.

.DESCRIPTION
  Normally you do not run this: the XAMPP monitor (cms-monitor.ps1, installed by
  install-xampp-autostart.ps1) runs it when Apache starts. Run it by hand to recover.
  Safe to run repeatedly: running components are detected and never duplicated, and a port held by
  an unrelated program is reported, never terminated.
  - MySQL: the existing MySQL80 service only (started if stopped and permitted); never XAMPP MySQL.
  - Never starts the Node/Express backend, email workers or the scheduler; never uses test mode.
  - Servers run hidden, bound to 127.0.0.1, with the settings in scripts\cms-common.ps1.
  - Clears a "keep stopped" hold left by stop-cms.ps1.
  - Logs: logs\cms\start-*.log, server output in logs\cms\php-*.log and vite-*.log.

.PARAMETER CheckOnly
  Run the pre-flight checks only; start nothing.
.PARAMETER Caller
  Recorded in the log (the monitor passes "monitor").
#>
[CmdletBinding()]
param(
    [switch]$CheckOnly,
    [string]$Caller = 'manual'
)

. (Join-Path $PSScriptRoot 'cms-common.ps1')
$logFile = Start-CmsLog 'start'
$failures = New-Object System.Collections.Generic.List[string]
$warnings = New-Object System.Collections.Generic.List[string]
function Fail([string]$m) { Write-CmsLog 'FAIL' $m; $script:failures.Add($m) }
function Warn([string]$m) { Write-CmsLog 'WARN' $m; $script:warnings.Add($m) }

Write-CmsLog 'STEP' ("start-cms (caller {0}, user {1}, log {2})" -f $Caller, [Environment]::UserName, $logFile)

$lock = Enter-CmsFileLock $Cms.LockFile 120
if ($null -eq $lock) { Write-CmsLog 'FAIL' 'Another start/stop operation is still running after 120 s; try again shortly.'; exit 1 }
try {
    if (-not $CheckOnly) { Remove-Item -LiteralPath $Cms.HoldFlag -Force -ErrorAction SilentlyContinue }

    # ---- pre-flight -----------------------------------------------------------------------------
    Write-CmsLog 'STEP' 'Pre-flight checks'
    $php = Resolve-CmsTool 'php'
    $node = Resolve-CmsTool 'node'
    if (-not $php) { Fail 'php.exe (PHP 8.3) was not found.' }
    else {
        $ver = (& $php -r 'echo PHP_VERSION;' 2>$null)
        if ($ver -and ([version]($ver -replace '[^0-9.].*$', '')) -ge $Cms.MinPhp) { Write-CmsLog 'OK' "PHP $ver ($php)" }
        else { Fail "PHP 8.3 or newer is required (found '$ver' at $php)." }
    }
    if ($node) { Write-CmsLog 'OK' ("Node {0} ({1}) - used for Vite only" -f (& $node --version), $node) } else { Fail 'node.exe was not found.' }
    if (-not (Test-Path (Join-Path $Cms.Backend 'vendor\autoload.php'))) { Fail 'backend-php\vendor is missing (run "composer install" in backend-php once).' }
    if (-not (Test-Path (Join-Path $Cms.Root 'node_modules\vite\bin\vite.js'))) { Fail 'node_modules is missing (run "npm install" in the project root once).' }

    $envFile = Join-Path $Cms.Backend '.env'
    if (-not (Test-Path $envFile)) { Fail 'backend-php\.env is missing.' }
    else {
        $db = Read-DotEnvValue $envFile 'DB_NAME'
        if ($Cms.ReservedDbNames -contains $db) { Fail "backend-php\.env uses DB_NAME=$db, which is reserved for the Node reference backend." }
        elseif (-not $db) { Fail 'backend-php\.env has no DB_NAME.' }
        else {
            $dbAlias = Read-DotEnvValue $envFile 'DB_DATABASE'
            $userAlias = Read-DotEnvValue $envFile 'DB_USERNAME'
            if ($dbAlias -and $dbAlias -ne $db) { Fail "backend-php\.env is inconsistent: DB_NAME=$db but DB_DATABASE=$dbAlias." }
            elseif ($userAlias -and $userAlias -ne (Read-DotEnvValue $envFile 'DB_USER')) { Fail 'backend-php\.env is inconsistent: DB_USER and DB_USERNAME differ.' }
            # Pinned machine: never start on any other database (e.g. silently back on the migration DB).
            $pinned = if (Test-Path -LiteralPath $Cms.ExpectedDbFile) { (Get-Content -LiteralPath $Cms.ExpectedDbFile -TotalCount 1).Trim() } else { $null }
            if ($pinned -and $pinned -ne $db) { Fail "backend-php\.env uses DB_NAME=$db, but this machine is pinned to $pinned (.local-run\expected-database.txt). Fix .env or run backend-php\scripts\local-db\switch-database.ps1 [-Rollback]." }
            elseif ($pinned) { Write-CmsLog 'OK' "database $db (pinned working database)" }
            elseif ($db -like '*_test' -or $db -like '*_verify') { Warn "database $db is a migration/verification database with synthetic data; see DATABASE_SETUP.md to switch to conference_cms_local." }
            else { Write-CmsLog 'OK' "database $db" }
        }
        $runtime = Get-CmsServerEnvironment
        foreach ($k in @('CLIENT_ORIGIN', 'CLIENT_ORIGINS', 'APP_URL', 'PORT')) {
            $v = Read-DotEnvValue $envFile $k
            if ($v -ne $runtime[$k]) { Warn ("backend-php\.env {0}={1} differs from the runtime value {2} (the runtime value is used; align .env so manual starts behave the same)." -f $k, $v, $runtime[$k]) }
        }
        if ((Read-DotEnvValue $envFile 'NODE_ENV') -eq 'test') { Warn 'backend-php\.env sets NODE_ENV=test; the servers are started with NODE_ENV=development regardless.' }
    }

    # MySQL: the existing Windows service only; never XAMPP MySQL.
    if ($CheckOnly) {
        $m = Get-CmsMySqlState
        if ($m.Status -eq 'Running' -and $m.Protocol) { Write-CmsLog 'OK' "MySQL service $($Cms.MySqlService) running and accepting connections" }
        else { Fail "MySQL service $($Cms.MySqlService) is $($m.Status) (accepting connections: $($m.Protocol))." }
    } elseif (-not (Start-CmsMySql 90)) { $failures.Add('mysql') }

    # Apache is started by you in the XAMPP Control Panel; it is only checked here.
    $apache = Get-CmsApache
    if ($apache) { Write-CmsLog 'OK' ("XAMPP Apache: {0}" -f (Format-ProcessForLog $apache)) }
    else {
        $p80 = Get-PortOwner $Cms.ApachePort
        if ($p80) { Warn ("Port {0} belongs to {1}, not XAMPP Apache: http://localhost will not reach the CMS." -f $Cms.ApachePort, (Format-ProcessForLog $p80)) }
        else { Warn "XAMPP Apache is not running: http://localhost is unavailable until you start Apache (direct address $($Cms.FrontendUrl) still works)." }
    }

    $qpdfDir = Get-CmsQpdfDir
    if ($null -eq $qpdfDir) { Write-CmsLog 'OK' 'qpdf found on PATH (PDF submission uploads)' }
    elseif ($qpdfDir) { Write-CmsLog 'OK' "qpdf: portable copy $qpdfDir is added to the API server's PATH" }
    else { Warn 'qpdf was not found: PDF submission uploads will be refused. Install qpdf or extract it to tools\qpdf (see DEPLOY_PHP.md).' }

    foreach ($w in @(Get-CmsForbiddenProcesses)) { Warn ("A process that should not run with this stack (email worker / Node backend) is running and was left alone: {0}" -f (Format-ProcessForLog $w)) }

    if ($failures.Count -gt 0) { Write-CmsLog 'FAIL' "Not starting: $($failures.Count) check(s) failed. Log: $logFile"; exit 1 }

    # ---- components -----------------------------------------------------------------------------
    Write-CmsLog 'STEP' 'Application processes'
    foreach ($c in (Get-CmsComponents $php $node)) {
        $s = Get-CmsComponentState $c
        switch ($s.kind) {
            'tracked'   { Write-CmsLog 'OK' ("{0} already running (managed): {1}" -f $c.label, (Format-ProcessForLog $s.owner)) }
            'untracked' { Warn ("{0} is already running but was started outside these scripts; it is used as is and is not supervised or stopped: {1}" -f $c.label, (Format-ProcessForLog $s.owner)) }
            'conflict'  { Fail ("port {0} needed by {1} is held by an unrelated program, which was left alone: {2}" -f $c.port, $c.label, (Format-ProcessForLog $s.owner)) }
            'free'      { if ($CheckOnly) { Write-CmsLog 'INFO' "$($c.label): port $($c.port) is free." } elseif (-not (Start-CmsComponent $c)) { $failures.Add($c.name) } }
        }
    }

    # ---- health -----------------------------------------------------------------------------------
    if (-not $CheckOnly -and $failures.Count -eq 0) {
        Write-CmsLog 'STEP' 'Health checks'
        if (-not (Test-CmsHealth)) { $failures.Add('health') }
        if (-not (Test-CmsOrigins $Cms.ApiUrl)) { $failures.Add('origins') }
        if ($apache) {
            $homePage = Invoke-CmsHttpRetry "$($Cms.PrimaryOrigin)/"
            $api = Invoke-CmsHttpRetry "$($Cms.PrimaryOrigin)/api/health"
            if ($homePage.Status -eq 200 -and $homePage.Body -match 'id="root"' -and $api.Status -eq 200) { Write-CmsLog 'OK' "$($Cms.PrimaryOrigin) serves the app and the API through Apache" }
            else { Fail ("{0} through Apache: page HTTP {1}, API HTTP {2}." -f $Cms.PrimaryOrigin, $homePage.Status, $api.Status) }
            # Apache passes Origin through unchanged, so one origin proves the path; all were checked directly above.
            if (-not (Test-CmsOrigins $Cms.PrimaryOrigin @($Cms.PrimaryOrigin))) { $failures.Add('origins-apache') }
        }
    }
    # Background jobs (scheduler, opt-in email worker): only on the pinned working database.
    if ($CheckOnly) {
        $plan = Get-CmsJobPlan
        if ($plan.eligible) { Write-CmsLog 'INFO' ("Background jobs that would run: {0}{1}" -f $(if ($plan.jobs) { $plan.jobs -join ', ' } else { 'none' }), $(if ($plan.notes) { '; ' + ($plan.notes -join '; ') } else { '' })) }
        else { Write-CmsLog 'INFO' "Background jobs: none ($($plan.reason))." }
    } elseif ($failures.Count -eq 0) {
        Write-CmsLog 'STEP' 'Background jobs'
        if ((Sync-CmsJobs $php) -gt 0) { $failures.Add('jobs') }
    }
} finally {
    $lock.Dispose()
}

$summary = if ($failures.Count -gt 0) { 'FAILED' } elseif ($CheckOnly) { 'CHECKS DONE' } elseif ($warnings.Count -gt 0) { 'RUNNING WITH WARNINGS' } else { 'RUNNING' }
Write-CmsLog $(if ($failures.Count -gt 0) { 'FAIL' } else { 'OK' }) ("Conference CMS: {0}. Open {1}  (direct: {2}). Log: {3}" -f $summary, $Cms.PrimaryOrigin, $Cms.FrontendUrl, $logFile)
if ($failures.Count -gt 0) { exit 1 } else { exit 0 }
