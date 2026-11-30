<#
.SYNOPSIS
  Starts the local PHP-based stack: Laravel/PHP API on 127.0.0.1:4237 and the Vite frontend on
  127.0.0.1:5276, reached directly or through the existing XAMPP Apache proxy at http://cms.localhost.

.DESCRIPTION
  - Never starts the Node backend (start.bat remains for that reference stack).
  - Always runs in NODE_ENV=development (never test mode) and never starts email workers or the
    scheduler (EMAIL_WORKER_ENABLED=false), so queued email is never processed.
  - Does not change XAMPP or MySQL; it only checks that they are running.
  - Refuses to start if a port is already in use, and names the process using it.
  - Prints no secrets: only non-secret settings are shown. Logs go to .local-run\.
  Stop with .\stop-php.ps1.

.PARAMETER BackendPort
  PHP API port (default 4237). The Apache vhost proxies to the frontend on 5276, so change ports only for side-by-side testing.
.PARAMETER FrontendPort
  Vite port (default 5276).
.PARAMETER CheckOnly
  Run all pre-flight checks and exit without starting anything.
#>
[CmdletBinding()]
param(
    [int]$BackendPort = 4237,
    [int]$FrontendPort = 5276,
    [switch]$CheckOnly
)

$ErrorActionPreference = 'Stop'
$Root = $PSScriptRoot
$Backend = Join-Path $Root 'backend-php'
$RunDir = Join-Path $Root '.local-run'
$PublicOrigin = 'http://cms.localhost'
$DirectOrigin = "http://127.0.0.1:$FrontendPort"
$failures = New-Object System.Collections.Generic.List[string]

function Write-Step([string]$text) { Write-Host "==> $text" -ForegroundColor Cyan }
function Write-Ok([string]$text) { Write-Host "    OK  $text" -ForegroundColor Green }
function Write-Warn2([string]$text) { Write-Host "    !!  $text" -ForegroundColor Yellow }
function Write-Fail([string]$text) { Write-Host "    XX  $text" -ForegroundColor Red; $script:failures.Add($text) }

function Get-Listener([int]$port) {
    Get-NetTCPConnection -State Listen -LocalPort $port -ErrorAction SilentlyContinue | Select-Object -First 1
}

function Get-ProcessSummary([int]$processId) {
    $p = Get-CimInstance Win32_Process -Filter "ProcessId=$processId" -ErrorAction SilentlyContinue
    if ($null -eq $p) { return "PID $processId" }
    $cmd = [string]$p.CommandLine
    # Never echo anything that looks like a credential.
    $cmd = $cmd -replace '(?i)((password|passwd|secret|token|key)[^=\s]*=)\S+', '$1<redacted>'
    if ($cmd.Length -gt 160) { $cmd = $cmd.Substring(0, 160) + '...' }
    return "PID $processId $($p.Name): $cmd"
}

function Read-DotEnvValue([string]$path, [string]$key) {
    # Reads one non-secret key from a .env file without printing the file.
    foreach ($line in Get-Content -LiteralPath $path) {
        if ($line -match "^\s*$key\s*=\s*(.*)$") { return $Matches[1].Trim().Trim('"') }
    }
    return $null
}

# ---------------------------------------------------------------------------------------------
Write-Step 'Pre-flight checks'

foreach ($tool in @('php', 'node')) {
    if (Get-Command $tool -ErrorAction SilentlyContinue) { Write-Ok "$tool found" } else { Write-Fail "$tool is not on PATH" }
}
if (Test-Path (Join-Path $Backend 'vendor\autoload.php')) { Write-Ok 'backend-php dependencies installed' }
else { Write-Fail 'backend-php\vendor is missing: run "composer install" in backend-php' }
if (Test-Path (Join-Path $Root 'node_modules\vite\bin\vite.js')) { Write-Ok 'frontend dependencies installed' }
else { Write-Fail 'node_modules is missing: run "npm install" in the repository root' }

$envFile = Join-Path $Backend '.env'
if (Test-Path $envFile) {
    $dbName = Read-DotEnvValue $envFile 'DB_NAME'
    if ($dbName -in @('conference_cms', 'conference_cms_test')) {
        Write-Fail "backend-php\.env uses DB_NAME=$dbName, which is reserved for the Node reference backend"
    } elseif ($dbName) { Write-Ok "database: $dbName" } else { Write-Fail 'DB_NAME is not set in backend-php\.env' }
} else {
    Write-Fail 'backend-php\.env is missing: copy backend-php\.env.example and fill in your local values'
}

