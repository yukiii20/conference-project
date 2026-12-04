# Final project report, 2026-12-04

**Summary.** The Conference Management System works on this computer in two separate forms: the daily application (XAMPP, real
data, Brevo email) and a new scalable version in Docker with several copies behind a load balancer. All automated tests passed; a final repeat of the browser tests was cut short by low memory (`TESTING_REPORT.md`).
It is **not deployed and not ready for public use**: see `REMAINING_TASKS.md`. Nothing was bought, published or pushed.

## Status

| Part | Status |
|---|---|
| Daily application, real database, Brevo email | Verified; real data not touched by tests |
| Production image (PHP 8.3 FPM, nginx, React, worker, scheduler) | Implemented and verified, also with https |
| Two application copies, load balancing, rolling update, rollback | Implemented and verified |
| Redis rate limits, S3 files, email workers, mail catcher | Implemented and verified |
| Monitoring (Prometheus, Grafana) | Implemented and verified; optional; CPU and memory only as totals |
| Backup and restore of both systems | Verified; **no off-site copy** |
| Render configuration, GitHub Actions | Prepared, not run |
| High availability, CDN, public https domain | Future production requirement |

## Architecture
`SCALABLE_ARCHITECTURE.md`; diagrams in `docs/ARCHITECTURE_DIAGRAMS.md`. Containers: gateway, 2 application copies (8 PHP
processes each), worker, scheduler, MySQL, Redis, file storage, mail catcher; optional monitoring. Images:
`conference-cms` (1.05 GB) and `conference-cms-gateway` (98 MB).

## Performance (`LOAD_TEST_REPORT.md`)
| | XAMPP-style server | 2 copies |
|---|---|---|
| Highest rate | about 20 requests/s | 398 requests/s |
| 100 people: median / p95 | 3,141 / 3,877 ms | 10 / 43 ms |

Largest workload tested: 500 simulated people, 0 errors, average 615 ms, p95 887 ms, p99 947 ms. MySQL is the limit on this
computer.

## Problems found and fixed in this work

| Problem | Severity |
|---|---|
| A clean installation could not create any PDF (certificates, badges, reports) | Critical for deployment |
| The production image's email worker and scheduler could not start | Critical for deployment |
| Email stopped after a database restart until the worker was restarted | High (also daily application) |
| Several email workers could pass the daily limit | Medium |
| Slow database queries: author papers, registrations, audit log, session updates | Medium |
| An author's open tab was reset when the page finished loading | Medium |
| Backups of the new file storage lost file types (found while testing restore) | Medium |
| Outdated packages with known weaknesses in the new images | Fixed: 0 left that have a fix |

## Failures tested
Killing a copy: 0 of 3,774 requests failed in 6 attempts. Redis stopped: site works, limits stay on. Database stopped: clear
error, recovers in 1-3 seconds. Restarting every copy at once does interrupt the site; use `update` instead.

## Security
Firewall: the 10 rules are still disabled, and no enabled rule opens MySQL, Apache or PHP. 72 requests for private files: no
leak. The new environment listens only on this computer, has no Brevo key, and its application network has no internet access.
Details and open points: `SECURITY_AUDIT.md`.

## Commands
Start `start-scalable.bat`, stop `stop-scalable.bat`, copies `scripts\scale-app.ps1 2`, undo an update
`scripts\scalable.ps1 rollback`. More: `INFRASTRUCTURE_SETUP.md`. Costs so far: 0. Future: `DEPLOYMENT_GUIDE.md`.

New dependencies: PHP `redis` extension (image only) and the Docker images above. No new npm or Composer packages.
Earlier reports remain in the Git history.
