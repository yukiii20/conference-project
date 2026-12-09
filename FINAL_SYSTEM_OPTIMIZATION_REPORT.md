# Final system optimization report (2026-12-09)

Companion reports: FINAL_SYSTEM_AUDIT.md (findings), FINAL_PERFORMANCE_REPORT.md, FINAL_SECURITY_REPORT.md,
FINAL_UI_UX_REPORT.md, FINAL_TEST_REPORT.md. Step-by-step record: FINAL_SYSTEM_OPTIMIZATION_PROGRESS.md.

## 1. Executive summary

The system was already in good shape. This pass found and fixed what still mattered:

- **GitHub:** the failing check was caused by a missing placeholder in the workflow, not by the code. It is fixed
  locally; the push needs your approval.
- **Speed:** CPU per API request is down by about a third. At 250 simultaneous users (mixed workload, test copy),
  p95 fell from 234–385 ms to **48–59 ms**, and the requests answered rose from 392–439 to **507 per second**, with
  0 % errors.
- **Reliability:** the backup retention bug is fixed. The live auto-start now retries; this is prepared and needs
  your approval to re-register the task.
- **Security and image:** the runtime image no longer contains the compiler or kernel headers, so Trivy finds 0
  fixable HIGH/CRITICAL problems.
- **Accessibility:** the notification bell problem on every signed-in page is fixed.
- **New test coverage:** a full-lifecycle test (75 checks) and responsive tests at 360 and 1920 px.

**Released to the live CMS on 2026-12-09 at 19:43 (+05:45), with your approval** (section 4 has the evidence). Before
that, all work was tested on the test copy with the candidate image.

| Item | Status |
|---|---|
| Backend, image and accessibility improvements | Implemented · tested · **released and verified on live** |
| CI fix | Implemented · locally verified · pushed (CI result: see section 3) |
| Backup retention fix + file-check fix | Implemented · verified · two verified live backups taken today |
| Auto-start retry | **Task re-registered**; real run (result 0, no container restarted); sign-in after sleep or reboot not yet observed |
| 500-user load, Firefox/WebKit | Not executed (owner-excluded / see FINAL_TEST_REPORT.md) |
| Binlog, monitoring account, root@'%', retention, contrast | Pending your decisions |

## 2. Commits (local, branch php-backend, on top of origin/php-backend a6eaadd)

| Commit | What |
|---|---|
| 1560ed9 | CI: placeholder for the required `CMS_PORT` in the compose check (the root cause of the failing check) |
| 6149314 | Backups: retention counts and prunes only complete backups |
| 5cb1996 | API: routers built only when reachable; patterns compiled on first use |
| f6e4723 | Image: Laravel config/event cache at start; no compiler or `-dev` headers |
| 1df12c8 | Test lab: `LAB_COMPOSE_EXTRA` for candidate images |
| f7e5b10 | Live auto-start: retried on failure (prepared) |
| cb960be | Progress file |
| 546ee22 | Email test suites: fresh rate-limit counters; candidate-aware |
| b4c7f5b | `scripts/lifecycle-check.mjs` |
| 98c5cf5 | Notification bell accessible name |
| e51d75a | Responsive tests at 360 and 1920 px |
| (this commit) | Reports |

Dependencies: none added or removed. axe-core was installed in a scratch folder only. Database: no schema change.
Rollback point: tag `checkpoint/pre-final-optimization-20261209` (local).

## 3. GitHub: the failing check, and moving the PHP version to the front

**Failing check:** "Production image", at the step "Compose files are valid": `required variable CMS_PORT is missing
a value` (run 48056623424). It has failed on every push since c1fc20a made the port required. The fix gives the
workflow a placeholder; `compose.yaml` keeps the requirement. The full image job was run locally against the
candidate and passed.

**What depends on `main` (checked through GitHub):** Vercel posts its deployments on `main`'s commits (fc03d12:
"Vercel success"). The scheduled `tick.yml` runs from the default branch `main` (green today). `main`'s
`render.yaml` defines the Node service with `autoDeploy: true`. So **any change to `main` redeploys the old public
site** (Vercel frontend + Render Node API). The old Node `server/` now has 8 npm advisories (2 high).

**Recommendation:** make `php-backend` the default branch; do **not** merge into `main` now.

1. Push `php-backend` (fast-forward, no force; your approval). CI should then be green.
2. Tag the old line: `git tag node-final fc03d12 && git push origin node-final`. A tag deploys nothing.
3. In GitHub settings, change the default branch to `php-backend`. Scheduled workflows then run from it; `tick.yml`
   is identical on both branches.
