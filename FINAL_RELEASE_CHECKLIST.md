# Final release and production launch checklist (updated 2026-12-27 night)

**Release status (2026-12-27 night, owner-approved):** documentation commit `ab7c7b2` pushed; CI success on
`final-hosting` (run 52103391828) and, after the fast-forward, on `php-backend` (run 52103747689); both branches =
`ab7c7b2`; `main` unchanged (fc03d12); Vercel/Render unchanged. Tag **`v1.0.0`** (annotated, → f9a9261, code = 4a28b30)
pushed; **GitHub prerelease published**:
https://github.com/yukiii20/conference-project/releases/tag/v1.0.0 — marked pre-release, not "latest", stating that
manual UAT and public deployment are pending; assets `SHA256SUMS.txt` and `RELEASE.txt` only (image archives stay on
this computer). Scan before publishing: no real secret value of the live or practice copy, no ngrok token, password or
tunnel address, no real UAT account and no private database record in the repository, the commit, the tag, the notes or
the assets (only the site's already-published contact address and test fixtures).

The single launch document: candidate, what is verified, what to buy, the 14 launch steps with exact commands,
rollback, GitHub settings, evidence. Background per topic: DEPLOYMENT_GUIDE.md Part 1 (the same steps in full),
DATABASE_DEPLOYMENT_GUIDE.md §4–6, HOSTING_COST_COMPARISON.md, FINAL_TEST_REPORT.md (top).

**Nothing has been bought, deployed publicly, released to the live copy, migrated or e-mailed; indexing is off.**
Every step marked **APPROVAL** needs your explicit approval at that moment.

## 1. Release candidate (v1.0.0)

| | |
|---|---|
| Code | commit **4a28b30** (D-1 fix); `final-hosting` = `php-backend` = **f9a9261** on GitHub (later commits are documents only; no code difference) — CI success on both branches |
| Tag and release | **`v1.0.0`** on f9a9261 (annotated) — pushed; GitHub **pre-release** published 12-27 (UAT and deployment pending) |
| App image | `conference-cms:final-4a28b30` **sha256:e01c55b1c708033484f11fd2deb6db0e1dab2b2b7bc3ffcaf7a2871b8ad654ba** |
| Gateway image | `conference-cms-gateway:final-4a28b30` **sha256:b1b583c546321e085e5cf013bd9e42088f26d3d3029178c50dd056fa79786a97** |
| Release archives (ready to copy to the server) | `%LOCALAPPDATA%\ConferenceCMS\releases\v1.0.0-final-4a28b30\`: `app.tar` **bea40e37499e6e0e3b39423ee40987c5aa87cb3851aeb7c910fa575804ad7829**, `gateway.tar` **d1851c4c6364d26f0015ce58046fc90896aee725ff549df6a0afeb7ccd76e347**, `SHA256SUMS.txt`, `RELEASE.txt` (checksums verified; archives carry the right tags) |
| Scans | Trivy 0.77.0 HIGH/CRITICAL with a fix: app 0, gateway 0; npm production 0, composer 0 |
| Built from | a clean `git archive` of 4a28b30 (allow-list build context) |
| Previous candidate | `final-8f295f2` (1ee31527f0d0 / 36c8d750bce3), differs only in the StatCard component |
| Never touched | `:candidate`, `:local`, `:previous`, `:candidate-20261223a` |
| Schema | the five reviewed, pending changes (§4 step 5); manifest checksums of all 7 changes and rollbacks re-verified 12-27 |
| Open defects | none confirmed. D-1 fixed and verified automatically; real-phone re-test by a tester outstanding |

## 2. Verified so far

| Item | Result (2026-12-27) | Kind |
|---|---|---|
| D-1 fix, regression test before/after, browser suites 29/29 × 3 engines, Vitest 334, PHPUnit 175, image smoke | pass (FINAL_TEST_REPORT.md top) | automated |
| UAT backup `20261227-145712` (KEEP): full restore = running database, 348/348 files | pass | automated |
| UAT practice copy on `final-4a28b30`: app ×2, worker, scheduler, gateway; MySQL, Redis, storage, mail catcher healthy; scheduler and worker heartbeats < 20 s | pass (evening re-check) | automated |
| UAT data: every table's row count unchanged except test activity (sign-in sessions; 5 probe reset e-mails to a synthetic address); 348 files | pass (evening re-check) | automated |
| 12/12 UAT accounts sign in with their role | pass (evening re-check) | automated |
| D-1 on the practice copy: 105/105 card measurements inside, 0 overflow (3 engines) | pass | automated |
| Mobile audit, all roles, 15 viewports: 405 measurements × 3 engines, 0 overflow | pass | automated |
| Security probe 38/38; e-mail isolation (catcher only, allow-list, no Brevo key, worker without internet; nothing ever delivered outside test domains); `noindex, nofollow` + robots "not invited" | pass (isolation and noindex re-checked in the evening) | automated |
| Demonstration tunnel: forwards only to the practice copy (`localhost:8090`); 401 without the testers' password | pass (evening re-check) | automated |
| Live copy (operational): healthy on its unchanged `:local` images, not tunnelled, database read only (`db-changes.sh status`: 2 of 7, five pending) | unchanged | automated, read-only |
| Production configuration: compose stack (15 services, only 80/443 published) valid with and without monitoring; Caddyfile valid (Caddy 2.11, pinned); `cms.sh` syntax ok; every command used below exists | pass | automated |
| Push `final-hosting`, fast-forward `php-backend` (approved) | done; `main` fc03d12, Vercel (disabled for both branches) and Render (`autoDeploy: false`) unchanged | — |
| Tester feedback | **none**: no tracker, defect report, sign-off, in-app suggestion or feedback; one tester sign-in (attendee) seen | — |

## 3. Purchasing and configuration checklist (nothing bought)

Prices **checked 2026-12-27 on official sources** (Vultr's public plans API, digitalocean.com, hetzner.com,
developers.cloudflare.com, uptimerobot.com, healthchecks.io), excluding VAT/GST. **Brevo's pricing pages refused
automated reading: confirm its figures in a browser.** The .com price is from cfdomainpricing.com (a third-party list
of Cloudflare's at-cost prices; Cloudflare's own page states "at cost" without numbers).

| # | Buy / open | Exact choice | Monthly |
|---|---|---|---|
| 1 | **Server — APPROVAL** | **Vultr Cloud Compute Regular `vc2-2c-4gb`: 2 vCPU, 4 GB RAM, 80 GB SSD, 3 TB transfer, Mumbai (`bom`) or Bangalore (`blr`)** — $20.00 (API, same price in bom/blr/del); Ubuntu **24.04 LTS** x64; add your SSH key at creation; IPv4 (static) on; provider firewall TCP 22/80/443 + UDP 443 | **$20.00** |
| 1b | (peaks) | resize to `vc2-4c-8gb` 4 vCPU / 8 GB / 160 GB / 4 TB = $40.00 for big deadline or check-in days | ($40.00) |
| — | alternatives | DigitalOcean Basic 2 vCPU/4 GB/80 GB $24.00 (4/8 $48.00), Bangalore; Hetzner CX33 4 vCPU/8 GB €8.99 incl. IPv4 — **every Hetzner cloud plan shows "currently unavailable"** (12-27) | — |
| 2 | **Domain — APPROVAL** | a `.com`/`.org` at an at-cost registrar (Cloudflare .com $11.17/year registration and renewal; .org $8.50 first year, $11.20 renewal), or a free university subdomain (`cms.<university>.edu.np`) via the IT office; turn on registrar lock, two-factor sign-in and auto-renew | ≈ $0.93 |
| 3 | **Brevo — APPROVAL** | the existing account: authenticate the sender domain (SPF, DKIM, DMARC), a new server-only API key, authorise the server's IPv4, webhook with the Bearer secret | $0 (free plan; Starter if more than the free daily limit is needed — confirm figures in the browser) |
| 4 | **Off-site backups — APPROVAL** | Cloudflare R2 bucket (Standard), key limited to that bucket; 10 GB-month free, then $0.0185/GB-month for new subscriptions from 2027-01-01; no egress fees; backups are a few MB a day | $0 |
| 5 | **Uptime monitoring — APPROVAL** | UptimeRobot free (50 monitors, 5-minute checks, commercial use allowed): `https://<SITE>/api/health` keyword `"ok":true` + certificate expiry | $0 |
| 6 | **Backup/scheduler heartbeat — APPROVAL** | Healthchecks.io Hobbyist (free, 20 checks): one check, its URL → `HEALTHCHECK_URL` | $0 |
| | **Total** | | **≈ $21 a month** (+ tax); ≈ $41 in a resized peak month |

**Configuration values** (`/etc/conference-cms/production.env`; `cms.sh secrets` fills every password/secret):

| Setting | Value for the 2 vCPU / 4 GB server |
|---|---|
| `SITE` / `SITE_ALIASES` | your host name, e.g. `cms.example.org` / `www.cms.example.org` or empty |
| `MAIL_FROM` | `Conference CMS <no-reply@<your domain>>` (the Brevo-authenticated domain) |
| `BREVO_API_KEY` | the new server-only key (never the one used on this computer) |
| `HEALTHCHECK_URL` | the Healthchecks.io ping URL |
| `EMAIL_WORKER_ENABLED` | `false` until launch step 6, then `true` |
| `APP_REPLICAS` / `FPM_MAX_CHILDREN` | `2` / `6` (4 vCPU / 8 GB: `2` / `8`) |
| `MYSQL_BUFFER` / `MYSQL_MEM_LIMIT` | `512M` / `900m` (4 vCPU / 8 GB: `1G` / `1600m`) |
| `DB_NAME` | `conference_cms_local` (unchanged: the migrated database keeps its name) |
| `SEO_INDEXING` | **`false`** until launch step 14 |

## 4. The launch sequence (14 steps)

Commands marked **(this computer)** run in PowerShell/Git Bash here; the rest on the server as your admin user.

**1. UAT completion and sign-off.** Testers run UAT_FINAL_ACCEPTANCE_PACK.md (§2a plan, 94 scenarios, 26 physical
checks, 6 cross-cutting X checks, the D-1 re-test). You review the trackers and sign UAT_SIGNOFF_FORM.md. A confirmed
defect → one fix round, a new candidate, repeat the affected tests. *Not started (12-27).*

**2. Server and domain purchase — APPROVAL.** §3 items 1–2. Create the DNS `A` record (TTL 300) now.

**3. Server security configuration.** SERVER_SETUP_GUIDE.md §2–§7:
```bash
ssh root@<server-ip>            # (this computer); then create your admin user, keep two sessions open
# keys only, no root login, ufw 22/80/443, fail2ban, unattended security upgrades, Docker from Docker's repository
docker compose version          # v5.x
```

**4. DNS and HTTPS.** DOMAIN_DNS_HTTPS_GUIDE.md §1–§4. Release files and first start (proves HTTPS before data):
```bash
# (this computer, Git Bash)
R="$LOCALAPPDATA/ConferenceCMS/releases/v1.0.0-final-4a28b30"
ssh <you>@<server-ip> mkdir -p release migrate
scp "$R/app.tar" "$R/gateway.tar" "$R/SHA256SUMS.txt" <you>@<server-ip>:release/
# server
sudo git clone https://github.com/yukiii20/conference-project /srv/conference-cms/app
cd /srv/conference-cms/app && sudo git checkout f9a9261          # = v1.0.0
sudo mkdir -p /root/release && sudo mv ~/release/* /root/release/ && (cd /root/release && sudo sha256sum -c SHA256SUMS.txt)
sudo docker load -i /root/release/app.tar && sudo docker load -i /root/release/gateway.tar
sudo docker tag conference-cms:final-4a28b30 conference-cms:local
sudo docker tag conference-cms-gateway:final-4a28b30 conference-cms-gateway:local
export CMS_NO_BUILD=1
sudo install -d -m 700 /etc/conference-cms /var/backups/conference-cms
sudo install -m 600 deploy/production/production.env.example /etc/conference-cms/production.env
sudo nano /etc/conference-cms/production.env                      # §3 values; EMAIL_WORKER_ENABLED=false
sudo -E deploy/production/cms.sh secrets && sudo -E deploy/production/cms.sh init
sudo -E deploy/production/cms.sh up && sudo ss -tlnp                # only 22, 80, 443; /api/health over HTTPS
curl -sI https://<SITE>/ | head -1                                  # HTTP/2 200, Let's Encrypt certificate (Caddy renews it automatically)
```

**5. Operational database and storage migration — APPROVAL (live backup, move window ≈ 30 min, each schema
change, grants).** Announce the window.
```powershell
# (this computer) fresh verified operational backup, then stop the live copy
backup-live.bat
$b = Get-ChildItem "$env:LOCALAPPDATA\ConferenceCMS\live\backups" -Directory | Sort-Object Name | Select-Object -Last 1
Get-Content "$($b.FullName)\SHA256SUMS.txt"                         # note the checksums
stop-live.bat
# copy WITHOUT the config folder (it holds this computer's passwords); scp is encrypted (SSH)
scp "$($b.FullName)\database.sql.gz" "$($b.FullName)\files.tar.gz" "$($b.FullName)\SHA256SUMS.txt" <you>@<server-ip>:migrate/
```
```bash
# server: checksums, restore, grants --apply, monitoring accounts, uploaded files, e-mail cut-off
sudo mkdir -p /root/migrate && sudo mv ~/migrate/* /root/migrate/
sudo -E deploy/production/cms.sh migrate /root/migrate
sudo -E deploy/production/cms.sh schema status                      # 2 of 7 (the live backup today)
# schema changes, one approval each (Path B, rehearsed 12-23 and 12-26)
sudo -E deploy/production/cms.sh backup && sudo -E deploy/production/cms.sh schema precheck
sudo -E CMS_CHANGE_APPROVED=2026-12-16_schema_changes  deploy/production/cms.sh schema apply next
sudo -E CMS_CHANGE_APPROVED=2026-12-15_attendance       deploy/production/cms.sh schema apply next
sudo -E CMS_CHANGE_APPROVED=2026-12-15_certificates     deploy/production/cms.sh schema apply next
sudo -E CMS_CHANGE_APPROVED=2026-12-15_live_qa_polls    deploy/production/cms.sh schema apply next
sudo -E CMS_CHANGE_APPROVED=2026-12-15_feature_indexes  deploy/production/cms.sh schema apply next
sudo -E CMS_CHANGE_APPROVED=adopt deploy/production/cms.sh schema adopt      # records the 12-07/12-08 changes
sudo -E deploy/production/cms.sh schema verify                       # 7 of 7, CHECK TABLE 18/18
sudo -E deploy/production/cms.sh grants --apply                      # restricted rights: UPDATE 73 / DELETE 24 (app-privileges.txt)
sudo -E deploy/production/cms.sh grants                              # "exactly as app-privileges.txt"
sudo -E deploy/production/cms.sh verify                              # restore check of the newest backup: tables, triggers, FKs, row counts
```
(Path A instead: run the five changes and grants on live first with OPERATIONAL_DATABASE_RELEASE.md, then `migrate`
reports 7 of 7. Either path needs the same approvals.)

**6. Application deployment.** Set `EMAIL_WORKER_ENABLED=true`, then
`sudo -E deploy/production/cms.sh up && sudo -E deploy/production/cms.sh health` (both PHP copies, worker, scheduler
heartbeat, restart alert). Sign in as the existing Super Admin; re-send pending invitations (public address).

**7. Brevo sender verification — APPROVAL.** EMAIL_PRODUCTION_GUIDE.md §2–§3 (DNS records, key, IP, webhook);
`sudo -E deploy/production/cms.sh email` (provider check, sends nothing).

**8. One individually approved real test e-mail — APPROVAL.**
`sudo docker compose -p cms exec app php artisan emails:test --database=conference_cms_local --to=<your own address>`
→ inbox, SPF/DKIM/DMARC pass, "Delivered" in the Email log.

**9. Off-site backup verification and restoration test — APPROVAL (bucket).**
```bash
sudo install -m 600 /dev/null /etc/conference-cms/restic.env && sudo nano /etc/conference-cms/restic.env   # R2 endpoint, key, repository password
sudo docker run --rm --env-file /etc/conference-cms/restic.env restic/restic:0.17.3 init
sudo -E deploy/production/cms.sh backup && sudo -E deploy/production/cms.sh schedule   # 02:30 backup, Sunday 04:00 verify, health 5 min, disk hourly
sudo docker run --rm --env-file /etc/conference-cms/restic.env -v /tmp/r:/tmp/r restic/restic:0.17.3 restore latest --target /tmp/r
sudo -E deploy/production/cms.sh verify /tmp/r/backups/<ts>         # restore test from the off-site copy
```

**10. Monitoring and alerts — APPROVAL (accounts).** UptimeRobot (health keyword + certificate), Healthchecks.io
(`HEALTHCHECK_URL`); optional Prometheus + Grafana: `sudo -E deploy/production/cms.sh monitor alerts` (rules only,
≈ 0.5 GB) or `monitor full` on a larger server; Grafana through an SSH tunnel only (MONITORING_AND_ALERTING.md §8).
Automatic restart and recovery: every service of the base stack has `restart: unless-stopped`, Docker starts on boot (rehearsed: server
restart back in 22 s), the restart alert reports a container that restarted.

**11. Production security smoke tests.**
```bash
sudo -E deploy/production/cms.sh health && sudo -E deploy/production/cms.sh grants
curl -sI https://<SITE>/ | grep -iE "strict-transport|content-security|x-frame"
curl -s -o /dev/null -w '%{http_code}\n' http://<SITE>/                       # 301/308 → https
curl -s -o /dev/null -w '%{http_code}\n' https://<SITE>/.env                  # 404
curl -s -o /dev/null -w '%{http_code}\n' https://<SITE>/api/admin/users       # 401
curl -s https://<SITE>/robots.txt                                             # "Disallow: /" while SEO_INDEXING=false
```
Browser: sign-in for each role, one private file as its owner (and refused as another user), a ticket QR, a
certificate verification link; PRODUCTION_SECURITY_CHECKLIST.md §4.

**12. Production performance checks.** `cms.sh health` latency; home, conference page and sign-in under 1 s from
Nepal; optional short k6 run from a separate machine (`load/README.md`, small scenario, never the full 250-user test
on the live site); watch CPU with `docker stats` during a deadline.

**13. Public website launch — APPROVAL ("go live").** Announce the address; keep this computer's live copy stopped
(tasks `ConferenceCMS-DockerLive` / `ConferenceCMS-LiveBackup` disabled) for two weeks as the fallback; publish the
privacy notice and terms after the university's review.

**14. Google Search Console and SEO indexing — APPROVAL ("public indexing"), only after 11–13.**
SEO_PRODUCTION_CHECKLIST.md: `SEO_INDEXING=true`, `cms.sh up`, check robots/sitemap/canonical, verify the domain in
Search Console (DNS TXT), submit the sitemap.

## 5. Rollback

| Situation | Action |
|---|---|
| Before step 13, anything wrong on the server | `sudo -E deploy/production/cms.sh stop` there; `start-live.bat` here (live is unchanged since its backup) |
| E-mail problem | `EMAIL_WORKER_ENABLED=false` + `cms.sh up` (mail waits in the queue) |
| After a later release | `sudo -E deploy/production/cms.sh rollback` (to `:previous`, rehearsed 6.6 s) or `rollback pre-<time>`; on the first deployment there is no `:previous` — keep `/root/release` and load `final-8f295f2` archives (made the same way) only if a regression in v1.0.0 itself appears |
| A schema change must be undone | `cms.sh grants` back to the pre-feature list, then `CMS_CHANGE_APPROVED=<id> cms.sh schema rollback last`, newest first, only while the new tables hold no data (else archive first: `2026-12-15_archive.sql`) — DATABASE_DEPLOYMENT_GUIDE.md §6 |
| Data damaged | restore the newest backup and replay the binary log to just before the damage (DISASTER_RECOVERY.md §3) |
| Whole server lost | DISASTER_RECOVERY.md "Full server recovery" from the R2 copy |
| SEO | `SEO_INDEXING=false`, `cms.sh up`, remove the sitemap in Search Console |

## 6. GitHub and release management (recommendations — APPROVAL; nothing changed)

Current (read 12-27 night): repository **public**, owned by the personal account **`yukiii20`**; default branch `main`;
**no branch protection and no rulesets**; no `.github/dependabot.yml`; **Dependabot alerts disabled** (API says so); no
code-scanning analysis; secret scanning not visible. **The account used on this computer (`prashant7-alt`) is a
collaborator without admin rights, so it cannot change these settings: they must be switched on by `yukiii20` (or an
admin) in the browser.** All of them are free for a public repository on a personal account.

Recommended settings, in this order (each **APPROVAL**, done by the owner account):
1. Settings → Code security: **Dependabot alerts on**, **Dependabot security updates on**, **Secret scanning on**,
   **Push protection on** (blocks a push that contains a recognised key).
2. Settings → Rules → Rulesets → New branch ruleset "release branches", target `php-backend` and `final-hosting`:
   restrict deletions, block force pushes, require status checks to pass (the 4 checks below, "require branches to be up
   to date" off). Optional: require a pull request (0 approvals) — then fast-forwards are done through a pull request.
3. A second ruleset for `main`: restrict deletions, block force pushes (it stays the old Node deployment branch).
4. After the freeze: `.github/dependabot.yml` (weekly, grouped, target branch `php-backend`) in a reviewed commit.
5. Optional: Code scanning → CodeQL "default setup" for JavaScript/TypeScript and GitHub Actions (free for public repositories).

| Setting | Recommendation | Command (run only after approval) |
|---|---|---|
| Branch protection `php-backend` (and `main`) | require a pull request, the 4 CI checks, no force push, no deletion | `gh api -X PUT repos/yukiii20/conference-project/branches/php-backend/protection --input protection.json` with `required_status_checks.contexts` = `Frontend (lint, types, unit tests, build)`, `Node reference API (types, lint)`, `PHP API (PHPUnit, routes, audit)`, `Production image (build and start)`; `allow_force_pushes:false`, `allow_deletions:false`, `required_pull_request_reviews:{required_approving_review_count:0}`, `enforce_admins:false` |
| Secret scanning + push protection | on (free for public repositories) | Settings → Code security → Secret scanning: enable, Push protection: enable |
| Dependabot alerts + security updates | on | `gh api -X PUT repos/yukiii20/conference-project/vulnerability-alerts` and `gh api -X PUT repos/yukiii20/conference-project/automated-security-fixes` |
| Dependabot version updates | weekly, grouped, target `php-backend`, ecosystems `npm` (`/`), `npm` (`/server`), `composer` (`/backend-php`), `docker` (`/`), `github-actions` (`/`) | add `.github/dependabot.yml` in a reviewed commit (after the freeze; every update goes through CI and the candidate procedure) |
| Release | **done 12-27**: tag pushed, pre-release published; after UAT sign-off and launch, edit it to a full release (untick pre-release) | owner: Releases → v1.0.0 → Edit — **APPROVAL** |
| Keep | `main` (old Node deployment) and the Vercel/Render settings unchanged; switch the old services off after the move (REMAINING_TASKS.md) | — |

## 7. Manual versus automated evidence

| Kind | What exists |
|---|---|
| **Automated** | everything in §2; synthetic data in the test lab, throw-away containers and the practice copy |
| **Manual by me** (not a tester) | WebKit screenshots of the Super Admin dashboard at 320 and 414 px checked by eye |
| **Manual by testers** | **none returned (2026-12-27 evening)**: the 94 lifecycle scenarios, 26 physical checks, 6 cross-cutting checks, D-1 real-phone re-test and the sign-off are all outstanding — you and your project members must perform them (UAT_FINAL_ACCEPTANCE_PACK.md §2a) |

## 8. What you must do personally (in this order)

| # | Action | Where | Needs |
|---|---|---|---|
| 1 | Send the testers the demonstration address, the testers' user name and password (privately) and UAT_FINAL_ACCEPTANCE_PACK.md; open the tunnel only for test sessions (`start-demo.bat` / `stop-demo.bat`) | this computer: `%LOCALAPPDATA%\ConferenceCMS\scalable\demo-url.txt` and `demo-access.txt` | — |
| 2 | Ask the person with the smallest phone to do the D-1 re-test (pack §6) | phone | tester |
| 3 | Make sure every one of the 94 + 26 + 6 checks is done by a real person; confirm the "email at 8026" steps for remote testers | your computer, http://localhost:8026 | testers |
| 4 | Collect the trackers and defect reports; report any defect to me (one fix round only for confirmed defects) | — | — |
| 5 | Sign UAT_SIGNOFF_FORM.md | — | your decision |
| 6 | Turn on the GitHub security settings (§6, steps 1–3) **as `yukiii20`** | github.com → Settings | owner account |
| 7 | Confirm Brevo's current free daily limit and Starter price in a browser | brevo.com/pricing | — |
| 8 | Buy the server (Vultr `vc2-2c-4gb`, Ubuntu 24.04, Mumbai/Bangalore, your SSH key) and the domain; create the DNS `A` record | provider and registrar sites | payment |
| 9 | Create the free accounts: Cloudflare R2 bucket + limited key, UptimeRobot, Healthchecks.io | provider sites | — |
| 10 | In Brevo: add and authenticate the sender domain (DNS records), create a new server-only API key, authorise the server IP | brevo.com + DNS | — |
| 11 | Choose the move window and tell me to start launch step 3 onwards (§4); approve each schema change, the grants, the one test e-mail, go-live and indexing separately | — | your approvals |
| 12 | Keep the password manager entry for `/etc/conference-cms/production.env` and `restic.env` (made in steps 4 and 9) | password manager | — |

### December 30 local release gates
- [ ] Verify receipt files, permissions, duplicate protection and responsive controls against isolated fixtures. Record fresh contract and browser results.
- [ ] Before UAT cutover, verify a fresh restore including file hashes, accounts, conferences and role counts. Confirm the testing session is idle. Retain final-4a28b30.
- [ ] For 8080 obtain separate owner approval. Follow OPERATIONAL_DATABASE_RELEASE.md with a fresh verified backup and network-isolated restore. Rehearse five manifest changes individually and restricted feature grants. Compare integrity, accounts, original administrator access, uploads and roles. Keep outbound mail disabled during rehearsal and reconcile historical queue IDs before enabling delivery. Verify both replicas and gateway. Roll back to recorded image IDs with compatible schema or recover the verified snapshot in isolation before switching back.
- [ ] Review staged paths and privacy scan, commit verified files only, fetch and compare origin/final-hosting, obtain approval for push, review CI and obtain separate merge approval.

### UAT release gate update following the concurrency fixes
- [x] All 36 concurrency cases covered across the audit and corrected P1 rerun. Two-server QR retry, separate partial payments and receipt API checks recorded in FINAL_HOSTING_PROGRESS.md.
- [ ] Finish browser and CI-equivalent checks and complete private-data review. Verify a new UAT snapshot including uploads by restoring to a new offline instance. Record aggregate counts and file hashes.
- [ ] Build and scan matching immutable images. Check for active testers before cutover. Keep the current gateway and app tags for rollback. Verify both replicas, worker, scheduler, local startup, tunnel authentication, secure cookies, indexing restrictions and mail capture.
- [ ] Owner approved publishing final-hosting once mandatory automated checks pass. This supersedes the earlier push approval gate. Wait for green CI, fast-forward php-backend only if its tip is an ancestor, then confirm CI on the new branch tip. No force push. A separate approval is required for port 8080.

### December 30 cutover sequence

- [x] Synthetic receipt navigation, responsive actions and read-only visibility in both themes. See FINAL_HOSTING_PROGRESS.md for verification limits.
- [x] Chromium rendered the synthetic PDF. Targeted contracts, privacy checks and online dependency and image scans passed. See the release checkpoint for the fixture and scan scope.
- [x] Snapshot 20261230-221955 restored offline. Rehearsed final-4a28b30 rollback and returned to final-9a41ae0 with start-uat.bat. Keep both image sets and the private backup.
- [ ] For 8080 use OPERATIONAL_DATABASE_RELEASE.md sections 0 through 9 under separate approvals. Record image digests and grants, pause writes and workers, hash and restore the database and uploads offline. Compare counts, file hashes and administrator access. Rehearse schema_changes, attendance, certificates, live_qa_polls and feature_indexes in manifest order with verification after each. Apply only the reviewed app privileges and repeat integrity checks. Validate the gateway and both replicas before resuming writes. Keep mail paused through queue review. On failure pause writes, preserve new records and follow section 8 for compatible image rollback or isolated recovery.
- [ ] Public demo requires approval for external access to this UAT dataset. Use the protected demo launcher, require HTTP 401 anonymously and 200 with tester access, check Secure session cookies, no-index and local mail capture. Close the tunnel on any failure.
