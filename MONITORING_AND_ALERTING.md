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

## 7. Review 2026-12-19: why it is stopped, a lighter option, production, pinned images

### Why Prometheus, Grafana and the exporters are stopped on the operational copy

They are **not failing**. On the operational copy monitoring is on demand by design (the header above): "Open Grafana"
starts it, and "Restart CMS" (`restart-live.bat` = `scalable.ps1 -Live restart`) stops the `monitoring` profile and
starts the CMS without it. The containers show exactly that: all seven started at 2026-12-06 13:42:04 UTC and stopped
14 s later, cleanly (exit 0, or 143/137 for terminate/kill after the grace period; not OOM-killed). Monitoring has not
been started since, because the computer usually has 1–2.5 GB of free memory, and the full profile is about 1 GB.
Consequence: the 15 alert rules are not evaluated on the operational copy. `/api/health`, the backup check
(`status-live.bat`) and the e-mail queue status (section 3) still cover the essentials. **Starting it on live needs the
owner's decision** (memory). Nothing was started on 2026-12-19.

### Resource-efficient option: profile `alerts` (prepared 2026-12-19)

`deploy/scalable/compose.yaml` now has two monitoring profiles:

| Profile | Services | Memory limits (sum) | What you get |
|---|---|---|---|
| `monitoring` (unchanged) | log-exporter 64, redis-exporter 48, mysql-exporter 48, docker-api 48, container-stats 64, Prometheus 256, Grafana 320 MB | 848 MB | dashboards + every alert rule |
| `alerts` (new) | the same collectors + Prometheus, **no Grafana** | 528 MB | every alert rule evaluated (`cms.sh monitor status` lists the firing ones) |

Every collector stays in `alerts`, because each one feeds at least one rule: web (ServerErrors, SlowResponses,
LiveFeatureServerErrors), php (AppCopiesDown/Missing, PhpQueueing), mysql, redis, containers (ContainerMemoryHigh).
Only the viewer (Grafana) is dropped. The figures are **limits, not measurements**. Actual use is measured the first
time the profile runs (FINAL_CONFERENCE_FEATURES_TEST_PLAN.md, step 18b). The Windows script still offers only the
full profile (`-Monitoring`). `scalable.ps1` was not changed, because the operational start and the automatic start
at sign-in depend on it.

### Enabling monitoring on the public server (prepared, not yet run on Linux)

```bash
deploy/production/cms.sh secrets            # also fills GRAFANA_PASSWORD now (an empty one left Grafana's default)
deploy/production/cms.sh monitor-accounts   # restricted exporter / Grafana accounts (required)
deploy/production/cms.sh monitor alerts     # collectors + Prometheus (or: monitor full = + Grafana)
deploy/production/cms.sh monitor status     # alerts firing or pending now
deploy/production/cms.sh monitor off        # removes the monitoring containers; history volume kept
```

`cms.sh monitor` keeps the order that the gateway needs. It starts the log exporter **before** writing `METRICS_LOG` to
production.env, and clears `METRICS_LOG` **before** removing the exporter. nginx looks the exporter up when it starts,
so a wrong order stops the gateway (this happened on the test copy on 2026-12-11). Before this change nothing on the
server set `METRICS_LOG` at all: with the monitoring profile started by hand, the four web alerts would never have
fired. `off` removes the containers rather than stopping them, so `cms.sh health` does not report stopped ones.
Grafana listens on the server's 127.0.0.1 only. Open it through an SSH tunnel (`ssh -L 3001:127.0.0.1:3001 <server>`),
never through a public port. No notification channel is configured (section 2). The primary alerting on the server
stays the external uptime check and the backup heartbeat (PUBLIC_DEPLOYMENT_PLAN.md section 11).

### Pinned images (2026-12-19)

The eight images that used `:latest` are pinned to the exact builds already on this computer, the ones tested here.
Each tag was checked against the registry (same digest), except where noted:

| Service | Pinned reference | Version check |
|---|---|---|
| mail-catcher (test copy only) | `axllent/mailpit:v1.34.1@sha256:1c0beb8d…` | tag = digest |
| log-exporter | `…/prometheus-nginxlog-exporter/exporter:v1.9.2@sha256:62987d85…` | tag = digest (build of 2021-11-26; upstream inactive) |
| redis-exporter | `oliver006/redis_exporter:v1.99.0@sha256:2c0cdc24…` | tag = digest |
| mysql-exporter | `prom/mysqld-exporter:v0.21.0@sha256:afad0c59…` | tag = digest |
| docker-api | `tecnativa/docker-socket-proxy@sha256:be1ac64f…` | **no version tag** for this build (master, 2026-11-17, HAProxy 3.4.7): digest only |
| prometheus | `prom/prometheus:v3.16.0@sha256:e0498764…` | tag = digest |
| grafana | `grafana/grafana:13.3.2@sha256:81556409…` | tag = digest |
| storage | `versity/versitygw:v1.11.0@sha256:8319a530…` | tag = digest; **pinned in compose.production.yaml only** (see below) |
| CI image scan | `aquasec/trivy:0.77.0@sha256:6c905f47…` (`.github/workflows/ci.yml`) | tag = digest |

