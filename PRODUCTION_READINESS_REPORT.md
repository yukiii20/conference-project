# Production readiness report

## Final decision 2026-12-27 evening

**Release candidate v1.0.0** (code 4a28b30, `final-hosting` = `php-backend` = f9a9261, CI success; images
`final-4a28b30`, Trivy 0; release archives and checksums prepared; local tag `v1.0.0`, not pushed).

| Area | Status |
|---|---|
| UAT environment | runs v1.0.0; all services, heartbeats, 12/12 accounts, e-mail isolation, noindex, password-protected tunnel re-verified; UAT data preserved |
| Confirmed defects | none open (D-1 fixed, automated verification; real-phone re-test outstanding) |
| Tester feedback | none returned; lifecycle testing not started |
| Hosting configuration | production compose stack, Caddyfile, `cms.sh`, schema-change checksums verified; procedure and exact commands in FINAL_RELEASE_CHECKLIST.md §4 |
| Costs | ≈ $21/month (Vultr 2 vCPU/4 GB $20 + domain), prices checked on official sources 12-27 except Brevo |
| Operational database | untouched; read-only status 2 of 7 changes, five pending |

**Decision: technically ready, not yet accepted.** The release may go ahead only after (1) the testers' manual
acceptance and your sign-off, and (2) your approvals for each purchase, the move and the launch
(FINAL_RELEASE_CHECKLIST.md §4 steps 1–14).

---

## Update 2026-12-27 — after the acceptance fix round

**Release candidate: commit 4a28b30, images `final-4a28b30`** (app e01c55b1c708, gateway b1b583c54632; Trivy 0).
Checklist and approvals: FINAL_RELEASE_CHECKLIST.md. Results: FINAL_TEST_REPORT.md (top).

| | Status |
|---|---|
| Tester results / feedback | **none returned yet** (blank tracker, no defect reports, no sign-off) |
| Confirmed defects | D-1 (Low) **fixed and verified by automated tests** in 3 engines; real-phone re-test by a tester outstanding. No other open defect |
| Automated verification of the candidate | Vitest 334, PHPUnit 175, browsers 29/29 ×3 engines, D-1 before/after proof, image smoke, audits 0, Trivy 0 |
| Manual verification | by me: screenshots at 320/414 px only. **By testers: none** (94 lifecycle scenarios, 26 physical checks outstanding) |
| Unchanged | architecture, branding, dark mode, business behaviour, API, schema; UAT data; live and its database; no e-mail sent; nothing pushed, bought or deployed |

**Decision:** the candidate is technically ready. Release acceptance (UAT_FINAL_ACCEPTANCE_PACK.md §7) is **not yet met**:
it needs the testers' results, the D-1 re-test on a real phone, and your sign-off. Everything after that needs your
approvals (FINAL_RELEASE_CHECKLIST.md §2 B–E). The matrix below (12-26) still applies; only its candidate changes to
`final-4a28b30`.

---

# Production readiness report — final hosting preparation (2026-12-26)

Branch `final-hosting` (local, not pushed). Candidate images `final-8f295f2` (app 1ee31527f0d0, gateway 36c8d750bce3;
Trivy 0). Results: FINAL_TEST_REPORT.md. Procedure: DEPLOYMENT_GUIDE.md Part 1. Record: FINAL_HOSTING_PROGRESS.md.
Earlier report (2026-12-11) below, kept for the record.

## 1. Decision

**Technically ready for deployment to a public Linux server, pending three things that cannot be done here:**
1. **People:** team UAT of the whole lifecycle and real-device/camera/print checks (none done; required before real
   participants).
2. **Purchases and accounts:** a server, a domain, Brevo sender domain + server key, an off-site backup bucket,
   uptime/heartbeat accounts.
3. **Your approvals** for each step marked APPROVAL in DEPLOYMENT_GUIDE.md (push, live backup, schema changes, grants,
   move window, real e-mail, go-live, indexing).

No critical or high-severity defect is open. Every defect found in this pass is fixed and re-verified (FINAL_TEST_REPORT.md).

## 2. Readiness matrix

