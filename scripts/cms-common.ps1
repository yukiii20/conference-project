# Shared configuration and helpers for the Conference CMS local runtime scripts.
# Dot-sourced by start-cms.ps1, stop-cms.ps1, restart-cms.ps1, status-cms.ps1, cms-monitor.ps1 and
# the autostart installers. Windows PowerShell 5.1 compatible. Never prints secrets.

$ErrorActionPreference = 'Stop'

# ---------------------------------------------------------------------------------------------
# Configuration (single source of truth for the local stack)
# ---------------------------------------------------------------------------------------------
$Cms = [ordered]@{
    Root            = (Resolve-Path (Join-Path $PSScriptRoot '..')).Path
    BackendPort     = 4237
    FrontendPort    = 5276
    # Canonical browser origin (CLIENT_ORIGIN, APP_URL, links in emails).
    PrimaryOrigin   = 'http://localhost'
    # Exact extra browser origins the API accepts (CLIENT_ORIGINS; no wildcards).
    ExtraOrigins    = @('http://cms.localhost', 'http://127.0.0.1:5276')
    MySqlService    = 'MySQL80'
    MySqlPort       = 3306
    ApacheExe       = 'C:\xampp\apache\bin\httpd.exe'
    XamppRoot       = 'C:\xampp'
    ApachePort      = 80
    MinPhp          = [version]'8.3.0'
    ReservedDbNames = @('conference_cms', 'conference_cms_test')
    # Scheduled tasks created by install-xampp-autostart.ps1.
    TaskName        = 'ConferenceCMS-XamppMonitor'
    MySqlTaskName   = 'ConferenceCMS-StartMySQL'
}
$Cms.Backend = Join-Path $Cms.Root 'backend-php'
$Cms.LogDir = Join-Path $Cms.Root 'logs\cms'
$Cms.ErrorLog = Join-Path $Cms.LogDir 'errors.log'
$Cms.StateDir = Join-Path $Cms.Root '.local-run'
$Cms.StateFile = Join-Path $Cms.StateDir 'cms-state.json'
$Cms.LockFile = Join-Path $Cms.StateDir 'cms-start.lock'
$Cms.MonitorLockFile = Join-Path $Cms.StateDir 'cms-monitor.lock'
$Cms.MonitorStopFlag = Join-Path $Cms.StateDir 'cms-monitor-stop.flag'
# Written by stop-cms.ps1: "keep the servers stopped" until start-cms.ps1 runs or Apache starts again.
$Cms.HoldFlag = Join-Path $Cms.StateDir 'cms-hold.flag'
# Written by backend-php\scripts\local-db\switch-database.ps1: the only database this machine may run on.
$Cms.ExpectedDbFile = Join-Path $Cms.StateDir 'expected-database.txt'
$Cms.ApiUrl = "http://127.0.0.1:$($Cms.BackendPort)"
$Cms.FrontendUrl = "http://127.0.0.1:$($Cms.FrontendPort)"
$Cms.AllOrigins = @($Cms.PrimaryOrigin) + $Cms.ExtraOrigins

# ---------------------------------------------------------------------------------------------
# Logging: every run writes a timestamped log file; WARN/FAIL lines also go to errors.log.
# ---------------------------------------------------------------------------------------------
$script:CmsLogFile = $null
function Start-CmsLog([string]$kind) {
    New-Item -ItemType Directory -Force -Path $Cms.LogDir | Out-Null
    $script:CmsLogFile = Join-Path $Cms.LogDir ("{0}-{1}.log" -f $kind, (Get-Date -Format 'yyyyMMdd-HHmmss'))
    # Keep the newest 30 logs of each kind (server logs php-*/vite-* are pruned the same way).
    foreach ($k in @($kind, 'php', 'vite')) {
        Get-ChildItem $Cms.LogDir -Filter "$k-*.log" | Sort-Object LastWriteTime -Descending | Select-Object -Skip 30 |
            Remove-Item -Force -ErrorAction SilentlyContinue
    }
    if ((Test-Path $Cms.ErrorLog) -and (Get-Item $Cms.ErrorLog).Length -gt 1MB) {
        Move-Item -Force $Cms.ErrorLog ($Cms.ErrorLog + '.1')
    }
    return $script:CmsLogFile
}
function Write-CmsLog([string]$level, [string]$message) {
    $line = '{0} [{1}] {2}' -f (Get-Date -Format 'yyyy-MM-dd HH:mm:ss'), $level, $message
    foreach ($attempt in 1..3) {
        try {
            if ($script:CmsLogFile) { Add-Content -LiteralPath $script:CmsLogFile -Value $line -Encoding utf8 }
            if ($level -in @('WARN', 'FAIL')) {
                $tag = if ($script:CmsLogFile) { Split-Path $script:CmsLogFile -Leaf } else { 'console' }
                Add-Content -LiteralPath $Cms.ErrorLog -Value "$line  ($tag)" -Encoding utf8
            }
            break
        } catch { Start-Sleep -Milliseconds 100 }
    }
    $color = switch ($level) { 'OK' { 'Green' } 'WARN' { 'Yellow' } 'FAIL' { 'Red' } 'STEP' { 'Cyan' } default { 'Gray' } }
    Write-Host $line -ForegroundColor $color
}

# ---------------------------------------------------------------------------------------------
# Locks: one start/stop operation at a time (scripts and monitor), one monitor per user.
# ---------------------------------------------------------------------------------------------
function Enter-CmsFileLock([string]$path, [int]$waitSeconds) {
    New-Item -ItemType Directory -Force -Path $Cms.StateDir | Out-Null
    $deadline = (Get-Date).AddSeconds($waitSeconds)
    while ($true) {
        try { return [System.IO.File]::Open($path, 'OpenOrCreate', 'ReadWrite', 'None') }
        catch { if ((Get-Date) -ge $deadline) { return $null }; Start-Sleep -Milliseconds 250 }
    }
}

