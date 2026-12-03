<#
.SYNOPSIS
  Connects the working database's email to Brevo, and turns the automatic email worker on or off.

.DESCRIPTION
      cd "<repo>\backend-php"
      powershell -ExecutionPolicy Bypass -File scripts\local-db\configure-email.ps1                # enter the Brevo API key
      powershell -ExecutionPolicy Bypass -File scripts\local-db\configure-email.ps1 -EnableWorker  # after a test email arrived
      powershell -ExecutionPolicy Bypass -File scripts\local-db\configure-email.ps1 -DisableWorker
      powershell -ExecutionPolicy Bypass -File scripts\local-db\configure-email.ps1 -Off           # back to sending nothing

  Setup asks for the API key at a hidden prompt, the sender (default: MAIL_FROM of the original Node
  backend, server\.env) and the approved recipient(s). It backs up backend-php\.env, writes the
  settings, and asks Brevo whether the key and sender are accepted. No email is sent. If Brevo refuses
  them, the previous .env is restored. The key is never printed and never put on a command line.

  -EnableWorker refuses until `php artisan emails:test` has succeeded and you confirm the message
  arrived. From then on the XAMPP startup system starts and stops the worker with Apache.
#>
[CmdletBinding()]
param([switch]$EnableWorker, [switch]$DisableWorker, [switch]$Off)

$ErrorActionPreference = 'Stop'
$Backend = (Resolve-Path (Join-Path $PSScriptRoot '..\..')).Path
$Root = Split-Path $Backend -Parent
$EnvFile = Join-Path $Backend '.env'
$BackupDir = Join-Path $Root '.local-run\backup'
$Db = 'conference_cms_local'

function Read-EnvValue([string]$path, [string]$key) {
    if (-not (Test-Path -LiteralPath $path)) { return '' }
    foreach ($line in Get-Content -LiteralPath $path -Encoding UTF8) { if ($line -match "^\s*$key\s*=\s*(.*)$") { return $Matches[1].Trim().Trim('"') } }
    return ''
}
function Set-EnvValues($values) {
    $seen = @{}
    $out = @(foreach ($line in Get-Content -LiteralPath $EnvFile -Encoding UTF8) {
        if ($line -match '^\s*([A-Z0-9_]+)\s*=' -and $values.Contains($Matches[1])) {
            $k = $Matches[1]
            if (-not $seen[$k]) { $seen[$k] = $true; "$k=$($values[$k])" }
            continue
        }
        $line
    })
    foreach ($k in $values.Keys) { if (-not $seen[$k]) { $out += "$k=$($values[$k])" } }
    [System.IO.File]::WriteAllLines($EnvFile, [string[]]$out, (New-Object System.Text.UTF8Encoding $false))
}
function Invoke-Artisan([string[]]$ArtisanArgs) {
    # Out-Host keeps PHP's output out of the return value.
    Push-Location $Backend
    try { & php artisan @ArtisanArgs | Out-Host; return $LASTEXITCODE } finally { Pop-Location }
}
function Restart-Cms {
    if (Test-Path (Join-Path $Root '.local-run\cms-state.json')) { & powershell -NoProfile -ExecutionPolicy Bypass -File (Join-Path $Root 'scripts\restart-cms.ps1') | Out-Host }
}

if ((Read-EnvValue $EnvFile 'DB_NAME') -ne $Db) { throw "backend-php\.env does not use $Db. Real email is only allowed from that database. Nothing was changed." }

if ($Off) {
    Set-EnvValues ([ordered]@{ EMAIL_MODE = 'console'; CMS_EMAIL_WORKER = 'off' })
    Restart-Cms
    Write-Host 'Email is off: nothing will be sent. The Brevo key stays in backend-php\.env.' -ForegroundColor Yellow
    return
}
if ($DisableWorker) {
    Set-EnvValues ([ordered]@{ CMS_EMAIL_WORKER = 'off' })
    Restart-Cms
    Write-Host 'The email worker is off. Queued email waits.' -ForegroundColor Yellow
    return
}
if ($EnableWorker) {
    if ((Invoke-Artisan @('emails:check', '--provider', '--require-test')) -ne 0) { throw 'The checks above must pass first. The worker was not enabled.' }
    if ((Read-Host 'Did the test email arrive in the recipient''s mailbox? Type yes to enable automatic sending') -ne 'yes') { Write-Host 'Not enabled.'; return }
    Set-EnvValues ([ordered]@{ CMS_EMAIL_WORKER = 'on' })
    Restart-Cms
    Write-Host 'The email worker now starts and stops with Apache. Check it with status-cms.bat.' -ForegroundColor Green
    return
}

$secure = Read-Host 'Brevo API key (hidden; starts with xkeysib-)' -AsSecureString
$ptr = [Runtime.InteropServices.Marshal]::SecureStringToBSTR($secure)
try { $key = [Runtime.InteropServices.Marshal]::PtrToStringBSTR($ptr).Trim() } finally { [Runtime.InteropServices.Marshal]::ZeroFreeBSTR($ptr) }
if ($key -like 'xsmtpsib-*') { throw 'That is a Brevo SMTP key. Use an API key (starts with xkeysib-). Nothing was changed.' }
if ($key -notmatch '^xkeysib-[A-Za-z0-9-]{20,}$') { throw 'That does not look like a Brevo API key. Nothing was changed.' }

$oldFrom = Read-EnvValue $EnvFile 'MAIL_FROM'
if (-not $oldFrom) { $oldFrom = Read-EnvValue (Join-Path $Root 'server\.env') 'MAIL_FROM' }
$from = Read-Host "Sender [$oldFrom]"
if (-not $from) { $from = $oldFrom }
if ($from -notmatch '^[^"\\$<>]*<?[^\s<>@"$]+@[^\s<>@"$]+\.[^\s<>@"$]+>?$') { throw 'The sender must look like: Conference CMS <address@example.org>. Nothing was changed.' }
$to = (Read-Host 'Approved recipient address(es), comma separated (only these can receive email)') -replace '\s', ''
if ($to -notmatch '^[^,@$"#]+@[^,@$"#]+(,[^,@$"#]+@[^,@$"#]+)*$') { throw 'Enter at least one full email address. Nothing was changed.' }

New-Item -ItemType Directory -Force -Path $BackupDir | Out-Null
$backup = Join-Path $BackupDir ("backend-php.env.before-email.{0}.bak" -f (Get-Date -Format 'yyyyMMdd-HHmmss'))
Copy-Item -LiteralPath $EnvFile -Destination $backup
Set-EnvValues ([ordered]@{
    EMAIL_MODE = 'brevo'; BREVO_API_KEY = $key; MAIL_FROM = "`"$from`""
    EMAIL_ALLOWED_RECIPIENTS = $to; CMS_EMAIL_WORKER = 'off'
})
$key = $null

Write-Host '==> Checking the configuration with Brevo (no email is sent)'
if ((Invoke-Artisan @('emails:check', '--provider')) -ne 0) {
    Copy-Item -LiteralPath $backup -Destination $EnvFile -Force
    throw 'Brevo did not accept the settings (see FAIL above). The previous .env was restored.'
}
Restart-Cms
Write-Host ''
Write-Host 'Brevo is configured. Next, send one test email:' -ForegroundColor Green
Write-Host "  php artisan emails:test --database=$Db --to=<approved recipient>"
Write-Host 'When it has arrived, turn on automatic sending:'
Write-Host '  powershell -ExecutionPolicy Bypass -File scripts\local-db\configure-email.ps1 -EnableWorker'
