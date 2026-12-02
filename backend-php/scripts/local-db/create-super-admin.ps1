<#
.SYNOPSIS
  Creates the first Super Admin in conference_cms_local before the application is switched to it.

.DESCRIPTION
      cd "<repo>\backend-php"
      powershell -ExecutionPolicy Bypass -File scripts\local-db\create-super-admin.ps1

  Runs `php artisan cms:create-super-admin --database=conference_cms_local` with the working
  database credentials from .env.local-db supplied through this process's environment only
  (backend-php\.env is not read for DB settings and not changed). You are asked for the email,
  full name and a password at a hidden prompt; the password never appears on a command line,
  in a log or in this window. After the switch, run the artisan command directly instead:

      php artisan cms:create-super-admin --database=conference_cms_local
      php artisan cms:reset-admin-password --database=conference_cms_local   (recovery)
#>
[CmdletBinding()]
param([string]$Email, [switch]$Existing, [switch]$Additional)

$ErrorActionPreference = 'Stop'
$Backend = (Resolve-Path (Join-Path $PSScriptRoot '..\..')).Path
$EnvLocal = Join-Path $Backend '.env.local-db'
if (-not (Test-Path $EnvLocal)) { throw ".env.local-db not found: run scripts\local-db\provision.ps1 first." }

$names = @('DB_NAME', 'DB_DATABASE', 'DB_USER', 'DB_USERNAME', 'DB_PASSWORD', 'NODE_ENV', 'EMAIL_MODE')
foreach ($line in Get-Content -LiteralPath $EnvLocal) {
    if ($line -match '^DB_NAME=(.*)$') { $env:DB_NAME = $Matches[1]; $env:DB_DATABASE = $Matches[1] }
    elseif ($line -match '^DB_USER=(.*)$') { $env:DB_USER = $Matches[1]; $env:DB_USERNAME = $Matches[1] }
    elseif ($line -match '^DB_PASSWORD=(.*)$') { $env:DB_PASSWORD = $Matches[1] }
}
$env:NODE_ENV = 'development'; $env:EMAIL_MODE = 'console'
$argsList = @('artisan', 'cms:create-super-admin', '--database=conference_cms_local')
if ($Email) { $argsList += "--email=$Email" }
if ($Existing) { $argsList += '--existing' }
if ($Additional) { $argsList += '--additional' }
try {
    Push-Location $Backend
    & php @argsList
    $code = $LASTEXITCODE
} finally {
    Pop-Location
    foreach ($n in $names) { Remove-Item "Env:$n" -ErrorAction SilentlyContinue }
}
exit $code