| Area | Completed | Verified | Failed | Blocked | Requires my approval | Requires domain/server | Requires manual UAT |
|---|---|---|---|---|---|---|---|
| Frontend & UI/UX (whitespace, uploads, video, images, refresh, mobile, wording, loading, duplicate submits, dark mode) | ✓ | ✓ 3 engines 29/29 | — | — | release | — | ✓ real devices |
| Seven roles + public pages | ✓ | ✓ (e2e every role, contrast audit) | — | — | — | — | ✓ UAT |
| Backend / API contract | ✓ | ✓ PHPUnit 175, contract 82/88 + 6 documented | — | — | — | — | — |
| Architecture (nginx, 2 PHP copies, MySQL, Redis, storage, worker, scheduler, Caddy) | ✓ | ✓ Linux rehearsal | — | — | — | ✓ | — |
| Server sizing & cost | ✓ | estimates from measurements | — | — | ✓ purchase | ✓ | — |
| Domain, DNS, HTTPS, aliases, headers, cookies, CSRF | ✓ | ✓ through Caddy (local certificate) | — | — | ✓ DNS | ✓ Let's Encrypt | — |
| Linux hardening | ✓ guide | — (needs a real VM) | — | — | — | ✓ | — |
| Database (indexes, integrity, accounts, binlog, migrations) | ✓ | ✓ rehearsal on today's live backup | — | — | ✓ 5 changes + grants | — | — |
| Environment configuration and fail-safe start | ✓ | ✓ | — | — | — | — | — |
| E-mail (Brevo) | ✓ guide, recipient policy | ✓ code paths, catcher | — | — | ✓ sender domain, key, real test e-mail | ✓ | — |
| Files and images | ✓ | ✓ (e2e, contract, private/public rules) | — | — | — | — | — |
| Security review | ✓ | ✓ audits 0, Trivy 0, probes (12-09/12-23) | — | — | GitHub settings | — | — |
| Performance | ✓ | ✓ targeted (bundle; earlier load tests) | — | — | — | load test on the server | — |
| Backups & disaster recovery | ✓ | ✓ backup/verify/PITR (locally), server recovery rehearsed in parts | — | — | ✓ bucket | ✓ restic, off-site restore | — |
| Monitoring & alerts | ✓ | ✓ health, heartbeats, restart alert | — | — | ✓ accounts | ✓ external uptime | — |
| CI/CD | ✓ | ✓ actionlint; workflows not run on GitHub yet | — | — | ✓ push | — | — |
| SEO | ✓ (unchanged, S1–S18 12-23) | ✓ noindex while `SEO_INDEXING=false` | — | — | ✓ indexing | ✓ | — |
| Privacy & terms | ✓ drafts | — | — | — | ✓ university review | — | — |
| UAT | prepared (packs, accounts, tracker) | — | — | — | sign-off | — | ✓ |

"Failed" is empty because every failure found was fixed and re-run; nothing is left failing.

## 3. Architecture

```mermaid
flowchart LR
  U[Users: browsers, phones, QR scanners] --> DNS[DNS: A/AAAA for SITE, www alias]
  DNS --> C[Caddy 2.11.9<br/>HTTPS, Let's Encrypt, http to https, www 301]
  C --> G[nginx gateway<br/>static app, load balancing, security headers]
  G --> A1[PHP-FPM copy 1]
  G --> A2[PHP-FPM copy 2]
  subgraph private[private Docker network - no internet, no published ports]
    M[(MySQL 8.0.46<br/>binlog 14 d)]
    R[(Redis 7.4.12<br/>rate limits, short caches)]
    S[(S3 storage versitygw<br/>private files, public images)]
  end
  A1 --> M & R & S
  A2 --> M & R & S
  W[E-mail worker] --> M
  W --> B[Brevo API<br/>SPF/DKIM/DMARC, webhook]
  B -.webhook.-> C
  SC[Scheduler<br/>announcements, reminders, heartbeat] --> M
  BK[cms.sh backup 02:30<br/>dump + files + SHA-256] --> M & S
  BK --> RS[restic AES-256<br/>off-site R2/B2]
  MON[Prometheus alerts optional<br/>cms.sh health every 5 min] --> HC[Healthchecks.io / uptime check]
  EXT[External uptime + certificate expiry] --> C
  GH[GitHub: CI + manual Release images<br/>Trivy gate, saved images] -.cms.sh release.-> A1
```

Only Caddy publishes ports (80/443). Grafana (optional) is reachable only through an SSH tunnel.

## 4. Answers in brief

