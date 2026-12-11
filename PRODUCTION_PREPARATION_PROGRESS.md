# Production preparation and UAT: progress (started 2026-12-11)

Step-by-step record of the final preparation pass (no new features). Results: FINAL_HANDOVER.md.

## Phase 1: remaining technical issues

| Item | State found on 2026-12-11 | Done in this pass |
|---|---|---|
| Windows automatic start | Not observed until now | **Verified**: restart 2026-12-10 03:47 → off → boot 2026-12-11 09:34; task `ConferenceCMS-DockerLive` ran 09:38:38, result 0; autostart.log "attempt ended, exit code 0"; 8/8 live containers healthy |
| Automatic backup | **Failing silently**: no backup since 2026-12-09 19:58. 2026-12-10 13:00 missed (computer off); caught up 2026-12-11 09:44 but ended 0xC000013A before writing a line (PowerShell started 09:44:06, nothing logged) — the same failure the auto-start task had before it moved to the hidden launcher | `scripts/live-backup-task.ps1` (log header, waits ≤10 min for Docker/MySQL, verdict from LAST-RESULT.txt, exit code to Task Scheduler) + installer uses `wscript launch-hidden.vbs`, 2 retries 15 min apart. **Tested** through the same launcher: exit 0 in 32 s, backup `20261211-104018` restored in a separate MySQL, identical. **Task not re-registered yet** (needs approval) |
| Unsaved-changes warning outside the convenor area | Prepared but uncommitted (Super Admin sections, profile, change password, browser "Leave site?") | tsc, eslint, 152/152 unit tests pass; full browser suite running in the lab |
| Role-chip contrast (last axe finding) | Prepared but uncommitted: new token `--color-gold-ink-on-soft: #806229` used only by the header chip (4.84:1); comment says approved 2026-12-09 | Kept as prepared; release needs your confirmation |
| Cross-browser | Firefox all passed; WebKit responsive 53/54 + 1 flaky (768 px) | Test helper fix prepared (uncommitted): drawer decision by viewport |
| PITR, monitoring account, root@'%' restriction, retention/erasure | Prepared and tested on the test copy (commit 89e56da); nothing applied to live | No repetition. Applying to live = approval list |
| GitHub CI | Green on every pushed commit (runs 48319177249, 48324127897, 48338383968). 89e56da is local only | Repository settings checked read-only: no branch protection, no rulesets, Dependabot alerts **disabled**; signed-in account `prashant7-alt` has push, not admin → owner must change settings |

## Phase 2: UAT

- `scripts/uat-setup.mjs`: test copy only (refuses otherwise); conference `uat-2027` + 11 accounts (all roles). Not run yet.

## Phase 3: deployment preparation

- Measured live (idle, 2026-12-11): 8 containers ≈ 410 MiB; MySQL data 212 MB; images 1.01 GB + 129 MB.
- `deploy/production/compose.production.yaml` (overlay: Caddy HTTPS; gateway port removed; production env),
  `production.env.example`, `cms.sh` (secrets/init/up/status/backup/verify/migrate/update/rollback/logs). `bash -n` OK.
- Live grants read (read-only): app account has SELECT, INSERT on all; UPDATE, DELETE on 70/71 tables (not `audit_logs`).

## Findings during testing

- Lab browser suite, first run: `responsive` (Super Admin at 320–390 px) failed on a strict-mode violation in the
  uncommitted test helper (each Super Admin tab exists twice on phones). Test fixed; not an application fault.
- `reviewBidding` and `sessionTimer` failed because the lab's stored seed (2026-12-08) made `e2e-conf` end today
  (the seed uses CURDATE() when it is created): sessions "tomorrow" got 400. `lab.sh reseed` fixed it. Advice: run
  `lab.sh reseed` before a full run when the last seed is more than a day old.
- After reseed: reviewBidding, sessionTimer, responsive passed → **23/23 spec files**.
- WebKit responsive (Docker test copy): 53 + 1 flaky (staff "My ticket" 768 px: a link removed by the 768→760 px
  layout switch while measured → 45 s wait). Helper measures with a 1 s limit and re-checks → **WebKit 54/54 and
  Chromium 54/54 with --retries=0**. (The Docker image holds the released frontend; the new screens were covered by
  the lab run.)

## Phase 2 result

`node scripts/uat-setup.mjs`: conference `uat-2027`, 2 tracks, double-blind / 2 reviews, NPR 2,500 fee ("General"),
room, windows open; 11 accounts signed up and approved as a real user would be; all 11 sign in with their role;
second run idempotent. Baseline backup `%LOCALAPPDATA%\ConferenceCMS\scalable\backups\20261211-112812` (KEEP.txt). UAT itself: **not run**.

## Phase 3 result

Production rehearsal `cms-prodtest` (synthetic UAT baseline, production mode, Caddy 8180/8443): all checks passed
(PUBLIC_DEPLOYMENT_PLAN.md §14). Fixes found by it: `cms.sh` `val` tolerant of missing keys; health URL with port
suffix; `CMS_NO_BUILD` / `CMS_CURL_OPTS` / `CMS_ROOT` for rehearsals; archive check portable. Stack and volumes removed;
live untouched (8/8 up, image tags unchanged).

## Commits (local, not pushed)

faab8e7 backup task · cfb8ab8 unsaved changes + contrast + tests · 37d43a3 responsive helper · (next) UAT + deployment
preparation + reports.

## Next exact action

Nothing runs. Owner's approvals: FINAL_HANDOVER.md §8 (first: re-register the backup task).
