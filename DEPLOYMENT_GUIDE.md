# Deployment guide

**Part 1 is the procedure of record for the public Linux server (2026-12-26).** Nothing has been bought or deployed.
Every step marked **APPROVAL** needs your explicit go-ahead at that moment. Commands run on the server as your admin
user with `sudo`, from `/srv/conference-cms/app`, unless marked **(this computer)**. `cms.sh` means
`deploy/production/cms.sh`. Part 2 (appendix) is the earlier material, kept for the alternatives (Render, several
servers); where it differs, Part 1 applies.

Related guides: SERVER_SETUP_GUIDE.md (Linux hardening), DOMAIN_DNS_HTTPS_GUIDE.md, EMAIL_PRODUCTION_GUIDE.md,
DATABASE_DEPLOYMENT_GUIDE.md, DISASTER_RECOVERY.md, MONITORING_AND_ALERTING.md, PRODUCTION_SECURITY_CHECKLIST.md,
HOSTING_COST_COMPARISON.md, SEO_PRODUCTION_CHECKLIST.md.

# Part 1 — Final production deployment procedure

## Stage A — Prepare (no effect on the running CMS on this computer)

**1. Select the server — APPROVAL (purchase).** HOSTING_COST_COMPARISON.md §6: Ubuntu 24.04 LTS, 2 vCPU / 4 GB /
80 GB (Vultr, Mumbai or Bangalore) or Hetzner CX33 if orderable; your SSH key added at creation; provider firewall
TCP 22/80/443 + UDP 443. *Rollback:* destroy the server (nothing is on it yet).

**2. Register the domain — APPROVAL (purchase, DNS).** DOMAIN_DNS_HTTPS_GUIDE.md §1–2. Create the `A` record for the
chosen host name now (TTL 300 s) so the certificate can be issued in step 12; `www.` only if wanted.
*Rollback:* delete the record.

**3. Connect through SSH.** **(this computer)** `ssh root@<server-ip>` with your key; then SERVER_SETUP_GUIDE.md §2
(personal admin user; keep two sessions open).

**4. Secure the server.** SERVER_SETUP_GUIDE.md §3–§6 (keys only, no root login, ufw 22/80/443, fail2ban, automatic
security updates). *Rollback:* the still-open session or the provider's web console; remove
`/etc/ssh/sshd_config.d/10-conference-cms.conf` and `systemctl reload ssh`.

**5. Install Docker** from Docker's repository: SERVER_SETUP_GUIDE.md §7 (`docker compose version` v5.x).
*Rollback:* `apt purge docker-ce docker-ce-cli containerd.io docker-compose-plugin`.

**6. Retrieve the verified release — APPROVAL (push, if the release is made by CI).**
```bash
sudo git clone https://github.com/yukiii20/conference-project /srv/conference-cms/app
cd /srv/conference-cms/app && sudo git checkout <verified commit>        # FINAL_DEPLOYMENT_HANDOVER.md §2
```
Images — use the scanned ones, not a new build (L-1). Either GitHub *Actions → Release images → Run workflow* with
the verified commit (after the push), download the artifact; or **(this computer)**:
`docker save conference-cms:<final tag> -o app.tar`, `docker save conference-cms-gateway:<final tag> -o gateway.tar`,
`sha256sum app.tar gateway.tar > SHA256SUMS.txt` (Git Bash), then `ssh <you>@<server-ip> mkdir -p release migrate` and
`scp app.tar gateway.tar SHA256SUMS.txt <you>@<server-ip>:release/`.
On the server:
```bash
sudo mkdir -p /root/release && sudo mv ~/release/* /root/release/ && cd /root/release && sudo sha256sum -c SHA256SUMS.txt
sudo docker load -i app.tar && sudo docker load -i gateway.tar
sudo docker tag conference-cms:<final tag> conference-cms:local && sudo docker tag conference-cms-gateway:<final tag> conference-cms-gateway:local
export CMS_NO_BUILD=1        # from here on, every cms.sh command starts these images instead of building (sudo -E keeps it)
```
*Rollback:* `docker image rm` the loaded images.