| | |
|---|---|
| Recommended hosting | Vultr Regular Cloud Compute 2 vCPU / 4 GB / 80 GB, Mumbai or Bangalore, Ubuntu 24.04 (resize to 4/8 before big peaks); Hetzner CX33 (8 GB, ≈ €9) if it can be ordered (HOSTING_COST_COMPARISON.md) |
| Monthly cost | ≈ $21–22 (server ≈ $20 + domain ≈ $1); e-mail, backups, monitoring on free plans; Brevo Starter ≈ $9 only if > 300 e-mails/day |
| Purchases | server, domain; free accounts: Cloudflare R2 (or B2), Brevo sender domain, UptimeRobot/Better Stack, Healthchecks.io |
| Configuration you provide | domain (+ www?), server IPv4, sender address, Brevo server key, Healthchecks URL, R2 bucket + key, restic password (password manager), the release commit you approve |
| Deployment / rollback | DEPLOYMENT_GUIDE.md Part 1 (21 steps, rollback per stage); `cms.sh release` / `cms.sh rollback [TAG]` |
| Remaining operational limits | single server (no automatic failover); ≈ 6–8 s of 502 during a release or rollback (announce a short window); server loss → ≤ 24 h data loss (daily off-site); real devices/Safari/cameras untested; names on certificates/badges limited to supported scripts; Brevo free plan 300/day |

---

# Earlier report (2026-12-11), kept for the record


Final report of the readiness pass. Step-by-step record: PRODUCTION_READINESS_PROGRESS.md (this pass) and
PRODUCTION_PREPARATION_PROGRESS.md (the same morning). **Distinguishes done-and-verified work from preparation.**
Nothing was released to the live copy, bought, deployed, pushed or emailed; no GitHub, Render, Vercel or Aiven
setting was changed; no live database setting or privilege was changed.

## Part A — Readiness matrix

Status values: **Verified** · **Implemented, unverified** · **Ready for approval** · **Pending infrastructure** ·
**Pending real users** · **Blocked** · **Optional**. "Blocks" = blocks *public* deployment.