if (Get-Listener 3306) { Write-Ok 'MySQL is listening on 3306' } else { Write-Fail 'MySQL is not running on port 3306 (start it from the XAMPP Control Panel or its service)' }

foreach ($entry in @(@{ Port = $BackendPort; Name = 'PHP API' }, @{ Port = $FrontendPort; Name = 'Vite frontend' })) {
    $listener = Get-Listener $entry.Port
    if ($listener) {
        Write-Fail ("port {0} ({1}) is already in use by {2}. Stop it first (.\stop-php.ps1 stops a stack started by this script)." -f $entry.Port, $entry.Name, (Get-ProcessSummary $listener.OwningProcess))
    } else { Write-Ok ("port {0} is free for the {1}" -f $entry.Port, $entry.Name) }
}

$apache = Get-Listener 80
if ($apache) { Write-Ok ("Apache is listening on 80 ({0})" -f (Get-ProcessSummary $apache.OwningProcess)) }
else { Write-Warn2 'Nothing listens on port 80: http://cms.localhost will not work until XAMPP Apache is started (this script does not start or change it).' }
if ($FrontendPort -ne 5276) { Write-Warn2 'The cms.localhost vhost proxies to port 5276; with another frontend port only the direct address works.' }

if ($failures.Count -gt 0) {
    Write-Host ''
    Write-Host "Not starting: $($failures.Count) check(s) failed." -ForegroundColor Red
    exit 1
}
if ($CheckOnly) { Write-Host ''; Write-Host 'All checks passed (-CheckOnly: nothing started).' -ForegroundColor Green; exit 0 }

# ---------------------------------------------------------------------------------------------
Write-Step 'Starting the stack'
New-Item -ItemType Directory -Force -Path $RunDir | Out-Null

# Settings that override backend-php\.env for the two server processes only (passed in their
# environment block; this session's environment is not changed). They are not secrets.
$overrides = [ordered]@{
    NODE_ENV               = 'development'
    APP_ENV                = 'local'
    PORT                   = "$BackendPort"
    CLIENT_ORIGIN          = $PublicOrigin
    CLIENT_ORIGINS         = "$PublicOrigin,$DirectOrigin"
    APP_URL                = $PublicOrigin
    EMAIL_WORKER_ENABLED   = 'false'
    VITE_API_PROXY_TARGET  = "http://127.0.0.1:$BackendPort"
}
$removed = @('CMS_TEST_SERVER', 'EMAIL_WORKER_NOT_BEFORE')

# The servers are created through WMI (Win32_Process.Create), so they inherit none of this
# script's handles. With Start-Process they kept the caller's output pipe open, and a caller that
# captured the output (a pipe, CI log, Tee-Object) waited forever. The environment block is passed
# explicitly: the current process environment plus the overrides above, and never printed.
function Start-Detached([string]$name, [string]$commandLine, [string]$workingDirectory, [string]$match) {
    $vars = @{}
    foreach ($item in [Environment]::GetEnvironmentVariables('Process').GetEnumerator()) { $vars[[string]$item.Key] = [string]$item.Value }
    foreach ($k in $overrides.Keys) { $vars[$k] = $overrides[$k] }
    foreach ($k in $removed) { $vars.Remove($k) }
    $block = @($vars.GetEnumerator() | Sort-Object Name | ForEach-Object { '{0}={1}' -f $_.Name, $_.Value })
    $startup = New-CimInstance -ClassName Win32_ProcessStartup -ClientOnly -Property @{ ShowWindow = [uint16]0; EnvironmentVariables = [string[]]$block }
    $result = Invoke-CimMethod -ClassName Win32_Process -MethodName Create -Arguments @{
        CommandLine = $commandLine; CurrentDirectory = $workingDirectory; ProcessStartupInformation = $startup
    }
    if ($result.ReturnValue -ne 0) { throw "Could not start the $name (Win32_Process.Create returned $($result.ReturnValue))." }
    Write-Ok "$name started (PID $($result.ProcessId))"
    return @{ name = $name; pid = [int]$result.ProcessId; match = $match }
}

$phpExe = (Get-Command php).Source
$nodeExe = (Get-Command node).Source
$q = '"'
$started = @()
$started += Start-Detached 'PHP API' `
    ("cmd.exe /d /c {0}{0}{1}{0} -S 127.0.0.1:{2} -t public public/index.php 1>{0}{3}{0} 2>{0}{4}{0}{0}" -f $q, $phpExe, $BackendPort, (Join-Path $RunDir 'php.out.log'), (Join-Path $RunDir 'php.err.log')) `
    $Backend "127.0.0.1:$BackendPort"
