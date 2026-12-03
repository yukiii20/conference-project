<#
.SYNOPSIS
  Proves a backup can be restored, by restoring it into a NEW disposable database.

.DESCRIPTION
      cd "<repo>\backend-php"
      powershell -ExecutionPolicy Bypass -File scripts\local-db\restore-test.ps1 [-Backup <folder>] [-Keep]

  - Checks the SHA-256 values in the backup's manifest.json first.
  - Creates conference_cms_restore_<yyyyMMddHHmmss> (a name no other database uses), imports the
    dump there as the MySQL admin (MySQL prompts for the password itself), and compares table,
    trigger and per-table row counts with the live conference_cms_local.
  - Never writes to conference_cms_local or any other existing database. Unless -Keep is given,
    the disposable database it just created is dropped at the end (only that exact name).
  - Opens uploads.zip and counts its entries, without extracting anything.
  Restoring for real (replacing the working database) is a deliberate manual procedure:
  DATABASE_SETUP.md section 7.
#>
[CmdletBinding()]
param([string]$Backup, [string]$AdminUser = 'root', [switch]$Keep)

$ErrorActionPreference = 'Stop'
$Backend = (Resolve-Path (Join-Path $PSScriptRoot '..\..')).Path
$Root = Split-Path $Backend -Parent
$Mysql = 'C:\Program Files\MySQL\MySQL Server 8.0\bin\mysql.exe'
if (-not $Backup) {
    $Backup = Get-ChildItem -LiteralPath (Join-Path $env:LOCALAPPDATA 'ConferenceCMS\backups') -Directory -ErrorAction SilentlyContinue |
        Where-Object { $_.Name -match '^\d{8}-\d{6}$' } | Sort-Object Name -Descending | Select-Object -First 1 -ExpandProperty FullName
    if (-not $Backup) { throw 'No backup found in %LOCALAPPDATA%\ConferenceCMS\backups. Run scripts\local-db\backup.ps1 first.' }
}
$manifestPath = Join-Path $Backup 'manifest.json'
$dump = Join-Path $Backup 'conference_cms_local.sql'
if (-not (Test-Path $manifestPath) -or -not (Test-Path $dump)) { throw "$Backup is not a backup folder made by backup.ps1." }

Write-Host "==> Checking file integrity ($Backup)"
$manifest = Get-Content -LiteralPath $manifestPath -Raw | ConvertFrom-Json
foreach ($f in $manifest.files) {
    $actual = (Get-FileHash -Algorithm SHA256 -LiteralPath (Join-Path $Backup $f.name)).Hash.ToLower()
    if ($actual -ne $f.sha256) { throw "$($f.name) does not match its manifest checksum; do not use this backup." }
    Write-Host "    ok  $($f.name) ($($f.bytes) bytes)"
}
$zip = Join-Path $Backup 'uploads.zip'
if (Test-Path $zip) {
    Add-Type -AssemblyName System.IO.Compression.FileSystem
    $z = [System.IO.Compression.ZipFile]::OpenRead($zip)
    try { Write-Host "    ok  uploads.zip opens ($($z.Entries.Count) entries)" } finally { $z.Dispose() }
}

$scratch = 'conference_cms_restore_' + (Get-Date -Format 'yyyyMMddHHmmss')
$dumpPath = $dump -replace '\\', '/'
$sql = @"
CREATE DATABASE $scratch CHARACTER SET utf8mb4 COLLATE utf8mb4_0900_ai_ci;
USE $scratch;
SOURCE $dumpPath;
SELECT 'tables', COUNT(*) FROM information_schema.tables WHERE table_schema = '$scratch' AND table_type = 'BASE TABLE';
SELECT 'triggers', COUNT(*) FROM information_schema.triggers WHERE trigger_schema = '$scratch';
"@
# Exact per-table comparison: generated statements counting rows in both databases.
$tables = [regex]::Matches((Get-Content -LiteralPath $dump -Raw), '(?m)^CREATE TABLE `([a-z0-9_]+)`') | ForEach-Object { $_.Groups[1].Value }
$compare = ($tables | ForEach-Object { "SELECT '$_' AS t, (SELECT COUNT(*) FROM ``$scratch``.``$_``) AS restored, (SELECT COUNT(*) FROM ``conference_cms_local``.``$_``) AS live" }) -join "`nUNION ALL "
$sql += "`n$compare;`n"
if (-not $Keep) { $sql += "DROP DATABASE $scratch;`n" }

Write-Host "==> Restoring into the new disposable database $scratch (enter the MySQL '$AdminUser' password when asked)"
$out = $sql | & $Mysql --user=$AdminUser --password --host=127.0.0.1 --port=3306 --default-character-set=utf8mb4 --batch --skip-column-names
if ($LASTEXITCODE -ne 0) { throw "The restore failed (see above). If $scratch was created, remove it with: DROP DATABASE $scratch;" }

$mismatch = 0; $tableCount = 0; $triggerCount = 0
foreach ($line in $out) {
    $p = $line -split "`t"
    if ($p[0] -eq 'tables') { $tableCount = [int]$p[1] }
    elseif ($p[0] -eq 'triggers') { $triggerCount = [int]$p[1] }
    elseif ($p.Count -eq 3 -and $p[1] -ne $p[2]) { $mismatch++; Write-Host ("    differs {0}: restored {1}, live {2} (live data may have changed since the backup)" -f $p[0], $p[1], $p[2]) -ForegroundColor Yellow }
}
Write-Host ("    restored {0} tables and {1} triggers; {2} table(s) differ from the live database" -f $tableCount, $triggerCount, $mismatch)
if ($tableCount -ne 71 -or $triggerCount -ne 14) { throw 'The restored database is incomplete.' }
if ($Keep) { Write-Host "Kept $scratch for inspection. Remove it later with: DROP DATABASE $scratch;" }
else { Write-Host "Dropped the disposable database $scratch." }
Write-Host 'Restore test passed.' -ForegroundColor Green
