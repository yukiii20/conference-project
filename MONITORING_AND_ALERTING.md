# Monitoring and alerting (2026-12-11)

What is watched today, what is missing, and the alerts prepared. Monitoring is the optional `monitoring` profile of
the Docker stack. Test copy: `scripts\scalable.ps1 start -Monitoring`. Live copy: **on demand** through the desktop
shortcut "Open Grafana" (`scripts\open-grafana.ps1` starts `-Live start -Monitoring`, ~1 GB memory; "Restart CMS"
stops it again); it is not running now. Prometheus and Grafana listen only on the private Docker network / loopback
(Grafana http://localhost:3000); nothing here is published.

## 1. Coverage

| Area | Watched by | State |
|---|---|---|
| Availability of each PHP copy | Prometheus `up{job="php"}` (FPM status through the gateway) | ✓ panel + alert |
| Request rate, errors by status, p50/p95/p99 latency | nginx access log → `cms_http_*` (log exporter) | ✓ panels + alerts |
| PHP-FPM saturation | `phpfpm_active_processes`, `phpfpm_listen_queue` | ✓ panel + alert |
| CPU and memory per container | `container-stats` (Docker API through a read-only socket proxy) | ✓ panels + alert (memory vs limit) |
| MySQL availability, connections, queries, slow queries, buffer pool, row-lock waits, temp tables | mysqld-exporter | ✓ panels + alerts |
| MySQL deadlocks | not exported (needs the `innodb_metrics` collector) | gap (shown by `SHOW ENGINE INNODB STATUS`; 0 measured in the race test) |
| Redis | redis-exporter | ✓ panels + alert |
| Object storage (versitygw) | only indirectly: `/api/health` reports `storage` | gap (health check covers it) |
| Email queue, sent today vs limit, queued→accepted time, worker heartbeat | Grafana reads `email_logs` / `platform_settings` directly (MySQL data source) | ✓ panels; no alert (see §3) |
| Scheduler | no metric (it logs each job run) | gap → §3 |
| Backups | `LAST-RESULT.txt` (`status-live.bat`) | not in Prometheus → §3 |
| Disk space | not in Prometheus | gap → §3 |
| Whole-site availability from outside | none locally | for the server: external uptime check |

## 2. Alert rules prepared (`deploy/scalable/monitoring/alert-rules.yml`, 14 rules, `promtool` SUCCESS)

| Alert | Condition | Severity | Basis |
|---|---|---|---|
| AppCopiesDown / AppCopyMissing | no copy answers 1 min / fewer than 2 for 5 min | critical / warning | 2 copies by design |
| ServerErrors / ServerErrorsHigh | 5xx > 2 % / > 10 % for 5 min, only with ≥ 0.2 req/s | warning / critical | 0 % errors measured up to 250 users |
| SlowResponses / SlowResponsesHigh | p95 > 0.5 s for 10 min / > 2 s for 5 min | warning / critical | p95 34–59 ms measured (≈ 10× margin) |
| PhpQueueing | requests waiting for a PHP process for 5 min | warning | saturation point at ~250 users with the old image |
| ContainerMemoryHigh | working set > 90 % of the limit for 10 min | warning | idle PHP ≈ 40 of 640 MiB |
| DatabaseDown, RedisDown | not answering 1 min | critical | |
| DatabaseConnectionsHigh | > 80 % of max_connections (80) for 10 min | warning | |
| DatabaseSlowQueries | > 6 slow queries/min for 15 min | warning | slow log threshold 0.5 s |
| DatabaseLockWaits | > 1 row-lock wait/s for 10 min | warning | |
| MonitoringTargetDown | an exporter unreadable 5 min | warning | |

`for:` durations and the minimum-traffic condition keep noise low (one failed request at night does not alert).
The rules are evaluated and visible in Prometheus (Alerts) and Grafana; **no notification channel is configured**
(Alertmanager or Grafana contact points would need an email/Telegram/etc. account: owner's choice, later).

## 3. Watched outside Prometheus (simpler and sufficient)

| Check | This computer | Public server (PUBLIC_DEPLOYMENT_PLAN.md §11) |
|---|---|---|
| Backup failed / missing | `status-live.bat` "Last backup …"; task retries (after re-registration) | Healthchecks.io heartbeat pinged by `cms.sh backup` only on success (alert after 26 h) |
| Worker stopped, queue growing | `email-live.bat` / `scalable.ps1 -Live queue` (heartbeat age, stuck, failed); Grafana panels | same command over SSH; optional Grafana alert: heartbeat > 300 s, queued (not provider-waiting) > 50 for 30 min |
| Scheduler stopped | `logs-live.bat` (scheduler lines every minute) | cron-style heartbeat: proposal — scheduler job that pings a Healthchecks URL hourly (not implemented) |
| Disk | Windows | cron `df` > 80 % → Healthchecks `/fail` |
| Site down | — | UptimeRobot / Better Stack on `https://<domain>/api/health` |

## 4. Least-privilege accounts for monitoring (active on live since 2026-12-11)

- **Exporter:** `scripts\db-hardening.ps1 -Live monitor-account -Apply` creates an account with only `PROCESS,
  REPLICATION CLIENT` and at most 3 connections — enough for the default collectors (global status/variables, InnoDB
  information-schema tables); tested on the test copy (SELECT and UPDATE on data refused). Without it the exporter
  falls back to the **application account, which can read all data** — and that is what happens on live today whenever
  "Open Grafana" is used; that is the reason to approve it.
- **Grafana email panels:** today they use the application account. Proposal: a separate read-only account with
  column-level `SELECT (status, error_message, queued_at, sent_at) ON email_logs` and `SELECT ON platform_settings`
  (the worker heartbeat row), so dashboards cannot read names, addresses or message contents. Not implemented;
  do it together with the exporter account.
- Credentials: generated, stored only in `live.env` / the server's env file (mode 600), never in Git or images.

## 5. Verification done today

`promtool check rules` and `check config`: SUCCESS (14 rules). The dashboard (24 panels) and 27 expressions were
verified on the test copy on 2026-12-09 (FINAL_TEST_REPORT.md). The rules were **not** seen firing (that needs a
running stack and induced faults); first check when monitoring is next started: Prometheus → Alerts shows 14 inactive.

## 6. Status 2026-12-11 evening

Live: `cms_local_monitor` (exporter) and `cms_local_grafana` (email panels, column-limited) created in the maintenance
window; `live.env` holds their credentials. Starting monitoring on live without them is refused (no silent fallback to
the application account). Verified on live by SQL (6/6 panel queries, private columns and UPDATE denied; exporter reads
status, no database access) and end to end on the test copy (Grafana data source healthy as the restricted account;
Prometheus targets up; 14 rules ok; RedisDown fired on an induced outage and cleared). Not started on live today
(≈ 1 GB memory); first "Open Grafana" will use the restricted accounts.
