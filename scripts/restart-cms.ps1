<#
.SYNOPSIS
  Restarts the Conference CMS servers (Laravel API and Vite): stop-cms.ps1, then start-cms.ps1.
  MySQL and Apache are not restarted. The XAMPP monitor, if installed, keeps supervising afterwards.
#>
[CmdletBinding()]
param([switch]$IncludeUntracked)

# The hold set by stop-cms keeps the monitor from starting the servers in between; start-cms clears it.
& (Join-Path $PSScriptRoot 'stop-cms.ps1') -IncludeUntracked:$IncludeUntracked -Caller 'restart'
Start-Sleep -Seconds 2
& (Join-Path $PSScriptRoot 'start-cms.ps1') -Caller 'restart'
exit $LASTEXITCODE
