<#
.SYNOPSIS
  Creates the clean working database conference_cms_local: canonical schema, 14 triggers and the
  authoritative reference rows only. No synthetic, test or migration data is copied.

.DESCRIPTION
  Run it yourself in a normal PowerShell window. MySQL asks for the admin password at its own
  prompt; this script never sees, stores or prints it:

      cd "<repo>\backend-php"
      powershell -ExecutionPolicy Bypass -File scripts\local-db\provision.ps1

  What it creates (and nothing else):
  - database conference_cms_local (utf8mb4 / utf8mb4_0900_ai_ci);
  - cms_local_app@localhost  - the application's login. Least privilege: SELECT and INSERT on the
    database, UPDATE and DELETE on every table except audit_logs (append-only, as the schema
    comment requires). No DDL, no GRANT, no access to any other database;
  - cms_local_backup@localhost - dump account for scripts\local-db\backup.ps1 only: SELECT, SHOW VIEW,
    TRIGGER (needed to read trigger definitions), LOCK TABLES on this database; never used by the
    app; its password stays in the git-ignored .env.local-db;
  - cms_local_owner@localhost - ACCOUNT LOCK (cannot sign in). It is only the DEFINER of the 14
    triggers, so they run with its DML + TRIGGER rights instead of the application's.

  Safety:
  - Fails before changing anything if backend-php\.env.local-db already exists.
  - CREATE DATABASE runs first and fails if the name exists, so an existing database is never
    imported into. If a later statement fails, the message says exactly what to clean up.
  - Never selects conference_cms, conference_cms_test, conference_cms_php_test or
    conference_cms_php_verify.
  - The app password is random, piped to mysql over stdin, written only to the git-ignored
    backend-php\.env.local-db and never printed.
  - Reference rows come from reference-export\ through the guarded import-reference-data.php.
  - Afterwards scripts\local-db\verify-local.php --fresh checks the result read-only.

  Next steps (printed at the end): create the Super Admin, then switch the app over with
  scripts\local-db\switch-database.ps1. See DATABASE_SETUP.md.
#>
[CmdletBinding()]
param([string]$AdminUser = 'root')

$ErrorActionPreference = 'Stop'
$Backend = (Resolve-Path (Join-Path $PSScriptRoot '..\..')).Path
$EnvLocal = Join-Path $Backend '.env.local-db'
$Schema = Join-Path $Backend 'storage\local-schema.sql'
$Mysql = 'C:\Program Files\MySQL\MySQL Server 8.0\bin\mysql.exe'
$Db = 'conference_cms_local'
$App = 'cms_local_app'
$Owner = 'cms_local_owner'
$Backup = 'cms_local_backup'

if (-not (Test-Path $Mysql)) { throw "MySQL 8 client not found at $Mysql" }
if (Test-Path $EnvLocal) { throw ".env.local-db already exists: $Db looks provisioned already. Nothing was changed." }

Write-Host '==> Preparing the reviewed schema copy (triggers owned by the locked account)'
& php (Join-Path $Backend 'scripts\verify-db\prepare-schema.php') "--definer=$Owner" '--out=local-schema.sql'
if ($LASTEXITCODE -ne 0) { throw 'Schema preparation refused the dump; nothing was changed.' }

# Table list from the reviewed schema: every table gets UPDATE/DELETE except the append-only log.
$tables = [regex]::Matches((Get-Content $Schema -Raw), '(?m)^CREATE TABLE `([a-z0-9_]+)`') | ForEach-Object { $_.Groups[1].Value }
if ($tables.Count -ne 71) { throw "Expected 71 tables in the reviewed schema, found $($tables.Count)." }
$tableGrants = ($tables | Where-Object { $_ -ne 'audit_logs' } | ForEach-Object {
    "GRANT UPDATE, DELETE ON ``$Db``.``$_`` TO '$App'@'localhost';"
}) -join "`n"

function New-RandomSecret {
    $bytes = New-Object byte[] 24
    [System.Security.Cryptography.RandomNumberGenerator]::Create().GetBytes($bytes)
    return ([Convert]::ToBase64String($bytes)) -replace '[+/=]', 'x'
}
$appPassword = New-RandomSecret
$backupPassword = New-RandomSecret
$ownerPassword = New-RandomSecret   # never used: the account is locked; discarded below