**7. Configure production secrets.** SERVER_SETUP_GUIDE.md §8–§9:
```bash
sudo install -d -m 700 /etc/conference-cms /var/backups/conference-cms
sudo install -m 600 deploy/production/production.env.example /etc/conference-cms/production.env
sudo nano /etc/conference-cms/production.env     # SITE, SITE_ALIASES, MAIL_FROM, BREVO_API_KEY (new server key),
                                                 # HEALTHCHECK_URL, EMAIL_WORKER_ENABLED=false for now, sizes (§2 of
                                                 # HOSTING_COST_COMPARISON.md: APP_REPLICAS, MYSQL_BUFFER, MYSQL_MEM_LIMIT)
sudo -E deploy/production/cms.sh secrets
```
Copy the filled file into your password manager. *Rollback:* edit the file; nothing runs yet.

**8. Configure MySQL, Redis and storage.** `sudo -E deploy/production/cms.sh init` (MySQL first-start file: database,
locked owner account, application account; Redis and storage take their passwords from production.env; all three stay
on the internal network). *Rollback:* `sudo rm -r /srv/conference-cms/init` before step 9.

**9. Start the empty stack once** (proves the server, the images and HTTPS before any data moves):
```bash
sudo -E deploy/production/cms.sh up          # all containers healthy, binary log 14 days, /api/health over HTTPS
sudo ss -tlnp                                 # only 22, 80, 443
```
*Rollback:* `sudo -E deploy/production/cms.sh stop`.

## Stage B — Move the data (planned window ≈ 30 minutes; announce it)