# ---------------------------------------------------------------------------------------------
# Processes, ports and ownership
# ---------------------------------------------------------------------------------------------
function Get-PortOwner([int]$port) {
    $c = Get-NetTCPConnection -State Listen -LocalPort $port -ErrorAction SilentlyContinue | Select-Object -First 1
    if ($null -eq $c) { return $null }
    $p = Get-CimInstance Win32_Process -Filter "ProcessId=$($c.OwningProcess)" -ErrorAction SilentlyContinue
    if ($null -eq $p) { return [pscustomobject]@{ ProcessId = [int]$c.OwningProcess; Name = '(unknown)'; CommandLine = ''; ExecutablePath = $null; CreationDate = $null } }
    return $p
}

function Format-ProcessForLog($p) {
    if ($null -eq $p) { return '(none)' }
    $cmd = [string]$p.CommandLine
    $cmd = $cmd -replace '(?i)((password|passwd|secret|token|key)[^=\s]*=)\S+', '$1<redacted>'
    if ($cmd.Length -gt 180) { $cmd = $cmd.Substring(0, 180) + '...' }
    if ($cmd -eq '') { $cmd = '(command line not visible to this user)' }
    return "PID $($p.ProcessId) $($p.Name): $cmd"
}

function Get-CreationKey($p) {
    # Creation time distinguishes a live process from a later process that reused its PID.
    if ($null -eq $p -or $null -eq $p.CreationDate) { return '' }
    return ([datetime]$p.CreationDate).ToUniversalTime().ToString('o')
}

# Is this listener one of this project's application servers (started by us or by hand)?
function Test-IsCmsBackend($p) {
    if ($null -eq $p -or $p.Name -ne 'php.exe') { return $false }
    $cmd = [string]$p.CommandLine
    $onPort = ($cmd -match [regex]::Escape("127.0.0.1:$($Cms.BackendPort)")) -or ($cmd -match "artisan\s+serve.*--port[= ]$($Cms.BackendPort)")
    return $onPort -and (($cmd -like "*$($Cms.Backend)*") -or ($cmd -match 'public[\\/]index\.php') -or ($cmd -match 'artisan'))
}
function Test-IsCmsFrontend($p) {
    if ($null -eq $p -or $p.Name -ne 'node.exe') { return $false }
    $cmd = [string]$p.CommandLine
    return ($cmd -match 'vite') -and ($cmd -match "--port\s+$($Cms.FrontendPort)") -and
        (($cmd -like "*$($Cms.Root)*") -or ($cmd -match 'node_modules[\\/]vite[\\/]bin[\\/]vite\.js'))
}

function Read-CmsState {
    if (-not (Test-Path $Cms.StateFile)) { return @() }
    try {
        $raw = Get-Content -LiteralPath $Cms.StateFile -Raw | ConvertFrom-Json
        return @($raw | ForEach-Object { $_ })
    } catch { return @() }
}
function Write-CmsState([object[]]$entries) {
    New-Item -ItemType Directory -Force -Path $Cms.StateDir | Out-Null
    $entries = @($entries | Where-Object { $null -ne $_ })
    if ($entries.Count -eq 0) { Remove-Item -LiteralPath $Cms.StateFile -Force -ErrorAction SilentlyContinue; return }
    ConvertTo-Json -InputObject @($entries) -Depth 4 | Set-Content -LiteralPath $Cms.StateFile -Encoding utf8
}

# A tracked process is ours only if PID, creation time and command line all still match.
function Test-TrackedAlive($entry) {
    $p = Get-CimInstance Win32_Process -Filter ("ProcessId=" + [int]$entry.pid) -ErrorAction SilentlyContinue
    if ($null -eq $p) { return $null }
    if ((Get-CreationKey $p) -ne $entry.created) { return $null }
    if ([string]$p.CommandLine -notlike "*$($entry.match)*") { return $null }
    return $p
}

# Stops a process and its descendants (children first). Never throws: a process that has already
# exited is simply skipped. (taskkill's "could not be terminated" on stderr becomes a terminating
# error in Windows PowerShell 5.1 when $ErrorActionPreference is Stop.)
function Stop-CmsProcessTree([int]$processId) {
    $all = @(Get-CimInstance Win32_Process -ErrorAction SilentlyContinue)
    $order = New-Object System.Collections.Generic.List[int]
    $queue = New-Object System.Collections.Generic.Queue[int]
    $queue.Enqueue($processId)
    while ($queue.Count -gt 0) {
        $id = $queue.Dequeue(); $order.Insert(0, $id)
        foreach ($child in ($all | Where-Object { $_.ParentProcessId -eq $id -and $_.ProcessId -ne $id })) { $queue.Enqueue([int]$child.ProcessId) }
    }
    foreach ($id in $order) { Stop-Process -Id $id -Force -ErrorAction SilentlyContinue }
    $deadline = (Get-Date).AddSeconds(10)
    while ((Get-Process -Id $processId -ErrorAction SilentlyContinue) -and (Get-Date) -lt $deadline) { Start-Sleep -Milliseconds 200 }
}

