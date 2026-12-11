<#
.SYNOPSIS
  Manages the Docker environments. See INFRASTRUCTURE_SETUP.md and LIVE_DOCKER.md.

  Test copy (synthetic data, http://localhost:8090):  scripts\scalable.ps1 <action>
  Live copy (your real data, http://localhost:8080):  scripts\scalable.ps1 -Live <action>
  The two have separate databases, files, passwords, networks and ports.

.DESCRIPTION
  scripts\scalable.ps1 start [-Replicas 2] [-Build] [-Monitoring]
  scripts\scalable.ps1 stop | restart | status
  scripts\scalable.ps1 scale -Replicas 3
  scripts\scalable.ps1 update                        builds the current code and replaces the copies one at a time
  scripts\scalable.ps1 rollback                      returns to the version before the last update
  scripts\scalable.ps1 backup [-CopyTo E:\cms-backups]   also copies the new backup elsewhere and checks it
  scripts\scalable.ps1 restore [-Backup <folder>]     replaces the data of that copy; asks first unless -Force
  scripts\scalable.ps1 -Live migrate                  copies conference_cms_local and its files into the live copy and
                                                     checks every row; email stays off. Never changes the XAMPP database.
  scripts\scalable.ps1 logs [-Service worker]        the last 200 log lines of every service (or one), with times
  scripts\scalable.ps1 queue                          email queue, daily limit and worker heartbeat; sends nothing
  scripts\scalable.ps1 -Live cutover-check            what the cutover would do, checked now; changes nothing
  scripts\scalable.ps1 -Live cutover                  (only with your approval) LIVE_DOCKER.md section 4
                                                     add -Confirmation CUTOVER to approve without the prompt

  It never touches the XAMPP application, its database or its files. Stopping keeps all data.
  Passwords are generated once and stored in %LOCALAPPDATA%\ConferenceCMS\scalable.
#>
[CmdletBinding()]
param([Parameter(Position = 0)][ValidateSet('start', 'stop', 'restart', 'status', 'scale', 'update', 'rollback', 'backup', 'restore', 'migrate', 'cutover', 'cutover-check', 'email-check', 'logs', 'queue')][string]$Action = 'status',
      [ValidateRange(1, 4)][int]$Replicas = 0, [switch]$Build, [switch]$Monitoring, [string]$Backup, [switch]$Force, [switch]$Live, [switch]$WaitForDocker, [string]$NotBefore,
      # Non-interactive approval of -Live cutover (exactly 'CUTOVER'); without it the script asks.
      [string]$Confirmation,
      [ValidateSet('', 'app', 'worker', 'scheduler', 'gateway', 'mysql', 'redis', 'storage')][string]$Service = '',
      # backup: also copy the new backup folder here (external disk, synced folder); skipped if the place is missing.
      [string]$CopyTo)

$Root = Split-Path $PSScriptRoot -Parent
if ($Live) {
    $Home_ = Join-Path $env:LOCALAPPDATA 'ConferenceCMS\live'; $EnvFile = Join-Path $Home_ 'live.env'; $Project = 'cms-live'
    $Db = 'conference_cms_local'; $DbUser = 'cms_local_app'; $Port = 8080; $MailPort = 8025; $GrafanaPort = 3000
} else {
    $Home_ = Join-Path $env:LOCALAPPDATA 'ConferenceCMS\scalable'; $EnvFile = Join-Path $Home_ 'scalable.env'; $Project = 'cms-scalable'
    $Db = 'conference_cms_scale'; $DbUser = 'cms_scale_app'; $Port = 8090; $MailPort = 8026; $GrafanaPort = 3001
}
$ComposeFiles = @('-f', (Join-Path $Root 'deploy\scalable\compose.yaml'))
if ($Live) { $ComposeFiles += @('-f', (Join-Path $Root 'deploy\scalable\live.yaml')) }
$Url = "http://localhost:$Port"
$docker = (Get-Command docker -ErrorAction SilentlyContinue).Source
if (-not $docker) { $docker = 'C:\Program Files\Docker\Docker\resources\bin\docker.exe' }
if (-not (Test-Path $docker)) { Write-Host 'Docker Desktop is not installed.' -ForegroundColor Red; exit 1 }
$env:PATH = (Split-Path $docker) + ';' + $env:PATH   # its credential helper and Compose live there

function Invoke-Compose { & $docker compose -p $Project --env-file $EnvFile @ComposeFiles @args }
# Same, with text for the program's standard input (a function does not pass pipeline input on by itself).
function Send-Compose([string]$StdinText) { $StdinText | & $docker compose -p $Project --env-file $EnvFile @ComposeFiles @args }
function Stop-Script([string]$Message) {
    Write-Host "PROBLEM  $Message" -ForegroundColor Red
    if ($Live -and $Action -eq 'backup') { try { Write-Utf8 (Join-Path $Home_ 'backups\LAST-RESULT.txt') "$(Get-Date -Format o) FAILED $Message`n" } catch { } }
    exit 1
}
function New-Password { $b = New-Object byte[] 24; $r = [Security.Cryptography.RandomNumberGenerator]::Create(); $r.GetBytes($b); ([Convert]::ToBase64String($b)) -replace '[+/=]', 'x' }
function Read-Setting([string]$Name) { ((Get-Content $EnvFile | Where-Object { $_ -like "$Name=*" }) -replace "^$Name=", '') }
function Write-Utf8([string]$Path, [string]$Text) { [IO.File]::WriteAllText($Path, $Text, (New-Object Text.UTF8Encoding $false)) }
function Set-Setting([string]$Name, [string]$Value) {
    $lines = @(Get-Content $EnvFile | Where-Object { $_ -notlike "$Name=*" }) + "$Name=$Value"
    Write-Utf8 $EnvFile (($lines -join "`n") + "`n")
}

function Initialize-Environment {
    New-Item -ItemType Directory -Force -Path (Join-Path $Home_ 'init') | Out-Null
    if (-not (Test-Path $EnvFile)) {
        if ($Live) {
            # Only you can read this folder: it will hold the Brevo key.
            $acl = New-Object System.Security.AccessControl.DirectorySecurity; $acl.SetAccessRuleProtection($true, $false)
            foreach ($sid in @([Security.Principal.WindowsIdentity]::GetCurrent().User.Value, 'S-1-5-18', 'S-1-5-32-544')) {
                $acl.AddAccessRule((New-Object System.Security.AccessControl.FileSystemAccessRule((New-Object Security.Principal.SecurityIdentifier $sid), 'FullControl', 'ContainerInherit,ObjectInherit', 'None', 'Allow')))
            }
            Set-Acl -LiteralPath $Home_ -AclObject $acl
        }
        $text = "CMS_SCALE_HOME=$($Home_ -replace '\\', '/')`nAPP_REPLICAS=2`nSHOW_REPLICA=$(if ($Live) { 0 } else { 1 })`n"
        foreach ($k in 'SESSION_SECRET', 'DB_PASSWORD', 'REDIS_PASSWORD', 'S3_SECRET', 'MYSQL_ROOT_PASSWORD', 'GRAFANA_PASSWORD') { $text += "$k=$(New-Password)$(New-Password)`n" }
        Write-Utf8 $EnvFile $text
    }
    $settings = @{ CMS_PORT = $Port; MAIL_PORT = $MailPort; GRAFANA_PORT = $GrafanaPort; DB_NAME = $Db; DB_USER = $DbUser }
    # Until the cutover the live copy sends no email at all (console mode, no worker).
    if ($Live) {
        $settings += @{ EMAIL_MODE = 'console'; EMAIL_WORKER_ENABLED = 'false'; EMAIL_WORKER_NOT_BEFORE = '' }
        # The Brevo settings of the XAMPP application, copied without being shown. Unused while EMAIL_MODE=console.
        $xampp = Join-Path $Root 'backend-php\.env'
        foreach ($k in 'BREVO_API_KEY', 'MAIL_FROM', 'EMAIL_ALLOWED_RECIPIENTS') {
            $line = Get-Content $xampp | Where-Object { $_ -match "^$k=" } | Select-Object -Last 1
            if ($line) { $settings[$k] = ($line -replace "^$k=", '').Trim().Trim('"') }
        }
    }
    else { $settings += @{ EMAIL_VERIFICATION_ENFORCED_FROM = '2030-01-01T00:00:00Z' } }
    foreach ($k in $settings.Keys) { if (-not (Select-String -Path $EnvFile -Pattern "^$k=" -Quiet)) { Set-Setting $k $settings[$k] } }
    $sqlFile = Join-Path $Home_ 'init\10-cms.sql'
    if (Test-Path $sqlFile) { return }
    if ($Live) {
        # Accounts only. The data comes from "scalable.ps1 -Live migrate". The owner account (locked) owns the triggers.
        Write-Utf8 $sqlFile ((@"
CREATE DATABASE $Db CHARACTER SET utf8mb4 COLLATE utf8mb4_0900_ai_ci;
CREATE USER 'cms_local_owner'@'localhost' IDENTIFIED BY '$(New-Password)' ACCOUNT LOCK;
GRANT SELECT, INSERT, UPDATE, DELETE, TRIGGER ON ``$Db``.* TO 'cms_local_owner'@'localhost';
CREATE USER '$DbUser'@'%' IDENTIFIED BY '$(Read-Setting 'DB_PASSWORD')';
GRANT SELECT, INSERT ON ``$Db``.* TO '$DbUser'@'%';
CREATE TABLE $Db.roles (code VARCHAR(40) PRIMARY KEY);
"@) -replace "`r`n", "`n")
        return
    }
    # The synthetic data set (schema, reference rows, example accounts) comes from the test lab.
    $dump = Join-Path $env:LOCALAPPDATA 'ConferenceCMS\test-lab\verify.sql'
    if (-not (Test-Path $dump)) {
        Write-Host '==> Creating the synthetic database (first time only)'
        $bash = 'C:\Program Files\Git\bin\bash.exe'
        & $bash (Join-Path $Root 'scripts/test-lab/lab.sh') up | Out-Host
        & $bash (Join-Path $Root 'scripts/test-lab/lab.sh') down | Out-Host
        if (-not (Test-Path $dump)) { Stop-Script 'The synthetic database could not be created (see above).' }
    }
    $sql = [IO.File]::ReadAllText($dump) -replace 'DEFINER=`[^`]+`@`[^`]+`', 'DEFINER=`cms_scale_owner`@`localhost`'
    $pw = Read-Setting 'DB_PASSWORD'
    # The application account has no rights to change tables, and can only add to the audit log.
    $grants = [regex]::Matches($sql, 'CREATE TABLE `([a-z_]+)`') | ForEach-Object { $_.Groups[1].Value } | Where-Object { $_ -ne 'audit_logs' } |
        ForEach-Object { "GRANT UPDATE, DELETE ON ``$Db``.``$_`` TO 'cms_scale_app'@'%';" }
    Write-Utf8 $sqlFile (@"
CREATE DATABASE $Db CHARACTER SET utf8mb4 COLLATE utf8mb4_0900_ai_ci;
CREATE USER 'cms_scale_owner'@'localhost' IDENTIFIED BY '$(New-Password)' ACCOUNT LOCK;
GRANT SELECT, INSERT, UPDATE, DELETE, TRIGGER ON ``$Db``.* TO 'cms_scale_owner'@'localhost';
CREATE USER 'cms_scale_app'@'%' IDENTIFIED BY '$pw';
GRANT SELECT, INSERT ON ``$Db``.* TO 'cms_scale_app'@'%';
USE $Db;
$sql
$($grants -join "`n")
"@ -replace "`r`n", "`n")
}

function Wait-Healthy([int]$Seconds) {
    for ($i = 0; $i -lt $Seconds; $i += 2) {
        try { if ((Invoke-WebRequest "$Url/api/health" -UseBasicParsing -TimeoutSec 5).StatusCode -eq 200) { return $true } } catch { }
        Start-Sleep 2
    }
    return $false
}

function Start-Environment {
    & $docker info --format '{{.ServerVersion}}' 2>$null | Out-Null
    if ($LASTEXITCODE -ne 0 -and $WaitForDocker) {
        # Used at sign-in: open Docker Desktop and give it up to five minutes.
        $desktop = 'C:\Program Files\Docker\Docker\Docker Desktop.exe'
        if (-not (Get-Process 'Docker Desktop' -ErrorAction SilentlyContinue) -and (Test-Path $desktop)) { Start-Process $desktop }
        for ($i = 0; $i -lt 150 -and $LASTEXITCODE -ne 0; $i++) { Start-Sleep 2; & $docker info --format '{{.ServerVersion}}' 2>$null | Out-Null }
    }
    if ($LASTEXITCODE -ne 0) { Stop-Script 'Docker Desktop is not running. Start it, wait until it says "Engine running", and try again.' }
    $free = [int]((Get-CimInstance Win32_OperatingSystem).FreePhysicalMemory / 1024)
    $disk = [int]((Get-PSDrive C).Free / 1GB)
    Write-Host "Free memory: $free MB; free disk: $disk GB"
    if ($disk -lt 10) { Stop-Script 'Less than 10 GB of free disk space.' }
    $running = @(& $docker ps -q --filter "label=com.docker.compose.project=$Project").Count -gt 0
    if (-not $running) {
        if ($free -lt 1200) { Stop-Script 'Less than 1.2 GB of free memory. Close some programs (browsers use the most) and try again.' }
        foreach ($port in @($Port) + $(if ($Live) { @() } else { @($MailPort) })) {
            if (Get-NetTCPConnection -State Listen -LocalPort $port -ErrorAction SilentlyContinue) { Stop-Script "Port $port is already used by another program." }
        }
    }
    Initialize-Environment
    if ($Live -and -not (Test-Path (Join-Path $Home_ 'migrated.txt'))) { Stop-Script 'The live copy has no data yet. Run: scripts\scalable.ps1 -Live migrate' }
    # Only one place may send real email: never start the live worker while the XAMPP worker or scheduler runs.
    if ($Live -and (Read-Setting 'EMAIL_WORKER_ENABLED') -eq 'true') {
        $xampp = @(Get-XamppJobs)
        if ($xampp) { Stop-Script "The XAMPP email worker or scheduler is running ($($xampp -join ', ')). Stop XAMPP first (stop-cms.bat); the live copy was not started." }
    }
    # The email catcher is for the test copy only.
    if ($Live) { Invoke-Compose rm -s -f mail-catcher 2>$null | Out-Null }
    if ($Replicas) { Set-Setting 'APP_REPLICAS' $Replicas }
    if ($Build -or -not (& $docker images -q conference-cms:local) -or -not (& $docker images -q conference-cms-gateway:local)) {
        Write-Host '==> Building the images (several minutes the first time)'
        Invoke-Compose build app gateway
        if ($LASTEXITCODE -ne 0) { Stop-Script 'The build failed (see above).' }
    }
    Invoke-Compose config --quiet
    if ($LASTEXITCODE -ne 0) { Stop-Script 'The configuration is not valid (see above).' }
    $profileArgs = @(); $metrics = ''
    if ($Monitoring -and $Live -and -not ((Read-Setting 'DB_MONITOR_USER') -and (Read-Setting 'DB_GRAFANA_USER'))) {
        # Without the restricted accounts the exporter and Grafana would read the real database with the application
        # account (all data). On the live copy that fallback is refused instead of happening silently: the CMS starts,
        # monitoring does not.
        Write-Host 'Monitoring NOT started: its restricted database accounts are missing (scripts\db-hardening.ps1 -Live monitor-account -Apply).' -ForegroundColor Yellow
        $Monitoring = $false
    }
    if ($Monitoring) {
        $profileArgs = '--profile', 'monitoring'; $metrics ='access_log syslog:server=log-exporter:5531,tag=nginx timing;'
        Invoke-Compose @profileArgs up -d --no-build --no-deps log-exporter   # the load balancer looks it up when it starts
    }
    Set-Setting 'METRICS_LOG' $metrics
    Invoke-Compose @profileArgs up -d --no-build
    if ($LASTEXITCODE -ne 0) { Stop-Script 'Some services did not start (see above).' }
    # Uploads go to a private bucket; create it once.
    Invoke-Compose exec -T app php -r 'require "vendor/autoload.php"; $c = new Aws\S3\S3Client(["version" => "latest", "region" => getenv("S3_REGION"), "endpoint" => getenv("S3_ENDPOINT"), "use_path_style_endpoint" => true, "credentials" => ["key" => getenv("S3_ACCESS_KEY_ID"), "secret" => getenv("S3_SECRET_ACCESS_KEY")]]); $b = getenv("S3_BUCKET"); if (!$c->doesBucketExistV2($b)) { $c->createBucket(["Bucket" => $b]); }'.Replace('"', '\"')
    if ($LASTEXITCODE -ne 0) { Stop-Script 'File storage is not ready.' }
    if (-not (Wait-Healthy 90)) { Invoke-Compose ps; Stop-Script "$Url does not answer." }
    Write-Host "`nReady: $Url" -ForegroundColor Green
    if ($Live) { Write-Host "  Your real data. Email: $(Read-Setting 'EMAIL_MODE')$(if ((Read-Setting 'EMAIL_WORKER_ENABLED') -ne 'true') { ', worker off' })" }
    else { Write-Host "  Caught email:  http://localhost:$MailPort"; Write-Host '  Example sign-in: e2e-convenor@example.com / Str0ng!Pass1 (synthetic data only)' }
    if ($Monitoring) { Write-Host "  Monitoring:    http://localhost:$GrafanaPort (user admin, password: GRAFANA_PASSWORD in $EnvFile)" }
}

# New copies start and answer before the old ones stop. The load balancer itself is replaced last (about two seconds).
function Switch-Version {
    $old = @(Invoke-Compose ps -q app)
    Invoke-Compose up -d --no-build --no-recreate --scale "app=$($old.Count * 2)" app
    if ($LASTEXITCODE -ne 0) { Stop-Script 'The new version did not start; the old one is still running.' }
    $new = @(Invoke-Compose ps -q app | Where-Object { $old -notcontains $_ })
    for ($i = 0; $i -lt 60; $i++) {
        if (@($new | Where-Object { (& $docker inspect -f '{{.State.Health.Status}}' $_) -ne 'healthy' }).Count -eq 0) { break }
        Start-Sleep 2
    }
    if ($i -eq 60) { & $docker rm -f $new | Out-Null; Stop-Script 'The new version is not healthy and was removed; the old one is still running.' }
    Start-Sleep 6   # the load balancer looks for new copies every 5 seconds
    foreach ($id in $old) { & $docker stop -t 40 $id | Out-Null; & $docker rm $id | Out-Null }
    Invoke-Compose up -d --no-build --no-deps worker scheduler
    Invoke-Compose up -d --no-build --no-deps gateway
    if (-not (Wait-Healthy 60)) { Stop-Script "$Url does not answer." }
}

# XAMPP background jobs (email worker, scheduler) and its API, as running processes on this computer.
function Get-XamppJobs {
    $found = @(Get-CimInstance Win32_Process -Filter "Name='php.exe'" -ErrorAction SilentlyContinue |
        Where-Object { [string]$_.CommandLine -match 'emails:work|schedule:work|schedule:run|queue:work' } |
        ForEach-Object { "PID $($_.ProcessId) " + $(if ([string]$_.CommandLine -match 'emails:work') { 'email worker' } else { 'scheduler' }) })
    if (Get-NetTCPConnection -State Listen -LocalPort 4237 -ErrorAction SilentlyContinue) { $found += 'XAMPP API on port 4237' }
    return $found
}

# The dump the live copy was last made from: the reference for "what changed since".
function Get-MigrationSource {
    $kept = Join-Path $Home_ 'migration-source.sql'
    if (Test-Path $kept) { return $kept }
    $marker = Join-Path $Home_ 'migrated.txt'
    if (Test-Path $marker) {
        $dir = ((Get-Content $marker | Where-Object { $_ -like 'source=*' }) -replace '^source=', '')
        $dump = Join-Path $dir "$Db.sql"
        if ($dir -and (Test-Path $dump)) { Copy-Item $dump $kept; return $kept }
    }
    return $null
}

# A fresh dump of the live copy's database, as a file on this computer.
function Export-LiveDatabase {
    $dir = Join-Path $Home_ 'compare'; New-Item -ItemType Directory -Force -Path $dir | Out-Null
    $file = Join-Path $dir 'live-now.sql'
    Invoke-Compose exec -T mysql sh -c "MYSQL_PWD=`$MYSQL_ROOT_PASSWORD mysqldump -uroot --single-transaction --triggers --no-tablespaces --set-gtid-purged=OFF --hex-blob --default-character-set=utf8mb4 $Db > /tmp/live-now.sql"
    if ($LASTEXITCODE -ne 0) { Stop-Script 'The live database could not be read.' }
    Invoke-Compose cp mysql:/tmp/live-now.sql $file
    Invoke-Compose exec -T mysql rm -f /tmp/live-now.sql
    return $file
}

# Tables whose content differs between two dumps, compared in a throwaway MySQL without network.
# Sign-in sessions and sign-in bookkeeping do not count (deploy/scalable/compare-data.sh).
function Compare-Data([string]$A, [string]$B) {
    $name = 'cms-compare-' + [guid]::NewGuid().ToString('N').Substring(0, 8)
    $script = Join-Path $Root 'deploy\scalable\compare-data.sh'
    & $docker run -d --name $name --network none -e "MYSQL_ROOT_PASSWORD=$(New-Password)" -v "${A}:/a.sql:ro" -v "${B}:/b.sql:ro" -v "${script}:/compare.sh:ro" `
        mysql:8.0 --innodb-buffer-pool-size=64M --performance-schema=OFF --skip-log-bin | Out-Null
    if ($LASTEXITCODE -ne 0) { Stop-Script 'The comparison database could not be started.' }
    try { $out = @(& $docker exec $name bash /compare.sh 2>&1); $rc = $LASTEXITCODE } finally { & $docker rm -f $name 2>$null | Out-Null }
    $summary = $out | Where-Object { "$_" -like 'compared *' }
    if ($rc -ne 0 -or -not $summary -or [int]("$summary" -replace '\D', '') -lt 70) { $out | Out-Host; Stop-Script 'The comparison failed; nothing was changed.' }
    return @($out | Where-Object { "$_" -match '^[a-z_0-9]+$' })
}

# Decides which data the live copy keeps at the cutover. XAMPP and the live copy started equal (the migration
# source); whichever side has real changes since then wins. If both have, nothing is decided automatically.
function Get-CutoverPlan {
    $source = Get-MigrationSource
    if (-not $source) { Stop-Script 'The live copy has no recorded source. Run: scripts\scalable.ps1 -Live migrate' }
    Write-Host '==> Fresh backup of conference_cms_local (read only)'
    & powershell -NoProfile -ExecutionPolicy Bypass -File (Join-Path $Root 'backend-php\scripts\local-db\backup.ps1') | Out-Host
    if ($LASTEXITCODE -ne 0) { Stop-Script 'The XAMPP backup failed; nothing was changed.' }
    $xBackup = (Get-ChildItem (Join-Path $env:LOCALAPPDATA 'ConferenceCMS\backups') -Directory | Sort-Object Name | Select-Object -Last 1).FullName
    $xDump = Join-Path $xBackup "$Db.sql"
    Write-Host '==> Comparing XAMPP and the live copy with the copy made on' (Get-Item $source).LastWriteTime.ToString('yyyy-MM-dd HH:mm')
    $liveDump = Export-LiveDatabase
    $xChanged = Compare-Data $source $xDump
    $lChanged = Compare-Data $source $liveDump
    Write-Host "    XAMPP changed since then:     $(if ($xChanged) { $xChanged -join ', ' } else { 'nothing' })"
    Write-Host "    live copy changed since then: $(if ($lChanged) { $lChanged -join ', ' } else { 'nothing' })"
    $decision = if (-not $xChanged) { 'keep-live' } elseif (-not $lChanged) { 'copy-xampp' } else { 'conflict' }
    return @{ decision = $decision; xampp = $xChanged; live = $lChanged; xamppBackup = $xBackup }
}

# Copies the XAMPP database and its uploaded files into the live copy and proves the copy is identical.
# The XAMPP database is only read (by its backup account). Whatever the live copy held before is replaced.
function Invoke-Migration {
    if (-not $Live) { Stop-Script 'migrate is only for the live copy (-Live).' }
    Initialize-Environment
    $backupScript = Join-Path $Root 'backend-php\scripts\local-db\backup.ps1'
    Write-Host '==> Fresh backup of conference_cms_local (read only)'
    & powershell -NoProfile -ExecutionPolicy Bypass -File $backupScript | Out-Host
    if ($LASTEXITCODE -ne 0) { Stop-Script 'The backup failed; nothing was changed.' }
    $source = (Get-ChildItem (Join-Path $env:LOCALAPPDATA 'ConferenceCMS\backups') -Directory | Sort-Object Name | Select-Object -Last 1).FullName
    $manifest = Get-Content (Join-Path $source 'manifest.json') -Raw | ConvertFrom-Json
    $dump = Join-Path $source "$Db.sql"
    if ((Get-FileHash $dump -Algorithm SHA256).Hash -ne ($manifest.files | Where-Object { $_.name -eq "$Db.sql" }).sha256.ToUpper()) { Stop-Script 'The backup does not match its checksum.' }
    Write-Host "    $source"

    Write-Host '==> Stopping the live application (nothing may write during the copy)'
    Invoke-Compose stop gateway app worker scheduler 2>$null
    Invoke-Compose up -d --no-build mysql redis storage
    for ($i = 0; $i -lt 60; $i++) {
        # "ping" answers during MySQL's first-time setup too; a real query does not.
        Invoke-Compose exec -T mysql sh -c "MYSQL_PWD=`$MYSQL_ROOT_PASSWORD mysql -uroot -D $Db -e 'SELECT 1'" 2>$null | Out-Null
        if ($LASTEXITCODE -eq 0) { break }; Start-Sleep 2
    }
    $mysql = 'MYSQL_PWD=$MYSQL_ROOT_PASSWORD mysql -uroot --default-character-set=utf8mb4'
    $dumpCmd = "MYSQL_PWD=`$MYSQL_ROOT_PASSWORD mysqldump -uroot --single-transaction --triggers --no-tablespaces --set-gtid-purged=OFF --hex-blob --default-character-set=utf8mb4 $Db"
    Write-Host '==> Loading the copy'
    Invoke-Compose cp $dump mysql:/tmp/source.sql
    Invoke-Compose exec -T mysql sh -c "$mysql -e 'DROP DATABASE IF EXISTS $Db; CREATE DATABASE $Db CHARACTER SET utf8mb4 COLLATE utf8mb4_0900_ai_ci' && $mysql $Db < /tmp/source.sql"
    if ($LASTEXITCODE -ne 0) { Stop-Script 'The copy could not be loaded.' }
    $grants = "SELECT CONCAT('GRANT UPDATE, DELETE ON $Db.', table_name, ' TO ''$DbUser''@''%'';') FROM information_schema.tables WHERE table_schema='$Db' AND table_type='BASE TABLE' AND table_name<>'audit_logs'"
    # SQL goes in through standard input: PowerShell 5.1 damages quotes inside arguments.
    Send-Compose $grants exec -T mysql sh -c "$mysql -N | $mysql"
    if ($LASTEXITCODE -ne 0) { Stop-Script 'The account rights could not be set.' }

    Write-Host '==> Checking that the copy is identical'
    # Both dumps without their comment lines (dates, versions), compared by checksum.
    $check = Invoke-Compose exec -T mysql sh -c "a=`$(grep -v '^-- ' /tmp/source.sql | sha256sum | cut -c1-64); b=`$($dumpCmd 2>/dev/null | grep -v '^-- ' | sha256sum | cut -c1-64); echo `$a `$b; rm /tmp/source.sql"
    $counts = Send-Compose "SELECT (SELECT COUNT(*) FROM information_schema.tables WHERE table_schema='$Db' AND table_type='BASE TABLE'), (SELECT COUNT(*) FROM information_schema.triggers WHERE trigger_schema='$Db')" exec -T mysql sh -c "$mysql -N"
    $a, $b = "$check".Trim() -split '\s+'
    Write-Host "    tables and triggers: $counts; source $($a.Substring(0,12)), copy $($b.Substring(0,12))"
    if ($a -ne $b -or "$counts".Trim() -notmatch '^71\s+14$') { Stop-Script 'The copy is NOT identical. The live copy must not be used; XAMPP is unchanged.' }

    Write-Host '==> Uploaded files'
    $zip = Join-Path $source 'uploads.zip'
    $files = 0
    if (Test-Path $zip) {
        $tmp = Join-Path $Home_ ('files-' + [guid]::NewGuid().ToString('N')); Expand-Archive $zip $tmp
        $files = @(Get-ChildItem $tmp -Recurse -File).Count
        Invoke-Compose up -d --no-build --no-deps --scale app=1 app | Out-Null
        $app = @(Invoke-Compose ps -q app)[0]
        & $docker cp "$tmp\." "${app}:/tmp/import" | Out-Null
        # Each file through the application's own storage, so keys and types are exactly what it expects;
        # then every file is read back and compared.
        & $docker exec $app php -r '
            require "vendor/autoload.php"; $app = require "bootstrap/app.php"; $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
            $d = App\Storage\Storage::driver(); $n = 0; $bad = 0;
            foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator("/tmp/import", FilesystemIterator::SKIP_DOTS)) as $f) {
                $rel = str_replace("\\", "/", substr($f->getPathname(), strlen("/tmp/import/")));
                [$area, $key] = explode("/", $rel, 2) + [1 => ""];
                if (!in_array($area, ["public", "private"], true) || $key === "") { fwrite(STDERR, "skipped $rel\n"); continue; }
                $body = file_get_contents($f->getPathname()); $d->put($area, $key, $body);
                if ($d->get($area, $key) !== $body) $bad++; $n++;
            }
            echo "$n copied, $bad different\n"; exit($bad ? 1 : 0);'
        $ok = $LASTEXITCODE -eq 0
        & $docker exec -u root $app rm -rf /tmp/import
        Remove-Item -Recurse -Force -LiteralPath $tmp
        if (-not $ok) { Stop-Script 'Some files were not copied correctly.' }
    }
    Write-Host "    $files file(s)"
    Copy-Item $dump (Join-Path $Home_ 'migration-source.sql') -Force   # backups of XAMPP are pruned; this reference is not
    Write-Utf8 (Join-Path $Home_ 'migrated.txt') "$(Get-Date -Format o)`nsource=$source`nfiles=$files`n"
    Write-Host 'The live copy now holds an identical copy of your data. Email is still off.' -ForegroundColor Green
}

# A backup of this copy's database and files, with checksums. Returns its folder.
function Invoke-Backup {
    $name = Get-Date -Format 'yyyyMMdd-HHmmss'; $dir = Join-Path $Home_ "backups\$name"
    New-Item -ItemType Directory -Force -Path $dir | Out-Null
    # Dump and archive inside the containers, then copy: PowerShell pipes would damage the bytes.
    # With the binary log on (db-hardening.ps1 binlog-on), the dump records its position as a comment
    # (--source-data=2), where a point-in-time recovery starts replaying. With it off, the command is as before.
    Invoke-Compose exec -T mysql sh -c "export MYSQL_PWD=`$MYSQL_ROOT_PASSWORD; SD=; case `$(mysql -uroot -N -e 'SELECT @@log_bin') in 1) SD=--source-data=2;; esac; mysqldump -uroot --single-transaction `$SD --triggers --hex-blob --set-gtid-purged=OFF $Db | gzip > /tmp/db.sql.gz && gzip -t /tmp/db.sql.gz"
    if ($LASTEXITCODE -ne 0) { Stop-Script 'The database backup failed.' }
    Invoke-Compose cp mysql:/tmp/db.sql.gz "$dir\database.sql.gz"
    & $docker run --rm --network none -v ${Project}_storage-data:/data:ro -v "${dir}:/out" --user root conference-cms:local tar --xattrs --xattrs-include=user.* -czf /out/files.tar.gz -C /data .
    if ($LASTEXITCODE -ne 0) { Stop-Script 'The file backup failed.' }
    if ($Live) { Save-RecoveryInfo $dir }
    Get-ChildItem $dir -Recurse -File | Where-Object { $_.Name -ne 'SHA256SUMS.txt' } |
        ForEach-Object { "$((Get-FileHash $_.FullName).Hash)  $($_.FullName.Substring($dir.Length + 1))" } | Set-Content "$dir\SHA256SUMS.txt"
    # Retention: the newest 14 complete backups are kept; folders marked with KEEP.txt (e.g. the backups made before
    # automatic backups existed, or one you want to keep for good) are never removed. Only complete backups (with
    # SHA256SUMS.txt) count and are pruned: a failed run (e.g. Docker not running) leaves an incomplete folder, which
    # must not take the place of a good backup. Incomplete folders are left alone (they hold no verified data).
    Get-ChildItem (Join-Path $Home_ 'backups') -Directory | Where-Object { $_.Name -match '^\d{8}-\d{6}$' -and (Test-Path (Join-Path $_.FullName 'SHA256SUMS.txt')) -and -not (Test-Path (Join-Path $_.FullName 'KEEP.txt')) } |
        Sort-Object Name -Descending | Select-Object -Skip 14 | ForEach-Object { Remove-Item -LiteralPath $_.FullName -Recurse -Force; Write-Host "    removed old backup $($_.Name) (retention 14)" }
    Write-Host "Backup: $dir" -ForegroundColor Green
    return $dir
}

# Everything needed to rebuild the operational copy on a new computer, kept inside the backup folder (which, like the
# whole live folder, only your account, SYSTEM and administrators can open). The settings file holds the passwords and the
# Brevo key: never copy a backup to an unencrypted or shared place with it (scalable.ps1 -CopyTo leaves it out).
function Save-RecoveryInfo([string]$Dir) {
    $cfg = Join-Path $Dir 'config'; New-Item -ItemType Directory -Force -Path $cfg | Out-Null
    Copy-Item -LiteralPath $EnvFile -Destination (Join-Path $cfg 'live.env')
    Copy-Item (Join-Path $Root 'deploy\scalable\compose.yaml'), (Join-Path $Root 'deploy\scalable\live.yaml') -Destination $cfg
    $commit = (& git -C $Root rev-parse --short HEAD 2>$null); $branch = (& git -C $Root rev-parse --abbrev-ref HEAD 2>$null)
    $images = foreach ($i in 'conference-cms:local', 'conference-cms-gateway:local') { "$i $(& $docker image inspect -f '{{.Id}}' $i 2>$null)" }
    Write-Utf8 (Join-Path $Dir 'RECOVERY.txt') (@"
Conference CMS operational backup, made $(Get-Date -Format o)
Database: $Db (database.sql.gz). Uploaded files: files.tar.gz (S3 storage volume). Checksums: SHA256SUMS.txt.
Code: branch $branch, commit $commit. Images: $($images -join '; ').
Settings: config\live.env (passwords, Brevo key), config\compose.yaml, config\live.yaml.

Restore on this computer (replaces the operational data; asks first):
  powershell -ExecutionPolicy Bypass -File scripts\scalable.ps1 -Live restore -Backup "$Dir"
Restore on a new computer:
  1. Install Docker Desktop and Git; clone the project; git checkout $commit
  2. Copy this folder; put config\live.env at %LOCALAPPDATA%\ConferenceCMS\live\live.env
  3. Write %LOCALAPPDATA%\ConferenceCMS\live\migrated.txt (any text), then start-live.bat -Build
  4. scripts\scalable.ps1 -Live restore -Backup <this folder>
  5. Brevo: authorise the new computer's public IPv4 (EMAIL_TROUBLESHOOTING.md section 1)
"@ -replace "`r`n", "`n")
}

# Writes the outcome of a backup run where status-live.bat and the backup task log can see it.
function Set-BackupResult([string]$Text) {
    Write-Utf8 (Join-Path $Home_ 'backups\LAST-RESULT.txt') "$(Get-Date -Format o) $Text`n"
}

# Restores a backup's database into a throwaway MySQL and proves it equals the live database now.
function Test-Backup([string]$Dir) {
    $sql = Join-Path $Home_ 'compare\backup-check.sql'
    New-Item -ItemType Directory -Force -Path (Split-Path $sql) | Out-Null
    $in = [IO.Compression.GZipStream]::new([IO.File]::OpenRead("$Dir\database.sql.gz"), [IO.Compression.CompressionMode]::Decompress)
    $out = [IO.File]::Create($sql); $in.CopyTo($out); $out.Close(); $in.Close()
    $diff = Compare-Data $sql (Export-LiveDatabase)
    Remove-Item -LiteralPath $sql -Force
    if ($diff) { Stop-Script "The backup in $Dir does not restore to the same data ($($diff -join ', '))." }
    Write-Host '    restored in a separate MySQL: identical to the live database' -ForegroundColor Green
    # Uploaded files: unpack the archive in a throwaway container (no network) and compare every file with the storage.
    # The script goes in as a mounted file (UTF-8 without BOM, LF): PowerShell 5.1 damages quotes inside arguments, and
    # through standard input a UTF-8 console (code page 65001) prefixes a BOM, which disabled 'set -e' (2026-12-09).
    # With 'set -e' a damaged archive fails here even when the storage holds no files.
    $sh = @'
set -e
mkdir /tmp/r
tar -xzf /in/files.tar.gz -C /tmp/r
list() { cd "$1" && find . -type f ! -path './.sgwtmp/*' -exec sha256sum {} + | sort; }
a=$(list /data | sha256sum); b=$(list /tmp/r | sha256sum)
n=$(cd /tmp/r && find . -type f ! -path './.sgwtmp/*' | wc -l)
[ "$a" = "$b" ] && echo "same $n"
'@
    $script = Join-Path $Home_ 'compare\backup-files-check.sh'
    [IO.File]::WriteAllText($script, ($sh -replace "`r`n", "`n"), (New-Object System.Text.UTF8Encoding $false))
    $check = & $docker run --rm --network none -v ${Project}_storage-data:/data:ro -v "${Dir}:/in:ro" -v "${script}:/check.sh:ro" --user root conference-cms:local sh /check.sh
    Remove-Item -LiteralPath $script -Force -ErrorAction SilentlyContinue
    if ($LASTEXITCODE -ne 0 -or "$check" -notmatch '^same (\d+)') { Stop-Script "The file archive in $Dir does not unpack to the stored files." }
    Write-Host "    files unpacked in a separate container: $($Matches[1]) file(s), identical to the storage" -ForegroundColor Green
}

# Email in the live copy that is queued or waiting for a retry. After the cutover only email queued at or after
# EMAIL_WORKER_NOT_BEFORE is sent; older rows stay unsent.
function Show-WaitingEmail {
    Send-Compose "SELECT template_key, status, DATE_FORMAT(queued_at, '%Y-%m-%d %H:%i UTC') FROM email_logs WHERE status IN ('queued','failed','sending') ORDER BY queued_at" `
        exec -T mysql sh -c "MYSQL_PWD=`$MYSQL_ROOT_PASSWORD mysql -uroot -N $Db" | ForEach-Object { "    $_" }
}

# The switch from XAMPP to the live Docker copy. Run only after you approved it (LIVE_DOCKER.md section 4).
# -CheckOnly (scalable.ps1 -Live cutover-check) runs every check and changes nothing.
function Invoke-Cutover([switch]$CheckOnly) {
    if (-not $Live) { Stop-Script 'cutover is only for the live copy (-Live).' }
    if (Test-Path (Join-Path $Home_ 'cutover.txt')) { Stop-Script 'The cutover was already done: the live copy is your CMS.' }
    if (-not @(Invoke-Compose ps -q mysql)) { Stop-Script 'The live copy is not running. Start it first: start-live.bat' }
    $cutFrom = if ($NotBefore) { [DateTimeOffset]::Parse($NotBefore).UtcDateTime } else { $null }
    if ($cutFrom -and $cutFrom -gt (Get-Date).ToUniversalTime()) { Stop-Script '-NotBefore must be in the past.' }

    Write-Host '==> 1. Brevo: key and sender accepted from this computer? (sends nothing)'
    Invoke-Compose run --rm --no-deps -e EMAIL_MODE=brevo app php artisan emails:check --provider
    $brevoOk = $LASTEXITCODE -eq 0
    Write-Host '==> 2. Which data the live copy keeps'
    $plan = Get-CutoverPlan
    Write-Host '==> 3. Email in the live copy that has not been sent'
    Show-WaitingEmail
    Write-Host "    After the cutover only email queued from $(if ($cutFrom) { $cutFrom.ToString('yyyy-MM-dd HH:mm:ss') + ' UTC' } else { 'the cutover moment' }) on is sent; anything older stays unsent."
    Write-Host '==> 4. XAMPP background jobs running now'
    $jobs = @(Get-XamppJobs); Write-Host "    $(if ($jobs) { $jobs -join ', ' } else { 'none' })"

    $what = switch ($plan.decision) {
        'keep-live'  { 'keep the live copy''s data (XAMPP has nothing new since the copy)' }
        'copy-xampp' { 'copy XAMPP''s data into the live copy (the live copy has nothing new)' }
        'conflict'   { 'NOTHING: both XAMPP and the live copy have changes; they must be merged by hand first' }
    }
    Write-Host "`nThe cutover would: stop XAMPP; $what; back up the live copy and prove the backup restores; switch email on (Brevo, $((Read-Setting 'EMAIL_ALLOWED_RECIPIENTS').Split(',').Where({ $_.Trim() }).Count) allowed recipient(s), daily limit unchanged)."
    if (-not $brevoOk) { Write-Host 'PROBLEM  Brevo does not accept the key or sender from this computer; the cutover would stop.' -ForegroundColor Red }
    if ($plan.decision -eq 'conflict') { Write-Host 'PROBLEM  Both sides changed; the cutover would stop.' -ForegroundColor Red }
    if ($CheckOnly) { Write-Host 'Check only: nothing was changed.'; if (-not $brevoOk -or $plan.decision -eq 'conflict') { exit 1 }; return }
    if (-not $brevoOk -or $plan.decision -eq 'conflict') { Stop-Script 'Nothing was changed.' }

    Write-Host "`nThis makes the Docker copy your CMS. XAMPP stops (its database and files are kept for going back)."
    $answer = if ($Confirmation) { $Confirmation } else { Read-Host 'Type CUTOVER to continue' }
    if ($answer -cne 'CUTOVER') { Write-Host 'Nothing was changed.'; exit 0 }

    Write-Host '==> Stopping the XAMPP application'
    try { Stop-ScheduledTask -TaskName 'ConferenceCMS-XamppMonitor' -ErrorAction Stop; Disable-ScheduledTask -TaskName 'ConferenceCMS-XamppMonitor' -ErrorAction Stop | Out-Null }
    catch { Write-Host '    The XAMPP monitor could not be paused. Do not start Apache again until this is finished.' -ForegroundColor Yellow }
    & powershell -NoProfile -ExecutionPolicy Bypass -File (Join-Path $Root 'scripts\stop-cms.ps1') | Out-Host
    for ($i = 0; $i -lt 30 -and @(Get-XamppJobs).Count; $i++) { Start-Sleep 2 }
    $left = @(Get-XamppJobs)
    if ($left) { Stop-Script "XAMPP is still running ($($left -join ', ')). Email was NOT switched on. Stop it, then run the cutover again; or restart XAMPP: Enable-ScheduledTask ConferenceCMS-XamppMonitor; start-cms.bat" }

    Write-Host '==> Checking the data again now that XAMPP is stopped'
    $final = Get-CutoverPlan
    if ($final.decision -ne $plan.decision) { Stop-Script "The data changed during the check ($($final.decision)). Email was NOT switched on; XAMPP is stopped. Restart it with: Enable-ScheduledTask ConferenceCMS-XamppMonitor; start-cms.bat" }
    Write-Host '==> Backup of the live copy before anything changes'
    Test-Backup (Invoke-Backup)
    if ($final.decision -eq 'copy-xampp') { Invoke-Migration }
    # Only email queued from now on (or from -NotBefore) can be sent: nothing older is sent again.
    $cut = if ($cutFrom) { $cutFrom } else { (Get-Date).ToUniversalTime() }
    Set-Setting 'EMAIL_MODE' 'brevo'
    Set-Setting 'EMAIL_WORKER_ENABLED' 'true'
    Set-Setting 'EMAIL_WORKER_NOT_BEFORE' $cut.ToString('yyyy-MM-ddTHH:mm:ss.fffZ')
    Write-Utf8 (Join-Path $Home_ 'cutover.txt') "$(Get-Date -Format o)`ndata=$($final.decision)`nxampp-backup=$($final.xamppBackup)`n"
    Start-Environment
    Invoke-Compose exec -T app php artisan emails:check --provider
    Write-Host "`nDone: your CMS is $Url. To go back: scripts\restore-xampp-from-live.ps1 (LIVE_DOCKER.md section 5)." -ForegroundColor Green
}

if ($Action -notin 'start', 'migrate' -and -not (Test-Path $EnvFile)) { Write-Host 'The scalable environment has not been created yet. Run start-scalable.bat.'; exit 0 }
switch ($Action) {
    'start'   { Start-Environment }
    'migrate' {
        if (Test-Path (Join-Path $Home_ 'cutover.txt')) { Stop-Script 'The live copy is your CMS since the cutover; migrate would replace its data with the old XAMPP data.' }
        # Never replace work done in the live copy without being asked twice.
        $source = Get-MigrationSource
        if ($source) {
            if (-not @(Invoke-Compose ps -q mysql)) { Stop-Script 'Start the live copy first (start-live.bat): its data must be checked before it is replaced.' }
            $changed = Compare-Data $source (Export-LiveDatabase)
            if ($changed -and -not $Force) { Stop-Script "The live copy has its own changes ($($changed -join ', ')); migrate would delete them. Nothing was changed. Back it up first (-Live backup) and add -Force if that is really what you want." }
        }
        Invoke-Migration; Start-Environment
    }
    'cutover' { Invoke-Cutover }
    'cutover-check' { Invoke-Cutover -CheckOnly }
    # Asks Brevo whether the key and sender are accepted from this computer. Sends nothing.
    'email-check' { Invoke-Compose run --rm --no-deps -e EMAIL_MODE=brevo app php artisan emails:check --provider }
    'logs'    { if ($Service) { Invoke-Compose logs --timestamps --tail 200 $Service } else { Invoke-Compose logs --timestamps --tail 200 } }
    'queue'   { Invoke-Compose exec -T worker php artisan emails:check }
    'stop'    { Invoke-Compose --profile monitoring --profile load stop; Write-Host 'Stopped. Data is kept.' }
    'restart' { Invoke-Compose --profile monitoring stop; Start-Environment }
    'scale'   {
        if (-not $Replicas) { Stop-Script 'Add -Replicas 1, 2, 3 or 4.' }
        Set-Setting 'APP_REPLICAS' $Replicas
        Invoke-Compose up -d --no-build --no-recreate --scale "app=$Replicas" app
        if (-not (Wait-Healthy 60)) { Stop-Script "$Url does not answer." }
        Write-Host "$Replicas copies of the application are running." -ForegroundColor Green
    }
    'update'  {
        foreach ($i in 'conference-cms', 'conference-cms-gateway') { & $docker tag "${i}:local" "${i}:previous" }
        Invoke-Compose build app gateway
        if ($LASTEXITCODE -ne 0) { Stop-Script 'The build failed; nothing was changed.' }
        Switch-Version; Write-Host "Updated. Undo with: scripts\scalable.ps1 $(if ($Live) { '-Live ' })rollback" -ForegroundColor Green
    }
    'rollback' {
        foreach ($i in 'conference-cms', 'conference-cms-gateway') {
            if (-not (& $docker images -q "${i}:previous")) { Stop-Script 'There is no earlier version.' }
            & $docker tag "${i}:previous" "${i}:local"
        }
        Switch-Version; Write-Host 'The earlier version is running again.' -ForegroundColor Green
    }
    'status'  {
        Invoke-Compose --profile monitoring ps --format 'table {{.Name}}\t{{.Status}}'
        $ids = @(Invoke-Compose ps -q); if ($ids) { & $docker stats --no-stream --format 'table {{.Name}}\t{{.CPUPerc}}\t{{.MemUsage}}' $ids }
        try { Write-Host "`n$Url/api/health: $((Invoke-WebRequest "$Url/api/health" -UseBasicParsing -TimeoutSec 5).Content)" } catch { Write-Host "`n$Url does not answer." -ForegroundColor Yellow }
        $last = Join-Path $Home_ 'backups\LAST-RESULT.txt'
        if ($Live) { Write-Host "Last backup: $(if (Test-Path $last) { (Get-Content $last -Raw).Trim() } else { 'none recorded yet' })" }
    }
    'backup'  {
        # Any failure below ends the script through Stop-Script; record that for status-live.bat and the task log.
        if ($Live) { Set-BackupResult 'RUNNING' }
        $dir = Invoke-Backup; if ($Live) { Test-Backup $dir; Set-BackupResult "OK $dir" }
        if ($CopyTo) {
            if (Test-Path -LiteralPath (Split-Path -Qualifier $CopyTo -ErrorAction SilentlyContinue) -ErrorAction SilentlyContinue) {
                $target = Join-Path $CopyTo (Split-Path $dir -Leaf)
                New-Item -ItemType Directory -Force -Path $target | Out-Null
                # The settings (passwords, Brevo key) stay in the protected local folder, not on the other disk.
                Copy-Item -Path "$dir\*" -Destination $target -Recurse -Force -Exclude 'config'
                foreach ($line in Get-Content "$target\SHA256SUMS.txt") { $hash, $file = $line -split '  '; if ($file -like 'config\*') { continue }; if ((Get-FileHash "$target\$file").Hash -ne $hash) { Stop-Script "The copy in $target is damaged." } }
                Write-Host "Copied and checked: $target" -ForegroundColor Green
            } else { Write-Host "SKIPPED copy: $CopyTo is not available now (disk not connected?)." -ForegroundColor Yellow }
        }
    }
    'restore' {
        if (-not $Backup) { $Backup = (Get-ChildItem (Join-Path $Home_ 'backups') -Directory | Sort-Object Name | Select-Object -Last 1).FullName }
        if (-not $Backup -or -not (Test-Path "$Backup\database.sql.gz")) { Stop-Script 'No backup found.' }
        foreach ($line in Get-Content "$Backup\SHA256SUMS.txt") { $hash, $file = $line -split '  '; if ((Get-FileHash "$Backup\$file").Hash -ne $hash) { Stop-Script "$file is damaged." } }
        if (-not $Force -and (Read-Host "Replace the data of the scalable environment with $Backup ? (yes/no)") -ne 'yes') { exit 0 }
        $started = Get-Date
        Invoke-Compose stop gateway app worker scheduler storage
        Invoke-Compose cp "$Backup\database.sql.gz" mysql:/tmp/restore.sql.gz
        Invoke-Compose exec -T -u root mysql sh -c "export MYSQL_PWD=`$MYSQL_ROOT_PASSWORD; mysql -uroot -e 'DROP DATABASE IF EXISTS $Db; CREATE DATABASE $Db CHARACTER SET utf8mb4 COLLATE utf8mb4_0900_ai_ci' && gunzip -c /tmp/restore.sql.gz | mysql -uroot $Db; s=`$?; rm /tmp/restore.sql.gz; exit `$s"
        if ($LASTEXITCODE -ne 0) { Stop-Script 'The database restore failed.' }
        & $docker run --rm --network none -v ${Project}_storage-data:/data -v "${Backup}:/in:ro" --user root conference-cms:local sh -c "find /data -mindepth 1 -delete; tar --xattrs --xattrs-include=user.* -xzf /in/files.tar.gz -C /data"
        if ($LASTEXITCODE -ne 0) { Stop-Script 'The file restore failed.' }
        Start-Environment
        Write-Host ("Restored in {0:N0} seconds." -f ((Get-Date) - $started).TotalSeconds) -ForegroundColor Green
    }
}
