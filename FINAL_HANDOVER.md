# Final handover: production preparation and user acceptance testing (2026-12-11)

> **Superseded on 2026-12-11 by PRODUCTION_READINESS_REPORT.md (parts A–F)** for status and approvals; this file stays
> as the morning record.

Scope: close genuinely unfinished technical items, prepare UAT, prepare (not execute) the public deployment.
No new features. Nothing bought, nothing deployed, no real email sent, the old `main` deployment untouched,
nothing pushed. Step-by-step record: PRODUCTION_PREPARATION_PROGRESS.md.

**Not claimed:** UAT has **not** been carried out by real users; the system is **not** publicly deployed; nothing
in this pass was released to the live copy.

## 1. Remaining local technical issues and their status

| Item | Status | Evidence / what is left |
|---|---|---|
| Windows automatic startup | **Verified** after a real restart | Boot 2026-12-11 09:34; `ConferenceCMS-DockerLive` 09:38:38 result 0; autostart.log "attempt ended, exit code 0"; 8/8 containers healthy |
| Automatic backup verification | **Defect found and fixed (prepared)** | The task failed silently: none since 2026-12-09 19:58 (12-10 missed while the computer was off; the catch-up run on 12-11 09:44 was killed, 0xC000013A, before writing a line — the same cause the auto-start task had). Fix: `scripts/live-backup-task.ps1` + hidden launcher + 2 retries. Tested through the launcher: exit 0, backup `20261211-104018` restored and identical. **Needs approval: re-register the task** (approval 1) |
| Unsaved-changes warnings | **Implemented, tested, not released** | Super Admin sections, My profile, Change password, browser "Leave site?" on close/reload. tsc, eslint, 152/152 unit tests; lab browser suite (Chromium, fresh seed): **23/23 spec files** incl. the new `unsavedChanges` (3 tests) |
| Remaining accessibility issue (role-chip contrast 4.28:1) | **Implemented, not released** | Chip text `#806229` (4.84:1, AA) via a new token used only by the chip; the brand colours are unchanged. The prepared change is marked "approved 2026-12-09"; please confirm (approval 2) |
| Cross-browser compatibility | Firefox: all passed (12-09). **WebKit responsive 54/54, no retries** (12-11); Chromium 54/54 the same way | The flaky 768 px test was a test-helper problem (closed-drawer links count as visible; a layout switch removed a link while it was measured), fixed in the test, not the app. Not checked: real Safari on macOS/iOS, Edge (Chromium-based, expected same as Chrome) |
| Point-in-time recovery | Prepared and tested on the test copy (commit 89e56da, PITR PASS ×2) | Switching on for live = 10–20 s MySQL restart (approval 3). On the public server it is on from the start |
| Least-privilege monitoring account | Prepared and tested (PROCESS, REPLICATION CLIENT, 3 connections; SELECT/UPDATE refused) | Only useful once someone runs Prometheus on live; optional (approval 3) |
| Remote MySQL root access | Prepared and tested (`root@'%'` → `root@'127.0.0.1'`, self-rollback) | Live: approval 3. Public server: restricted from the first start (`MYSQL_ROOT_HOST`) |
| GitHub CI | **Green** on every pushed commit (last: run 48338383968) | Local commits not pushed (approval 6). Repository settings need the owner's admin account (section 6) |
| Personal-data erasure on a Linux server | **Open** | The tested tool is Windows PowerShell; port it to `cms.sh` before launch (PUBLIC_DEPLOYMENT_PLAN.md §15) |
| Known limits (unchanged) | Documented | Devanagari names in PDFs; member list loads all at once; sign-up reveals an existing address |

## 2. User acceptance testing instructions

