<#
.SYNOPSIS
  Manages the scalable local environment (Docker, http://localhost:8080). See INFRASTRUCTURE_SETUP.md.

.DESCRIPTION
  scripts\scalable.ps1 start [-Replicas 2] [-Build] [-Monitoring]
  scripts\scalable.ps1 stop | restart | status
  scripts\scalable.ps1 scale -Replicas 3
  scripts\scalable.ps1 update                        builds the current code and replaces the copies one at a time
  scripts\scalable.ps1 rollback                      returns to the version before the last update
  scripts\scalable.ps1 backup
  scripts\scalable.ps1 restore [-Backup <folder>]     replaces the synthetic data; asks first unless -Force

  It never touches the XAMPP application, its database or its files. Stopping keeps all data.
  Passwords are generated once and stored in %LOCALAPPDATA%\ConferenceCMS\scalable.
#>
[CmdletBinding()]
param([Parameter(Position = 0)][ValidateSet('start', 'stop', 'restart', 'status', 'scale', 'update', 'rollback', 'backup', 'restore')][string]$Action = 'status',
      [ValidateRange(1, 4)][int]$Replicas = 0, [switch]$Build, [switch]$Monitoring, [string]$Backup, [switch]$Force)

$Root = Split-Path $PSScriptRoot -Parent
$Home_ = Join-Path $env:LOCALAPPDATA 'ConferenceCMS\scalable'
$EnvFile = Join-Path $Home_ 'scalable.env'
$Compose = Join-Path $Root 'deploy\scalable\compose.yaml'
$Db = 'conference_cms_scale'
$Url = 'http://localhost:8080'
$docker = (Get-Command docker -ErrorAction SilentlyContinue).Source
if (-not $docker) { $docker = 'C:\Program Files\Docker\Docker\resources\bin\docker.exe' }
if (-not (Test-Path $docker)) { Write-Host 'Docker Desktop is not installed.' -ForegroundColor Red; exit 1 }
$env:PATH = (Split-Path $docker) + ';' + $env:PATH   # its credential helper and Compose live there

function Invoke-Compose { & $docker compose --env-file $EnvFile -f $Compose @args }
function Stop-Script([string]$Message) { Write-Host "PROBLEM  $Message" -ForegroundColor Red; exit 1 }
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
        $text = "CMS_SCALE_HOME=$($Home_ -replace '\\', '/')`nAPP_REPLICAS=2`nSHOW_REPLICA=1`n"
        foreach ($k in 'SESSION_SECRET', 'DB_PASSWORD', 'REDIS_PASSWORD', 'S3_SECRET', 'MYSQL_ROOT_PASSWORD', 'GRAFANA_PASSWORD') { $text += "$k=$(New-Password)$(New-Password)`n" }
        Write-Utf8 $EnvFile $text
    }
    $sqlFile = Join-Path $Home_ 'init\10-cms.sql'
    if (Test-Path $sqlFile) { return }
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
    if ($LASTEXITCODE -ne 0) { Stop-Script 'Docker Desktop is not running. Start it, wait until it says "Engine running", and try again.' }
    $free = [int]((Get-CimInstance Win32_OperatingSystem).FreePhysicalMemory / 1024)
    $disk = [int]((Get-PSDrive C).Free / 1GB)
    Write-Host "Free memory: $free MB; free disk: $disk GB"
    if ($disk -lt 10) { Stop-Script 'Less than 10 GB of free disk space.' }
    $running = @(& $docker ps -q --filter 'label=com.docker.compose.project=cms-scalable').Count -gt 0
    if (-not $running) {
        if ($free -lt 1200) { Stop-Script 'Less than 1.2 GB of free memory. Close some programs (browsers use the most) and try again.' }
        foreach ($port in 8080, 8025) {
            if (Get-NetTCPConnection -State Listen -LocalPort $port -ErrorAction SilentlyContinue) { Stop-Script "Port $port is already used by another program." }
        }
    }
    Initialize-Environment
    if ($Replicas) { Set-Setting 'APP_REPLICAS' $Replicas }
    if ($Build -or -not (& $docker images -q conference-cms:local) -or -not (& $docker images -q conference-cms-gateway:local)) {
        Write-Host '==> Building the images (several minutes the first time)'
        Invoke-Compose build app gateway
        if ($LASTEXITCODE -ne 0) { Stop-Script 'The build failed (see above).' }
    }
    Invoke-Compose config --quiet
    if ($LASTEXITCODE -ne 0) { Stop-Script 'The configuration is not valid (see above).' }
    $profileArgs = @(); $metrics = ''
    if ($Monitoring) {
        $profileArgs = '--profile', 'monitoring'; $metrics = 'access_log syslog:server=log-exporter:5531,tag=nginx timing;'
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
    Write-Host '  Caught email:  http://localhost:8025'
    if ($Monitoring) { Write-Host "  Monitoring:    http://localhost:3000 (user admin, password: GRAFANA_PASSWORD in $EnvFile)" }
    Write-Host '  Example sign-in: e2e-convenor@example.com / Str0ng!Pass1 (synthetic data only)'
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

if ($Action -ne 'start' -and -not (Test-Path $EnvFile)) { Write-Host 'The scalable environment has not been created yet. Run start-scalable.bat.'; exit 0 }
switch ($Action) {
    'start'   { Start-Environment }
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
        Switch-Version; Write-Host 'Updated. Undo with: scripts\scalable.ps1 rollback' -ForegroundColor Green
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
    }
    'backup'  {
        $name = Get-Date -Format 'yyyyMMdd-HHmmss'; $dir = Join-Path $Home_ "backups\$name"
        New-Item -ItemType Directory -Force -Path $dir | Out-Null
        # Dump and archive inside the containers, then copy: PowerShell pipes would damage the bytes.
        Invoke-Compose exec -T mysql sh -c "MYSQL_PWD=`$MYSQL_ROOT_PASSWORD mysqldump -uroot --single-transaction --triggers --hex-blob --set-gtid-purged=OFF $Db | gzip > /tmp/db.sql.gz && gzip -t /tmp/db.sql.gz"
        if ($LASTEXITCODE -ne 0) { Stop-Script 'The database backup failed.' }
        Invoke-Compose cp mysql:/tmp/db.sql.gz "$dir\database.sql.gz"
        & $docker run --rm --network none -v cms-scalable_storage-data:/data:ro -v "${dir}:/out" --user root conference-cms:local tar --xattrs --xattrs-include=user.* -czf /out/files.tar.gz -C /data .
        if ($LASTEXITCODE -ne 0) { Stop-Script 'The file backup failed.' }
        Get-ChildItem $dir\*.gz | ForEach-Object { "$((Get-FileHash $_).Hash)  $($_.Name)" } | Set-Content "$dir\SHA256SUMS.txt"
        Get-ChildItem (Join-Path $Home_ 'backups') -Directory | Sort-Object Name -Descending | Select-Object -Skip 7 | Remove-Item -Recurse -Force
        Write-Host "Backup: $dir" -ForegroundColor Green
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
        & $docker run --rm --network none -v cms-scalable_storage-data:/data -v "${Backup}:/in:ro" --user root conference-cms:local sh -c "find /data -mindepth 1 -delete; tar --xattrs --xattrs-include=user.* -xzf /in/files.tar.gz -C /data"
        if ($LASTEXITCODE -ne 0) { Stop-Script 'The file restore failed.' }
        Start-Environment
        Write-Host ("Restored in {0:N0} seconds." -f ((Get-Date) - $started).TotalSeconds) -ForegroundColor Green
    }
}
