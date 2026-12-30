<#
.SYNOPSIS
  UAT practice copy (the Docker TEST copy, synthetic data) for approved testers through an ngrok HTTPS tunnel.
  UAT_DEMO_ACCESS.md. Never the live copy: only the test copy's gateway (127.0.0.1:8090) is tunnelled. MySQL, Redis,
  storage, the mail catcher, Grafana and Prometheus stay on this computer.

  scripts\demo.ps1 start [-Confirmation OPEN]   asks before opening the public address (or -Confirmation OPEN)
  scripts\demo.ps1 stop                          closes the tunnel; the practice copy goes back to localhost only
  scripts\demo.ps1 status                        tunnel, address, practice copy, access check (sends nothing)

  The ngrok account token stays in ngrok's own configuration (ngrok config add-authtoken, run by the owner).
  The testers' access password is generated once and kept in %LOCALAPPDATA%\ConferenceCMS\scalable\demo-access.txt
  (only the owner's Windows account can read it); delete that file to make a new one at the next start.
#>
[CmdletBinding()]
param([Parameter(Position = 0)][ValidateSet('start', 'stop', 'status')][string]$Action = 'status', [string]$Confirmation)

$ErrorActionPreference = 'Continue'
$Root = Split-Path $PSScriptRoot -Parent
$Home_ = Join-Path $env:LOCALAPPDATA 'ConferenceCMS\scalable'
$EnvFile = Join-Path $Home_ 'scalable.env'
$Access = Join-Path $Home_ 'demo-access.txt'
$Policy = Join-Path $Home_ 'ngrok-demo.yml'
$PidFile = Join-Path $Home_ 'demo-ngrok.pid'
$UrlFile = Join-Path $Home_ 'demo-url.txt'
$Log = Join-Path $Home_ 'demo-ngrok.log'
$Local = 'http://localhost:8090'
Clear-Item Env:UAT_IMAGE_TAG -ErrorAction SilentlyContinue
$Compose = @('compose', '-p', 'cms-scalable', '--env-file', $EnvFile, '-f', (Join-Path $Root 'deploy\scalable\compose.yaml'), '-f', (Join-Path $Root 'deploy\scalable\candidate.yaml'))
$DemoFile = @('-f', (Join-Path $Root 'deploy\scalable\demo.yaml'))

function Stop-Script([string]$Message) { Write-Host "PROBLEM  $Message" -ForegroundColor Red; exit 1 }
function Find-Ngrok {
    $c = Get-Command ngrok -ErrorAction SilentlyContinue
    if ($c) { return $c.Source }
    foreach ($p in (Join-Path $env:LOCALAPPDATA 'Microsoft\WinGet\Links\ngrok.exe'), (Join-Path $env:LOCALAPPDATA 'Microsoft\WindowsApps\ngrok.exe'), (Join-Path $env:LOCALAPPDATA 'ngrok\ngrok.exe')) { if (Test-Path $p) { return $p } }
    return $null
}
# The Microsoft Store (MSIX) edition keeps %LOCALAPPDATA%\ngrok\ngrok.yml inside its package folder.
function Get-NgrokConfig {
    $plain = Join-Path $env:LOCALAPPDATA 'ngrok\ngrok.yml'
    if (Test-Path $plain) { return $plain }
    $msix = Get-ChildItem (Join-Path $env:LOCALAPPDATA 'Packages') -Directory -Filter 'ngrok.ngrok_*' -ErrorAction SilentlyContinue |
        ForEach-Object { Join-Path $_.FullName 'LocalCache\Local\ngrok\ngrok.yml' } | Where-Object { Test-Path $_ } | Select-Object -First 1
    if ($msix) { return $msix }
    return $plain
}
function Get-Running {
    if (-not (Test-Path $PidFile)) { return $null }
    $p = Get-Process -Id ([int](Get-Content $PidFile)) -ErrorAction SilentlyContinue
    if ($p -and $p.ProcessName -eq 'ngrok') { return $p }
    return $null
}
function Get-TunnelUrl {
    foreach ($path in '/api/endpoints', '/api/tunnels') {
        try {
            $r = Invoke-RestMethod "http://127.0.0.1:4040$path" -TimeoutSec 3
            $u = @($r.endpoints.url) + @($r.tunnels.public_url) | Where-Object { $_ -like 'https://*' } | Select-Object -First 1
            if ($u) { return $u.TrimEnd('/') }
        } catch { }
    }
    return $null
}
function Read-Access { $l = Get-Content $Access | Where-Object { $_ -like 'user=*' -or $_ -like 'password=*' }; @{ user = (($l -like 'user=*') -replace '^user=', ''); password = (($l -like 'password=*') -replace '^password=', '') } }
function Test-Remote([string]$Url) {
    $a = Read-Access
    $plain = try { (Invoke-WebRequest "$Url/api/health" -UseBasicParsing -TimeoutSec 15 -Headers @{ 'ngrok-skip-browser-warning' = '1' }).StatusCode } catch { [int]$_.Exception.Response.StatusCode }
    $auth = 'Basic ' + [Convert]::ToBase64String([Text.Encoding]::UTF8.GetBytes("$($a.user):$($a.password)"))
    $ok = try { (Invoke-WebRequest "$Url/api/health" -UseBasicParsing -TimeoutSec 15 -Headers @{ 'ngrok-skip-browser-warning' = '1'; Authorization = $auth }).StatusCode } catch { [int]$_.Exception.Response.StatusCode }
    Write-Host "  through the tunnel without the testers' password: $plain (expected 401)"
    Write-Host "  through the tunnel with it:                      $ok (expected 200)"
    # The practice copy, not the live CMS: its own UAT conference answers, and the database name is the test copy's.
    $conf = try { (Invoke-WebRequest "$Url/api/conferences/uat-2027" -UseBasicParsing -TimeoutSec 15 -Headers @{ 'ngrok-skip-browser-warning' = '1'; Authorization = $auth }).StatusCode } catch { [int]$_.Exception.Response.StatusCode }
    $db = ((Get-Content $EnvFile | Where-Object { $_ -like 'DB_NAME=*' }) -replace '^DB_NAME=', '')
    Write-Host "  practice-copy conference uat-2027 through the tunnel: $conf (expected 200); upstream database: $db (expected conference_cms_scale)"
    # A synthetic sign-in through the tunnel: the session cookie must arrive Secure and HttpOnly.
    $body = '{"email":"uat-attendee1@example.com","password":"UatTest!2027","role":"attendee","conference":"uat-2027"}'
    $cookie = try { (Invoke-WebRequest "$Url/api/auth/login" -Method Post -Body $body -ContentType 'application/json' -UseBasicParsing -TimeoutSec 15 -Headers @{ 'ngrok-skip-browser-warning' = '1'; Authorization = $auth; Origin = $Url }).Headers['Set-Cookie'] } catch { '' }
    $secure = ($cookie -match 'cms_session=') -and ($cookie -match ';\s*Secure') -and ($cookie -match 'HttpOnly')
    Write-Host "  session cookie through the tunnel: $(if ($secure) { 'HttpOnly, SameSite=Lax, Secure' } else { "NOT secure: $($cookie -replace '=([^;]{4})[^;]*', '=$1...')" })"
    return ($plain -eq 401 -and $ok -eq 200 -and $conf -eq 200 -and $db -eq 'conference_cms_scale' -and $secure)
}
function Restore-Local {
    Write-Host '==> Practice copy back to localhost-only settings (candidate images)'
    & docker @Compose up -d --no-build --wait app worker scheduler 2>&1 | Out-Null
    if ($LASTEXITCODE -ne 0) { Write-Host 'The practice copy did not restart cleanly: run status-scalable.bat.' -ForegroundColor Yellow }
}

if (-not (Test-Path $EnvFile)) { Stop-Script 'The test copy has not been created on this computer (UAT_GUIDE.md section 2).' }
switch ($Action) {
    'start' {
        $ngrok = Find-Ngrok
        if (-not $ngrok) { Stop-Script 'ngrok is not installed (UAT_DEMO_ACCESS.md section 2).' }
        $cfg = Get-NgrokConfig
        if (-not ((Test-Path $cfg) -and (Select-String -Path $cfg -Pattern '^\s*authtoken:\s*\S' -Quiet))) { Stop-Script "No ngrok account token in $cfg yet (UAT_DEMO_ACCESS.md section 2, step 4)." }
        if (Get-Running) { Write-Host "Already open: $(Get-Content $UrlFile -ErrorAction SilentlyContinue)"; exit 0 }
        $images = & docker @Compose config --images
        if ($LASTEXITCODE -ne 0) { Stop-Script 'Cannot resolve UAT images.' }
        foreach ($image in ($images | Where-Object { $_ -match '^conference-cms(-gateway)?:' } | Sort-Object -Unique)) {
            & docker image inspect $image *> $null
            if ($LASTEXITCODE -ne 0) { Stop-Script "Missing UAT image $image" }
        }
        if (-not (Test-Path $Access)) {
            $b = New-Object byte[] 24; [Security.Cryptography.RandomNumberGenerator]::Create().GetBytes($b)
            $pw = ([Convert]::ToBase64String($b) -replace '[+/=]', '').Substring(0, 24)
            [IO.File]::WriteAllText($Access, "Testers' access to the UAT demo address (ngrok basic authentication). Share only with approved testers, privately.`r`nuser=uat-tester`r`npassword=$pw`r`n")
        }
        $a = Read-Access
        # Policy file: basic authentication in front of every request, and a no-index header on every answer.
        [IO.File]::WriteAllText($Policy, @"
version: 3
endpoints:
  - name: cms-uat-demo
    upstream:
      url: $Local
    traffic_policy:
      on_http_request:
        - actions:
            - type: basic-auth
              config:
                realm: Conference CMS UAT (synthetic data)
                credentials:
                  - "$($a.user):$($a.password)"
      on_http_response:
        # The practice copy runs in development mode, which never marks its session cookie Secure. Over this HTTPS-only
        # address ngrok re-adds every Set-Cookie with "; Secure" (the CMS sets at most its one session cookie).
        - expressions:
            - "'set-cookie' in res.headers"
          actions:
            - type: set-vars
              config:
                vars:
                  - cms_cookies: "`${res.headers['set-cookie']}"
            - type: remove-headers
              config:
                headers: [set-cookie]
            - type: add-headers
              config:
                headers:
                  set-cookie: "`${vars.cms_cookies[0]}; Secure"
        - expressions:
            - "'set-cookie' in res.headers && size(vars.cms_cookies) > 1"
          actions:
            - type: add-headers
              config:
                headers:
                  set-cookie: "`${vars.cms_cookies[1]}; Secure"
        - actions:
            - type: add-headers
              config:
                headers:
                  X-Robots-Tag: "noindex, nofollow"
"@)
        foreach ($f in $Access, $Policy) { & icacls $f /inheritance:r /grant:r "$($env:USERNAME):F" *> $null }
        if ($Confirmation -ne 'OPEN') {
            Write-Host 'This opens a PUBLIC https address on the internet for the UAT practice copy (synthetic data, protected by the testers'' password).' -ForegroundColor Yellow
            # Fails closed: no console, a refused prompt or any other answer means "do not open".
            $answer = $null
            try { $answer = Read-Host 'Type OPEN to continue' } catch { $answer = $null }
            if ($answer -cne 'OPEN') { Write-Host 'Nothing was opened.'; exit 0 }
        }
        Remove-Item $Log -ErrorAction SilentlyContinue
        $p = Start-Process $ngrok -ArgumentList @('start', '--config', "`"$cfg`"", '--config', "`"$Policy`"", 'cms-uat-demo', '--log', "`"$Log`"", '--log-format', 'logfmt') -WindowStyle Hidden -PassThru
        Set-Content $PidFile $p.Id
        $url = $null
        for ($i = 0; $i -lt 30 -and -not $url; $i++) { Start-Sleep 1; if ($p.HasExited) { break }; $url = Get-TunnelUrl }
        if (-not $url) {
            Write-Host (Get-Content $Log -Tail 8 -ErrorAction SilentlyContinue | Out-String)
            if (-not $p.HasExited) { Stop-Process -Id $p.Id -Force }
            Remove-Item $PidFile -ErrorAction SilentlyContinue
            Stop-Script 'The tunnel did not open (see the ngrok log above).'
        }
        Set-Content $UrlFile $url
        Write-Host "==> Tunnel open: $url. Practice copy now uses that address (candidate images)"
        $env:DEMO_URL = $url
        & docker @Compose @DemoFile up -d --no-build --wait 2>&1 | Out-Null   # the whole practice copy; only app, worker and scheduler change
        if ($LASTEXITCODE -ne 0) { Stop-Script 'The practice copy did not start with the demo settings (status-demo.bat). The tunnel is still open: stop-demo.bat closes it.' }
        if (-not (Test-Remote $url)) {
            # Password protection, isolation or the Secure cookie failed: close the tunnel at once.
            Stop-Process -Id $p.Id -Force -ErrorAction SilentlyContinue
            Remove-Item $PidFile, $UrlFile -ErrorAction SilentlyContinue
            Restore-Local
            Stop-Script 'A safety check failed (above): the tunnel was closed at once and the practice copy is local only again. Do not share the address.'
        }
        Write-Host "`nReady: $url/c/uat-2027" -ForegroundColor Green
        Write-Host "  Testers' access (first prompt in the browser): user and password in $Access"
        Write-Host '  Then the synthetic accounts of UAT_GUIDE.md section 3. Caught e-mail stays local: http://localhost:8026'
        Write-Host '  Close it again with stop-demo.bat.'
    }
    'stop' {
        $p = Get-Running
        if ($p) { Stop-Process -Id $p.Id -Force; Write-Host 'Tunnel closed.' } else { Write-Host 'No demo tunnel was running.' }
        Remove-Item $PidFile, $UrlFile -ErrorAction SilentlyContinue
        if (@(& docker ps -q --filter label=com.docker.compose.project=cms-scalable --filter label=com.docker.compose.service=app).Count -gt 0) { Restore-Local }
        Write-Host 'The practice copy is local only again (http://localhost:8090). stop-scalable.bat stops it completely.'
    }
    'status' {
        $p = Get-Running
        $url = Get-TunnelUrl
        Write-Host "Tunnel: $(if ($p) { "open (ngrok process $($p.Id)) $url" } else { 'closed' })"
        & docker ps --filter label=com.docker.compose.project=cms-scalable --format 'table {{.Names}}\t{{.Image}}\t{{.Status}}'
        foreach ($c in @(& docker ps -q --filter label=com.docker.compose.project=cms-scalable --filter label=com.docker.compose.service=app | Select-Object -First 1)) {
            Write-Host "Practice copy address (APP_URL): $(& docker exec $c printenv APP_URL)"
        }
        try { Write-Host "Local health: $((Invoke-WebRequest "$Local/api/health" -UseBasicParsing -TimeoutSec 5).StatusCode)" } catch { Write-Host 'Local health: no answer' }
        if ($p -and $url) {
            if (-not (Test-Remote $url)) { Write-Host 'A safety check failed: run stop-demo.bat now.' -ForegroundColor Red }
        }
        Write-Host 'Requests used this month: ngrok dashboard (dashboard.ngrok.com, Usage); the free plan allows 20,000 requests and 1 GB a month.'
    }
}
