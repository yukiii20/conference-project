<#
.SYNOPSIS
  Database hardening for the Docker copies: point-in-time recovery (binary log), a read-only monitoring account, and
  root restricted to the database container itself. Test copy by default; -Live for the operational copy.
  Every action only reports what it would do unless -Apply is given. Each has an exact reversal.

      scripts\db-hardening.ps1 [-Live] status
      scripts\db-hardening.ps1 [-Live] binlog-on        [-Apply]   restart of MySQL (~10-20 s): binary log, 14 days kept
      scripts\db-hardening.ps1 [-Live] binlog-off       [-Apply]   reversal (restart)
      scripts\db-hardening.ps1 [-Live] monitor-account  [-Apply]   <db>_monitor (PROCESS, REPLICATION CLIENT) + <db>_grafana (email-panel columns only)
      scripts\db-hardening.ps1 [-Live] monitor-remove   [-Apply]   reversal
      scripts\db-hardening.ps1 [-Live] root-local       [-Apply]   root@'%' -> root@'127.0.0.1' (same password and rights)
      scripts\db-hardening.ps1 [-Live] root-remote      [-Apply]   reversal
      scripts\db-hardening.ps1 [-Live] retention-report             audit and email log rows by age (read-only)
      scripts\db-hardening.ps1 [-Live] erasure-report -Email <addr> where one person's data is stored (read-only, counts)
      scripts\db-hardening.ps1 [-Live] erase-person -Email <addr> [-Apply]   erasure on request (RETENTION_AND_ERASURE.md)
      scripts\db-hardening.ps1 [-Live] delete-narrow    [-Apply]   app account: DELETE only on the 21 tables the code deletes from
      scripts\db-hardening.ps1 [-Live] delete-restore   [-Apply]   reversal (DELETE on every table except audit_logs, as before)
      scripts\db-hardening.ps1 [-Live] feature-grants   [-Apply]   app account: UPDATE/DELETE on the 2026-12-15 conference-feature tables (after their migrations)
      scripts\db-hardening.ps1 [-Live] feature-revoke   [-Apply]   reversal (before rolling the migrations back)

  Why root@'127.0.0.1' and not just dropping root@'%': MySQL's own health check logs in as root over TCP to
  127.0.0.1, which with --skip-name-resolve matches root@'%', not root@localhost. Dropping it would make MySQL
  "unhealthy" and stop the stack from starting. Backups and restores use the socket (root@localhost): unaffected.
  Run a verified backup first (backup-live.bat). DATABASE_MAINTENANCE_GUIDE.md section "Hardening and PITR".
#>
param(
    [Parameter(Position = 0)][ValidateSet('status', 'binlog-on', 'binlog-off', 'monitor-account', 'monitor-remove', 'root-local', 'root-remote', 'retention-report', 'erasure-report', 'erase-person', 'delete-narrow', 'delete-restore', 'feature-grants', 'feature-revoke')]
    [string]$Action = 'status',
    [switch]$Live, [switch]$Apply, [string]$Email
)
# 'Continue': Windows PowerShell 5.1 turns docker compose's normal progress output on stderr into an error under
# 'Stop'. Failures are caught by exit codes (Sql, Invoke-SqlFile, Wait-Healthy throw on their own).
$ErrorActionPreference = 'Continue'
$Root = Split-Path $PSScriptRoot -Parent
if ($Live) { $Home_ = Join-Path $env:LOCALAPPDATA 'ConferenceCMS\live'; $EnvFile = Join-Path $Home_ 'live.env'; $Project = 'cms-live'; $Prefix = 'cms_local' }
else { $Home_ = Join-Path $env:LOCALAPPDATA 'ConferenceCMS\scalable'; $EnvFile = Join-Path $Home_ 'scalable.env'; $Project = 'cms-scalable'; $Prefix = 'cms_scale' }
$ComposeFiles = @('-f', (Join-Path $Root 'deploy\scalable\compose.yaml')); if ($Live) { $ComposeFiles += @('-f', (Join-Path $Root 'deploy\scalable\live.yaml')) }
$docker = 'C:\Program Files\Docker\Docker\resources\bin\docker.exe'
$Container = "$Project-mysql-1"
$BinlogExpireSeconds = 14 * 86400   # the same 14 days the daily backups are kept

