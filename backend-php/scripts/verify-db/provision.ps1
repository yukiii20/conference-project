<#
.SYNOPSIS
  Provisions the isolated verification database conference_cms_php_verify with its own
  restricted principal cms_php_verify, the reviewed canonical schema and the authoritative
  reference rows. No synthetic or production data is copied.

.DESCRIPTION
  Run it yourself in a normal PowerShell window (the MySQL admin password is typed into MySQL's
  own prompt; this script never sees, stores or prints it):

      cd "<repo>\backend-php"
      powershell -ExecutionPolicy Bypass -File scripts\verify-db\provision.ps1

  Safety:
  - Touches only conference_cms_php_verify and the new user cms_php_verify. It fails (changing
    nothing) if either already exists. It never selects conference_cms, conference_cms_test or
    conference_cms_php_test.
  - The new user's random password goes only into backend-php\.env.verify (git-ignored). It is
    piped to mysql over stdin, never placed on a command line, and never printed.
  - The schema is the reviewed copy from prepare-schema.php: no USE, no data, no grants.
  - Reference rows come from reference-export\ through the guarded import-reference-data.php.
#>
[CmdletBinding()]
param([string]$AdminUser = 'root')

$ErrorActionPreference = 'Stop'
$Backend = Resolve-Path (Join-Path $PSScriptRoot '..\..')
$EnvVerify = Join-Path $Backend '.env.verify'
$Schema = Join-Path $Backend 'storage\verify-schema.sql'
$Mysql = 'C:\Program Files\MySQL\MySQL Server 8.0\bin\mysql.exe'
$Db = 'conference_cms_php_verify'
$User = 'cms_php_verify'

if (-not (Test-Path $Mysql)) { throw "MySQL 8 client not found at $Mysql" }
if (Test-Path $EnvVerify) { throw ".env.verify already exists: the verification database looks provisioned. Nothing was changed." }

Write-Host '==> Preparing the reviewed schema copy'
& php (Join-Path $PSScriptRoot 'prepare-schema.php') "--definer=$User"
if ($LASTEXITCODE -ne 0) { throw 'Schema preparation refused the dump; nothing was changed.' }

# 32-character random password for the new restricted principal.
$bytes = New-Object byte[] 24
[System.Security.Cryptography.RandomNumberGenerator]::Create().GetBytes($bytes)
$password = ([Convert]::ToBase64String($bytes)) -replace '[+/=]', 'x'

$schemaPath = ($Schema -replace '\\', '/')
$sql = @"
CREATE DATABASE $Db CHARACTER SET utf8mb4 COLLATE utf8mb4_0900_ai_ci;
CREATE USER '$User'@'localhost' IDENTIFIED BY '$password';
GRANT ALL PRIVILEGES ON ``$Db``.* TO '$User'@'localhost';
USE $Db;
SOURCE $schemaPath;
SELECT COUNT(*) AS tables_created FROM information_schema.tables WHERE table_schema = '$Db' AND table_type = 'BASE TABLE';
SELECT COUNT(*) AS triggers_created FROM information_schema.triggers WHERE trigger_schema = '$Db';
"@

Write-Host "==> Creating $Db and $User (enter the MySQL '$AdminUser' password when MySQL asks)"
$sql | & $Mysql --user=$AdminUser --password --host=127.0.0.1 --port=3306 --default-character-set=utf8mb4 --batch
if ($LASTEXITCODE -ne 0) { throw 'MySQL reported an error (see above). If the database or user already existed, nothing was changed.' }

Set-Content -Path $EnvVerify -Encoding ascii -Value @(
    '# Isolated verification database (scripts/verify-db/provision.ps1). Never commit.',
    "DB_NAME=$Db",
    "DB_USER=$User",
    "DB_PASSWORD=$password"
)
$password = $null

Write-Host '==> Importing the authoritative reference rows (roles, permissions, deadline types, email templates)'
$env:DB_NAME = $Db; $env:DB_USER = $User
$env:DB_PASSWORD = (Get-Content $EnvVerify | Where-Object { $_ -like 'DB_PASSWORD=*' }) -replace '^DB_PASSWORD=', ''
try {
    Push-Location $Backend
    & php scripts\import-reference-data.php
    if ($LASTEXITCODE -ne 0) { throw 'Reference import failed (see above).' }
} finally {
    Pop-Location
    Remove-Item Env:DB_PASSWORD, Env:DB_USER, Env:DB_NAME -ErrorAction SilentlyContinue
}

Write-Host ''
Write-Host "Done. $Db is ready; credentials are in backend-php\.env.verify (git-ignored)." -ForegroundColor Green
Write-Host 'Next: php scripts\verify-db\run-integration.php'
