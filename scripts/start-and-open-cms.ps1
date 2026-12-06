<#
.SYNOPSIS
  Desktop "Start CMS": checks that Docker is available (opens Docker Desktop and waits up to five minutes if it is not),
  starts the operational CMS (live Docker copy), waits until /api/health answers, then opens it in the browser.
  The operational copy only; it never touches the test copy or XAMPP.
#>
$url = 'http://localhost:8080'
$scalable = Join-Path $PSScriptRoot 'scalable.ps1'
Write-Host 'Starting the Conference CMS (operational copy)...'
& powershell -NoProfile -ExecutionPolicy Bypass -File $scalable -Live start -WaitForDocker
$ok = $false
if ($LASTEXITCODE -eq 0) {
    for ($i = 0; $i -lt 30 -and -not $ok; $i++) {
        try { $ok = (Invoke-WebRequest "$url/api/health" -UseBasicParsing -TimeoutSec 5).Content -match '"ok":true' } catch { Start-Sleep 2 }
    }
}
if ($ok) {
    Write-Host "Healthy. Opening $url" -ForegroundColor Green
    Start-Process $url
    Start-Sleep 3
} else {
    Write-Host "The CMS did not become healthy. See the messages above, or run 'CMS Status' / 'View Logs'." -ForegroundColor Red
    Read-Host 'Press Enter to close'
    exit 1
}