| Area | Status | Evidence | Remaining work | Who | Approval | Blocks |
|---|---|---|---|---|---|---|
| Application functionality | Verified (synthetic) | lifecycle 75/75 (E31, again today), browser 23/23 lab, contract 88 (12-09) | real-user UAT | testers | — | no |
| Database performance | Verified | DATABASE_BENCHMARK_REPORT.md; indexes live since 12-08 | — | — | — | no |
| Backend performance | Verified (local) | 507 req/s at 250 users, p95 48–59 ms (test copy) | measure on the real server | owner | — | no |
| Frontend performance | Verified | FINAL_PERFORMANCE_REPORT.md | — | — | — | no |
| UI/UX | Verified | FINAL_UI_UX_REPORT.md | UAT feedback | testers | — | no |
| Accessibility | Ready for approval | chip 4.84:1 (cfb8ab8); axe: only that finding left | release; manual screen-reader pass | owner | release | no |
| Unsaved-changes protection | Ready for approval | cfb8ab8, 9d84301; lab specs pass | release; raw browser Back not intercepted | owner | release | no |
| Authentication / sessions | Verified | security probe 38/38 (E30); today: Secure/HttpOnly/SameSite cookie in production mode | — | — | — | no |
| Authorisation, conference isolation | Verified | 75/75 role boundaries, lifecycle checks | — | — | — | no |
| Database security (accounts) | Ready for approval | root-local, monitor account (12-09), **delete-narrow** (today, E42) | apply on live | owner | yes | no (recommended before) |
| Data integrity | Verified | 14 triggers, 148 FKs; restore identical; PITR drill (E41) | — | — | — | no |
| File storage | Verified (local) | backup file-by-file check; private files behind permission checks | durable storage on the server | owner | — | **yes** (server) |
| Email delivery | Verified (local, real Brevo 12-06) | queue 0 failed; worker heartbeat | sender domain, server key, webhook | owner | yes | **yes** |
| Background processing | Verified | worker/scheduler running; boot race recovers by itself | — | — | — | no |
| Cross-browser | Verified (engines) | Firefox (12-09), WebKit 54/54, Chromium 54/54 no retries (E40) | real Safari/phones in UAT | testers | — | no |
| Automated testing | Verified | vitest 155, PHPUnit 93, browser 23 specs, lifecycle 75, routes 368 | contract 88 after the dependency update (pending memory) | me/next session | — | no |
| User acceptance testing | **Pending real users** | package ready (UAT_GUIDE, tracker, 12 accounts) | run it; UAT test copy must be restored first (§E) | testers, owner | distribute | **yes** |
| GitHub collaboration | Implemented, unverified | TEAM_SETUP.md + onboarding checklist; CI green on pushed commits | push; owner's repo settings | owner | yes | no |
| CI/CD | Implemented (CI) / Optional (CD) | 4 CI jobs; CI will fail on the old lock file until pushed | push; release workflow later | owner | yes | no |
| Backup and recovery | Verified (local) / Ready for approval | 13:00 run OK today; launcher fix tested | re-register task; off-site copy | owner | yes | **yes** (off-site) |
| Point-in-time recovery | Ready for approval | drill PASS (E41); 14-day retention justified | `binlog-on` on live | owner | yes | no (on by default on the server) |
| Monitoring | Implemented, unverified alerts | 24 panels verified 12-09; 14 rules pass promtool | notification channel; server uptime checks | owner | — | no |
| Alerting | Pending infrastructure | rules + plan (MONITORING_AND_ALERTING.md) | external uptime + heartbeat on the server | owner | accounts | **yes** |
| Privacy procedures | Ready for approval (draft) | DATA_PRIVACY_AND_RETENTION.md, PRIVACY_NOTICE_DRAFT.md | legal confirmation; erasure tool on Linux | owner, institution | yes | **yes** |
| Network security | Implemented, rehearsed | production overlay: only Caddy published; private networks | firewall on the server | owner | — | **yes** (server) |
| Public hosting | Pending infrastructure | three tiers + providers (PUBLIC_DEPLOYMENT_PLAN.md §17–18) | buy | owner | **purchase** | **yes** |
| HTTPS | Implemented, rehearsed (local cert) | Caddy, HSTS, https-only APP_URL | real domain + Let's Encrypt | owner | yes | **yes** |
| Domain configuration | Pending infrastructure | §4 of the plan | buy or university subdomain | owner | **purchase** | **yes** |
| Production deployment | Implemented, rehearsed | `deploy/production/` rehearsal (plan §14) | on Linux; Let's Encrypt; restic to S3 | owner | yes | **yes** |
| Incident response | Implemented | INCIDENT_RESPONSE.md (18 scenarios, RPO/RTO) | — | — | — | no |
| Dependency security | Ready for approval | composer audit 0 (8657186); npm audit 0 (frontend) | push + release | owner | yes | no |
| Legacy Node site | Ready for decision | 8 server + 2 frontend advisories on `main` | retire after the move | owner | yes | no |

## Part B — Approval package

Group 1 is independent and can be approved now; group 2 is one database maintenance window; group 3 depends on
infrastructure. Every live change below requires a fresh verified backup (`backup-live.bat`; the scripts refuse
without one) and is reversible.