4. Keep `main` frozen as the historical Node version (optionally rename it `legacy-node` later). Before anything ever
   lands on `main`, switch off auto-deploy for the Render Node service and the Vercel project, or archive them, if
   the old public site is no longer wanted.
5. Merge or fast-forward `main` only after the PHP version has its own public deployment
   (REMAINING_TASKS.md §2) and the old services are switched off.

**Outcome (2026-12-09, approved):** `php-backend` was pushed as a fast-forward (`a6eaadd..7cf3685`, then the later
commits), with no force-push. GitHub Actions run 48319177249: **4/4 green**, so the `CMS_PORT` fix resolves the failing
check. `main` was not touched or merged. **The default branch stays `main`.** I could not verify that switching it
leaves Vercel and Render alone: their branch settings live in their own dashboards, and the scheduled `tick.yml` would
move to the new default branch. Check Vercel (Settings → Git → Production Branch) and Render (service → Settings →
Branch) first. A `node-final` tag was not created (not requested in the approval).

## 4. Release to the live copy (approved and done 2026-12-09)

**Result: released and verified, no rollback needed.**

| Check | Result |
|---|---|
| Code released | commit 36dd670 tree: application code identical to the tested candidate (98c5cf5); image `conference-cms:local` = `ca578371102b` |
| Rollback set | `conference-cms:previous` `5b0320215eed` and `conference-cms-gateway:previous` `0664e357d553`, exactly the images live ran before |
| Backup before | `backups\20261209-194207`: database restored in a separate MySQL, identical to live; files identical; 6/6 checksums |
| Update | `scripts\scalable.ps1 -Live update`, exit 0 in 25 s (build cached from the candidate); copies replaced side by side |
| Containers | 8/8 up: app ×2, gateway, MySQL and Redis healthy (the four with health checks); worker, scheduler and storage running |
| Site | `/` renders; `/api/health` ok (database 2 ms, storage s3); the public list answers 200 in 12 ms; SPA deep links 200 |
| Protection | admin API unsigned 401; cross-origin write 403; unknown route 404; `/.env` 404; anonymous session `user: null` |
| Redis / worker / scheduler | PONG; worker heartbeat 1 s, queue unchanged (1 held, 0 failed); scheduler ran its job (5 ms) |
| Screens (read-only, no sign-in) | home, Super Admin sign-in, a conference page and its sign-in at 390 and 1440 px: rendered, no overflow, 0 script errors |
| New code active | lazy router present; config cache 0600 www-data; no compiler in the image |
| Backup after | `backups\20261209-194538`: OK (verified the live data after the release and the fixed file check) |
| Not done on live | no benchmarks; no sign-in with real accounts (that would write audit and rate-limit entries); Prometheus/Grafana are not run for the live copy (they were not before either) |

The original plan follows.

| Step | Action |
|---|---|
| 1. What is released | Commits 5cb1996, f6e4723, 98c5cf5 (backend speed, image, bell). The others are tooling, CI and docs. |
| 2. Expected benefit | about −32 to −38 % CPU per request; much lower latency under load; smaller, cleaner image |
| 3. Risks | the entrypoint now runs `artisan config:cache` at start (if it fails, the container starts without the cache and is just slower); route building is lazy (order unchanged; all route and browser suites passed) |
| 4. Database migrations | none |
| 5. Configuration changes | none (`live.env` unchanged) |
| 6. Fresh backup | `backup-live.bat`, then check `status-live.bat` says the last backup is OK (the backup includes a restore check) |
| 7. Sequence | stop the test copy to free memory (`stop-scalable.bat`); `powershell -File scripts\scalable.ps1 -Live update` (tags the running images `:previous`, builds `:local` from this commit, starts new copies next to the old ones, waits until healthy, stops the old ones, restarts worker, scheduler and gateway) |
| 8. Health checks | `status-live.bat`; http://localhost:8080/api/health = 200; sign in as an organiser; `scripts\scalable.ps1 -Live queue` (worker heartbeat) |
| 9. Rollback | `powershell -File scripts\scalable.ps1 -Live rollback` (re-tags `:previous` and switches back the same way). Data is untouched either way |
| 10. Downtime | none expected for API requests (copies are replaced one set after the other); a few seconds while the gateway restarts; the email worker stops gracefully (finishes its current message) |
| 11. After the release | the same health checks, then the next day `status-live.bat` (13:00 backup OK) |