# Asks the email worker to finish the message it is sending and exit (app\Jobs\EmailWorker::stopFile).
# Killing it mid-send could leave an email that Brevo accepted marked unsent, and so sent twice.
function Request-EmailWorkerStop([int]$processId) {
    $flag = Join-Path $Cms.Backend 'storage\framework\email-worker.stop'
    try { Set-Content -LiteralPath $flag -Value (Get-Date -Format o) -Encoding ascii -ErrorAction Stop } catch { return }
    # One SMTP conversation can take several 8 s timeouts; normal stops take about a second.
    $deadline = (Get-Date).AddSeconds(30)
    while ((Get-Process -Id $processId -ErrorAction SilentlyContinue) -and (Get-Date) -lt $deadline) { Start-Sleep -Milliseconds 250 }
    Remove-Item -LiteralPath $flag -Force -ErrorAction SilentlyContinue
}

function Stop-TrackedEntry($entry) {
    $stopped = $false
    if ($entry.name -eq 'email-worker' -and (Test-TrackedAlive $entry)) { Request-EmailWorkerStop ([int]$entry.pid); $stopped = $true }
    if (Test-TrackedAlive $entry) { Stop-CmsProcessTree ([int]$entry.pid); $stopped = $true }
    # The cmd.exe wrapper normally ends with its child; stop it too if it is still the same process.
    if ($entry.wrapper) {
        $w = Get-CimInstance Win32_Process -Filter ("ProcessId=" + [int]$entry.wrapper) -ErrorAction SilentlyContinue
        if ($w -and $w.Name -eq 'cmd.exe' -and (Get-CreationKey $w) -eq $entry.wrapperCreated) { Stop-CmsProcessTree ([int]$entry.wrapper) }
    }
    return $stopped
}

# ---------------------------------------------------------------------------------------------
# Apache (XAMPP) and MySQL
# ---------------------------------------------------------------------------------------------
# XAMPP Apache counts as running when httpd.exe listens on port 80. The executable path is checked
# when Windows lets this user read it (an elevated XAMPP Control Panel hides it).
function Get-CmsApache {
    if (-not (Get-Process -Name httpd -ErrorAction SilentlyContinue)) { return $null }
    $owner = Get-PortOwner $Cms.ApachePort
    if ($null -eq $owner -or $owner.Name -ne 'httpd.exe') { return $null }
    if ($owner.ExecutablePath -and $owner.ExecutablePath -ne $Cms.ApacheExe) { return $null }
    return $owner
}

# Reads the MySQL server greeting: proves a MySQL server accepts connections, without logging in.
function Test-MySqlProtocol([int]$timeoutMs = 3000) {
    $client = New-Object System.Net.Sockets.TcpClient
    try {
        $ar = $client.BeginConnect('127.0.0.1', $Cms.MySqlPort, $null, $null)
        if (-not $ar.AsyncWaitHandle.WaitOne($timeoutMs)) { return $false }
        $client.EndConnect($ar)
        $stream = $client.GetStream(); $stream.ReadTimeout = $timeoutMs
        $buf = New-Object byte[] 64
        $n = $stream.Read($buf, 0, $buf.Length)
        # 4-byte packet header, then protocol version 10 (handshake) or 0xFF (error packet).
        return ($n -ge 5 -and $buf[4] -eq 10)
    } catch { return $false } finally { $client.Close() }
}

function Get-CmsMySqlState {
    $svc = Get-Service -Name $Cms.MySqlService -ErrorAction SilentlyContinue
    $owner = Get-PortOwner $Cms.MySqlPort
    $xampp = @(Get-CimInstance Win32_Process -Filter "Name='mysqld.exe'" -ErrorAction SilentlyContinue |
        Where-Object { $_.ExecutablePath -and $_.ExecutablePath -like "$($Cms.XamppRoot)\*" })
    return @{
        Service  = $svc
        Status   = $(if ($svc) { [string]$svc.Status } else { 'NotInstalled' })
        Owner    = $owner
        Xampp    = $xampp
        Protocol = $(if ($owner) { Test-MySqlProtocol } else { $false })
    }
}

# Makes sure the existing MySQL80 service is running and answering. Never starts XAMPP MySQL and
# never stops anything. A stopped service is started directly when elevated, otherwise through the
# narrow elevated helper task (install-xampp-autostart.ps1) if it is installed.
function Start-CmsMySql([int]$waitSeconds = 60) {
    $s = Get-CmsMySqlState
    if ($null -eq $s.Service) { Write-CmsLog 'FAIL' "MySQL service '$($Cms.MySqlService)' was not found."; return $false }
    if ($s.Xampp.Count -gt 0) { Write-CmsLog 'FAIL' ("XAMPP's own MySQL/MariaDB is running ({0}); it conflicts with {1} on port {2}. Stop it in the XAMPP Control Panel." -f (Format-ProcessForLog $s.Xampp[0]), $Cms.MySqlService, $Cms.MySqlPort); return $false }
    if ($s.Status -eq 'Running' -and $s.Protocol) { Write-CmsLog 'OK' "MySQL service $($Cms.MySqlService) is running and accepting connections on $($Cms.MySqlPort)"; return $true }
    if ($s.Status -ne 'Running' -and $s.Status -notlike '*Pending') {
        if ($s.Owner) { Write-CmsLog 'FAIL' ("{0} is {1} but port {2} is held by {3}; not starting it." -f $Cms.MySqlService, $s.Status, $Cms.MySqlPort, (Format-ProcessForLog $s.Owner)); return $false }
        Write-CmsLog 'INFO' "MySQL service $($Cms.MySqlService) is $($s.Status); starting it."
        $started = $false
        try { Start-Service -Name $Cms.MySqlService -ErrorAction Stop; $started = $true } catch { }
        if (-not $started) {
            $task = Get-ScheduledTask -TaskName $Cms.MySqlTaskName -ErrorAction SilentlyContinue
            if ($task) { Start-ScheduledTask -TaskName $Cms.MySqlTaskName; $started = $true; Write-CmsLog 'INFO' "Asked helper task $($Cms.MySqlTaskName) to start the service." }
            else { Write-CmsLog 'FAIL' "Starting $($Cms.MySqlService) needs administrator rights and the helper task $($Cms.MySqlTaskName) is not installed. Start the service from services.msc."; return $false }
        }
    }
    $deadline = (Get-Date).AddSeconds($waitSeconds)
    do {
        Start-Sleep -Seconds 2
        $s = Get-CmsMySqlState
        if ($s.Status -eq 'Running' -and $s.Protocol) { Write-CmsLog 'OK' "MySQL service $($Cms.MySqlService) is running and accepting connections on $($Cms.MySqlPort)"; return $true }
    } while ((Get-Date) -lt $deadline)
    Write-CmsLog 'FAIL' ("MySQL is not accepting connections on port {0} (service {1}, listener {2})." -f $Cms.MySqlPort, $s.Status, (Format-ProcessForLog $s.Owner))
    return $false
}