$started += Start-Detached 'Vite frontend' `
    ("cmd.exe /d /c {0}{0}{1}{0} node_modules/vite/bin/vite.js --host 127.0.0.1 --port {2} --strictPort 1>{0}{3}{0} 2>{0}{4}{0}{0}" -f $q, $nodeExe, $FrontendPort, (Join-Path $RunDir 'vite.out.log'), (Join-Path $RunDir 'vite.err.log')) `
    $Root "--port $FrontendPort"
$started | ConvertTo-Json | Set-Content -Encoding utf8 (Join-Path $RunDir 'pids.json')

function Stop-Started {
    # Each recorded PID is a cmd.exe wrapper: stop it together with its server process.
    foreach ($s in $started) { & taskkill.exe /PID $s.pid /T /F 2>&1 | Out-Null }
}

function Wait-Http([string]$url, [int]$seconds) {
    $deadline = (Get-Date).AddSeconds($seconds)
    while ((Get-Date) -lt $deadline) {
        try {
            return Invoke-WebRequest -Uri $url -UseBasicParsing -TimeoutSec 5
        } catch [System.Net.WebException] {
            if ($_.Exception.Response) { return $_.Exception.Response }
        } catch { }
        Start-Sleep -Milliseconds 500
    }
    return $null
}

# ---------------------------------------------------------------------------------------------
Write-Step 'Health checks'
$health = Wait-Http "http://127.0.0.1:$BackendPort/api/health" 30
if ($null -eq $health) {
    Write-Fail 'The PHP API did not answer within 30 seconds. Last lines of .local-run\php.err.log:'
    Get-Content (Join-Path $RunDir 'php.err.log') -Tail 15 -ErrorAction SilentlyContinue | ForEach-Object { Write-Host "      $_" }
    Stop-Started; exit 1
}
$status = [int]$health.StatusCode
try {
    $body = (New-Object System.IO.StreamReader($health.GetResponseStream())).ReadToEnd()
} catch { $body = $health.Content }
if ($status -eq 503 -and $body -match 'NODE_ENV=test') { Write-Fail 'The API is in test mode; this must never happen for a normal start.'; Stop-Started; exit 1 }
try { $h = $body | ConvertFrom-Json } catch { $h = $null }
if ($status -eq 200 -and $h -and $h.ok) {
    Write-Ok ("API healthy: database ok ({0} ms), storage {1}, email queue {2} queued / {3} failed in 24h (worker off)" -f $h.database.latency_ms, $h.storage, $h.email_queue.queued, $h.email_queue.failed_24h)
} else {
    Write-Warn2 "API answered $status but is not healthy (check MySQL and backend-php\.env)."
}

if (Wait-Http "http://127.0.0.1:$FrontendPort/" 45) { Write-Ok "Frontend answering on $DirectOrigin" }
else { Write-Fail 'Vite did not answer within 45 seconds (see .local-run\vite.err.log)'; Stop-Started; exit 1 }

# A state-changing request with an invalid body: 400 proves the origin was accepted (403 would mean
# rejected). It fails validation before any database write.
foreach ($origin in @($PublicOrigin, $DirectOrigin)) {
    try {
        Invoke-WebRequest -Uri "http://127.0.0.1:$BackendPort/api/auth/login" -Method POST -UseBasicParsing `
            -Headers @{ Origin = $origin } -ContentType 'application/json' -Body '{}' -TimeoutSec 10 | Out-Null
        Write-Warn2 "Unexpected success for the origin self-test from $origin"
    } catch [System.Net.WebException] {
        $code = [int]$_.Exception.Response.StatusCode
        if ($code -eq 400) { Write-Ok "writes accepted from $origin" } else { Write-Fail "writes from $origin returned HTTP $code (expected 400 from validation)" }
    }
}

if ($apache -and $FrontendPort -eq 5276) {
    if (Wait-Http "$PublicOrigin/api/health" 10) { Write-Ok "$PublicOrigin reaches the API through Apache and Vite" }
    else { Write-Warn2 "$PublicOrigin did not answer (check the XAMPP vhost and hosts file)." }
}

Write-Host ''
Write-Host 'Local stack is running:' -ForegroundColor Green
Write-Host "  Through Apache : $PublicOrigin"
Write-Host "  Direct         : $DirectOrigin"
Write-Host "  API            : http://127.0.0.1:$BackendPort/api/health"
Write-Host '  Mode           : NODE_ENV=development, email worker OFF, no Node backend'
Write-Host '  Logs           : .local-run\'
Write-Host '  Stop with      : .\stop-php.ps1'
if ($failures.Count -gt 0) { exit 1 }
