<#
.SYNOPSIS
  Load test of the scalable environment (synthetic data only). Results: %LOCALAPPDATA%\ConferenceCMS\scalable\load-results.csv

      scripts\run-load-tests.ps1 -Label "two copies" [-Levels 10,25,50,100] [-Seconds 30]

  Stops by itself when memory runs low, more than 10% of requests fail, or pages take over 5 seconds (p95).
#>
param([string]$Label = 'test', [int[]]$Levels = @(10, 25, 50, 100), [int]$Seconds = 30, [string]$BaseUrl = 'http://gateway:8080', [string]$Network = 'cms-scalable_private', [string]$Mix = 'all')
$docker = 'C:\Program Files\Docker\Docker\resources\bin\docker.exe'; $env:PATH = (Split-Path $docker) + ';' + $env:PATH
$root = Split-Path $PSScriptRoot -Parent; $home_ = Join-Path $env:LOCALAPPDATA 'ConferenceCMS\scalable'
$compose = @('compose', '-p', 'cms-scalable', '--env-file', "$home_\scalable.env", '-f', "$root\deploy\scalable\compose.yaml")
function Sql([string]$q) { $q | & $docker @compose exec -T mysql sh -c 'MYSQL_PWD=$MYSQL_ROOT_PASSWORD mysql -uroot -N conference_cms_scale' }
if ((Sql "SELECT COUNT(*) FROM users WHERE email LIKE 'load-%'") -eq '0') {
    Write-Host '==> Adding the large synthetic data set (10,000 people, 8,000 registrations, 100,000 log entries)'
    & $docker @compose cp "$root\scripts\test-lab\load-seed.sql" mysql:/tmp/load.sql
    & $docker @compose exec -T mysql sh -c 'MYSQL_PWD=$MYSQL_ROOT_PASSWORD mysql -uroot conference_cms_scale < /tmp/load.sql > /dev/null'
    if ($LASTEXITCODE -ne 0) { Write-Host 'The data could not be added.' -ForegroundColor Red; exit 1 }
}
foreach ($vus in $Levels) {
    $free = [int]((Get-CimInstance Win32_OperatingSystem).FreePhysicalMemory / 1024)
    if ($free -lt 900) { Write-Host "Stopped: only $free MB of memory is free." -ForegroundColor Yellow; break }
    # Every run starts from the same data: remove the drafts an earlier run wrote.
    Sql "DELETE a FROM submission_authors a JOIN submissions s ON s.id=a.submission_id WHERE s.title LIKE 'Load draft%'; DELETE h FROM submission_status_history h JOIN submissions s ON s.id=h.submission_id WHERE s.title LIKE 'Load draft%'; DELETE FROM submissions WHERE title LIKE 'Load draft%'" | Out-Null
    # The test signs in from one address, so start each run with a fresh sign-in allowance.
    & $docker @compose exec -T redis sh -c 'REDISCLI_AUTH=$REDIS_PASSWORD redis-cli FLUSHALL' | Out-Null
    & $docker rm -f cms-k6 2>$null | Out-Null
    & $docker run -d --name cms-k6 --network $Network -e "VUS=$vus" -e "SECONDS=$Seconds" -e "BASE_URL=$BaseUrl" -e "MIX=$Mix" -v "${root}\deploy\scalable\load.js:/load.js:ro" grafana/k6:1.4.2 run --quiet /load.js | Out-Null
    $cpu = @{}; $mem = @{}; $minFree = $free; $conn = 0
    while ((& $docker inspect -f '{{.State.Running}}' cms-k6) -eq 'true') {
        foreach ($l in & $docker stats --no-stream --format '{{.Name}}|{{.CPUPerc}}|{{.MemUsage}}') {
            $n, $c, $u = $l -split '\|'; if ($n -notmatch '^cms-scalable-(app|mysql)') { continue }
            $n = if ($n -match 'mysql') { 'mysql' } else { $n -replace 'cms-scalable-' }; $v = [double]($c -replace '%'); if ($v -gt $cpu[$n]) { $cpu[$n] = $v }
            $v = [double]($u -replace '([\d.]+).*', '$1'); if ($v -gt $mem[$n]) { $mem[$n] = $v }
        }
        $minFree = [math]::Min($minFree, [int]((Get-CimInstance Win32_OperatingSystem).FreePhysicalMemory / 1024))
        if ($minFree -lt 500) { & $docker stop -t 2 cms-k6 | Out-Null }
    }
    $log = & $docker logs cms-k6 2>&1; & $docker rm -f cms-k6 | Out-Null
    $line = $log | Where-Object { "$_" -like 'RESULT *' } | Select-Object -Last 1
    if (-not $line) { Write-Host "No result for $vus people:"; $log | Select-Object -Last 8; break }
    $r = ("$line" -replace '^RESULT ', '') | ConvertFrom-Json
    $r | Add-Member label $Label; $r | Add-Member app_cpu_pct ([int]($cpu.Keys | Where-Object { $_ -ne 'mysql' } | ForEach-Object { $cpu[$_] } | Measure-Object -Sum).Sum)
    $r | Add-Member app_mb ([int]($mem.Keys | Where-Object { $_ -ne 'mysql' } | ForEach-Object { $mem[$_] } | Measure-Object -Sum).Sum)
    $r | Add-Member mysql_cpu_pct ([int]$cpu['mysql']); $r | Add-Member host_free_mb $minFree
    $r | Select-Object label, vus, rps, requests, errors_pct, checks_failed, avg, p50, p95, p99, max, app_cpu_pct, app_mb, mysql_cpu_pct, host_free_mb | Export-Csv "$home_\load-results.csv" -Append -NoTypeInformation
    Write-Host ("{0,-22} {1,4} people: {2,6} requests/s, median {3} ms, p95 {4} ms, p99 {5} ms, errors {6}%, app CPU {7}%, MySQL CPU {8}%" -f $Label, $vus, $r.rps, $r.p50, $r.p95, $r.p99, $r.errors_pct, $r.app_cpu_pct, $r.mysql_cpu_pct)
    if ($r.errors_pct -gt 10 -or $r.p95 -gt 5000) { Write-Host 'Stopped: the limit was reached.' -ForegroundColor Yellow; break }
}