# ---------------------------------------------------------------------------------------------
# Tools
# ---------------------------------------------------------------------------------------------
function Resolve-CmsTool([string]$name) {
    $cmd = Get-Command $name -CommandType Application -ErrorAction SilentlyContinue | Select-Object -First 1
    if ($cmd) { return $cmd.Source }
    # Fallbacks for a task started before the user PATH is complete.
    $candidates = switch ($name) {
        'php' { @(Get-ChildItem (Join-Path $env:LOCALAPPDATA 'Microsoft\WinGet\Packages\PHP.PHP.8.3_*\php.exe') -ErrorAction SilentlyContinue | ForEach-Object FullName) }
        'node' { @('C:\nvm4w\nodejs\node.exe', (Join-Path $env:ProgramFiles 'nodejs\node.exe')) }
    }
    foreach ($c in $candidates) { if ($c -and (Test-Path -LiteralPath $c)) { return $c } }
    return $null
}

function Read-DotEnvValue([string]$path, [string]$key) {
    if (-not (Test-Path -LiteralPath $path)) { return $null }
    foreach ($line in Get-Content -LiteralPath $path) {
        if ($line -match "^\s*$key\s*=\s*(.*)$") { return $Matches[1].Trim().Trim('"') }
    }
    return $null
}

# ---------------------------------------------------------------------------------------------
# Environment the two servers run with. These override backend-php\.env for these processes only
# (Laravel's Dotenv never overwrites a variable that is already set). Not secrets; never printed.
# ---------------------------------------------------------------------------------------------
# qpdf strips metadata from uploaded submission PDFs; without it every PDF upload is refused
# ("PDF metadata removal is unavailable"). Use one on PATH, else a portable copy in the project
# (tools\qpdf\bin, or the checksum-verified copy from the migration work, see DEPLOY_PHP.md).
function Get-CmsQpdfDir {
    $onPath = Get-Command qpdf.exe -ErrorAction SilentlyContinue
    if ($onPath) { return $null }   # nothing to add
    foreach ($d in @((Join-Path $Cms.Root 'tools\qpdf\bin'),
                     (Join-Path $Cms.Backend 'storage\framework\testing\qpdf-12.4.2-msvc64\qpdf-12.4.2-msvc64\bin'))) {
        if (Test-Path -LiteralPath (Join-Path $d 'qpdf.exe')) { return $d }
    }
    return ''
}

function Get-CmsServerEnvironment {
    $vars = @{
        NODE_ENV              = 'development'
        APP_ENV               = 'local'
        PORT                  = [string]$Cms.BackendPort
        CLIENT_ORIGIN         = $Cms.PrimaryOrigin
        CLIENT_ORIGINS        = $Cms.ExtraOrigins -join ','
        APP_URL               = $Cms.PrimaryOrigin
        EMAIL_WORKER_ENABLED  = 'false'
        VITE_API_PROXY_TARGET = $Cms.ApiUrl
    }
    $qpdf = Get-CmsQpdfDir
    if ($qpdf) { $vars.Path = "$qpdf;$env:Path" }
    return $vars
}
# Never inherited: test-mode opt-in and any worker cutoff from the caller's environment.
$CmsRemovedVariables = @('CMS_TEST_SERVER', 'EMAIL_WORKER_NOT_BEFORE')

function Start-CmsDetached([string]$name, [string]$commandLine, [string]$workingDirectory, [hashtable]$overrides, [string[]]$remove) {
    # Created through WMI so the server inherits no handles from the caller and has no window.
    $vars = @{}
    foreach ($item in [Environment]::GetEnvironmentVariables('Process').GetEnumerator()) { $vars[[string]$item.Key] = [string]$item.Value }
    foreach ($k in $overrides.Keys) { $vars[$k] = [string]$overrides[$k] }
    foreach ($k in $remove) { $vars.Remove($k) }
    $block = [string[]]@($vars.GetEnumerator() | Sort-Object Name | ForEach-Object { '{0}={1}' -f $_.Name, $_.Value })
    $startup = New-CimInstance -ClassName Win32_ProcessStartup -ClientOnly -Property @{ ShowWindow = [uint16]0; EnvironmentVariables = $block }
    $r = Invoke-CimMethod -ClassName Win32_Process -MethodName Create -Arguments @{
        CommandLine = $commandLine; CurrentDirectory = $workingDirectory; ProcessStartupInformation = $startup
    }
    if ($r.ReturnValue -ne 0) { throw "Could not start $name (Win32_Process.Create returned $($r.ReturnValue))." }
    return [int]$r.ProcessId
}

