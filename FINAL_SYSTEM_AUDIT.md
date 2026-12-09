# Final system audit (2026-12-09)

A targeted audit on top of the earlier ones (CODEBASE_AUDIT, SECURITY_AUDIT, DATABASE_AUDIT, UI_UX_AUDIT). Those
reports were re-read and not repeated. Status: **Fixed** (committed, tested on the test copy) · **Prepared** (ready,
needs your approval to apply) · **Open** (your decision) · **No change** (checked, nothing justified).

| # | Severity | Finding | Status | Evidence |
|---|---|---|---|---|
| A1 | High | The GitHub check "Production image" failed on every push. Its compose step needs `CMS_PORT`, which is required on purpose so the test and live copies never share a port, and the workflow did not set it | Fixed (1560ed9); pushed, GitHub CI 4/4 green (run 48319177249) | GitHub run 48056623424: `required variable CMS_PORT is missing a value` |
| A2 | High | The live auto-start task was killed one second after sign-in on 2026-12-09 (0xC000013A, no PowerShell stop event) and had no retry, so the live CMS stayed down until noticed | Fixed (f7e5b10); task re-registered 2026-12-09, real run result 0; sign-in after reboot/sleep not yet observed | events 400 without 403; task settings |
| A3 | High | Backup retention counted failed, incomplete backup folders among the 14 kept, so each failure pushed a verified backup out early | Fixed (6149314); applies to the live task's next run | dry run on live backups: nothing removed |
| A4 | Medium | PHP CPU limited throughput at 250 users: p95 234–385 ms. Every request built the whole route table, and Laravel's config and events were not cached | Fixed (5cb1996, f6e4723); released to live 2026-12-09 | FINAL_PERFORMANCE_REPORT.md |
| A5 | Medium | The runtime image carried the compiler and kernel headers, the source of 190 of the 191 fixable HIGH/CRITICAL findings whenever the image layer was older than Debian's fixes | Fixed (f6e4723) | Trivy 191 → 0 |
| A6 | Medium | The notification bell's accessible name did not contain its visible count (WCAG 2.5.3) on every signed-in page | Fixed (98c5cf5); live | axe 25 → 18 |
| A7 | Medium | The Node reference `server/` now has 8 npm advisories (2 high). It runs on the old Render service from `main` | Open; analysed in LEGACY_NODE_VULNERABILITIES.md: all from exceljs, not reachable (write-only use); recommended: switch the old services off once PHP is public | npm audit |
| A8 | Medium | Today's live backup failed because Docker was not running (a consequence of A2) | Three verified live backups taken by hand today (19:42, 19:45, 19:58); next scheduled run 2026-12-10 13:00 | LAST-RESULT.txt |
| A15 | Medium | The backup file check, when started from a UTF-8 console, received a BOM, so `set -e` was lost and a damaged archive could pass when storage is empty | Fixed (5c3131f): script mounted as a file; damaged archive → exit 2 | reproduced and verified |
| A16 | Low | The sign-up role cards' accessible name left out their visible hint (6 axe findings) | Fixed (c4e0725); live | axe 18 → 12 |
| A9 | Low | Running the two email test suites back to back failed with 429s (a shared sign-in allowance in the tests) | Fixed (546ee22) | 6/6, 111/111, 6/6 |
| A10 | Low | The responsive tests did not cover 360 px or 1920 px | Fixed (e51d75a) | 54/54 |
| A11 | Low | No lifecycle test took one conference through every stage; revisions and payments had no browser coverage | Fixed (b4c7f5b) | 75/75 |
| A12 | Low | The test copy and the live copy use the same image tag `conference-cms:local`, so any rebuild through the normal scripts is picked up by the next live restart | Open (process) | candidates are tagged `:candidate` and run through an override |
| A13 | Optional | Two `SET` statements per new database connection could be one | No change | identical on MySQL 8; MariaDB not verified |
| A14 | Optional | No Prometheus alert rules; no panels for queue depth, backups or disk | Open (recommendations below) | prometheus.yml has no rule_files |
| — | — | Nginx, Redis caching, MySQL configuration, FPM workers, frontend bundle, client error handling | No change | reviewed and measured; see the progress file |

Owner decisions carried over: F5 binlog/PITR, F6 live monitoring account, F8 `root@'%'`, P1 log retention and
erasure, role-chip contrast, the unsaved-changes warning outside the convenor area, Render/Aiven credential
comparison, and an external backup disk.

## Alert recommendations (A14), for when monitoring runs permanently

| Alert | Expression (Prometheus) | For |
|---|---|---|
| Site down | `sum(up{job="php"}) < 1` | 2 m |
| Database down | `mysql_up == 0` | 1 m |
| Errors | 5xx share > 2 % (`sum(rate(cms_http_response_count_total{status=~"5.."}[5m])) / sum(rate(cms_http_response_count_total[5m]))`) | 5 m |
| Slow | p95 > 1 s (`histogram_quantile(0.95, sum by (le) (rate(cms_http_response_time_seconds_hist_bucket[5m])))`) | 10 m |
| PHP saturated | `sum(phpfpm_listen_queue) > 0` | 5 m |
| DB connections | `mysql_global_status_threads_connected / mysql_global_variables_max_connections > 0.8` | 5 m |

Backup success, the email queue and the worker heartbeat are reported by `status-live.bat` and
`scripts\scalable.ps1 -Live queue`, not by Prometheus. Exposing them as metrics would need a new endpoint, which was
not added without a measured need.