| # | Exact change | Reason / benefit | Security | Performance | Downtime | Data-loss risk | Test evidence | Rollback |
|---|---|---|---|---|---|---|---|---|
| **1.1** | `powershell -ExecutionPolicy Bypass -File scripts\install-live-backup-task.ps1 -At 13:00` | catch-up runs after sign-in were killed (0xC000013A); adds Docker wait + 2 retries | none | none | none | none | manual run through the launcher OK (10:40); 13:00 run OK on the old action | re-run the old installer from Git (`git show 89e56da:scripts/install-live-backup-task.ps1`) |
| **1.2** | Release: `powershell -File scripts\scalable.ps1 -Live update` (frontend: unsaved changes + dialogs + chip `#806229`; backend: patched PHP libraries) | data-loss prevention; AA contrast; 13 advisories closed | positive | none measurable | a few seconds while copies are replaced | none (no schema change) | lab 23/23 specs; vitest 155; PHPUnit 93; routes 368; audit 0 | `scalable.ps1 -Live rollback` |
| **1.3** | Push `php-backend` (13 local commits incl. this report, fast-forward, no force) | CI otherwise fails on the old lock file; teammates and the server need the code | public repo: commits checked for secrets/addresses before push | — | — | none | `git log origin/php-backend..HEAD` | none needed (no force-push ever) |
| **2.1** | `scripts\db-hardening.ps1 -Live binlog-on -Apply` | point-in-time recovery (RPO from 24 h to seconds) | binlogs hold data: same protection as the volume | negligible (ROW, ~55 KiB per 470 row changes) | MySQL restart 5–20 s | none | PITR drill PASS (E41), test copy runs with it since 12-09 | `binlog-off -Apply` |
| **2.2** | `… -Live root-local -Apply` | other containers can no longer log in as MySQL root | positive | none | none | none | test copy since 12-09; self-rollback if the health login fails | `root-remote -Apply` |
| **2.3** | `… -Live delete-narrow -Apply` | payments, registrations, certificates, decisions, reviews, users cannot be deleted by the app account | positive | none | none | none (a code path needing DELETE would fail visibly) | lifecycle 75/75; browser 22/23 (E42) | `delete-restore -Apply` (tested) |
| **2.4** | `… -Live monitor-account -Apply` (+ column-limited Grafana account, to be scripted) | "Open Grafana" currently reads the DB with the app account | positive | none | none | none | test copy (SELECT/UPDATE refused) | `monitor-remove -Apply` |
| **2.5** | Decide retention periods (email log 12 months, audit 24 months redaction) | privacy | positive | none | none | redaction is irreversible (backups keep old values until rotation) | report-only today | restore a backup |
| **3.1** | Buy server (recommended Hetzner CX33 ≈ €9/month) + domain (≈ $10–15/year) or university subdomain | public access | new attack surface: plan §7 | — | — | — | rehearsal (plan §14) | cancel |
| **3.2** | Brevo: verified sender domain, server-only key, webhook; R2/B2 bucket; UptimeRobot + Healthchecks.io | delivery, off-site backups, alerts | keys stay on the server | — | — | — | — | delete keys |
| **3.3** | Move window (plan §12 B): stop local live, migrate, start server | go public | — | — | ~30 min announced | none if the plan is followed (local copy kept unchanged) | rehearsal | restart local live |
| **3.4** | After the move: switch off Render + Vercel (old Node site); then decide the default branch | 10 advisories on an unused public site | positive | — | old site gone | none (main kept) | — | re-enable services |
| **3.5** | GitHub settings: protect `main`/`php-backend`, Dependabot alerts, secret scanning | supply-chain hygiene | positive | — | — | — | — | turn off |
| **3.6** | Off-site copy for this computer meanwhile: BitLocker external disk + `install-live-backup-task.ps1 -At 13:00 -CopyTo E:\cms-backups` | today a disk failure loses everything | positive | none | none | none | `-CopyTo` checked 12-06 | `-CopyTo` removed |

## Part C — Final completion report

1. **Executive summary.** The CMS runs healthily on this computer and is functionally verified with synthetic data.
   This pass found and fixed two real problems (a silently failing backup task; forms in dialogs losing input),
   closed 13 new library advisories, prepared stronger database permissions and point-in-time recovery (both tested),
   and completed UAT, privacy, monitoring, incident and deployment material. It is **not** publicly deployed and
   **not** user-acceptance tested.
2. **Previous state.** Optimised release live since 2026-12-09 (image 7602f81ef3a0); morning pass of 12-11 (backup
   fix, unsaved changes, UAT environment, deployment plan) committed locally.
3. **Issues identified today.** Backup catch-up killed after sign-in; dialog forms unguarded; app account may delete
   financial records; 13 PHP advisories (CI would fail); legacy frontend advisory on `main`; "Open Grafana" reads the DB
   with the app account; worker logs a start-up error after reboot (self-recovering); stale lab seed (test tooling).
4. **Resolved.** Backup launcher (prepared); dialog guard (committed); delete-narrow (prepared); PHP advisories
   (committed); lab reseed; documentation of every remaining item.
5. **Operational health.** 8/8 live containers healthy since the reboot, 0 restarts, no OOM; health ok; queue 1 held,
   0 failed; logs clean except boot-time races; image = approved release; rollback images present.
6. **Database recovery.** Daily verified backups (13:00 OK today); PITR drill PASS (position and time; ~6 s); binlog
   off on live pending approval.
7. **Privileges.** App never uses root; backups use root over the socket; owner account locked; root@'%' restriction
   and delete-narrow ready.