# ---------------------------------------------------------------------------------------------
# HTTP helpers (Windows PowerShell 5.1: non-2xx answers arrive as WebException)
# ---------------------------------------------------------------------------------------------
function Invoke-CmsHttp([string]$url, [string]$method = 'GET', [hashtable]$headers = @{}, [string]$body = $null, [int]$timeout = 8) {
    try {
        $params = @{ Uri = $url; Method = $method; UseBasicParsing = $true; TimeoutSec = $timeout; Headers = $headers }
        if ($body) { $params.Body = $body; $params.ContentType = 'application/json' }
        $r = Invoke-WebRequest @params
        return @{ Status = [int]$r.StatusCode; Body = [string]$r.Content }
    } catch [System.Net.WebException] {
        $resp = $_.Exception.Response
        if ($null -eq $resp) { return @{ Status = 0; Body = $_.Exception.Message } }
        $text = ''
        try { $text = (New-Object System.IO.StreamReader($resp.GetResponseStream())).ReadToEnd() } catch { }
        return @{ Status = [int]$resp.StatusCode; Body = $text }
    } catch {
        return @{ Status = 0; Body = $_.Exception.Message }
    }
}

# A request that gets no answer at all (status 0: timeout, connection reset) is retried: the PHP
# development server is single-threaded and the first requests after a start can be slow.
function Invoke-CmsHttpRetry([string]$url, [string]$method = 'GET', [hashtable]$headers = @{}, [string]$body = $null, [int]$attempts = 3) {
    for ($i = 1; $i -le $attempts; $i++) {
        $r = Invoke-CmsHttp $url $method $headers $body 20
        if ($r.Status -ne 0) { return $r }
        Start-Sleep -Seconds 1
    }
    return $r
}

function Wait-CmsHttp([string]$url, [int]$seconds, [int[]]$okStatuses = @(200)) {
    $deadline = (Get-Date).AddSeconds($seconds)
    do {
        $r = Invoke-CmsHttp $url
        if ($okStatuses -contains $r.Status) { return $r }
        Start-Sleep -Milliseconds 750
    } while ((Get-Date) -lt $deadline)
    return $r
}

# ---------------------------------------------------------------------------------------------
# Application components (PHP API, Vite) - shared by start-cms.ps1 and the monitor
# ---------------------------------------------------------------------------------------------
# OPcache for the built-in server (per process; php.ini is not changed). Measured 2026-12-02:
# ~420 ms -> ~35 ms per API request. revalidate_freq=0 so edited PHP files take effect at once.
# Added only when the extension ships with this PHP and is not already loaded.
function Get-CmsOpcacheArgs([string]$php) {
    # Never allowed to stop a start: any problem simply means "no OPcache".
    # (No double quotes in the php arguments: Windows PowerShell 5.1 mangles them for native commands.)
    try {
        if (-not $php) { return '' }
        $flags = '-d opcache.enable_cli=1 -d opcache.validate_timestamps=1 -d opcache.revalidate_freq=0 '
        $modules = @(& $php -m)
        if ($modules -contains 'Zend OPcache') { return $flags }
        $extDir = [string](& $php -r 'echo ini_get(''extension_dir'');')
        if (-not $extDir) { return '' }
        if (-not [System.IO.Path]::IsPathRooted($extDir)) { $extDir = Join-Path (Split-Path $php -Parent) $extDir }
        if (-not (Test-Path -LiteralPath (Join-Path $extDir 'php_opcache.dll'))) { return '' }
        return '-d zend_extension=opcache ' + $flags + '-d opcache.memory_consumption=128 '
    } catch { return '' }
}

# PHP's own defaults (2 MB uploads) reject papers the application allows; its limits apply instead.
$CmsPhpLimits = '-d upload_max_filesize=101M -d post_max_size=105M -d memory_limit=512M '

function Get-CmsComponents([string]$php, [string]$node) {
    $index = Join-Path $Cms.Backend 'public\index.php'
    $docroot = Join-Path $Cms.Backend 'public'
    $vite = Join-Path $Cms.Root 'node_modules\vite\bin\vite.js'
    return @(
        @{
            name = 'backend'; label = 'Laravel API'; port = $Cms.BackendPort; logPrefix = 'php'; test = ${function:Test-IsCmsBackend}
            cwd = $Cms.Backend; match = "127.0.0.1:$($Cms.BackendPort)"; healthUrl = "$($Cms.ApiUrl)/api/health"
            command = ('cmd.exe /d /c ""{0}" {4}{5}-S 127.0.0.1:{1} -t "{2}" "{3}" 1>>"{{LOG}}" 2>&1"' -f $php, $Cms.BackendPort, $docroot, $index, (Get-CmsOpcacheArgs $php), $CmsPhpLimits)
        },
        @{
            name = 'frontend'; label = 'React (Vite)'; port = $Cms.FrontendPort; logPrefix = 'vite'; test = ${function:Test-IsCmsFrontend}
            cwd = $Cms.Root; match = "--port $($Cms.FrontendPort)"; healthUrl = "$($Cms.FrontendUrl)/"
            command = ('cmd.exe /d /c ""{0}" "{1}" --host 127.0.0.1 --port {2} --strictPort 1>>"{{LOG}}" 2>&1"' -f $node, $vite, $Cms.FrontendPort)
        }
    )
}

