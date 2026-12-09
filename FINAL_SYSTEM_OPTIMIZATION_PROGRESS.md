# Final system optimization progress

Resume file for the 35-phase final audit and optimization task (started 2026-12-09). A new session reads this first,
continues from **Next exact action**, and does not repeat phases marked Done.

Environments: operational = `cms-live` (port 8080, `conference_cms_local`, real data, **never changed without approval**);
test copy = `cms-scalable` (port 8090, `conference_cms_scale`, synthetic only); lab = `scripts/test-lab` (isolated).
Rollback checkpoint: local tag `checkpoint/pre-final-optimization-20261209` → `a6eaadd` (= `origin/php-backend`).

Status words: **Done** (implemented and verified) · **Verified (earlier evidence)** · **Partial** · **Blocked** ·
**Not started** · **Proposed** (needs owner approval).

## Phase table

| # | Phase | Status | Evidence / result | Commit |
|---|---|---|---|---|
| 0 | Recover state, safety | Done | See Phase 0 below; Docker started with owner approval 2026-12-09; live/test separation verified | tag only |
| 1 | Audit | Done (targeted) | Findings list below; earlier audits (SECURITY_AUDIT, UI_UX_AUDIT, DATABASE_AUDIT) re-read, not repeated | – |
| 2 | Baseline | Done | 10–250 users, two baseline runs at 100/250 (Phase 2 below); 500 users not run (owner: excluded) | – |
| 3 | Backend optimization | Done (test copy; live release pending approval) | CPU/request −32 %/−38 %; 250 users 392/439 → 507/507 req/s, p95 385/234 → 59/48 ms | 5cb1996, f6e4723 |
| 6 | Docker image | Done (test copy) | No compiler/-dev headers at runtime, 1.07 → 1.01 GB, Trivy 0 fixable HIGH/CRITICAL; entrypoint verified with backup tar and stdin scripts | f6e4723 |
| 7 | Nginx | Done (reviewed, no change) | No unsafe retries (GET/HEAD only), token-safe logs, loopback ports, immutable assets, FPM status unpublished; failover verified by scalable-test | – |
| 8 | Frontend performance | Done (measured, no change) | Initial load 6 files 533 kB / 146 kB gz; ZXing (125 kB gz), Recharts (109 kB gz), docx-preview (47 kB gz) already lazy; 57 files 658 kB gz total | – |
| 4 | Database | Done (earlier 2026-12-08, re-verified) | counts 71 tables / 148 FKs / 14 triggers / 292 indexes on the test copy; 0 deadlocks; decisions F5/F6/F8/P1 still owner's | – |
| 5 | Redis | Done (earlier, no change) | caching off by measurement (LOAD_TEST_REPORT.md); rate-limit keys `rl:*` only | – |
| 9–11, 13, 31 | UI/UX, states, tables | Done | uxResilience and usabilityAudit specs pass; no visual change; FINAL_UI_UX_REPORT.md | – |
| 12 | Error handling (client) | Done (verified, no change) | src/lib/api.ts: writes never retried or timed out, reads 30 s timeout, write-generation cache guard, 401 event, 502/503/504 message | – |
| 14 | Responsive, accessibility | Done | responsive 54/54 incl. 360/1920; axe 25 → 18 (bell fixed; rest owner decisions) | 98c5cf5, e51d75a |
| 15/16 | Security, isolation | Done (test copy, candidate) | security-probe 38/38; lifecycle role boundaries 75/75; npm audit: Node reference 8 (2 high) | – |
| 17 | Files | Done (review + tests) | public images re-encoded by GD, no SVG; private files 401/403; nginx runs only index.php | – |
| 18 | Email | Done (test copy, candidate) | invite 6/6, email-verify 111/111 (429 test-order issue fixed, 546ee22); daily cap holds the queue as designed | 546ee22 |
| 19 | Concurrency | Done | race 1 ok/19 conflict, 20 unique consecutive, 0 deadlocks; scalable-test races | – |
| 20 | Lifecycle | Done | scripts/lifecycle-check.mjs 75/75 twice | b4c7f5b |
| 21 | Load | Done (10–250) / not executed (500, owner) | FINAL_PERFORMANCE_REPORT.md | – |
| 22 | Resilience | Done (test copy, candidate) | scalable-test: replica kill 331/0, Redis down, MySQL down → 503 and recovery in 1 s, all passed | – |
| 23 | Backups | Done (test copy) / live next run | Retention fix (6149314); test-copy backup + restore 23 s, all counts identical | 6149314 |
| 24 | Monitoring | Done (test copy) | 6/6 targets up, 27/27 expressions with data; alert recommendations in FINAL_SYSTEM_AUDIT.md | – |
| 25 | Code quality | Done (targeted) | no dead-code removals without need; Node reference kept | – |
| 26 | GitHub checks | Done locally (push pending approval) | GitHub log confirms: step "Compose files are valid", CMS_PORT missing (run 48056623424); fixed 1560ed9; Trivy fragility removed (f6e4723) | 1560ed9 |
| 27 | Public repo privacy | Done (tracked tree) | No key/token/private-key shapes; one bcrypt = timing-equaliser constant; history: GIT_HISTORY_AUDIT.md | – |
| 28 | Daily operation | Prepared | Autostart retry verified with stubs (f7e5b10); re-registering the task needs approval | f7e5b10 |
| 29 | Regression | Done | FINAL_TEST_REPORT.md; Firefox/WebKit not installed (not executed) | – |
| 30 | Comparison | Done | FINAL_PERFORMANCE_REPORT.md | – |
| 32 | Production readiness | Done (assessment) | not ready for public use; mandatory list in report §5 | – |
| 33 | Documentation | Done | FINAL_* reports, REMAINING_TASKS.md §7; university folder: addendum files (untracked, not committed) | – |
| 34 | Release plan | Done, awaiting approval | FINAL_SYSTEM_OPTIMIZATION_REPORT.md §4 | – |
| 35 | Final report | Done | FINAL_SYSTEM_OPTIMIZATION_REPORT.md | – |

