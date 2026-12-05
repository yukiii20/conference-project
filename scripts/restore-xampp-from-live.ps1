<#
.SYNOPSIS
  Going back to XAMPP after a cutover: copies the live Docker data into conference_cms_local and starts XAMPP again.
  Prepared and rehearsed (LIVE_DOCKER.md section 5), never run on your real database without you.

      powershell -ExecutionPolicy Bypass -File scripts\restore-xampp-from-live.ps1

  1. Backs up conference_cms_local as it is now (so this step can be undone too).
  2. Stops the live copy's application and switches its email off, then backs up the live copy.
  3. Replaces conference_cms_local with that backup. MySQL asks for its root password; this script never sees it.
  4. Checks the result is identical, starts the XAMPP monitor and the XAMPP application.
#>
$ErrorActionPreference = 'Stop'
$root = Split-Path $PSScriptRoot -Parent
$mysqlBin = 'C:\Program Files\MySQL\MySQL Server 8.0\bin'
$db = 'conference_cms_local'
Write-Host 'This replaces the XAMPP database with the data of the live Docker copy.'
if ((Read-Host 'Type RESTORE to continue') -cne 'RESTORE') { Write-Host 'Nothing was changed.'; exit 0 }

Write-Host '==> 1. Backup of the XAMPP database as it is now'
& powershell -NoProfile -ExecutionPolicy Bypass -File (Join-Path $root 'backend-php\scripts\local-db\backup.ps1')
if ($LASTEXITCODE -ne 0) { throw 'Backup failed; nothing was changed.' }

Write-Host '==> 2. Live copy: stop the application, email off, backup'
$scalable = Join-Path $PSScriptRoot 'scalable.ps1'
$liveEnv = Join-Path $env:LOCALAPPDATA 'ConferenceCMS\live\live.env'
$lines = Get-Content $liveEnv | Where-Object { $_ -notmatch '^(EMAIL_MODE|EMAIL_WORKER_ENABLED)=' }
[IO.File]::WriteAllText($liveEnv, (($lines + 'EMAIL_MODE=console', 'EMAIL_WORKER_ENABLED=false') -join "`n") + "`n", (New-Object Text.UTF8Encoding $false))
& powershell -NoProfile -ExecutionPolicy Bypass -File $scalable -Live backup
if ($LASTEXITCODE -ne 0) { throw 'The live backup failed; nothing was changed in XAMPP.' }
& powershell -NoProfile -ExecutionPolicy Bypass -File $scalable -Live stop
$backup = (Get-ChildItem (Join-Path $env:LOCALAPPDATA 'ConferenceCMS\live\backups') -Directory | Sort-Object Name | Select-Object -Last 1).FullName
$sql = Join-Path $env:TEMP ('cms-restore-' + [guid]::NewGuid().ToString('N') + '.sql')
$in = [IO.Compression.GZipStream]::new([IO.File]::OpenRead("$backup\database.sql.gz"), [IO.Compression.CompressionMode]::Decompress)
$out = [IO.File]::Create($sql); $in.CopyTo($out); $out.Close(); $in.Close()
try {
    Write-Host "==> 3. Replacing $db (enter the MySQL root password when MySQL asks)"
    $script = "DROP DATABASE $db; CREATE DATABASE $db CHARACTER SET utf8mb4 COLLATE utf8mb4_0900_ai_ci; USE $db; SOURCE $($sql -replace '\\', '/');"
    $script | & "$mysqlBin\mysql.exe" --user=root --password --host=127.0.0.1 --port=3306 --default-character-set=utf8mb4
    if ($LASTEXITCODE -ne 0) { throw "MySQL reported an error. Your earlier XAMPP data is in the newest folder of $env:LOCALAPPDATA\ConferenceCMS\backups." }
    Write-Host '==> 4. Check and start XAMPP'
    & php (Join-Path $root 'backend-php\scripts\local-db\verify-local.php')
} finally { Remove-Item -LiteralPath $sql -Force -ErrorAction SilentlyContinue }
# The marker blocks XAMPP's email worker and scheduler; it must go before XAMPP starts. Kept as a record.
$marker = Join-Path $env:LOCALAPPDATA 'ConferenceCMS\live\cutover.txt'
if (Test-Path $marker) { Move-Item -LiteralPath $marker -Destination ($marker -replace '\.txt$', "-ended-$(Get-Date -Format 'yyyyMMdd-HHmmss').txt") -Force }
Enable-ScheduledTask -TaskName 'ConferenceCMS-XamppMonitor' -ErrorAction SilentlyContinue | Out-Null
& powershell -NoProfile -ExecutionPolicy Bypass -File (Join-Path $root 'scripts\start-cms.ps1')
Write-Host 'XAMPP is your CMS again: http://localhost' -ForegroundColor Green
