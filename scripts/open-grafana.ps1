<#
.SYNOPSIS
  Desktop "Open Grafana": starts the optional monitoring of the operational CMS (Prometheus, Grafana, exporters; about
  1 GB of memory) if it is not running, waits for Grafana, and opens it. Sign in as admin with GRAFANA_PASSWORD from
  %LOCALAPPDATA%\ConferenceCMS\live\live.env. Stop monitoring again with "Restart CMS" (it restarts without monitoring).
#>
$url = 'http://localhost:3000'
$up = $false
try { $up = (Invoke-WebRequest "$url/api/health" -UseBasicParsing -TimeoutSec 3).StatusCode -eq 200 } catch { }
if (-not $up) {
    Write-Host 'Starting monitoring for the operational CMS...'
    & powershell -NoProfile -ExecutionPolicy Bypass -File (Join-Path $PSScriptRoot 'scalable.ps1') -Live start -Monitoring -WaitForDocker
    for ($i = 0; $i -lt 45 -and -not $up; $i++) {
        try { $up = (Invoke-WebRequest "$url/api/health" -UseBasicParsing -TimeoutSec 3).StatusCode -eq 200 } catch { Start-Sleep 2 }
    }
}
if ($up) { Write-Host "Opening $url (user admin; password: GRAFANA_PASSWORD in live.env)" -ForegroundColor Green; Start-Process $url; Start-Sleep 3 }
else { Write-Host 'Grafana did not start. Run "View Logs".' -ForegroundColor Red; Read-Host 'Press Enter to close'; exit 1 }