**Auto-start (approved and done 2026-12-09):** `ConferenceCMS-DockerLive` was re-registered with the installer:
`wscript.exe //B //NoLogo scripts\launch-hidden.vbs live-autostart.ps1`, at sign-in + 1 minute, 3 restarts 2 minutes
apart, one instance, 15-minute limit, normal user rights. One run started by hand: result 0 after 12 s, log
`autostart.log` "attempt ended, exit code 0", same 8 container IDs before and after (nothing restarted).
`ConferenceCMS-XamppMonitor` stays disabled, and `ConferenceCMS-LiveBackup` (daily 13:00) is unchanged.
**Not yet observed:** a real sign-in after a restart or after sleep (it needs a Windows restart, which you did not
approve). Check after the next restart: `autostart.log` should end with "attempt ended, exit code 0".

## 5. Production readiness (public use)

Not ready for public use. Local tests passing does not make it ready. Mandatory before going public: a server and a
domain with HTTPS; a verified sender domain in Brevo with a webhook; a firewall; encrypted off-site backups with a
restore test there; external monitoring with alerts (recommendations in FINAL_SYSTEM_AUDIT.md); binlog/PITR; a
privacy notice and an erasure procedure; and an incident contact. Optional: Redis public cache, a third copy, a CDN.
Details: DEPLOYMENT_GUIDE.md and REMAINING_TASKS.md §2.

## 6. Completion checklist

| Criterion | State |
|---|---|
| Major modules audited | Done (targeted; earlier audits re-read) |
| Critical/high issues resolved or documented | Done: A1–A3 fixed or prepared; A7 and A8 documented |
| Database optimized for measured workloads | Done earlier (2026-12-08), re-verified: 0 deadlocks, restore identical |
| Backend bottleneck addressed | Done (test copy) — release pending |
| Frontend performance | Checked; no change justified |
| UI/UX consistent, design identity kept | Done; one accessibility fix; no visual change |
| Security controls verified | Done (38/38, 75/75 role boundaries, Trivy 0) |
| Data integrity verified | Done (race test, lifecycle, restore identical) |
| Regression tests pass | Done (FINAL_TEST_REPORT.md) |
| Backup and recovery functional | Done (test copy); live: next run after the fix |
| Monitoring reliable | Done (6/6 targets, 27/27 expressions); alerts recommended |
| Changes documented and committed locally | Done |
| Safe release plan ready | Done (section 4) |
| Remaining limitations identified | Done (FINAL_SYSTEM_AUDIT.md, REMAINING_TASKS.md) |

## 7. Second release (accessibility, 2026-12-09 19:59)

The sign-up card fix (c4e0725) went live with the same procedure: the original pre-optimization images were first
kept as `conference-cms:pre-final-20261209` / `conference-cms-gateway:pre-final-20261209`; verified backup
`20261209-195854`; `-Live update` exit 0. `:previous` now holds the first release (`ca578371102b`), and `:local` is
`7602f81ef3a0`. The same read-only checks passed (8/8 containers, health, 401/403/404, Redis, 5 pages × 2 widths, 0
errors), and live's sign-up cards no longer carry a role-only `aria-label`.

## 8. Final architecture (unchanged in shape)

Browser → `127.0.0.1:8080` → nginx gateway (static React build; `/api` and `/files` to PHP) → 2 PHP-FPM copies
(custom Express-compatible kernel on Laravel 12; lazy route table; Laravel config/event cache made at container start)
→ MySQL 8 (`conference_cms_local`), Redis (shared rate limits), S3-compatible storage (versitygw); an email worker
(Brevo) and a scheduler from the same image. All on one computer, in Docker, with loopback-only ports. The test copy
(8090) is the same stack with synthetic data and a local mail catcher. Monitoring (Prometheus/Grafana) is an optional
profile. Diagrams: `docs/images/diagrams/`, SCALABLE_ARCHITECTURE.md.

## 9. Daily operation (double-click files in the project folder)

| Task | Command |
|---|---|
| Start / stop / restart the live CMS | `start-live.bat` · `stop-live.bat` · `restart-live.bat` |
| Health, containers, last backup | `status-live.bat` |
| Email: queue, worker, Brevo authorisation | `email-live.bat` |
| Backup now (with restore check) | `backup-live.bat` (automatic daily at 13:00) |
| Logs | `logs-live.bat` |
| Release new code / undo | `powershell -File scripts\scalable.ps1 -Live update` · `… -Live rollback` |
| Test copy (synthetic) | `start-scalable.bat` · `stop-scalable.bat` (http://localhost:8090) |

Logs to know: `%LOCALAPPDATA%\ConferenceCMS\live\autostart.log`, `backup-task.log`, `backups\LAST-RESULT.txt`.
