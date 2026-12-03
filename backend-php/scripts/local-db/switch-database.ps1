<#
.SYNOPSIS
  Points the local application at the working database conference_cms_local (or rolls back).

.DESCRIPTION
      cd "<repo>\backend-php"
      powershell -ExecutionPolicy Bypass -File scripts\local-db\switch-database.ps1
      powershell -ExecutionPolicy Bypass -File scripts\local-db\switch-database.ps1 -Rollback

  Switch:
  1. Verifies conference_cms_local read-only with its own credentials (schema, triggers, grants,
     reference data, no synthetic data, at least one active Super Admin). Stops on any failure.
  2. Backs up backend-php\.env to .local-run\backup\ (git-ignored).
  3. Sets DB_NAME / DB_DATABASE, DB_USER / DB_USERNAME and DB_PASSWORD from .env.local-db, so
     both alias pairs stay consistent, and STORAGE_DIR=storage-local so real uploads never mix
     with the synthetic files in storage-files. Every other line (secrets included) is kept.
  4. Pins the machine to the working database (.local-run\expected-database.txt): start-cms then
     refuses to start the CMS if .env ever points anywhere else (e.g. back at the migration DB).
  5. Verifies again through backend-php\.env, and restarts the CMS if it is running.

  Rollback: restores the newest .env backup made by this script, removes the pin and restarts.
  No database is created, changed or dropped by either direction. Secrets are never printed.
#>
[CmdletBinding()]
param([switch]$Rollback, [switch]$NoRestart)

$ErrorActionPreference = 'Stop'
$Backend = (Resolve-Path (Join-Path $PSScriptRoot '..\..')).Path
$Root = Split-Path $Backend -Parent
$EnvFile = Join-Path $Backend '.env'
$EnvLocal = Join-Path $Backend '.env.local-db'
$BackupDir = Join-Path $Root '.local-run\backup'
$PinFile = Join-Path $Root '.local-run\expected-database.txt'
$Verify = Join-Path $PSScriptRoot 'verify-local.php'
$Db = 'conference_cms_local'

function Invoke-Verify([string]$credentials) {
    Push-Location $Backend
    # Out-Host: without it PHP's output joins the return value and success reads as failure.
    try { & php $Verify "--credentials=$credentials" | Out-Host; return $LASTEXITCODE } finally { Pop-Location }
}
function Restart-CmsIfRunning {
    if ($NoRestart) { Write-Host 'Not restarting (-NoRestart). Run restart-cms.bat when ready.'; return }
    $state = Join-Path $Root '.local-run\cms-state.json'
    if (Test-Path $state) {
        Write-Host '==> Restarting the CMS so it uses the new configuration'
        & powershell -NoProfile -ExecutionPolicy Bypass -File (Join-Path $Root 'scripts\restart-cms.ps1')
    } else {
        Write-Host 'The CMS is not running; it will use the new configuration at its next start (Apache start or start-cms.bat).'
    }
}

if ($Rollback) {
    $latest = Get-ChildItem -Path $BackupDir -Filter 'backend-php.env.before-local-db.*.bak' -ErrorAction SilentlyContinue | Sort-Object LastWriteTime -Descending | Select-Object -First 1
    if (-not $latest) { throw "No backup made by this script was found in $BackupDir. Nothing was changed." }
    Copy-Item -LiteralPath $latest.FullName -Destination $EnvFile -Force
    Remove-Item -LiteralPath $PinFile -Force -ErrorAction SilentlyContinue
    Write-Host "Restored backend-php\.env from $($latest.Name) and removed the database pin." -ForegroundColor Yellow
    Restart-CmsIfRunning
    return
}

if (-not (Test-Path $EnvLocal)) { throw ".env.local-db not found: run scripts\local-db\provision.ps1 first. Nothing was changed." }
if (-not (Test-Path $EnvFile)) { throw 'backend-php\.env not found. Nothing was changed.' }

Write-Host "==> Verifying $Db with its own credentials (read-only)"
if ((Invoke-Verify '.env.local-db') -ne 0) { throw "Verification failed (see above). Nothing was changed. If only the Super Admin is missing, run scripts\local-db\create-super-admin.ps1 first." }

# Values from .env.local-db (kept in memory only).
$new = @{}
foreach ($line in Get-Content -LiteralPath $EnvLocal) {
    if ($line -match '^(DB_NAME|DB_USER|DB_PASSWORD)=(.*)$') { $new[$Matches[1]] = $Matches[2] }
}
if ($new.DB_NAME -ne $Db -or -not $new.DB_USER -or -not $new.DB_PASSWORD) { throw '.env.local-db is incomplete. Nothing was changed.' }
$wanted = [ordered]@{
    DB_DATABASE = $new.DB_NAME; DB_NAME = $new.DB_NAME
    DB_USERNAME = $new.DB_USER; DB_USER = $new.DB_USER
    DB_PASSWORD = $new.DB_PASSWORD
    # Real uploads live apart from the synthetic migration files in storage-files.
    STORAGE_DIR = 'storage-local'
}

New-Item -ItemType Directory -Force -Path $BackupDir | Out-Null
$stamp = Get-Date -Format 'yyyyMMdd-HHmmss'
$backup = Join-Path $BackupDir "backend-php.env.before-local-db.$stamp.bak"
Copy-Item -LiteralPath $EnvFile -Destination $backup
Write-Host "==> Backed up backend-php\.env to .local-run\backup\$(Split-Path $backup -Leaf)"

$seen = @{}
$out = foreach ($line in Get-Content -LiteralPath $EnvFile) {
    if ($line -match '^\s*([A-Z0-9_]+)\s*=') {
        $k = $Matches[1]
        if ($wanted.Contains($k)) { $seen[$k] = $true; "$k=$($wanted[$k])"; continue }
    }
    $line
}
foreach ($k in $wanted.Keys) { if (-not $seen[$k]) { $out += "$k=$($wanted[$k])" } }
# UTF-8 without BOM, which Laravel's dotenv reads reliably.
[System.IO.File]::WriteAllLines($EnvFile, [string[]]$out, (New-Object System.Text.UTF8Encoding $false))
$out = $null; $wanted = $null; $new = $null

New-Item -ItemType Directory -Force -Path (Join-Path $Backend 'storage-local') | Out-Null
Set-Content -LiteralPath $PinFile -Value $Db -Encoding ascii
Write-Host "==> backend-php\.env now uses $Db; this machine is pinned to it (.local-run\expected-database.txt)"

Write-Host '==> Verifying through backend-php\.env'
if ((Invoke-Verify '.env') -ne 0) {
    Copy-Item -LiteralPath $backup -Destination $EnvFile -Force
    Remove-Item -LiteralPath $PinFile -Force -ErrorAction SilentlyContinue
    throw 'Verification through the updated .env failed; the previous .env was restored and the pin removed.'
}
Restart-CmsIfRunning
Write-Host ''
Write-Host "Done. The application now uses $Db. Roll back with: scripts\local-db\switch-database.ps1 -Rollback" -ForegroundColor Green