# tracked = started by these scripts and still the same process; untracked = a CMS server started by
# hand (used, never stopped); conflict = an unrelated program holds the port (never touched).
function Get-CmsComponentState($c) {
    $tracked = @(Read-CmsState | Where-Object { $_.name -eq $c.name }) | Select-Object -First 1
    $owner = Get-PortOwner $c.port
    if ($tracked -and $owner -and $owner.ProcessId -eq $tracked.pid -and (Test-TrackedAlive $tracked)) { return @{ kind = 'tracked'; owner = $owner } }
    if ($null -eq $owner) { return @{ kind = 'free'; owner = $null } }
    if (& $c.test $owner) { return @{ kind = 'untracked'; owner = $owner } }
    return @{ kind = 'conflict'; owner = $owner }
}

function Start-CmsComponent($c) {
    New-Item -ItemType Directory -Force -Path $Cms.LogDir | Out-Null
    $log = Join-Path $Cms.LogDir ("{0}-{1}.log" -f $c.logPrefix, (Get-Date -Format 'yyyyMMdd-HHmmss'))
    $wrapper = Start-CmsDetached $c.name ($c.command -replace '\{LOG\}', $log) $c.cwd (Get-CmsServerEnvironment) $CmsRemovedVariables
    $deadline = (Get-Date).AddSeconds(45)
    $owner = $null
    while ((Get-Date) -lt $deadline) {
        $owner = Get-PortOwner $c.port
        if ($owner -and (& $c.test $owner)) { break }
        $owner = $null
        Start-Sleep -Milliseconds 500
    }
    if ($null -eq $owner) {
        Stop-CmsProcessTree $wrapper
        Write-CmsLog 'FAIL' ("{0} did not start listening on 127.0.0.1:{1} within 45 s. Last log lines:" -f $c.label, $c.port)
        Get-Content -LiteralPath $log -Tail 12 -ErrorAction SilentlyContinue | ForEach-Object { Write-CmsLog 'FAIL' "    $_" }
        return $false
    }
    $wrapperProc = Get-CimInstance Win32_Process -Filter "ProcessId=$wrapper" -ErrorAction SilentlyContinue
    $entries = @(Read-CmsState | Where-Object { $_.name -ne $c.name })
    $entries += [pscustomobject]@{
        name = $c.name; pid = [int]$owner.ProcessId; created = (Get-CreationKey $owner); match = $c.match
        wrapper = $wrapper; wrapperCreated = (Get-CreationKey $wrapperProc); log = $log; started = (Get-Date).ToString('o')
    }
    Write-CmsState $entries
    Write-CmsLog 'OK' ("{0} started: PID {1} on 127.0.0.1:{2} (log {3})" -f $c.label, $owner.ProcessId, $c.port, (Split-Path $log -Leaf))
    return $true
}

# Stops the servers these scripts started (PID + creation time + command line must all match).
function Stop-CmsManaged {
    $remaining = @()
    foreach ($e in @(Read-CmsState)) {
        if ($e.name -notin (@('backend', 'frontend') + $Cms.JobNames)) { continue }
        if (Stop-TrackedEntry $e) { Write-CmsLog 'OK' "$($e.name) stopped (PID $($e.pid))." }
        else { Write-CmsLog 'INFO' "$($e.name): PID $($e.pid) is no longer the process these scripts started; nothing to stop." }
    }
    Write-CmsState $remaining
}

# Health of the running stack. Returns $true when the API (with database), frontend and proxy answer.
function Test-CmsHealth([int]$apiWait = 30, [int]$frontWait = 60, [switch]$Quiet) {
    $ok = $true
    $h = Wait-CmsHttp "$($Cms.ApiUrl)/api/health" $apiWait
    $json = $null; try { $json = $h.Body | ConvertFrom-Json } catch { }
    if ($h.Status -eq 200 -and $json -and $json.ok -and $json.database.ok) {
        if (-not $Quiet) { Write-CmsLog 'OK' ("API healthy: database connected ({0} ms), storage {1}, email queue {2} queued (worker off)" -f $json.database.latency_ms, $json.storage, $json.email_queue.queued) }
    } else {
        $ok = $false
        if ($h.Body -match 'NODE_ENV=test') { Write-CmsLog 'FAIL' 'The API is running in test mode.' }
        Write-CmsLog 'FAIL' ("API health check failed (HTTP {0}; database ok: {1})." -f $h.Status, $(if ($json) { [bool]$json.database.ok } else { 'unknown' }))
    }
    $f = Wait-CmsHttp "$($Cms.FrontendUrl)/" $frontWait
    if ($f.Status -eq 200 -and $f.Body -match 'id="root"') { if (-not $Quiet) { Write-CmsLog 'OK' "Frontend answering on $($Cms.FrontendUrl)" } }
    else { $ok = $false; Write-CmsLog 'FAIL' ("Frontend check failed (HTTP {0})." -f $f.Status) }
    $p = Invoke-CmsHttpRetry "$($Cms.FrontendUrl)/api/health"
    if ($p.Status -eq 200 -and $p.Body -match '"database"') { if (-not $Quiet) { Write-CmsLog 'OK' "Vite proxies /api to the PHP API at $($Cms.ApiUrl)" } }
    else { $ok = $false; Write-CmsLog 'FAIL' ("Vite /api proxy check failed (HTTP {0}); is VITE_API_PROXY_TARGET wrong?" -f $p.Status) }
    if (-not $Quiet) {
        # The dev server must serve only the frontend (vite.config.ts server.fs): project files such
        # as backend sources, private uploads, logs and dumps must be refused.
        $leak = Invoke-CmsHttp "$($Cms.FrontendUrl)/backend-php/composer.json"
        if ($leak.Status -eq 403) { Write-CmsLog 'OK' 'Vite refuses to serve files outside src/, public/ and node_modules/' }
        else { $ok = $false; Write-CmsLog 'FAIL' ("Vite served a backend file (HTTP {0}); check server.fs in vite.config.ts before using the CMS." -f $leak.Status) }
    }
    return $ok
}

