# Production readiness: progress (started 2026-12-11 13:38 +05:45)

Continues PRODUCTION_PREPARATION_PROGRESS.md (same day, earlier). Final reports: PRODUCTION_READINESS_REPORT.md
(matrix, approval package, completion report). Every phase: status · findings · changes · tests · results · commits ·
remaining · next action.

## Phase 0: recovered state (13:38)

| Item | Found |
|---|---|
| Branch / commit | `php-backend` at 543572c; **6 local commits ahead** of origin/php-backend (faab8e7 … 543572c), 0 behind; not pushed |
| Uncommitted | only `docs/university-submission/` (untracked, preserved) |
| Live (8080) | 8/8 containers up since the reboot 2026-12-11 09:24 local, 0 restarts, no OOM; image `7602f81ef3a0` = approved release 2 (2026-12-09 19:59); rollback images `:previous` ca578371102b and `:pre-final-20261209` 5b0320215eed kept; `/api/health` ok (DB 1 ms, storage s3); queue 1 (held invitation #51), 0 failed |
| Test copy (8090) | stopped by me to free memory (1.3 GB free); data kept (UAT conference + baseline backup 20261211-112812) |
| Resources | 1.4 GB RAM free with the test copy stopped (other programs use the rest); 50 GB disk free on C: |

Classification of earlier open items:

| Item | Class | Evidence |
|---|---|---|
| Scheduled backup after the retention fix | **Completed and verified** | task run 2026-12-11 13:00:01, result 0; LAST-RESULT `OK …\20261211-130005` (restore check identical). 2026-12-10: **no run** (computer off 03:47 → 09:34 next day); the catch-up 09:44 was killed (0xC000013A) |
| Backup task hidden-launcher fix (faab8e7) | Implemented, verified by hand; **pending approval** (re-register) | manual launcher run 10:40 OK |
| Auto-start after reboot | **Completed and verified** | reboot 2026-12-11 09:34, task result 0, log "attempt ended, exit code 0" |
| Unsaved changes (Super Admin, profile, password) + chip `#806229` | Implemented and tested (23/23 specs); **pending release approval** | cfb8ab8 |
| WebKit 768 px flake | **Completed and verified** (test-tool defect) | 54/54 WebKit and Chromium, --retries=0 (37d43a3) |
| Binlog/PITR, monitoring account, root@'%' | Implemented as scripts, tested on test copy 12-09; **pending approval** | 89e56da |
| Retention / erasure procedure | Prepared (report-only + erase-person tested); **decisions pending** | RETENTION_AND_ERASURE.md |
| UAT environment + guide | Completed (environment); real UAT **pending people** | uat-setup.mjs, UAT_GUIDE.md |
| Deployment plan + production files | Prepared, rehearsed locally; **pending infrastructure** | PUBLIC_DEPLOYMENT_PLAN.md §14 |
| Push of 6 commits, GitHub settings, default branch | **Pending approval** | |
| Email #53 / Render-Aiven comparison / recovery bundles | Owner's (REMAINING_TASKS §5) | |
| 500-user load test | No longer necessary (owner excluded) | |
| Erasure tool on Linux | Open (development) | |

Live log scan (48 h, read-only): app 0 errors; worker 2 errors at 03:54:38 (boot: started before MySQL was ready,
because Docker's restart policy ignores `depends_on` after a reboot) — recovered by itself, heartbeat 16 s, 0 stuck;
gateway one "app could not be resolved" at boot (same race); MySQL only start-up warnings (self-signed CA,
deprecated `--skip-host-cache`, pid-file location); gateway 2030×200, 18×304, 2×404, 1×401, 1×403 (the last two are
the release probes of 12-09). No OOM, no restarts.

**Next exact action:** Phase 3/4 inspection (accessibility, unsaved-changes coverage of every form).

## Phase 3: accessibility (14:00)

Status: **verified, no further change needed.** Chip `#806229` on `#f5ecdb` = 4.84:1 (computed today; AA 4.5:1),
used only by the header role chip (cfb8ab8, committed, **not released** to live — live still shows 4.28:1). Previous
axe run: the chip was the only remaining finding. Checked in code: alerts `role="alert"`, toasts and spinners
`role="status"`, global `prefers-reduced-motion` rule, dialogs trap focus and return it, close buttons 40 px.
Not done: manual screen-reader pass (NVDA/VoiceOver); full WCAG 2.2 AA not claimed.

## Phase 4: unsaved changes (14:30)

Coverage found: page forms in convenor/manager portal (settings, dates, tracks, templates, programme, people …), the
shared portal (submissions, revisions, reviews, registration), Super Admin, profile, password — all one DirtyGuard.
**Gap fixed:** dialog/side-panel forms (payments, registration reject reason, suggestion note, session panel rows)
lost their text on Escape / backdrop / ×. Modal and Drawer now ask through the same guard only when a field inside
really changed; explicit Cancel closes at once; the anonymise typed confirmation is excluded. Commit **9d84301**.
Tests: vitest 155/155; lab Chromium: unsavedChanges 4/4 (incl. new dialog test), suggestions, adminPortal,
convenorPortal all passed. Verified behaviours: refresh/close/typed address (browser prompt), internal navigation,
section switch, Back link, dialog dismissal, no prompt without change, none after save (API_SAVED_EVENT), failed save
keeps the mark. Not covered (deliberately): public sign-up/login forms (short, no guard provider), browser
back/forward inside the SPA uses the same in-app guard only where the page routes through it (sidebar/tabs); a raw
history Back on a dirty page is not intercepted (React Router data-router blocker not used).

## Phase 6: point-in-time recovery (14:50)

Live: binlog **off**, format ROW, `sync_binlog=1`, `innodb_flush_log_at_trx_commit=1`. Write volume (live, 4.1 h
uptime): 1.5 MB redo, 488 row updates, DB 4.6 MB → 14-day binary log estimated < 50 MB now, < 1 GB at 20× conference
peak; 50 GB disk free. **Retention 14 days** (= backup retention; covers any accident found within two weeks).
New `scripts/test-lab/pitr-drill.sh` on the test copy (binlog already on there since 12-09): 100 rows → backup
(264 KB, 1.3 s, position recorded) → 50 inserts + 20 updates → accident (UPDATE all to archived + DELETE all) →
restore into a network-less MySQL + replay: **to the exact position** (found by decoding the log) and **to a time**:
both 150 rows / 20 resolved / 0 archived; tables/triggers/FKs/indexes 71/14/148/292 equal; audit log still refuses
changes. Restore 4.5–5.2 s, replay 0.4–0.5 s; binary log 55 KiB for ~470 row changes. **PASS.**
Live activation = `db-hardening.ps1 -Live binlog-on -Apply` (approval; MySQL restart ~5–20 s).

## Phase 7: database accounts (15:00)

Live accounts (read-only check): `root@'%'`, `root@localhost`, `cms_local_app@'%'` (SELECT, INSERT all; UPDATE,
DELETE on 70/71 tables, none on audit_logs), `cms_local_owner@localhost` (locked; trigger definer). The application,
worker and scheduler use `cms_local_app` (never root). Backups/restores use root over the socket. Test copy already
runs the hardened set (root@127.0.0.1 + root@localhost, monitor account).
**New finding:** the code deletes rows from only 21 tables, yet the app account may DELETE on 70 — payments,
registrations, certificates, decisions, reviews, users could be destroyed by a bug or a stolen app password.
New `db-hardening.ps1 delete-narrow / delete-restore` (dry run default). Test copy: applied → DELETE on 21 tables,
UPDATE on 70; app account refused DELETE on payments, registrations, certificates, audit_logs; allowed on
suggestions, conference_sessions; **lifecycle 75/75**; full browser suite against it: running.

## Phase 8: monitoring account (15:20)

Exporter default collectors need only `PROCESS, REPLICATION CLIENT` (prepared `monitor-account`, tested 12-09;
already present on the test copy). **Finding:** "Open Grafana" starts monitoring for the **live** copy on demand, and
then the exporter and the Grafana email panels use the application account (reads all data). Proposal: approve
`monitor-account` for live + a column-limited Grafana account (MONITORING_AND_ALERTING.md §4).

## Phase 9–10: retention and privacy (15:40)

DATA_PRIVACY_AND_RETENTION.md: inventory of 71 tables by category, per-category retention with approval owner, request
procedures (identity check, access/export, correction, deletion, erasure, backups, register), audit integrity, items
needing legal confirmation. Facts checked: bcrypt password hashes, SHA-256 token hashes; sessions/tokens already purged
daily; no temp/failed-upload tables; `payment_webhook_events` not written by PHP code; financial/review records are
changed by status only (code never deletes them) → delete-narrow proposal.

## Phase 11: email (15:50)

Webhook: bearer secret, constant-time compare, disabled (404) without a secret, query token off by default; idempotent
(status only moves sent→delivered, sent/delivered→bounced; unknown ids ignored; replays change nothing). No signature
from Brevo exists, so the bearer secret is the only authentication. Links: every emailed link = `APP_URL` + path;
production refuses non-https; frontend uses relative URLs; 30 stored templates contain no fixed URL (read-only check).
Worker: claims with `FOR UPDATE SKIP LOCKED`, daily cap shared, retry in the Email log. Live: brevo, open recipients,
worker heartbeat ok, 1 held (#51), 0 failed; nothing sent, held invitation untouched.

## Phase 12–13: backups and auto-start (16:00)

Backups: 12-10 no run (computer off); 12-11 09:44 catch-up killed; 12-11 10:40 manual (launcher) OK; **12-11 13:00
scheduled OK**. Incomplete folders ignored by retention (6149314, verified 12-09). Folder ACL: owner/SYSTEM/admins
only (12-06). Off-site: none yet (plan: BitLocker external disk with `-CopyTo`, or restic to cloud — approval).
Auto-start: verified after real reboot 12-11 09:34 (health-checked success, 3 retries, 2 min, 15 min limit, one
instance; idempotent when already running). XamppMonitor: Disabled.

## Phase 14: monitoring and alerting (16:10)

`deploy/scalable/monitoring/alert-rules.yml` (14 rules) wired into prometheus.yml/compose; `promtool check rules` and
`check config`: SUCCESS. MONITORING_AND_ALERTING.md: coverage, gaps (deadlocks, storage, scheduler, backups, disk),
thresholds from measurements, outside-Prometheus checks, least-privilege accounts. Not seen firing (needs running stack).

## Phase 15–17: UAT package (16:30)

Account `uat-admin@example.com` (platform administrator without super rights) + scenario A-5 added; uat-setup.mjs
creates missing platform accounts on re-runs. `scripts/uat-tracker.py` → **UAT_TRACKER.xlsx** (Read me, Summary
formulas, 50 scenarios with objective/preconditions/start page/actions/expected + empty yellow result columns, Bugs
with severity/status lists, Feature requests, Feedback) and **UAT_ROLE_INSTRUCTIONS.md** (per role, hand-over order).
No results filled in. Formulas not recalculated by LibreOffice (not installed); Excel recalculates on open.

## Phase 20 / 32: dependencies (16:40)

Legacy `main` (fc03d12): server 8 (2 high: exceljs→unzipper Zip Slip, archiver chain; fix only via exceljs major
change) — and **new: frontend react-router 7.0–7.18.4 high** (DoS via route-manifest expansion; the Vercel site is a
static SPA without that server endpoint, so likely not reachable, unverified). Current php-backend frontend: **0**.
PHP: `composer audit` found **13 advisories (4 packages, low/medium, reported 11/24–12/09)** → patch update
(laravel 12.75→12.77, carbon 3.15.2, commonmark 2.10.12, guzzle 7.18, symfony 7.4.26): audit 0, PHPUnit 93/93,
route inventory 368/368, php -l clean. CI would fail on the pushed lock file until this is pushed.

## Phases 18–37 (17:00)

- 18 Team: TEAM_SETUP.md already covers clone/branch/install/no `.env`/lab/test copy/tests; onboarding checklist added.
  Fresh-clone install **not re-run** (memory).
- 19 GitHub: public; 2 branches; 0 open PRs; no branch protection/rulesets; Dependabot alerts off; signed-in account
  has push, not admin. `tick.yml` identical on both branches (calls the old Render API via secrets; green). Vercel and
  Render follow their own dashboard branch settings; php-backend's vercel.json disables its builds, render.yaml
  autoDeploy false. Default-branch switch: low risk, dashboards unverified → owner.
- 21–29: PUBLIC_DEPLOYMENT_PLAN.md §17–22 (tiers, providers, secrets, release/rollback, CI/CD, capacity).
- 30: INCIDENT_RESPONSE.md. 33: university docs updated (E39–E42, limitations, story addendum, missing info);
  `_tools/copy_evidence.py` gained selective copying (older evidence never overwritten). 35–37: PRODUCTION_READINESS_REPORT.md.
- Evidence copies of today's runs: project `logs/2026-12-11-*` (ignored by Git) → university E39–E42.
- Memory: 1.2–1.4 GB free all afternoon (WSL holds ~2.4 GB); test copy restart refused by its guard.

## Next exact action

1. When ≥ 2 GB free: restore the UAT test copy and run the contract suite (PRODUCTION_READINESS_REPORT.md part E).
2. Owner approvals: PRODUCTION_READINESS_REPORT.md part B (start with 1.1 backup task, 1.3 push, 1.2 release).

## Approved actions (2026-12-11 evening, owner's approval of the readiness package)

### Resources (18:15)
2.7 GB RAM free, 50 GB disk. No leftover test processes (lab ports 3399/4100/4200/4201/4300/5273/1027 closed; rehearsal
containers removed; the two `mysqld` are the Windows MySQL80 service and XAMPP's — untouched). Stopped old containers
(`db-scale-c`, `welcome-to-docker`) use no memory; left as they are.

### Backup task re-registered (18:19) — verified
`install-live-backup-task.ps1 -At 13:00` (no admin rights needed). Now: `wscript.exe //B //NoLogo launch-hidden.vbs
live-backup-task.ps1`, working dir = project, daily 13:00, StartWhenAvailable (missed runs caught up), 2 restarts 15 min
apart, 45 min limit, IgnoreNew, battery allowed, Limited/Interactive; next run 2026-12-12 13:00. Started once through
Task Scheduler: result 0x0 in 53 s; backup `20261211-182032` OK (restored in a separate MySQL: identical; files
identical); log has the start and "backup ended, exit code 0" lines. Retention (newest 14 complete, KEEP.txt never,
incomplete folders ignored) is unchanged code (6149314, verified 12-09). Failure path: the wrapper returns 1 unless this
run wrote "OK" (code review; the FAILED record itself was seen on 12-09 when Docker was down).

### UAT_TRACKER.xlsx formulas (18:25) — verified in Excel 16 (scratch copy; original untouched)
Empty: 50 / 0 / 0 / 0 / 50 not run / blank average / 0 bugs / 0 / 0 / 0 / "Not yet". Sample values: 3 pass, 1 fail,
1 blocked → 45 not run; usability 4 and 2 → 3.0; bugs Critical-Open + High-Verified → 2 reported, 1 open Critical,
0 open High; 1 feature request; feedback average 4.5, empty row blank. 0 formula errors.

### Contract suite after the dependency update (19:00) — 87/88, as before
Lab synced, 88 scenario files: 87 PASS; `71-submission-files` 20/22 — the known reference difference: of two
simultaneous uploads the **Node** reference answers 500 (deadlock) and PHP 201 to both; #14 (version number) follows from
it. Same result as 12-06/12-09: no new difference. Evidence: logs/2026-12-11-contract-88.txt, -contract-71-detail.txt.

### Disk (19:05, PowerShell)
C: 49.7 GB free of 374.9 GB; live MySQL data 212 MB (inside Docker's WSL disk, 929 GB nominal, backed by C:).

### No silent monitoring fallback on live (19:05)
`scalable.ps1 -Live start -Monitoring` now starts the CMS but **not** monitoring when DB_MONITOR_USER/DB_GRAFANA_USER
are missing (warning); `open-grafana.ps1` refuses with the exact command. Test copy keeps the old fallback.

### UAT environment restored (19:12) — verified
Test copy started; UAT baseline 20261211-112812 restored (23 s); `uat-setup.mjs` added uat-admin; **12/12 accounts sign
in with their roles**; uat-admin: conferences 200, users 200, add administrator **403** (scenario A-5 as written);
email: EMAIL_MODE=smtp to `mail-catcher`, allow-list @example.com/.test/test.local, DB conference_cms_scale. New
baseline **20261211-191320** (KEEP.txt).

### Restricted monitoring accounts (19:15) — verified on the test copy
`monitor-account -Apply` created `cms_scale_grafana` (column SELECT on email_logs: status, error_message, attempts,
queued_at, sent_at; platform_settings: setting_key, setting_value, updated_at; 3 connections). As that account: all 6
dashboard SQL queries run; recipient_email, subject, users → denied (1143/1142); UPDATE → denied. Exporter account
`cms_scale_monitor`: SHOW GLOBAL STATUS ok; database access denied (1044). Monitoring started: Grafana's data source
user = cms_scale_grafana, health "Database Connection OK"; Prometheus targets containers/mysql/php×2/redis/web all up;
mysql_up 1, redis_up 1, php copies 2. **Alert rules: 14 loaded, health ok, inactive**; induced fault (test copy Redis
stopped 100 s) → **RedisDown firing**; after restart all inactive.

### Release attempt — BLOCKED (19:20–19:37)
Pre-release full lab browser run (new frontend + patched PHP libraries together) was **stopped by the system for
critically low memory** after 10 spec files; 6 of those had failed with "element not found within 5 s" while pages were
still loading (no PHP errors in the API log). Two-spec diagnostic rerun: the lab itself broke (site guard found no
seed; PHP dev server refusing connections) — no result about the code. Release **not done** (owner's rule: stop when
verification cannot be completed). Evidence that does exist: lab 23/23 with the new frontend (pre-update PHP);
contract 87/88 + PHPUnit 93 + routes 368 with the patched PHP. Missing: one full browser run of both together.

### Database maintenance window — DONE (19:38–19:43); details in DATABASE_MAINTENANCE_GUIDE.md
binlog ON 14 days · root@'%' gone (remote root refused) · app DELETE on 21 tables · monitor + grafana accounts ·
counts and structure unchanged · worker, scheduler, health, protections ok · backup with binlog position OK.

### Release — still BLOCKED (19:50–20:00); push and CI done
- Pushed `7bd3aa3..36bfab5` (15 commits, fast-forward, main untouched) after the final scan (no real addresses, public
  IPs, keys, env values, backups, logs or university files). **GitHub Actions run 48797441101: 4/4 success** (PHP incl.
  `composer audit`; frontend lint/types/unit/build; Node reference; production image build+start+Trivy).
- Batched lab run (2.5 GB free): adminPortal, agenda, analytics PASS; abstractBook, audience, badges FAIL; abstractBook
  alone FAIL again. Trace: every API call 0.5–5 s, queued on the single-threaded, opcache-less lab PHP server; the
  page's data request was still queued at the 5 s assertion; no PHP error. All specs ran ≈ 2× slower than in the
  morning. Likely environment (memory pressure), **not proven** → release not performed.
- Exact next step when ≥ 4 GB are free (close VS Code/Chrome): build the candidate image and run the browser suite on
  the Docker test copy with it (`LAB_COMPOSE_EXTRA`, multi-worker FPM + opcache like live); if 23/23 (or 22/23 plus a
  confirmed explanation), release with `scalable.ps1 -Live update`.