8. **Monitoring.** Dashboard verified; 14 alert rules valid; least-privilege accounts proposed.
9. **Accessibility.** Chip 4.84:1 (unreleased); no other automated finding; no screen-reader test.
10. **Unsaved changes.** Whole application incl. dialogs (unreleased); browser Back on a dirty page not intercepted.
11. **Cross-browser.** Chromium, Firefox, WebKit (Playwright engines) pass; not real Safari/phones.
12. **Email.** Brevo live, open recipients, safeguards intact; links follow APP_URL; webhook idempotent; nothing sent.
13. **Backups.** See 6; no off-site copy yet (approval 3.6 / server).
14. **Windows start-up.** Verified after a real reboot.
15. **UAT package.** UAT_GUIDE.md, UAT_ROLE_INSTRUCTIONS.md, UAT_TRACKER.xlsx, UAT_FEEDBACK_TEMPLATE.md, 12 accounts.
16. **Team collaboration.** TEAM_SETUP.md + checklist, CONTRIBUTING.md; not re-verified in a fresh clone (memory).
17. **GitHub/CI.** Public; CI green on pushed commits; push pending; settings owner-only.
18. **Legacy deployment.** `main` still deployed (Render/Vercel); 10 advisories; retire after the move.
19–20. **Hosting and cost.** Hetzner CX33 ≈ €10–11/month all-in; alternatives €6–7 (demo) to €30–45 (growth).
21–24. **Architecture, security, migration, release.** PUBLIC_DEPLOYMENT_PLAN.md §1–22 (rehearsed locally).
25. **Incidents.** INCIDENT_RESPONSE.md.
26. **Documentation updated.** See Part D.
27. **Local commits** (not pushed): 89e56da (12-09), faab8e7, cfb8ab8, 37d43a3, 3402082, 543572c, 9d84301, 8657186, 5d39fbc,
    acfab79, 937f5cf, edd9fb3 (+ this report).
28. **Limitations.** Single computer, no off-site copy, ISP-changing IP for Brevo, Devanagari in PDFs, no
    self-service data export, raw browser Back, no independent penetration test, cloud performance unmeasured.
29. **Mandatory before public deployment.** 3.1–3.3, off-site backups with a restore test there, alerts, privacy
    notice + Linux erasure tool, UAT passed, PHP release containing the dependency update.
30. **Approvals.** Part B.

## Part D — Documents

New today: PRODUCTION_READINESS_PROGRESS.md, PRODUCTION_READINESS_REPORT.md, MONITORING_AND_ALERTING.md,
DATA_PRIVACY_AND_RETENTION.md, INCIDENT_RESPONSE.md, UAT_ROLE_INSTRUCTIONS.md, UAT_TRACKER.xlsx (and in the morning
UAT_GUIDE.md, UAT_FEEDBACK_TEMPLATE.md, PUBLIC_DEPLOYMENT_PLAN.md, PRIVACY_NOTICE_DRAFT.md, FINAL_HANDOVER.md).
Updated: PUBLIC_DEPLOYMENT_PLAN.md (§17–22), TEAM_SETUP.md (§9), REMAINING_TASKS.md, university folder (Evidence
Register E39–E42, Software Test Documentation limitations, Project Story addendum, Missing Information §9; untracked,
not published; Word/PDF not rebuilt).

## Part E — Pending because of this computer's memory (exact next actions)

1. Restore the UAT test copy (the browser suite reloaded its data): `stop-scalable.bat` is already done; when ≥ 2 GB
   are free: `powershell -File scripts\scalable.ps1 start`, then
   `powershell -File scripts\scalable.ps1 restore -Backup %LOCALAPPDATA%\ConferenceCMS\scalable\backups\20261211-112812 -Force`,
   then `node scripts/uat-setup.mjs` (adds uat-admin), then `powershell -File scripts\scalable.ps1 backup` and put a
   `KEEP.txt` in the new folder (new UAT baseline).
2. Contract suite after the dependency update: `bash scripts/test-lab/lab.sh sync`, `bash scripts/test-lab/lab.sh
   reset-progress`, `bash scripts/test-lab/lab.sh contract` (expected 87/88; scenario 71 differs in the Node reference).

## Part F — Outcome of the approved actions (2026-12-11 evening)