- **Guide for project members:** `UAT_GUIDE.md`: access (own Docker test copy, or at the owner's computer),
  11 synthetic accounts (all roles, password `UatTest!2027`, test copy only), 49 scenarios across registration,
  submission, review, decisions and revision, payments, scheduling, check-in, certificates, notifications,
  administration and archive; phone, keyboard and browser checks; reset; completion criteria.
- **Template:** `UAT_FEEDBACK_TEMPLATE.md`: per-scenario results, bug reports with severity, usability questions,
  owner's sign-off.
- **Environment:** `node scripts/uat-setup.mjs` (refuses anything but the test copy). **Done on this computer:** "UAT Conference 2027" (`uat-2027`) and all 11 accounts created; each signs in with its own role; a second run only checks. Reset point: test-copy backup `20261211-112812` (KEEP.txt). The test copy was reloaded with the small e2e fixture by the WebKit run, so its 10,000-person load-test data set is no longer there (only matters for load tests: `lab.sh` reseeds it)
- UAT is complete only when the criteria in UAT_GUIDE.md §8 are met and signed.

## 3. Recommended hosting configuration

One Linux VPS running the **same** Docker stack as today (gateway, 2 PHP copies, worker, scheduler, MySQL, Redis,
S3 storage) plus Caddy for HTTPS. **Hetzner CX33** (4 vCPU, 8 GB, 80 GB SSD, Ubuntu 24.04, Europe); minimum
2 vCPU / 4 GB. Alternative with lower latency from Nepal: DigitalOcean Bangalore or Vultr Mumbai/Bangalore,
2 vCPU / 4 GB. Sizing from measurements: PUBLIC_DEPLOYMENT_PLAN.md §2.

## 4. Estimated operating costs (per month; check prices before buying)

| Item | Recommended | Alternative |
|---|---|---|
| Server | ≈ €9 (Hetzner CX33, IPv4 included) | ≈ $20–24 (India region, 2 vCPU/4 GB) |
| Domain | ≈ $1 ($10–15 a year), or $0 with a university subdomain | |
| Email (Brevo) | $0 (300/day) | ≈ $9 without the daily limit |
| Off-site backups (R2 / B2) | $0 (< 10 GB) | |
| Monitoring (UptimeRobot, Healthchecks.io) | $0 | |
| **Total** | **≈ €10–11 a month** | ≈ $25–35 a month |

## 5. Exact deployment procedure

PUBLIC_DEPLOYMENT_PLAN.md §12 (prepare with a full rehearsal on the server, then a ~30-minute move window, then
clean-up). Server operations: `deploy/production/cms.sh` (secrets, init, up, status, backup, verify, migrate,
update, rollback, logs). Configuration: `deploy/production/compose.production.yaml` + `production.env.example`.
**Rehearsed on this computer** with synthetic data in production mode (HTTPS via Caddy, migration, sign-in, cookies, headers, ports, grants, no `root@'%'`, backup, restore check, restic): all passed; details and what could not be rehearsed in PUBLIC_DEPLOYMENT_PLAN.md §14.

## 6. Production security checklist

Before the first real participant (✓ = already true in the prepared configuration):

- [✓] Only ports 80/443 published (Caddy); MySQL, Redis, storage on an internal network without internet
- [ ] Provider firewall + ufw: inbound 22, 80, 443 only; `ss -tlnp` checked
- [ ] SSH keys only, no password login; unattended security updates on
- [✓] HTTPS with automatic renewal; app refuses non-https `APP_URL` in production; Secure/HttpOnly/SameSite cookies
- [✓] `NODE_ENV=production` refuses weak `SESSION_SECRET`, test databases, file-based rate limits
- [ ] All secrets newly generated on the server (`cms.sh secrets`), `production.env` mode 600; none copied from this computer
- [ ] New Brevo API key for the server only; server IPv4 authorised in Brevo; sender domain verified (SPF, DKIM, DMARC)
- [✓] Brevo webhook protected by a bearer secret (no query-string token)
- [✓] MySQL root only inside its container; app account without schema rights; audit log append-only
- [✓] Shared Redis rate limits for sign-in, uploads, downloads, email triggers; `TRUST_PROXY=1` (exactly one proxy)
- [ ] Off-site encrypted backups running; restore tested from the off-site copy; restic password stored safely
- [ ] Uptime, certificate and backup-heartbeat alerts reach a phone
- [ ] First Super Admin with a strong unique password; UAT accounts and synthetic data never on the server
- [ ] Privacy notice published (PRIVACY_NOTICE_DRAFT.md completed); erasure tool available on the server
- [ ] GitHub (owner's admin account): protect `main` and `php-backend` (no force-push, no deletion), enable
      Dependabot alerts and secret scanning with push protection, Actions default token read-only
- [ ] Rotate the secret pair in pushed commit 609530b (`server/.env.example`) if still in use anywhere
- [ ] Old Node site (Render + Vercel) switched off after the move

## 7. Backup and disaster recovery plan

| | This computer (now) | Public server (planned) |
|---|---|---|
| Daily backup | 13:00, dump + files + checksums, restore-verified every run, 14 kept | 02:30 `cms.sh backup`, 14 kept on the server |
| Off-site | none yet (external disk via `-CopyTo` prepared) | restic, encrypted, other provider: 14 daily / 8 weekly / 6 monthly |
| Point in time | prepared (binlog, approval 3) | on from the start, 14 days |
| Restore test | every backup (automatic) | `cms.sh verify` monthly + once from off-site before launch |
| Failure alert | `status-live.bat` shows LAST-RESULT | Healthchecks.io heartbeat (alert if no good backup in 26 h) |

Scenarios and actions: wrong code → `cms.sh rollback` / `scalable.ps1 -Live rollback`; bad data change →
point-in-time recovery (`scripts/test-lab/pitr-test.sh` shows the steps); lost server → new server + newest
off-site backup (≤ 24 h lost); failed move → restart this computer's live copy (unchanged). Recovery objectives:
RPO 24 h (minutes with the binary log while the server exists), RTO about 2 hours on a new server.
Details: PUBLIC_DEPLOYMENT_PLAN.md §10, §13; DISASTER_RECOVERY.md (this computer).

## 8. Final actions requiring your approval

Nothing below has been done.

1. **Re-register the automatic backup task** with the fixed launcher (reversible; no data change):
   `powershell -ExecutionPolicy Bypass -File scripts\install-live-backup-task.ps1 -At 13:00`
2. **Release** the unsaved-changes warnings and the role-chip contrast to the live copy
   (`scripts\scalable.ps1 -Live update`, backup first; rollback `-Live rollback`). Please confirm the chip colour.
3. **Live database hardening** (each needs a fresh backup; the script refuses otherwise): binary log (10–20 s
   restart), `root@'%'` → `root@'127.0.0.1'`, optionally the monitoring account; retention periods (RETENTION_AND_ERASURE.md §1).
4. **Distribute the UAT guide** to project members and arrange sessions; UAT passes only on their signed reports.
5. **Buy** server and domain; create Brevo sender domain + server key, R2/B2 bucket, uptime and heartbeat checks.
6. **Push** `php-backend` (fast-forward, never force) so testers and the server can get the code.
7. **The move window** and the notice to users; afterwards switch off the old Node site and decide the default branch.
8. GitHub repository settings (owner's account; section 6).
9. Port the erasure tool to the server script before launch (development task).