## Phase 0: recover project state

- **Git:** branch `php-backend` at `a6eaadd`, equal to `origin/php-backend` (the 3 unpushed commits noted in
  `REMAINING_TASKS.md` §6.6 were pushed). `origin/main` = `fc03d12`; php-backend is 212 ahead, 0 behind (fast-forward
  possible). Only untracked item: `docs/university-submission/` (private, kept untracked, not committed).
- **Obsolete copy:** `C:\Users\ADMIN\OneDrive\Desktop\conference project` is at `274fdd8` (older); not used.
- **Host:** i9-12900H, 14 cores / 20 threads; 15.7 GB RAM (4.2 GB free at start); C: 67.8 GB free of 375 GB.
- **Docker Desktop was not running at start** → operational CMS on :8080 unreachable; test copy and lab also down.
  Starting Docker restarts `cms-live` containers (`restart: unless-stopped`) including the live email worker → owner
  decision requested before starting it.
- **GitHub checks (Phase 26 early look):** 4 checks = the 4 jobs of `.github/workflows/ci.yml`. Reproduced on a clean
  worktree of `origin/php-backend`: Frontend ✅ (lint, unit tests, build), Node reference ✅ (tsc, lint), PHP ✅
  (php -l, PHPUnit 93/93, route inventory 368/368 + 6, composer audit clean). **Production image** job not reproducible
  (Docker off) and the GitHub log is unreadable (private API 403, `gh` not authenticated) → the failing check is almost
  certainly `image`; root cause **not yet confirmed**.
- **Deployment dependency on `main`:** Render Node service `conference-cms-backend` (`autoDeploy: true`, rootDir
  `server`); Vercel production almost certainly tracks `main` and rewrites `/api` to the Node Render service. Changing
  `main` would redeploy the old site. php-backend's `render.yaml` defines a new paid Docker service (`autoDeploy: false`).
