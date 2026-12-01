<#
.SYNOPSIS
  Starts the local PHP-based stack. Kept for compatibility: it now runs scripts\start-cms.ps1, the
  single start path shared with the XAMPP automatic startup (see XAMPP_AUTOMATIC_STARTUP.md).

.DESCRIPTION
  Laravel/PHP API on 127.0.0.1:4237 and Vite on 127.0.0.1:5276, served at http://localhost (and
  http://cms.localhost) through the existing XAMPP Apache proxy. NODE_ENV=development, email worker
  off, never the Node backend. Stop with .\stop-php.ps1 (or stop-cms.bat).

.PARAMETER CheckOnly
  Run all pre-flight checks and exit without starting anything.
#>
[CmdletBinding()]
param([switch]$CheckOnly)

& (Join-Path $PSScriptRoot 'scripts\start-cms.ps1') -CheckOnly:$CheckOnly -Caller 'start-php'
exit $LASTEXITCODE