# Origin self-test. The API checks Origin on every state-changing request before routing, so a POST
# to the GET-only /api/health answers 404/405 when the origin is accepted and 403 ("Cross-origin
# request blocked") when it is refused. It reaches no route, writes nothing and uses no rate limit.
function Test-CmsOrigins([string]$baseUrl, [string[]]$origins = $Cms.AllOrigins) {
    $ok = $true
    foreach ($origin in $origins) {
        $o = Invoke-CmsHttpRetry "$baseUrl/api/health" 'POST' @{ Origin = $origin } '{}'
        if ($o.Status -in @(404, 405)) { Write-CmsLog 'OK' "state-changing requests (sign-in) from $origin pass the origin check" }
        else { $ok = $false; Write-CmsLog 'FAIL' ("origin check for {0}: HTTP {1} (expected 404/405; 403 means the origin is refused)." -f $origin, $o.Status) }
    }
    # Control: an origin that is not on the list must be refused.
    $bad = Invoke-CmsHttpRetry "$baseUrl/api/health" 'POST' @{ Origin = 'http://evil.example' } '{}'
    if ($bad.Status -eq 403) { Write-CmsLog 'OK' 'an unlisted origin is refused (403)' }
    else { $ok = $false; Write-CmsLog 'FAIL' "an unlisted origin was not refused (HTTP $($bad.Status))." }
    return $ok
}

# ---------------------------------------------------------------------------------------------
# Background jobs: the Laravel scheduler (announcement publishing, review reminders, schedule-change
# emails, session cleanup, stuck-email recovery) and the email worker. They change data and send
# mail, so they run ONLY when this machine is pinned to the working database
# (.local-run\expected-database.txt, written by backend-php\scripts\local-db\switch-database.ps1)
# and backend-php\.env names that same database. Never against the migration/test databases.
#   scheduler     on by default when pinned; CMS_SCHEDULER=off in backend-php\.env disables it.
#   email worker  off unless CMS_EMAIL_WORKER=on AND EMAIL_MODE is smtp or brevo (console mode would
#                 mark rows "sent" without sending). It only claims rows queued at or after
#                 CMS_EMAIL_WORKER_NOT_BEFORE (ISO-8601), default: when the machine was pinned.
#                 The recipient allow-list (EMAIL_ALLOWED_RECIPIENTS) still applies outside production.
# ---------------------------------------------------------------------------------------------
$Cms.WorkingDbNames = @('conference_cms_local')
$Cms.JobNames = @('scheduler', 'email-worker')

function Get-CmsJobPlan {
    $envFile = Join-Path $Cms.Backend '.env'
    $db = Read-DotEnvValue $envFile 'DB_NAME'
    $pinned = if (Test-Path -LiteralPath $Cms.ExpectedDbFile) { (Get-Content -LiteralPath $Cms.ExpectedDbFile -TotalCount 1).Trim() } else { $null }
    $plan = @{ eligible = $false; reason = ''; jobs = @(); notes = @(); cutoff = $null }
    # After the cutover the Docker live copy is the only place that may send email or run scheduled jobs.
    # scripts\restore-xampp-from-live.ps1 removes this marker when going back.
    if (Test-Path -LiteralPath (Join-Path $env:LOCALAPPDATA 'ConferenceCMS\live\cutover.txt')) { $plan.reason = 'the Docker live copy (http://localhost:8080) is the CMS since the cutover'; return $plan }
    if (-not $pinned) { $plan.reason = 'not pinned to the working database (background jobs never run on test databases)'; return $plan }
    if ($pinned -ne $db -or $Cms.WorkingDbNames -notcontains $db) { $plan.reason = "database $db is not the pinned working database"; return $plan }
    $plan.eligible = $true
    if ((Read-DotEnvValue $envFile 'CMS_SCHEDULER') -ne 'off') { $plan.jobs += 'scheduler' } else { $plan.notes += 'scheduler disabled (CMS_SCHEDULER=off)' }
    $want = Read-DotEnvValue $envFile 'CMS_EMAIL_WORKER'
    $mode = Read-DotEnvValue $envFile 'EMAIL_MODE'
    if ($want -ne 'on') { $plan.notes += 'email worker off (set CMS_EMAIL_WORKER=on to enable)' }
    elseif ($mode -notin @('smtp', 'brevo')) { $plan.notes += "email worker NOT started: EMAIL_MODE=$mode (needs smtp or brevo; see EMAIL_SYSTEM_SETUP.md)" }
    else {
        $cut = Read-DotEnvValue $envFile 'CMS_EMAIL_WORKER_NOT_BEFORE'
        if (-not $cut) { $cut = (Get-Item -LiteralPath $Cms.ExpectedDbFile).CreationTimeUtc.ToString('yyyy-MM-ddTHH:mm:ssZ') }
        $plan.cutoff = $cut
        $plan.jobs += 'email-worker'
    }
    return $plan
}

function Get-CmsJobEnvironment($plan) {
    $envVars = Get-CmsServerEnvironment
    if ($plan.jobs -contains 'email-worker') {
        # The scheduler gets the same gate so its stuck-email recovery covers the same rows.
        $envVars.EMAIL_WORKER_ENABLED = 'true'
        $envVars.EMAIL_WORKER_NOT_BEFORE = $plan.cutoff
    }
    return $envVars
}