| # | Item | Result |
|---|---|---|
| 1 | Operational release | **Not performed — blocked.** The combined browser run (new frontend + patched PHP) could not give a trustworthy result: the first run was stopped by the system for low memory; reruns at 2.3–2.5 GB free failed 3 spec files on 5 s timeouts while API calls queued for 0.5–5 s on the single-threaded lab server (no PHP errors; every spec ≈ 2× slower than in the morning). Live still runs the approved image `7602f81ef3a0`, unchanged. |
| 2 | Patched dependencies | composer audit 0; PHPUnit 93/93; routes 368/368; **contract 87/88** (only the known Node-side deadlock in scenario 71); **GitHub Actions 4/4** incl. production image build/start and Trivy |
| 3 | Database hardening | applied in a 5-minute window (19:38–19:43), all checks passed (DATABASE_MAINTENANCE_GUIDE.md "Maintenance window 2026-12-11") |
| 4 | Binary log | ON, ROW, sync_binlog=1, flush at commit=1, 14 days; ≈ 1 KB of log per handful of writes today |
| 5 | Point-in-time recovery | drill PASS on the test copy (position and time); live backups now record their log position (`binlog.000001:19244`) and the live log decodes |
| 6 | Final privileges | app: SELECT/INSERT all, UPDATE 70 tables, DELETE 21 tables, nothing on audit_logs changes; root only `@localhost` and `@127.0.0.1` (remote root refused); owner locked; monitor: PROCESS, REPLICATION CLIENT; grafana: 8 named columns |
| 7 | Monitoring accounts | live: SQL-verified (panels ok, private data and UPDATE denied, exporter no database access); test copy: Grafana data source healthy as the restricted account, targets up, 14 rules ok, RedisDown fired on an induced outage; live refuses to start monitoring without them |
| 8 | Backup task | re-registered (wscript launcher, 13:00, catch-up, 2 retries); Task Scheduler run result 0, backup verified; later backups (19:39, 19:42) verified, the last one with the binary-log position |
| 9 | Application health | 8/8 containers, health ok, routes 200, admin unsigned 401, cross-origin 403, worker heartbeat seconds old, scheduler every minute, 0 failed emails, held invitation untouched |
| 10 | Remaining tests | UAT tracker formulas verified in Excel; contract 87/88; full combined browser run **not completed** (memory) |
| 11 | UAT environment | restored and verified: uat-2027, 12 accounts sign in, local mail catcher, allow-list; baseline `20261211-191320` (KEEP); UAT_TEAM_HANDOVER.md |
| 12 | GitHub commits | pushed `7bd3aa3..36bfab5` (15 commits) + the documentation commit after this report; main untouched; default branch unchanged |
| 13 | GitHub Actions | run 48797441101 on 36bfab5: 4/4 success |
| 14 | Privacy decisions | retention periods recommended (DATA_PRIVACY_AND_RETENTION.md §5); legal periods, privacy notice details and the Linux erasure tool remain open |
| 15 | Daily commands | INCIDENT_RESPONSE.md "Everyday commands" |
| 16 | Remaining | below |

**Exact next step for the release** (when ≥ 4 GB are free, e.g. after closing VS Code and Chrome):
1. `docker build -t conference-cms:candidate .` and `docker build --target gateway -t conference-cms-gateway:candidate .`
   (never retag `:local` before the release — live restarts from it).
2. A scratch compose file that sets `image: conference-cms:candidate` for app, worker, scheduler and
   `conference-cms-gateway:candidate` for gateway; then `LAB_COMPOSE_EXTRA=<that file> LAB_RUN_TAG=candidate bash
   scripts/test-lab/lab.sh e2e-docker` (multi-process PHP-FPM with opcache, like live).
3. If 23/23 pass: `backup-live.bat`, then `powershell -File scripts\scalable.ps1 -Live update`, then the post-release
   checks (health, containers, 401/403, worker, scheduler, chip colour, a "Discard changes?" check in a dialog).
4. Restore the UAT baseline afterwards (e2e-docker reloads the test copy's data).

**Genuinely remaining:** the release (above); real UAT by the team; an encrypted external backup drive
(DISASTER_RECOVERY.md); academic Word/PDF conversion; future public deployment (server, domain, Brevo domain and
webhook, off-site backups, uptime alerts, privacy notice, Linux erasure tool); GitHub repository settings and the
default branch; retiring the old Node site.