- **Previous open decisions** (from `REMAINING_TASKS.md` §5–6 and `DATABASE_OPTIMIZATION_PROGRESS.md`): binlog/PITR (F5),
  live read-only monitor account (F6), log retention + erasure procedure (P1), `root@'%'` restriction (F8), Render/Aiven
  hidden-value comparison, git-recovery bundle deletion, external backup disk, invitation #51 held.

- **Live/test separation (0.7), verified 2026-12-09:** `cms-live` → `conference_cms_local` / `cms_local_app`, volume
  `cms-live_mysql-data`, network `cms-live_private`, EMAIL_MODE brevo, port 127.0.0.1:8080. `cms-scalable` →
  `conference_cms_scale` / `cms_scale_app`, volume `cms-scalable_mysql-data`, network `cms-scalable_private`, EMAIL_MODE
  smtp → mail-catcher, port 127.0.0.1:8090. No shared volume, network, database or account.
- **Image tag hazard:** test copy and live copy both run image `conference-cms:local`. Candidates are tagged
  `conference-cms:candidate` and run on the test copy through a scratch compose override; `:local` is not retagged
  until the owner approves a release (otherwise the next live restart would silently pick up unreleased code).

## Phase 26: the failing GitHub check

- Local reproduction on a clean worktree of `origin/php-backend` (a6eaadd): frontend, node-reference, php jobs pass.
- `image` job: build, start-up (4 RUNNING, site served, `/.env` 404, no `.env*` files) pass. **Trivy step fails** when
  the `apt-get upgrade` layer is older than Debian's newest security fixes: cached local build → 191 HIGH/CRITICAL fixable
  (190 HIGH, 1 CRITICAL), almost all in `linux-libc-dev` (kernel headers) plus util-linux, glibc. A fresh uncached
  build (as in CI) at 2026-12-09 → 0 findings. Composer packages: 0 findings.
- Root cause: the runtime image carries the compile toolchain (`$PHPIZE_DEPS`: gcc, libc6-dev → linux-libc-dev) and the
  `-dev` headers used only to build extensions. Kernel-header advisories are published very often, so the scan turns red
  between Debian's publication of an advisory and the fixed package, and on any cached build.
- Fix (candidate): extensions (incl. redis, moved from a later layer) are compiled in one step, then `$PHPIZE_DEPS` and
  the `-dev` packages are purged; runtime libraries kept via `ldd` (official php image pattern). Not loosened: Trivy
  severity, `--ignore-unfixed` and exit code unchanged.
- GitHub log itself not yet read (`gh` not authenticated); confirm the failing step there when available.

## Phase 3: backend optimization (test copy, synthetic data)

Method: app-container cgroup CPU (`usage_usec`) around 600 sequential requests, both replicas; alternated old/new.

| Variant | `/api/conferences/public` | `/api/conferences/e2e-conf` |
|---|---|---|
| a6eaadd | 7.50 / 7.74 ms | 6.32 / 6.25 ms |
| lazy route table | 6.05 / 5.99 ms | 4.96 / 4.73 ms |
| + Laravel config & event cache | 5.17 ms | 3.86 ms |

- Every request built all 374 routes (55 module routers) and compiled every pattern: 1.24 ms (CLI). Now: patterns
  compile on first use, routers are built only when the request reaches their mount. Order and matching unchanged.
- Laravel config/event cache: made at container start by `backend-php/docker/entrypoint.sh` (holds env → never in the
  image; file 0600 www-data). The app reads its own settings from the environment (`App\Core\Env`); no `config()`.
- Tests: PHPUnit 93/93, route inventory 368/368 + 6 PHP-only, php -l.

## Phase 2: baseline (2026-12-09, test copy, image a6eaadd, 2 replicas, mixed workload, 30 s per level)