$schemaPath = ($Schema -replace '\\', '/')
$sql = @"
CREATE DATABASE $Db CHARACTER SET utf8mb4 COLLATE utf8mb4_0900_ai_ci;
CREATE USER '$Owner'@'localhost' IDENTIFIED BY '$ownerPassword' ACCOUNT LOCK;
GRANT SELECT, INSERT, UPDATE, DELETE, TRIGGER ON ``$Db``.* TO '$Owner'@'localhost';
CREATE USER '$App'@'localhost' IDENTIFIED BY '$appPassword';
GRANT SELECT, INSERT ON ``$Db``.* TO '$App'@'localhost';
CREATE USER '$Backup'@'localhost' IDENTIFIED BY '$backupPassword';
GRANT SELECT, SHOW VIEW, TRIGGER, LOCK TABLES ON ``$Db``.* TO '$Backup'@'localhost';
USE $Db;
SOURCE $schemaPath;
$tableGrants
SELECT COUNT(*) AS tables_created FROM information_schema.tables WHERE table_schema = '$Db' AND table_type = 'BASE TABLE';
SELECT COUNT(*) AS triggers_created FROM information_schema.triggers WHERE trigger_schema = '$Db';
"@
$ownerPassword = $null

Write-Host "==> Creating $Db, $App and $Owner (enter the MySQL '$AdminUser' password when MySQL asks)"
$sql | & $Mysql --user=$AdminUser --password --host=127.0.0.1 --port=3306 --default-character-set=utf8mb4 --batch
$sql = $null
if ($LASTEXITCODE -ne 0) {
    $appPassword = $null; $backupPassword = $null
    Write-Host ''
    Write-Host 'MySQL reported an error (see above).' -ForegroundColor Red
    Write-Host "If the database already existed, nothing was changed. Otherwise, as the MySQL admin, review and remove the partial result before retrying:"
    Write-Host "  DROP USER IF EXISTS '$App'@'localhost', '$Owner'@'localhost', '$Backup'@'localhost';   -- only if this script created them"
    Write-Host "  DROP DATABASE $Db;   -- only if it was created by this run and holds no data"
    throw 'Provisioning failed.'
}

Set-Content -Path $EnvLocal -Encoding ascii -Value @(
    '# Working database credentials (scripts/local-db/provision.ps1). Never commit, never share.',
    "DB_NAME=$Db",
    "DB_USER=$App",
    "DB_PASSWORD=$appPassword",
    '# Dump account used by scripts/local-db/backup.ps1 only (not by the application).',
    "BACKUP_DB_USER=$Backup",
    "BACKUP_DB_PASSWORD=$backupPassword"
)
$appPassword = $null; $backupPassword = $null

$php = { param([string[]]$ScriptArgs)
    $env:DB_NAME = $Db; $env:DB_USER = $App
    $env:DB_PASSWORD = (Get-Content $EnvLocal | Where-Object { $_ -like 'DB_PASSWORD=*' }) -replace '^DB_PASSWORD=', ''
    # The importer boots Laravel; keep it in development mode and away from any mail transport.
    $env:NODE_ENV = 'development'; $env:EMAIL_MODE = 'console'
    try {
        Push-Location $Backend
        # Out-Host: without it PHP's output joins the return value and success reads as failure.
        & php @ScriptArgs | Out-Host
        return $LASTEXITCODE
    } finally {
        Pop-Location
        Remove-Item Env:DB_PASSWORD, Env:DB_USER, Env:DB_NAME, Env:NODE_ENV, Env:EMAIL_MODE -ErrorAction SilentlyContinue
    }
}

Write-Host '==> Importing the authoritative reference rows (roles, permissions, role mappings, deadline types, email templates)'
if ((& $php @('scripts\import-reference-data.php')) -ne 0) { throw 'Reference import failed (see above).' }

Write-Host '==> Verifying the new database (read-only)'
if ((& $php @('scripts\local-db\verify-local.php', '--credentials=.env.local-db', '--fresh')) -ne 0) { throw 'Verification failed (see above).' }

Write-Host ''
Write-Host "Done. $Db is ready; its credentials are in backend-php\.env.local-db (git-ignored)." -ForegroundColor Green
Write-Host 'Next:'
Write-Host '  1. powershell -ExecutionPolicy Bypass -File scripts\local-db\create-super-admin.ps1'
Write-Host '  2. powershell -ExecutionPolicy Bypass -File scripts\local-db\switch-database.ps1'