The full digests are in the compose files. On 2026-12-19 the registry's `:latest` had already moved for
docker-socket-proxy, versitygw and mailpit: an unpinned rebuild would have run untested code.

**Live containers are unchanged.** The operational copy reads `deploy/scalable/compose.yaml` from the working tree, and
a changed image reference makes `docker compose up` recreate that container. So `storage` (the only pinned service the
operational copy runs) keeps `versity/versitygw:latest` in compose.yaml. Its pin lives in
`deploy/production/compose.production.yaml`, which only the server reads. Verified with `docker compose config`: the
operational service set still resolves to the images it runs now. **At the approved release**, replace storage's
`image:` in compose.yaml with the pinned reference in the comment above it. The next `-Live start` then recreates the
storage container from byte-identical image content (data volume kept; a few seconds without file access). The
monitoring services are not running on live; their next start (owner's decision) recreates them from the pinned,
identical images.

Not pinned on this computer (floating within a major/minor line): `mysql:8.0`, `redis:7-alpine`, and the Dockerfile
bases. **Update 2026-12-26:** on the public server MySQL (8.0.46), Redis (7.4.12) and Caddy (2.11.9) are pinned by
digest in `deploy/production/compose.production.yaml`, so a new server runs exactly the tested builds; security
patches come in by moving those pins at a release (check for new patch versions, test, then change the digest), not by
an untested pull. Dockerfile bases `node:22-alpine`, `nginxinc/nginx-unprivileged:1.31-alpine`,
`php:8.3-fpm-bookworm`. Record their digests at each release (FINAL_CONFERENCE_FEATURES_TEST_PLAN.md step 7).

## 8. Final hosting preparation (2026-12-26)

New since §7:
- **Scheduler heartbeat:** the scheduler writes `platform_settings.scheduler_status` every minute
  (`App\Jobs\SchedulerHeartbeat`; closes the "Scheduler: no metric" gap of §1/§3).
- **`cms.sh health`** (cron every 5 minutes on the server; failures ping `HEALTHCHECK_URL/fail`) now also reports:
  scheduler heartbeat older than 3 minutes; e-mail worker heartbeat older than 5 minutes while sending is enabled;
  any container that restarted since the previous check (container restart alert); plus, as before, a container not
  running or unhealthy and `/api/health` not answering.

Complete set for the public server (all free; accounts are yours to create):

| What | How | Threshold (basis) |
|---|---|---|
| Site down from outside (also if the whole server stops) | UptimeRobot or Better Stack: HTTPS check of `https://SITE/api/health`, keyword `"ok":true`, every 1–5 min, alert by e-mail and the phone app | 2 consecutive failures (one missed request at night is not an outage) |
| HTTPS certificate expiry | the same service's SSL monitoring | 14 days before expiry (Caddy renews at ~30 days, so an alert means renewal is failing) |
| Response time | the same service's response-time graph; Prometheus `SlowResponses` | p95 > 0.5 s for 10 min (measured p95 34–59 ms at 100–250 users: ≈ 10× margin) |
| HTTP error rate | Prometheus `ServerErrors` / `ServerErrorsHigh` | 5xx > 2 % / > 10 % for 5 min with ≥ 0.2 req/s (0 % measured) |
| API health, worker, scheduler, containers, restarts | `cms.sh health` by cron → Healthchecks.io `/fail` | every 5 min |
| Backup ran and succeeded | `cms.sh backup` pings Healthchecks.io only after success | no ping for 26 h |
| Disk space | cron (`cms.sh schedule`) `df /` | above 80 % → Healthchecks.io `/fail` |
| CPU, memory, MySQL, Redis | `cms.sh monitor alerts` (Prometheus, 15 rules; 528 MB) — Grafana only on demand through an SSH tunnel | as §2 (`ContainerMemoryHigh` > 90 % of the limit, `DatabaseConnectionsHigh` > 80 % of 80, …) |
| E-mail queue and failures | `cms.sh email`, the Email log page, Brevo's own alerts | queued (not waiting for the provider) > 50 for 30 min |
| Storage | `/api/health` checks storage on every call | covered by the uptime check |

Prometheus alert notifications still need a channel (Alertmanager or Grafana contact point with your e-mail) — owner's
choice; without it the rules are visible in Prometheus/Grafana and the external checks above do the alerting.
Privacy: metrics and health answers hold counts and timings only — no addresses, names, tokens or message contents;
the nginx log exporter receives the client address, method, a coarse route area, status and timing — never the URL path or query string (where tokens could appear); dashboards are reachable only through SSH.
