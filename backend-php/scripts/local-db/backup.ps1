<#
.SYNOPSIS
  Backs up the working database conference_cms_local and its uploaded files.

.DESCRIPTION
      cd "<repo>\backend-php"
      powershell -ExecutionPolicy Bypass -File scripts\local-db\backup.ps1 [-Destination D:\cms-backups] [-Keep 14]   (-Keep: prune to the newest N; default keeps every backup)

  Produces <Destination>\<yyyyMMdd-HHmmss>\ with:
    conference_cms_local.sql  full logical dump (schema, 14 triggers, data) taken in one consistent
                              transaction (--single-transaction); restores into an EMPTY database
    uploads.zip               backend-php\storage-local (private and public uploads), if any
    manifest.json             sizes and SHA-256 of both files, for integrity checks before restore
  Default destination: %LOCALAPPDATA%\ConferenceCMS\backups, outside the project, OneDrive and every
  web root, readable only by you (plus SYSTEM and Administrators). Backups hold personal data and
  password hashes. For real protection also copy them to another disk you control.

  Uses the dedicated dump account from .env.local-db (never the application's login). Its
  password goes into a temporary MySQL option file readable only by you, deleted afterwards, so
  it never appears on a command line, in the process list or in output. Only conference_cms_local
  is ever dumped. Backup folders are never removed unless -Keep N is given; then only folders this script made, beyond
  the newest N (since 2026-12-06: XAMPP holds the rollback data, so nothing is pruned automatically).

  Test a backup with scripts\local-db\restore-test.ps1 (restores into a disposable database).
#>
[CmdletBinding()]
param([string]$Destination, [int]$Keep = 0)

$ErrorActionPreference = 'Stop'
$Backend = (Resolve-Path (Join-Path $PSScriptRoot '..\..')).Path
$Root = Split-Path $Backend -Parent
$EnvLocal = Join-Path $Backend '.env.local-db'
$MysqlDump = 'C:\Program Files\MySQL\MySQL Server 8.0\bin\mysqldump.exe'
$Db = 'conference_cms_local'
if (-not $Destination) { $Destination = Join-Path $env:LOCALAPPDATA 'ConferenceCMS\backups' }
if ($Keep -lt 0) { throw '-Keep must be 0 (keep all) or more.' }

if (-not (Test-Path $MysqlDump)) { throw "mysqldump not found at $MysqlDump" }
if (-not (Test-Path $EnvLocal)) { throw '.env.local-db not found: the working database is not provisioned (scripts\local-db\provision.ps1).' }
$cfg = @{}
foreach ($line in Get-Content -LiteralPath $EnvLocal) { if ($line -match '^([A-Z_]+)=(.*)$') { $cfg[$Matches[1]] = $Matches[2] } }
if ($cfg.DB_NAME -ne $Db -or -not $cfg.BACKUP_DB_USER -or -not $cfg.BACKUP_DB_PASSWORD) {
    throw ".env.local-db has no dump account (BACKUP_DB_USER/BACKUP_DB_PASSWORD) for $Db. See DATABASE_SETUP.md section 6."
}

$stamp = Get-Date -Format 'yyyyMMdd-HHmmss'
$target = Join-Path $Destination $stamp
if (-not (Test-Path -LiteralPath $Destination)) {
    New-Item -ItemType Directory -Force -Path $Destination | Out-Null
    # New folder: no inherited access, only this user, SYSTEM and Administrators.
    $dirAcl = New-Object System.Security.AccessControl.DirectorySecurity
    $dirAcl.SetAccessRuleProtection($true, $false)
    foreach ($sid in @([System.Security.Principal.WindowsIdentity]::GetCurrent().User.Value, 'S-1-5-18', 'S-1-5-32-544')) {
        $who = New-Object System.Security.Principal.SecurityIdentifier $sid
        $dirAcl.AddAccessRule((New-Object System.Security.AccessControl.FileSystemAccessRule($who, 'FullControl', 'ContainerInherit,ObjectInherit', 'None', 'Allow')))
    }
    Set-Acl -LiteralPath $Destination -AclObject $dirAcl
}
New-Item -ItemType Directory -Force -Path $target | Out-Null
$dumpFile = Join-Path $target "$Db.sql"
$zipFile = Join-Path $target 'uploads.zip'

# Temporary option file, readable by the current user only.
$optFile = Join-Path ([System.IO.Path]::GetTempPath()) ("cms-backup-{0}.cnf" -f [guid]::NewGuid().ToString('N'))
try {
    New-Item -ItemType File -Path $optFile -Force | Out-Null
    $acl = New-Object System.Security.AccessControl.FileSecurity
    $acl.SetAccessRuleProtection($true, $false)
    $me = [System.Security.Principal.WindowsIdentity]::GetCurrent().User
    $acl.AddAccessRule((New-Object System.Security.AccessControl.FileSystemAccessRule($me, 'FullControl', 'Allow')))
    Set-Acl -LiteralPath $optFile -AclObject $acl
    [System.IO.File]::WriteAllText($optFile, "[client]`nuser=$($cfg.BACKUP_DB_USER)`npassword=$($cfg.BACKUP_DB_PASSWORD)`nhost=127.0.0.1`nport=3306`n", (New-Object System.Text.UTF8Encoding $false))
    $cfg = $null

    Write-Host "==> Dumping $Db"
    & $MysqlDump "--defaults-extra-file=$optFile" --single-transaction --triggers --no-tablespaces `
        --set-gtid-purged=OFF --hex-blob --default-character-set=utf8mb4 "--result-file=$dumpFile" $Db
    if ($LASTEXITCODE -ne 0) { throw 'mysqldump failed (see above); the incomplete backup folder was left for inspection.' }
} finally {
    Remove-Item -LiteralPath $optFile -Force -ErrorAction SilentlyContinue
}
$tail = Get-Content -LiteralPath $dumpFile -Tail 1
if ($tail -notmatch '^-- Dump completed') { throw 'The dump does not end with "-- Dump completed"; treat it as incomplete.' }

$uploads = Join-Path $Backend 'storage-local'
$hasUploads = (Test-Path $uploads) -and (Get-ChildItem -LiteralPath $uploads -Recurse -File -ErrorAction SilentlyContinue | Select-Object -First 1)
if ($hasUploads) {
    Write-Host '==> Archiving uploaded files (storage-local)'
    Compress-Archive -Path (Join-Path $uploads '*') -DestinationPath $zipFile -CompressionLevel Optimal
}

$files = @(Get-Item -LiteralPath $dumpFile) + @(if (Test-Path $zipFile) { Get-Item -LiteralPath $zipFile })
$manifest = [ordered]@{
    database   = $Db
    created_at = (Get-Date).ToUniversalTime().ToString('yyyy-MM-ddTHH:mm:ssZ')
    files      = @($files | ForEach-Object { [ordered]@{ name = $_.Name; bytes = $_.Length; sha256 = (Get-FileHash -Algorithm SHA256 -LiteralPath $_.FullName).Hash.ToLower() } })
    uploads    = [bool]$hasUploads
}
$manifest | ConvertTo-Json -Depth 4 | Set-Content -LiteralPath (Join-Path $target 'manifest.json') -Encoding utf8

# Retention: only folders named like this script's output.
$old = if ($Keep -gt 0) { Get-ChildItem -LiteralPath $Destination -Directory | Where-Object { $_.Name -match '^\d{8}-\d{6}$' } | Sort-Object Name -Descending | Select-Object -Skip $Keep } else { @() }
foreach ($d in $old) { Remove-Item -LiteralPath $d.FullName -Recurse -Force; Write-Host "    removed old backup $($d.Name)" }

Write-Host ''
Write-Host ("Done: {0} ({1:N1} MB dump{2})" -f $target, ((Get-Item $dumpFile).Length / 1MB), $(if ($hasUploads) { ', uploads.zip' } else { ', no uploads yet' })) -ForegroundColor Green