function Get-CmsJobProcess([string]$name) {
    $entry = @(Read-CmsState | Where-Object { $_.name -eq $name }) | Select-Object -First 1
    if (-not $entry) { return $null }
    return Test-TrackedAlive $entry
}

# Starts planned jobs that are not running and stops tracked jobs that are no longer planned.
# Returns the number of planned jobs that could not be started.
function Sync-CmsJobs([string]$php, [switch]$Quiet) {
    $plan = Get-CmsJobPlan
    $failed = 0
    foreach ($e in @(Read-CmsState | Where-Object { $Cms.JobNames -contains $_.name })) {
        if ($plan.jobs -notcontains $e.name) {
            if (Stop-TrackedEntry $e) { Write-CmsLog 'OK' "$($e.name) stopped (no longer enabled for this database)." }
            Write-CmsState @(Read-CmsState | Where-Object { $_.name -ne $e.name })
        }
    }
    if (-not $plan.eligible) { if (-not $Quiet) { Write-CmsLog 'INFO' "Background jobs: none ($($plan.reason))." }; return 0 }
    foreach ($n in $plan.notes) { if (-not $Quiet) { Write-CmsLog 'INFO' "Background jobs: $n." } }
    $artisan = Join-Path $Cms.Backend 'artisan'
    foreach ($name in $plan.jobs) {
        if (Get-CmsJobProcess $name) { if (-not $Quiet) { Write-CmsLog 'OK' "$name already running (managed)." }; continue }
        $verb = if ($name -eq 'scheduler') { 'schedule:work' } else { 'emails:work' }
        $foreign = @(Get-CimInstance Win32_Process -Filter "Name='php.exe'" -ErrorAction SilentlyContinue | Where-Object { [string]$_.CommandLine -match [regex]::Escape($verb) })
        if ($foreign.Count -gt 0) { Write-CmsLog 'WARN' ("{0} is already running outside these scripts and was left alone: {1}" -f $name, (Format-ProcessForLog $foreign[0])); continue }
        New-Item -ItemType Directory -Force -Path $Cms.LogDir | Out-Null
        $log = Join-Path $Cms.LogDir ("{0}-{1}.log" -f $name, (Get-Date -Format 'yyyyMMdd-HHmmss'))
        $cmd = 'cmd.exe /d /c ""{0}" "{1}" {2} 1>>"{3}" 2>&1"' -f $php, $artisan, $verb, $log
        $remove = @('CMS_TEST_SERVER') + $(if ($plan.jobs -contains 'email-worker') { @() } else { @('EMAIL_WORKER_NOT_BEFORE') })
        $wrapper = Start-CmsDetached $name $cmd $Cms.Backend (Get-CmsJobEnvironment $plan) $remove
        $child = $null
        $deadline = (Get-Date).AddSeconds(15)
        while ((Get-Date) -lt $deadline -and -not $child) {
            Start-Sleep -Milliseconds 400
            $child = Get-CimInstance Win32_Process -Filter "ParentProcessId=$wrapper" -ErrorAction SilentlyContinue | Where-Object { $_.Name -eq 'php.exe' -and [string]$_.CommandLine -match [regex]::Escape($verb) } | Select-Object -First 1
        }
        Start-Sleep -Seconds 2
        if (-not $child -or -not (Get-Process -Id $child.ProcessId -ErrorAction SilentlyContinue)) {
            Stop-CmsProcessTree $wrapper
            $failed++
            Write-CmsLog 'FAIL' "$name did not keep running. Last log lines:"
            Get-Content -LiteralPath $log -Tail 8 -ErrorAction SilentlyContinue | ForEach-Object { Write-CmsLog 'FAIL' "    $_" }
            continue
        }
        $wrapperProc = Get-CimInstance Win32_Process -Filter "ProcessId=$wrapper" -ErrorAction SilentlyContinue
        $entries = @(Read-CmsState | Where-Object { $_.name -ne $name })
        $entries += [pscustomobject]@{
            name = $name; pid = [int]$child.ProcessId; created = (Get-CreationKey $child); match = $verb
            wrapper = $wrapper; wrapperCreated = (Get-CreationKey $wrapperProc); log = $log; started = (Get-Date).ToString('o')
        }
        Write-CmsState $entries
        $extra = if ($name -eq 'email-worker') { " (only email queued at or after $($plan.cutoff))" } else { '' }
        Write-CmsLog 'OK' ("{0} started: PID {1}{2} (log {3})" -f $name, $child.ProcessId, $extra, (Split-Path $log -Leaf))
    }
    return $failed
}

# Processes that must not run with this stack: email/scheduler workers not started by these scripts
# (the managed jobs above and the scheduler's schedule:run children are expected) and the Node API.
function Get-CmsForbiddenProcesses {
    $own = @(Read-CmsState | Where-Object { $Cms.JobNames -contains $_.name } | ForEach-Object { [int]$_.pid })
    $found = @()
    $found += @(Get-CimInstance Win32_Process -Filter "Name='php.exe'" -ErrorAction SilentlyContinue |
        Where-Object { [string]$_.CommandLine -match 'emails:work|schedule:work|schedule:run|queue:work|queue:listen' } |
        Where-Object { $own -notcontains [int]$_.ProcessId -and $own -notcontains [int]$_.ParentProcessId })
    $found += @(Get-CimInstance Win32_Process -Filter "Name='node.exe'" -ErrorAction SilentlyContinue |
        Where-Object { [string]$_.CommandLine -like "*$($Cms.Root)\server*" -or [string]$_.CommandLine -match 'server[\\/](src|dist)[\\/]server' })
    return $found
}