function Invoke-Compose { & $docker compose -p $Project --env-file $EnvFile @ComposeFiles @args }
function Sql([string]$Query) {
    # As root over the socket (root@localhost), like the backups. Output: tab-separated, no headers.
    # The query travels as an environment variable, not stdin: a UTF-8 console prefixes stdin with a BOM.
    # Queries here use single quotes only (PowerShell 5.1 mangles double quotes in native arguments).
    if ($Query.Contains('"')) { throw 'Sql(): use single quotes only.' }
    # \" : PowerShell 5.1 drops bare double quotes inside native arguments.
    & $docker exec -e "CMS_SQL=$Query" $Container sh -c 'MYSQL_PWD=$MYSQL_ROOT_PASSWORD mysql -uroot -N -B -e \"$CMS_SQL\"'
    if ($LASTEXITCODE -ne 0) { throw "MySQL refused: $Query" }
}
function Read-Setting([string]$Name) { ((Get-Content $EnvFile | Where-Object { $_ -like "$Name=*" }) -replace "^$Name=", '') }
function Set-Setting([string]$Name, [string]$Value) {
    $lines = @(Get-Content $EnvFile | Where-Object { $_ -notlike "$Name=*" }); if ($null -ne $Value) { $lines += "$Name=$Value" }
    [IO.File]::WriteAllText($EnvFile, (($lines -join "`n") + "`n"), (New-Object Text.UTF8Encoding $false))
}
function Remove-Setting([string]$Name) {
    $lines = @(Get-Content $EnvFile | Where-Object { $_ -notlike "$Name=*" })
    [IO.File]::WriteAllText($EnvFile, (($lines -join "`n") + "`n"), (New-Object Text.UTF8Encoding $false))
}
function New-Password { $b = New-Object byte[] 24; [Security.Cryptography.RandomNumberGenerator]::Create().GetBytes($b); ([Convert]::ToBase64String($b)) -replace '[+/=]', 'x' }
function Invoke-SqlFile([string]$Text) {
    # Multi-statement SQL as a file in the container: exact bytes (UTF-8 without BOM), no quoting through PowerShell.
    $tmp = Join-Path $env:TEMP ('cms-sql-' + [guid]::NewGuid().ToString('N') + '.sql')
    [IO.File]::WriteAllText($tmp, $Text, (New-Object Text.UTF8Encoding $false))
    try {
        & $docker cp $tmp "${Container}:/tmp/cms-admin.sql" | Out-Null
        $out = & $docker exec $Container sh -c 'MYSQL_PWD=$MYSQL_ROOT_PASSWORD mysql -uroot -N -B < /tmp/cms-admin.sql; rc=$?; rm -f /tmp/cms-admin.sql; exit $rc'
        if ($LASTEXITCODE -ne 0) { throw 'MySQL refused the SQL file (see above).' }
        $out
    } finally { Remove-Item -LiteralPath $tmp -Force -ErrorAction SilentlyContinue }
}
function Step([string]$Text) { if ($Apply) { Write-Host "==> $Text" } else { Write-Host "would: $Text" -ForegroundColor Yellow } }
function Wait-Healthy {
    for ($i = 0; $i -lt 90; $i++) { if ((& $docker inspect -f '{{.State.Health.Status}}' $Container) -eq 'healthy') { return }; Start-Sleep 2 }
    throw "$Container did not become healthy."
}
function Show-Status {
    $s = Sql 'SELECT @@log_bin, @@binlog_expire_logs_seconds, @@sync_binlog, @@innodb_flush_log_at_trx_commit'
    $b, $e, $sb, $fl = "$s" -split "`t"
    Write-Host "copy:            $Project"
    Write-Host "binary log:      $(if ($b -eq '1') { 'ON' } else { 'off' }) (kept $([int]$e / 86400) days; sync_binlog=$sb, flush_at_commit=$fl)"
    Write-Host "MYSQL_BINLOG:    $(Read-Setting 'MYSQL_BINLOG')"
    Write-Host "root accounts:   $((Sql "SELECT CONCAT(user,'@',host) FROM mysql.user WHERE user='root' ORDER BY host") -join ', ')"
    $m = Sql "SELECT CONCAT(user,'@',host,' max_conn=',max_user_connections) FROM mysql.user WHERE user='${Prefix}_monitor'"
    Write-Host "monitor account: $(if ($m) { $m } else { 'none' }); DB_MONITOR_USER=$(Read-Setting 'DB_MONITOR_USER')"
    if ($b -eq '1') { Write-Host "binary logs:     $((Sql 'SHOW BINARY LOGS' | ForEach-Object { ($_ -split "`t")[0] }) -join ', ')" }
}

if (-not (Test-Path $EnvFile)) { Write-Host "No settings file: $EnvFile" -ForegroundColor Red; exit 1 }
if (-not (& $docker ps -q --filter "name=^$Container$")) { Write-Host "$Container is not running." -ForegroundColor Red; exit 1 }
$Db = if ($Live) { 'conference_cms_local' } else { 'conference_cms_scale' }
if ($Action -in 'erasure-report', 'erase-person' -and $Email -notmatch "^[^@\s'`"\\]+@[^@\s'`"\\]+$") { Write-Host 'Give -Email <address>.' -ForegroundColor Red; exit 1 }
if ($Live -and $Apply -and $Action -notin 'status', 'retention-report', 'erasure-report') {
    $last = Join-Path $Home_ 'backups\LAST-RESULT.txt'
    $ok = (Test-Path $last) -and ((Get-Content $last -Raw) -match '^\S+ OK ') -and ((Get-Item $last).LastWriteTime -gt (Get-Date).AddHours(-2))
    if (-not $ok) { Write-Host 'Run backup-live.bat first (a verified backup of the last two hours is required).' -ForegroundColor Red; exit 1 }
}

switch ($Action) {
    'status' { Show-Status }
    'binlog-on' {
        # The compose file renders '--skip-log-bin' unless MYSQL_BINLOG is set, so nothing changes without this setting.
        Step "set MYSQL_BINLOG=log-bin=binlog in $EnvFile; recreate only the MySQL container (restart ~10-20 s)"
        Step "SET PERSIST binlog_expire_logs_seconds=$BinlogExpireSeconds (14 days, like the backups)"
        if ($Apply) {
            Set-Setting 'MYSQL_BINLOG' 'log-bin=binlog'
            Invoke-Compose up -d --no-deps mysql; Wait-Healthy
            Sql "SET PERSIST binlog_expire_logs_seconds = $BinlogExpireSeconds" | Out-Null
            Show-Status
        }
    }
    'binlog-off' {
        Step "remove MYSQL_BINLOG from $EnvFile; recreate only the MySQL container (binary log files stay in the data volume)"
        if ($Apply) { Remove-Setting 'MYSQL_BINLOG'; Invoke-Compose up -d --no-deps mysql; Wait-Healthy; Show-Status }
    }
    'monitor-account' {
        # 1. The MySQL exporter: server status only, no data.
        $user = "${Prefix}_monitor"
        if (Sql "SELECT 1 FROM mysql.user WHERE user='$user'") { Write-Host "$user exists already." }
        else {
            Step "CREATE USER '$user'@'%' (random password, at most 3 connections); GRANT PROCESS, REPLICATION CLIENT ON *.*; no data rights"
            Step "save DB_MONITOR_USER / DB_MONITOR_PASSWORD in $EnvFile (used by the MySQL exporter when monitoring is started)"
            if ($Apply) {
                $pw = New-Password
                Sql "CREATE USER '$user'@'%' IDENTIFIED BY '$pw' WITH MAX_USER_CONNECTIONS 3; GRANT PROCESS, REPLICATION CLIENT ON *.* TO '$user'@'%';" | Out-Null
                Set-Setting 'DB_MONITOR_USER' $user; Set-Setting 'DB_MONITOR_PASSWORD' $pw
                Write-Host "    grants: $(Sql "SHOW GRANTS FOR '$user'@'%'")"
            }
        }
        # 2. Grafana's email panels (dashboard.json): only the columns they read — no names, addresses, subjects or
        #    message contents. error_message is needed to tell "waiting for the email provider" from other waits.
        $graf = "${Prefix}_grafana"
        if (Sql "SELECT 1 FROM mysql.user WHERE user='$graf'") { Write-Host "$graf exists already." }
        else {
            Step "CREATE USER '$graf'@'%' (3 connections); SELECT (status, error_message, attempts, queued_at, sent_at) ON email_logs; SELECT (setting_key, setting_value, updated_at) ON platform_settings"
            Step "save DB_GRAFANA_USER / DB_GRAFANA_PASSWORD in $EnvFile (used by Grafana's database data source)"
            if ($Apply) {
                $pw = New-Password
                Sql "CREATE USER '$graf'@'%' IDENTIFIED BY '$pw' WITH MAX_USER_CONNECTIONS 3; GRANT SELECT (status, error_message, attempts, queued_at, sent_at) ON $Db.email_logs TO '$graf'@'%'; GRANT SELECT (setting_key, setting_value, updated_at) ON $Db.platform_settings TO '$graf'@'%';" | Out-Null
                Set-Setting 'DB_GRAFANA_USER' $graf; Set-Setting 'DB_GRAFANA_PASSWORD' $pw
                Write-Host "    grants: $((Sql "SHOW GRANTS FOR '$graf'@'%'") -join ' ; ')"
            }
        }
        if ($Apply) { Write-Host '    Monitoring uses these accounts the next time it starts ("Open Grafana", or start -Monitoring).' }
    }
    'monitor-remove' {
        Step "DROP USER '${Prefix}_monitor'@'%' and '${Prefix}_grafana'@'%'; remove their settings (monitoring falls back to the application account)"
        if ($Apply) {
            Sql "DROP USER IF EXISTS '${Prefix}_monitor'@'%'; DROP USER IF EXISTS '${Prefix}_grafana'@'%'" | Out-Null
            foreach ($k in 'DB_MONITOR_USER', 'DB_MONITOR_PASSWORD', 'DB_GRAFANA_USER', 'DB_GRAFANA_PASSWORD') { Remove-Setting $k }
        }
    }
    'root-local' {
        if (-not (Sql "SELECT 1 FROM mysql.user WHERE user='root' AND host='%'")) { Write-Host "root@'%' does not exist (already restricted?)."; Show-Status; break }
        if (-not (Sql "SELECT 1 FROM mysql.user WHERE user='root' AND host='localhost' AND Grant_priv='Y' AND Super_priv='Y'")) {
            Write-Host "root@localhost lacks full rights; nothing changed." -ForegroundColor Red; exit 1
        }
        Step "RENAME USER 'root'@'%' TO 'root'@'127.0.0.1' (password and rights unchanged; other containers can no longer log in as root)"
        if ($Apply) {
            Sql "RENAME USER 'root'@'%' TO 'root'@'127.0.0.1'" | Out-Null
            # The health check's exact login (TCP to 127.0.0.1 as root) must still work, or roll back at once.
            & $docker exec $Container sh -c 'MYSQL_PWD=$MYSQL_ROOT_PASSWORD mysql -h127.0.0.1 -uroot -N -e \"SELECT 1\"' | Out-Null
            if ($LASTEXITCODE -ne 0) { Sql "RENAME USER 'root'@'127.0.0.1' TO 'root'@'%'" | Out-Null; Write-Host 'Health-check login failed; rolled back.' -ForegroundColor Red; exit 1 }
            Show-Status
        }
    }
    { $_ -in 'delete-narrow', 'delete-restore' } {
        # The only tables the application's code deletes from (grep "DELETE FROM" backend-php/app, 2026-12-11; committees
        # and committee_members through CommitteeService::remove). Everything else (payments, registrations, certificates,
        # decisions, reviews, submissions, users, ...) is changed by status, never deleted, so the application account
        # does not need DELETE there; without it a bug or a stolen app password cannot destroy those records.
        # Foreign-key cascades are not affected (they need no privilege on the child table).
        $keep = @('agenda_items', 'announcements', 'auth_sessions', 'auth_tokens', 'bulk_emails', 'committee_members', 'committees',
            'conference_materials', 'conference_sessions', 'conference_speakers', 'conference_supporters', 'email_templates',
            'feedback_questions', 'platform_user_roles', 'registration_fees', 'reviewer_tracks', 'schedule_slots',
            'session_chairs', 'session_question_votes', 'submission_authors', 'suggestions',
            # 2026-12-15 conference features: draft polls and their options can be deleted; a changed vote replaces its rows.
            'session_polls', 'session_poll_options', 'session_poll_votes')
        $app = "${Prefix}_app"
        $tables = @(Sql "SELECT table_name FROM information_schema.tables WHERE table_schema = '$Db' AND table_type = 'BASE TABLE' AND table_name <> 'audit_logs' ORDER BY 1")
        $withDelete = @(Sql "SELECT table_name FROM mysql.tables_priv WHERE Db = '$Db' AND User = '$app' AND FIND_IN_SET('Delete', Table_priv) ORDER BY 1")
        if ($Action -eq 'delete-narrow') {
            $revoke = @($withDelete | Where-Object { $keep -notcontains $_ })
            Step "REVOKE DELETE on $($revoke.Count) tables from '$app'@'%' (UPDATE and every other right unchanged): $($revoke -join ', ')"
            if ($Apply -and $revoke.Count) { Invoke-SqlFile (($revoke | ForEach-Object { "REVOKE DELETE ON ``$Db``.``$_`` FROM '$app'@'%';" }) -join "`n") | Out-Null }
        } else {
            $grant = @($tables | Where-Object { $withDelete -notcontains $_ })
            Step "GRANT DELETE on $($grant.Count) tables back to '$app'@'%' (every table except audit_logs, as before)"
            if ($Apply -and $grant.Count) { Invoke-SqlFile (($grant | ForEach-Object { "GRANT DELETE ON ``$Db``.``$_`` TO '$app'@'%';" }) -join "`n") | Out-Null }
        }
        if ($Apply) {
            $now = Sql "SELECT COUNT(*) FROM mysql.tables_priv WHERE Db = '$Db' AND User = '$app' AND FIND_IN_SET('Delete', Table_priv)"
            $upd = Sql "SELECT COUNT(*) FROM mysql.tables_priv WHERE Db = '$Db' AND User = '$app' AND FIND_IN_SET('Update', Table_priv)"
            Write-Host "    '$app': DELETE on $now tables, UPDATE on $upd tables"
        }
    }
    { $_ -in 'feature-grants', 'feature-revoke' } {
        # Tables added by database-schema/changes/2026-12-15_*.sql. The app account already has SELECT and INSERT on the
        # whole database; these are the only UPDATE/DELETE rights the new code needs. Insert-only history tables
        # (attendance_ticket_events, attendance_corrections) get neither. Nothing on audit_logs changes.
        $app = "${Prefix}_app"
        # session_poll_options has no UPDATE: options are only inserted, or deleted and re-inserted while the poll is a draft
        # (2026-12-16 review of every UPDATE/DELETE statement in backend-php/app).
        $update = @('registrations', 'conference_attendance', 'session_attendance', 'session_live_settings', 'certificates',
            'session_questions', 'session_polls', 'session_poll_ballots')
        $delete = @('session_polls', 'session_poll_options', 'session_poll_votes')
        $missing = @($update + $delete | Sort-Object -Unique | Where-Object { -not (Sql "SELECT 1 FROM information_schema.tables WHERE table_schema = '$Db' AND table_name = '$_'") })
        if ($missing.Count) { Write-Host "Missing tables (apply the 2026-12-15 migrations first): $($missing -join ', ')" -ForegroundColor Red; exit 1 }
        if ($Action -eq 'feature-grants') {
            $sql = @($update | ForEach-Object { "GRANT UPDATE ON ``$Db``.``$_`` TO '$app'@'%';" }) + @($delete | ForEach-Object { "GRANT DELETE ON ``$Db``.``$_`` TO '$app'@'%';" })
            Step "GRANT UPDATE on $($update -join ', '); GRANT DELETE on $($delete -join ', ') to '$app'@'%' (existing rights unchanged)"
        } else {
            # Only the rights on the new tables are removed; UPDATE on existing tables (registrations, attendance,
            # certificates, session_questions) predates this work and stays.
            $new = @('session_live_settings', 'session_polls', 'session_poll_ballots')
            $sql = @($new | ForEach-Object { "REVOKE UPDATE ON ``$Db``.``$_`` FROM '$app'@'%';" }) + @($delete | ForEach-Object { "REVOKE DELETE ON ``$Db``.``$_`` FROM '$app'@'%';" })
            Step "REVOKE UPDATE on $($new -join ', '); REVOKE DELETE on $($delete -join ', ') from '$app'@'%'"
        }
        if ($Apply) { Invoke-SqlFile ($sql -join "`n") | Out-Null; Write-Host "    grants: $((Sql "SHOW GRANTS FOR '$app'@'%'") -join ' ; ')" }
    }
    'retention-report' {
        # Proposed periods (RETENTION_AND_ERASURE.md): email log 12 months, audit log 24 months. Nothing is deleted here.
        foreach ($t in @(@('audit_logs', 'occurred_at'), @('email_logs', 'queued_at'))) {
            $col = $t[1]; $tab = $t[0]
            $r = Sql "SELECT COUNT(*), IFNULL(MIN($col),'-'), IFNULL(SUM($col < UTC_TIMESTAMP() - INTERVAL 12 MONTH),0), IFNULL(SUM($col < UTC_TIMESTAMP() - INTERVAL 24 MONTH),0) FROM $Db.$tab"
            $n, $oldest, $m12, $m24 = "$r" -split "`t"
            Write-Host ('{0,-11} rows {1,7}  oldest {2,-23}  older than 12 months {3,6}  older than 24 months {4,6}' -f $tab, $n, $oldest, $m12, $m24)
        }
    }
    'erasure-report' {
        $e = $Email.ToLowerInvariant(); $u = Sql "SELECT id FROM $Db.users WHERE LOWER(email) = '$e'"
        Write-Host "account: $(if ($u) { 'yes' } else { 'none (data may still exist under the email address)' })"
        $byUser = @('auth_sessions:user_id', 'audit_logs:actor_user_id', 'email_logs:user_id', 'registrations:user_id', 'conference_members:user_id', 'certificates:user_id')
        $byEmail = @('email_logs:recipient_email', 'bulk_email_recipients:recipient_email', 'conference_invitations:email', 'submission_authors:email', 'conference_feedback:email', 'suggestions:email')
        if ($u) {
            foreach ($p in $byUser) {
                $tab, $col = $p -split ':'
                if (Sql "SELECT 1 FROM information_schema.columns WHERE table_schema='$Db' AND table_name='$tab' AND column_name='$col'") {
                    Write-Host ('  {0,-38} {1}' -f $p, (Sql "SELECT COUNT(*) FROM $Db.$tab WHERE $col = '$u'"))
                }
            }
            Write-Host ('  {0,-38} {1}' -f 'audit_logs about this person', (Sql "SELECT COUNT(*) FROM $Db.audit_logs WHERE entity_id = '$u' OR JSON_SEARCH(old_values, 'one', '$e') IS NOT NULL OR JSON_SEARCH(new_values, 'one', '$e') IS NOT NULL"))
        }
        foreach ($p in $byEmail) { $tab, $col = $p -split ':'; Write-Host ('  {0,-38} {1}' -f $p, (Sql "SELECT COUNT(*) FROM $Db.$tab WHERE LOWER($col) = '$e'")) }
        Write-Host 'Counts only. The erasure itself is the approved procedure in RETENTION_AND_ERASURE.md.'
    }
    'erase-person' {
        $e = $Email.ToLowerInvariant(); $u = Sql "SELECT id FROM $Db.users WHERE LOWER(email) = '$e'"
        if ($u -and (Sql "SELECT 1 FROM $Db.platform_user_roles WHERE user_id = '$u' AND role_code = 'admin'")) {
            Write-Host 'An administrator account cannot be erased; remove admin access first.' -ForegroundColor Red; exit 1
        }
        & $PSCommandPath -Live:$Live erasure-report -Email $Email
        Step "anonymise the account (as Super Admin > Users > Anonymise does) and revoke its sessions"
        Step "replace name/email/contact details in submission_authors, conference_invitations, email_logs, bulk_email_recipients, conference_feedback, suggestions, committee_members, conference_speakers, certificates"
        Step "suspend the 2 audit-log triggers, redact old/new values, IP and browser of this person's audit entries, restore the triggers exactly (always, also on error)"
        Step "add one audit entry 'user.erase' without personal values"
        if (-not $Apply) { break }
        $uid = if ($u) { "'$u'" } else { 'NULL' }
        # Pseudonymous replacement addresses satisfy the schema's email CHECK and never reach a real mailbox (.invalid).
        $anon = "CONCAT('anon+', SUBSTRING(REPLACE(UUID(), '-', ''), 1, 16), '@anonymized.invalid')"
        $triggers = @(Sql "SELECT trigger_name, definer, event_manipulation FROM information_schema.triggers WHERE trigger_schema = '$Db' AND event_object_table = 'audit_logs'")
        if ($triggers.Count -ne 2) { Write-Host "Expected 2 audit-log triggers, found $($triggers.Count); nothing changed." -ForegroundColor Red; exit 1 }
        $total = Sql "SELECT COUNT(*) FROM information_schema.triggers WHERE trigger_schema = '$Db'"
        $recreate = foreach ($t in $triggers) {
            $name, $definer, $event = "$t" -split "`t"; $dUser, $dHost = $definer -split '@', 2
            "CREATE DEFINER='$dUser'@'$dHost' TRIGGER $Db.$name BEFORE $event ON $Db.audit_logs FOR EACH ROW BEGIN`n  SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'The audit log cannot be changed.';`nEND//"
        }
        $erase = @"
START TRANSACTION;
SET @u := $uid, @e := '$e';
UPDATE $Db.users SET full_name = 'Anonymised user', email = $anon, phone = NULL, institution = NULL, department = NULL,
  position = NULL, country = NULL, orcid = NULL, bio = NULL, photo_path = NULL, status = 'deactivated', anonymized_at = NOW(3)
  WHERE id = @u;
UPDATE $Db.auth_sessions SET revoked_at = NOW(3) WHERE user_id = @u AND revoked_at IS NULL;
UPDATE $Db.submission_authors SET full_name = 'Anonymised author', email = $anon, affiliation = NULL, department = NULL,
  country = NULL, orcid = NULL WHERE user_id = @u OR LOWER(email) = @e;
UPDATE $Db.conference_invitations SET email = $anon WHERE user_id = @u OR LOWER(email) = @e;
UPDATE $Db.email_logs SET recipient_email = $anon, subject = '(erased)', template_data = JSON_OBJECT()
  WHERE user_id = @u OR LOWER(recipient_email) = @e;
UPDATE $Db.bulk_email_recipients SET recipient_email = $anon, recipient_name = NULL WHERE user_id = @u OR LOWER(recipient_email) = @e;
UPDATE $Db.conference_feedback SET name = NULL, email = NULL WHERE user_id = @u OR LOWER(email) = @e;
UPDATE $Db.suggestions SET name = NULL, email = NULL WHERE user_id = @u OR LOWER(email) = @e;
UPDATE $Db.committee_members SET display_name = 'Anonymised member', affiliation = NULL WHERE user_id = @u;
UPDATE $Db.conference_speakers SET full_name = 'Anonymised speaker', designation = NULL, affiliation = NULL, bio = NULL,
  research_topics = NULL, photo_path = NULL WHERE user_id = @u;
UPDATE $Db.certificates SET recipient_name = 'Anonymised recipient' WHERE recipient_user_id = @u;
COMMIT;
"@
        $suspend = ($triggers | ForEach-Object { "DROP TRIGGER $Db.$(("$_" -split "`t")[0]);" }) -join "`n"
        $redact = @"
SET @u := $uid, @e := '$e';
UPDATE $Db.audit_logs SET old_values = IF(old_values IS NULL, NULL, JSON_OBJECT('redacted', TRUE)),
  new_values = IF(new_values IS NULL, NULL, JSON_OBJECT('redacted', TRUE)), ip_address = NULL, user_agent = NULL
  WHERE actor_user_id = @u OR entity_id = @u OR JSON_SEARCH(old_values, 'one', @e) IS NOT NULL OR JSON_SEARCH(new_values, 'one', @e) IS NOT NULL;
"@
        Write-Host '==> erasing'
        Invoke-SqlFile $erase | Out-Null
        Write-Host '==> audit log: suspend triggers, redact, restore'
        try {
            Invoke-SqlFile $suspend | Out-Null
            Invoke-SqlFile $redact | Out-Null
        } finally {
            Invoke-SqlFile ("DELIMITER //`n" + ($recreate -join "`n") + "`nDELIMITER ;`n") | Out-Null
        }
        $now = Sql "SELECT COUNT(*) FROM information_schema.triggers WHERE trigger_schema = '$Db'"
        $back = Sql "SELECT COUNT(*) FROM information_schema.triggers WHERE trigger_schema = '$Db' AND event_object_table = 'audit_logs'"
        if ($now -ne $total -or $back -ne '2') { Write-Host "TRIGGERS NOT RESTORED ($now of $total). Restore them from database-schema/current_schema.sql now." -ForegroundColor Red; exit 1 }
        if ($u) { Sql "INSERT INTO $Db.audit_logs (actor_user_id, action, entity_type, entity_id) VALUES (NULL, 'user.erase', 'users', '$u')" | Out-Null }
        Write-Host "    triggers: $now of $total restored; audit entry 'user.erase' added (no personal values)"
        Write-Host '    after: (the address is now replaced everywhere, so the report counts by account only)'
        if ($u) { Write-Host "    account row anonymised: $(Sql "SELECT IF(anonymized_at IS NOT NULL AND email LIKE '%@anonymized.invalid', 'yes', 'NO') FROM $Db.users WHERE id = '$u'")" }
        Write-Host "    rows still holding the address: $(Sql "SELECT (SELECT COUNT(*) FROM $Db.users WHERE LOWER(email) = '$e') + (SELECT COUNT(*) FROM $Db.submission_authors WHERE LOWER(email) = '$e') + (SELECT COUNT(*) FROM $Db.email_logs WHERE LOWER(recipient_email) = '$e') + (SELECT COUNT(*) FROM $Db.conference_invitations WHERE LOWER(email) = '$e') + (SELECT COUNT(*) FROM $Db.audit_logs WHERE JSON_SEARCH(old_values, 'one', '$e') IS NOT NULL OR JSON_SEARCH(new_values, 'one', '$e') IS NOT NULL)")"
        Write-Host '    Files are not removed here: delete the person''s photo / speaker photo from file storage by hand (paths in the report).'
    }
    'root-remote' {
        Step "RENAME USER 'root'@'127.0.0.1' TO 'root'@'%'"
        if ($Apply) { Sql "RENAME USER 'root'@'127.0.0.1' TO 'root'@'%'" | Out-Null; Show-Status }
    }
}
