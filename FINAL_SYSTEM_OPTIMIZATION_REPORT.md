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

**The live CMS is unchanged.** It runs the a6eaadd image, so none of the improvements are in operation yet. All work
was tested on the test copy with the candidate image. Releasing it is section 4.

| Item | Status |
|---|---|
| Backend, image and accessibility improvements | Implemented · tested · verified on the test copy · **not released** |
| CI fix | Implemented · locally verified · **not pushed** |
| Backup retention fix | Implemented · dry-run verified · active from the next live backup run |
| Auto-start retry | Implemented · verified with stubs · **task not re-registered** |
| 500-user load, Firefox/WebKit | Not executed (owner-excluded / not installed) |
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

## 4. Release plan for the live copy (needs your approval)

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

Also waiting for approval: re-register the auto-start task with the retry (`powershell -File
scripts\install-live-autostart.ps1`). It is only active after that.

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