**10. Restore or migrate the verified database — APPROVAL (live backup, move window).**
**(this computer)** `backup-live.bat` (verified backup), then `stop-live.bat` (nothing changes and nothing is sent
from here any more). Copy that backup **without its `config` folder** (it holds this computer's passwords):
in PowerShell `$b = "$env:LOCALAPPDATA\ConferenceCMS\live\backups\<newest>"`, then
`scp "$b\database.sql.gz" "$b\files.tar.gz" "$b\SHA256SUMS.txt" <you>@<server-ip>:migrate/`.
On the server:
```bash
sudo mkdir -p /root/migrate && sudo mv ~/migrate/* /root/migrate/
sudo -E deploy/production/cms.sh migrate /root/migrate     # checksums, restore, grants, monitoring accounts, files, e-mail cut-off
sudo -E deploy/production/cms.sh status
```
*Rollback:* `cms.sh stop` on the server and `start-live.bat` on this computer (unchanged since the backup).

**11. Apply approved schema changes — APPROVAL (one per change)** and **approved database permissions — APPROVAL.**
DATABASE_DEPLOYMENT_GUIDE.md §4: Path A (already applied on live before the move: `cms.sh schema status` says 7 of
7; `cms.sh grants` reports "exactly as app-privileges.txt") or Path B (five `cms.sh schema apply next`, `adopt`,
`verify`, `grants --apply`). *Rollback:* DATABASE_DEPLOYMENT_GUIDE.md §6.

**12. Start the application.** Set `EMAIL_WORKER_ENABLED=true` in production.env (`EMAIL_WORKER_NOT_BEFORE` was set by
migrate), then:
```bash
sudo -E deploy/production/cms.sh up && sudo -E deploy/production/cms.sh health
```
*Rollback:* `EMAIL_WORKER_ENABLED=false` + `cms.sh up` (mail waits in the queue); or back to this computer (step 10).

**13. DNS and HTTPS.** DOMAIN_DNS_HTTPS_GUIDE.md §4 checks: http → https, aliases → canonical, certificate issuer
Let's Encrypt, `/api/health` `{"ok":true}`. *Rollback:* DNS back (if a previous site existed) — none today.

**14. Configure Brevo — APPROVAL (DNS records, new key, IP).** EMAIL_PRODUCTION_GUIDE.md §2–§3: sender domain with
SPF/DKIM/DMARC, server key, server IPv4 authorised, webhook with the Bearer secret. *Rollback:* remove the key in
Brevo; `EMAIL_WORKER_ENABLED=false`.

**15. Configure backup storage — APPROVAL (bucket account).** Create the R2/B2 bucket and a key limited to it;
`/etc/conference-cms/restic.env` (600) as in PUBLIC_DEPLOYMENT_PLAN.md §10; once:
`sudo docker run --rm --env-file /etc/conference-cms/restic.env restic/restic:0.17.3 init`; then
```bash
sudo -E deploy/production/cms.sh backup && sudo -E deploy/production/cms.sh verify
sudo -E deploy/production/cms.sh schedule      # cron: backup 02:30, verify Sunday 04:00, health every 5 min, disk hourly
```
Restore test from the off-site copy (DISASTER_RECOVERY.md "Full server recovery" step 3, into `/tmp/r`, then
`cms.sh verify /tmp/r/backups/<ts>`). *Rollback:* remove `restic.env` (local backups continue).

**16. Enable monitoring.** External uptime check + certificate expiry + Healthchecks.io heartbeat (MONITORING_AND_ALERTING.md
§8); optional `sudo -E deploy/production/cms.sh monitor alerts` (Prometheus rules, 528 MB). *Rollback:* `cms.sh monitor off`.

## Stage C — Verify and open

**17. Production smoke tests.**
```bash
sudo -E deploy/production/cms.sh health && sudo -E deploy/production/cms.sh email && sudo -E deploy/production/cms.sh grants
curl -sI https://<SITE>/ | grep -iE "strict-transport|content-security|x-frame"        # security headers
curl -s -o /dev/null -w '%{http_code}\n' https://<SITE>/c/does-not-exist               # 404
curl -s https://<SITE>/robots.txt                                                      # "Disallow: /" while SEO_INDEXING=false
```
In a browser: home, a conference page, sign-in, one private file download as its owner, a ticket QR, a certificate
verification link; the synthetic-data check in PRODUCTION_SECURITY_CHECKLIST.md §4. *Rollback:* step 12/10.

**18. Verify administrator access.** Sign in at `https://<SITE>/super-admin/login` with the existing Super Admin account
(migrated with its password hash), open Users and the Email log; sign in as a convenor. Re-send pending invitations so
their links use the public address.

**19. Send one individually approved test e-mail — APPROVAL ("real e-mail").**
`sudo docker compose -p cms exec app php artisan emails:test --database=conference_cms_local --to=<your address>`;
confirm inbox delivery, SPF/DKIM/DMARC pass, and "Delivered" in the Email log (webhook).

**20. Enable public access — APPROVAL ("go live").** Announce the address; keep this computer's live copy stopped
(and its `ConferenceCMS-DockerLive` / `ConferenceCMS-LiveBackup` tasks disabled) for two weeks as the fallback; publish
the privacy notice and terms (PRIVACY_NOTICE_DRAFT.md, TERMS_OF_USE_DRAFT.md, after the university's review).
*Rollback:* stop the server's containers, `start-live.bat` here (data since the move would have to be carried back by
a backup — decide before going back).

**21. Enable SEO indexing — APPROVAL ("public indexing"), only after 17–20.** SEO_PRODUCTION_CHECKLIST.md:
`SEO_INDEXING=true` in production.env, `cms.sh up`, check robots/sitemap/canonical, Google Search Console (DNS TXT),
submit the sitemap. *Rollback:* `SEO_INDEXING=false`, `cms.sh up`; remove the sitemap in Search Console.

## Later releases and rollback

| Action | Command |
|---|---|
| Release a new verified version | CI green → *Release images* workflow (or `docker save` here) → copy to `/root/release` → `sudo -E deploy/production/cms.sh release /root/release` (backup, keeps `:previous` and `:pre-<time>`, loads, restarts) |
| Roll back the application | `sudo -E deploy/production/cms.sh rollback` (to `:previous`) or `rollback pre-<time>`; only app/worker/scheduler/gateway restart |
| Roll back a schema change | DATABASE_DEPLOYMENT_GUIDE.md §6 |
| Recover data / the whole server | DISASTER_RECOVERY.md (public server section) |

Prevent accidental old deployments: Vercel builds are disabled for every release branch (`vercel.json`), the Render
blueprint has `autoDeploy: false`, and the old Node services follow `main` only — switch them off after the move
(REMAINING_TASKS.md).

# Part 2 — Appendix: earlier deployment notes (2026-12-04 … 12-16)

Status 2026-12-04: the production image is built and tested on this computer, including https, secure cookies, the first
administrator and an empty production database. **Nothing is deployed publicly**, and no real domain, real server or real
email domain has been tested.

## 1. Which option

| | A. One small server | B. Render | C. Several servers |
|---|---|---|---|
| For | One organisation, a few conferences | No server to look after | Hundreds of people at once, every day |
| You run | `deploy/vps` (Docker) | `render.yaml` | The same image behind a load balancer, with managed MySQL, Redis and S3 storage |
| Estimated cost per month | 6-20 EUR | 30-45 USD | 150 USD or more |
| Single point of failure | The server | Database plan | None, if every part has a standby |

**Recommendation: A.** In the load test, one copy answered 196 requests per second for 100 people at once.
Minimum: 2 processors, 4 GB memory, 40 GB disk.

Prices found on 2026-12-04; check them before buying:
- Server with 4 GB (Hetzner CX23): about 6 EUR, but often sold out; the next plan was about 20 EUR.
- Render: web service with 2 GB 25 USD; disk 0.25 USD per GB. The 7 USD plan has 512 MB, which is too little. A free service
  sleeps and stops the email worker.
- Aiven MySQL: from 5 USD. **The free MySQL plan has ended for new databases.** Aiven does not say what happens to existing
  free ones: if your old site uses one, sign in at Aiven and export it.
- Brevo: 300 emails a day free; from 9 USD without the daily limit.
- Cloudflare R2 storage: 10 GB free. Domain name: roughly 10-15 USD a year.

## 2. Before you start
1. A domain name.
2. In Brevo, verify your own sender domain and add the SPF, DKIM and DMARC records it shows. A gmail.com sender may land in spam.
3. A new Brevo key for this server, not the one on this computer. In Brevo, *Security > Authorised IPs*: add the server's
   fixed IPv4 address (keep the protection on; `EMAIL_TROUBLESHOOTING.md` section 1).

## 3. Option A: one server, step by step
1. Point the domain at the server's address. Open only ports 22, 80 and 443 in its firewall. Install Docker.
2. On this computer, copy `deploy/vps/.env.example` to `deploy/vps/.env` and fill it in. Then, in Git Bash, create the empty
   database file: `bash scripts/test-lab/lab.sh production-sql`.
3. Copy the project folder to the server, including `deploy/vps/.env` and `deploy/vps/init`, but not `backend-php/.env*`.
4. On the server: `chmod 600 deploy/vps/.env`, then `cd deploy/vps && docker compose up -d --build`. The https certificate
   is created automatically.
5. First administrator (asks for a password):
   `docker compose exec app php artisan cms:create-super-admin --database=conference_cms`
6. Check `https://your-domain/api/health`, sign in, and check email without sending: `docker compose exec app php artisan
   emails:check --provider`. Then send one email to yourself: `docker compose exec app php artisan emails:test --database=conference_cms --to=you@...`
   and confirm it **arrived** (Brevo accepting it is not proof).
7. Optional, for Delivered/Bounced on the email page: set `BREVO_WEBHOOK_SECRET` (24+ characters) and create the Brevo
   webhook to `https://your-domain/api/webhooks/brevo` (`EMAIL_SYSTEM_GUIDE.md` sections 8–9).
8. Daily backup of the two volumes `cms_mysql-data` (with `mysqldump`) and `cms_files`, copied to another place. Test one restore.

**Update:** copy the new code, `docker compose up -d --build`. **Roll back:** put the earlier code back and repeat. The
database does not change with an update.

## 4. Option B: Render
Create a Blueprint from `render.yaml` (new service `conference-cms`; the old Node service is not touched), fill in the
settings it asks for, deploy by hand, and create the administrator in the service's shell. Load the database file from step
2 above into the MySQL service first. Use S3/R2 storage (`docs/cloudflare-r2-setup.md`); files on Render's own disk are lost
on every deploy.

**`vercel.json` still points to the old Node service on purpose.** The live site uses it. The new image serves the website
itself, so Vercel is no longer needed: move the domain to the new service, and delete the Vercel project once it works.

## 5. Option C: several servers
Same image on each server with `RATE_LIMIT_STORE=redis`, `REDIS_HOST`, `STORAGE_DRIVER=s3` and one shared MySQL. The local
Docker environment is the working example (`deploy/scalable/compose.yaml`). Run the scheduler and email worker once (more are
safe). Put a CDN only in front of `/assets/`. `TRUST_PROXY` is the number of proxies in front of the application.

## 6. Settings that must be right
`Env` refuses to start in production with a weak `SESSION_SECRET`, a non-https address, a test database, or no shared rate
limits. `EMAIL_ALLOWED_RECIPIENTS` stays empty in production. `APP_URL` is the public https address: every link in every
email is built from it (a trailing slash is removed). Full list: `backend-php/.env.example`.

**Moving email from this computer to the server:** only one place may send. Before the server's worker starts, stop the
local worker (`stop-live.bat`, or set `EMAIL_WORKER_ENABLED=false` in `live.env` and `restart-live.bat`). Links in email
already sent from this computer point to `localhost` and do not work for other people; send new invitations from the
server. Email queued on this computer is not copied to the server's queue unless you move the database.

## 7. Still to do on the real server
Load test, restore test, monitoring alerts (poll `/api/health`), and a rollback rehearsal.

## 8. Public deployment plan (prepared 2026-12-06; superseded 2026-12-11 by PUBLIC_DEPLOYMENT_PLAN.md)

> The current plan of record, for the existing Docker stack with `deploy/production/`, is **PUBLIC_DEPLOYMENT_PLAN.md**.
> This section is kept for reference.

### 8.1 Mandatory before real participants use it

| Item | Requirement | How (in this project) |
|---|---|---|
| Server | 2 vCPU, 4 GB RAM, 40 GB SSD, Ubuntu 24.04 LTS, Docker. Enough for a university conference (this computer handled 196 req/s at p95 43 ms with one copy). About 6–12 EUR/month | Option A, `deploy/vps/compose.yaml` (Caddy + one app container + MySQL) |
| Domain | e.g. `cms.<your-domain>`; DNS `A` record to the server's IPv4 (and `AAAA` if it has IPv6) | registrar's DNS page |
| HTTPS | automatic Let's Encrypt certificate and renewal by Caddy; HTTP redirected to HTTPS | `SITE=cms.<domain>` in `deploy/vps/.env` |
| Production settings | `NODE_ENV=production`, `APP_URL=https://cms.<domain>` (every emailed link uses it), `CLIENT_ORIGIN` the same origin, strong random `SESSION_SECRET`, `CRON_SECRET`, `RATE_LIMIT_STORE` shared, `EMAIL_MODE=brevo`, `MAIL_FROM` on your own domain, `EMAIL_ALLOWED_RECIPIENTS` empty, `EMAIL_DAILY_LIMIT` = your plan | `deploy/vps/.env.example`, `backend-php/.env.example`; the application refuses to start with weak or test settings |
| Brevo | a **new** API key for the server; the server's **static public IPv4** in *Security > Authorised IPs* (servers keep their IP; no rotation problem); your sender domain verified with SPF, DKIM, DMARC | section 2 |
| Email links | public `APP_URL`; invitations sent from the server, not from this computer (`localhost` links do not work for others) | |
| Firewall | inbound only 22 (SSH, keys only, no passwords), 80, 443. MySQL, Redis and storage never published | cloud firewall + `ufw` |
| Database | not reachable from the internet; application account without schema rights, audit log append-only (as now); root password only in `.env` (0600) | `deploy/vps/init` from `lab.sh production-sql` |
| Backups | daily dump + files, 7 daily / 4 weekly / 3 monthly, **off the server** (object storage in another region or another provider), one restore test before launch and monthly | `deploy/backup.sh`, `deploy/restore.md` |
| Monitoring | external uptime check of `https://cms.<domain>/api/health` every minute with email/SMS alert; disk-space alert | any free uptime service |
| Rollback | keep the previous image tag; `docker compose up -d` with it; database changes are additive only (`CONTRIBUTING.md`); backup before every update | section 3 "Update/Roll back" |
| Data protection | privacy notice for participants; only organisers with a role see personal data (as built) | |

### 8.2 Brevo webhook (delivered / bounced), after HTTPS works

1. Generate a 24+ character secret; set `BREVO_WEBHOOK_SECRET` on the server and restart.
2. Brevo > Transactional > Settings > Webhooks > add `https://cms.<domain>/api/webhooks/brevo`, events delivered, hard
   bounce, blocked, invalid email, error; header `Authorization: Bearer <secret>` (keep `BREVO_WEBHOOK_ALLOW_QUERY_TOKEN=false`).
3. Send one test email; the email page should move it from "Accepted by provider" to "Delivered".

### 8.3 Optional, later

| Improvement | When it is worth it |
|---|---|
| Second application copy behind nginx (`deploy/scalable` design) with Redis | above ~150 simultaneous active users, or for zero-downtime updates |
| S3-compatible file storage (Cloudflare R2, `docs/cloudflare-r2-setup.md`) | several servers, or to keep files off the server disk |
| Managed MySQL with automatic backups | when nobody can look after the server's database |
| Grafana/Prometheus on the server (`deploy/scalable/monitoring`) | when someone will actually watch it |
| CDN for `/assets/` | many visitors far away |
| Brevo paid plan | more than 300 emails a day |

### 8.4 Moving from this computer to the server

Back up the live copy (`backup-live.bat`), restore that database on the server (`deploy/restore.md`), copy the files,
stop the email worker here **before** starting it there (only one place may send), then resend invitations from the
server so their links use the public address.

## 9. Conference features and the Linux server (2026-12-16; prepared, not run on Linux)

The server runbook is PUBLIC_DEPLOYMENT_PLAN.md with `deploy/production/cms.sh`. New since 2026-12-11:

| Task | Linux (server) | Windows (this computer, existing) |
|---|---|---|
| start / stop / restart | `cms.sh up` / `cms.sh stop` / `cms.sh restart [service]` | `start-scalable.bat`, `scripts\scalable.ps1 -Live …` |
| health (exit code for cron) | `cms.sh health` | `scripts\scalable.ps1 -Live status` |
| logs | `cms.sh logs [service]` | `docker compose … logs` |
| backup / verify a backup | `cms.sh backup` / `cms.sh verify [dir]` | `backup-live.bat` |
| restore onto a new server | `cms.sh migrate DIR` (once) | DISASTER_RECOVERY.md |
| e-mail queue (read only) | `cms.sh email` | Grafana e-mail panels |
| update / roll back the application | `cms.sh update` / `cms.sh rollback` | `scripts\scalable.ps1 -Live update / rollback` |
| schema changes | `CMS_CHANGE_APPROVED=<id> cms.sh schema apply next` (status, precheck, verify, rollback last) | `bash scripts/db-changes.sh --container cms-live-mysql-1 conference_cms_local …` |
| application account rights | `cms.sh grants [--apply]` (database-schema/app-privileges.txt) | `scripts\db-hardening.ps1 -Live delete-narrow / feature-grants` |
| monitoring accounts | `cms.sh monitor-accounts` (required by compose.production.yaml) | `scripts\db-hardening.ps1 -Live monitor-account` |
| optional monitoring (2026-12-19) | `cms.sh monitor alerts` (528 MB, no Grafana) / `monitor full` / `monitor status` / `monitor off` (MONITORING_AND_ALERTING.md §7) | "Open Grafana" (`-Live start -Monitoring`); "Restart CMS" stops it |
| scheduled jobs | `cms.sh schedule` → /etc/cron.d/conference-cms (backup 02:30, verify Sunday 04:00, health every 5 min, disk hourly) + logrotate | Windows Task Scheduler (existing) |

Windows-only pieces that have no server role: `.bat` launchers, Task Scheduler entries, Docker Desktop and WSL,
XAMPP (unrelated, never used by the CMS), `%LOCALAPPDATA%` backup folders (server: `/var/backups/conference-cms`
plus encrypted off-site copies with restic). The Windows scripts stay as they are.

Fixed on 2026-12-16 before any server use:
- `cms.sh migrate` granted UPDATE and DELETE on every table, which would have undone the 2026-12-11 DELETE
  narrowing. It now applies `cms.sh grants --apply`.
- the server template had no restricted monitoring accounts, so the exporter and Grafana would have used the
  application account. They are now required.
- `cms.sh up/update` refuse a placeholder, local or IP `SITE`, because APP_URL = `https://SITE` is printed into
  certificates.

Fixed on 2026-12-19 (FINAL_ENGINEERING_REVIEW.md addendum A-5, A-6):
- nothing on the server set `METRICS_LOG`, so with monitoring the web alerts would never fire, and setting it by hand
  without the log exporter stops the gateway. `cms.sh monitor` now does both in the safe order.
- `GRAFANA_PASSWORD` stayed empty on the server (Grafana's default admin password). `cms.sh secrets` fills it now.
- monitoring images and the storage image are pinned to tested digests (`compose.production.yaml`, `compose.yaml`).

HTTPS: Caddy obtains and renews the Let's Encrypt certificate itself (ports 80 and 443 open, DNS A/AAAA record for
SITE). Nothing to schedule; check expiry with `curl -vI https://SITE 2>&1 | grep expire`. The session cookie is HttpOnly,
SameSite=Lax and Secure in production mode (`NODE_ENV=production` on the server), `TRUST_PROXY=1` behind Caddy, and `CLIENT_ORIGIN = APP_URL` (CORS and origin check). Camera scanning works on
the HTTPS address. E-mail on the server: PUBLIC_DEPLOYMENT_PLAN.md §8–9 (verified sender domain with SPF, DKIM and
DMARC, Brevo IP allow-list = the server's fixed address, delivery webhook on HTTPS); queue protections unchanged
(daily limit; each message is claimed by one worker and a send with an uncertain outcome is never retried
automatically, EMAIL_SYSTEM_GUIDE.md; per-action limits such as 3 ticket e-mails per hour; `EMAIL_WORKER_NOT_BEFORE`
holds old mail after a migration).