| Users | req/s | median | p95 | p99 | errors | app CPU | MySQL CPU |
|---|---|---|---|---|---|---|---|
| 10 | 20.7 | 8 ms | 33 ms | 43 ms | 0 % | 27 % | 11 % |
| 25 | 51.9 | 8 ms | 32 ms | 39 ms | 0 % | 50 % | 22 % |
| 50 | 104.3 | 8 ms | 34 ms | 41 ms | 0 % | 113 % | 43 % |
| 100 | 207 | 9 ms | 38 ms | 50 ms | 0 % | 214 % | 101 % |
| 250 | 392 | 63 ms | 385 ms | 458 ms | 0 % | 629 % | 256 % |
| 500 | not measured: run stopped by the session's low-memory guard (2.3–2.7 GB free with live + test copy running); owner then excluded 500 | | | | | | |

Candidate (`conference-cms:candidate`: lazy routes + Laravel caches + slim image), same script, same data, same 2 replicas:

| Users | baseline req/s · median · p95 · p99 | candidate req/s · median · p95 · p99 | app CPU base → cand |
|---|---|---|---|
| 10 | 20.7 · 8 · 33 · 43 ms | 20.9 · 5 · 29 · 43 ms | 27 → 19 % |
| 25 | 51.9 · 8 · 32 · 39 ms | 51.9 · 5 · 30 · 37 ms | 50 → 52 % |
| 50 | 104.3 · 8 · 34 · 41 ms | 103.6 · 5 · 30 · 36 ms | 113 → 68 % |
| 100 | 207 · 9 · 38 · 50 / repeat 203 · 9 · 39 · 52 ms | 206 · 6 · 34 · 47 ms | 214/218 → 162 % |
| 250 | 392 · 63 · 385 · 458 / repeat 439 · 44 · 234 · 281 ms | 507 · 10 · 59 · 99 / repeat 507 · 8 · 48 · 72 ms | 629/630 → 504/496 % |

Errors 0 % in every run. Below 100 users throughput is set by the simulated people's pauses, so only latency and CPU
change. At 250 the baseline saturates PHP (≈630 % of the 6 cores allowed) and queues; the candidate does not.
MySQL CPU at 250 rose 256/268 → 318/314 % because more requests are served per second. Free memory stayed ≥ 2.9 GB.

Comparable with LOAD_TEST_REPORT.md (2 copies, 250 users: 356/s, p95 459 ms). Bottleneck at 250: PHP (app CPU 629 % of
6 cores allowed) ahead of MySQL (256 %). Same run for the candidate is pending (needs the same memory conditions).

## Other findings 2026-12-09

- Live autostart task `ConferenceCMS-DockerLive` ended 0xC000013A one second after logon (14:11:31), empty log; Task
  Scheduler history is disabled, so the cause is unknown. Consequence: CMS down until Docker was started at owner's OK.
- Live backup 14:16 failed (Docker not running) and left an incomplete folder; retention fixed (commit 6149314).
- Optional, not done: merging the two per-connection SET statements into one (verified identical on MySQL 8; unverified
  on XAMPP MariaDB; saves ~1 round trip/request).
- Unsaved-changes warning outside the convenor area: still an owner decision (UI_UX_AUDIT.md).

## Next exact action

All 35 phases have a status above. Waiting for the owner (REMAINING_TASKS.md §7):
1. Approve the live release (FINAL_SYSTEM_OPTIMIZATION_REPORT.md §4): backup-live.bat, then
   `scripts\scalable.ps1 -Live update`; verify; rollback with `-Live rollback`.
2. Approve re-registering the autostart task (`scripts\install-live-autostart.ps1`).
3. Approve the push of php-backend, then the default-branch change (report §3).

Test copy state: runs `conference-cms:candidate` and `conference-cms-gateway:candidate` through a scratch override:
```yaml
services:
  app: { image: "conference-cms:candidate" }
  worker: { image: "conference-cms:candidate" }
  scheduler: { image: "conference-cms:candidate" }
  gateway: { image: "conference-cms-gateway:candidate" }
```
A plain `start-scalable.bat` returns it to `:local`. Live runs `conference-cms:local` (a6eaadd code), unchanged.
