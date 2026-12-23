# Public deployment plan (prepared 2026-12-11; nothing bought, nothing deployed)

This plan moves the **existing** Docker architecture (the one running the operational CMS on this computer) to one
rented Linux server. Nothing new is introduced except what a public address needs: Caddy for HTTPS (already used in
`deploy/vps`), restic for encrypted off-site backups (run as a container), and a free external uptime check.
It replaces DEPLOYMENT_GUIDE.md section 8 as the plan of record; DEPLOYMENT_GUIDE.md stays the reference for the
alternatives (Render, several servers).

Files prepared (tested only on this computer; see section 14):
`deploy/production/compose.production.yaml` (overlay), `deploy/production/production.env.example` (settings
template, no secrets), `deploy/production/cms.sh` (server operations: secrets, init, up, status, backup, verify,
migrate, update, rollback, logs).

## 1. Architecture on the server (unchanged in shape)

```
Internet ──443/80──> Caddy (HTTPS, Let's Encrypt) ──> nginx gateway ──> PHP-FPM ×2 ──> MySQL 8 (private network)
                                                                    │                └─> Redis (rate limits; private)
                                                                    └─> S3 storage (versitygw; private)
                     email worker + scheduler (same image) ──> Brevo API (internet, server's static IPv4)
```
Only Caddy publishes ports. MySQL, Redis and storage are on Docker's `internal` network: no published port and no
route to the internet, so they cannot be reached from outside even if the firewall were open.

## 2. Measured resource usage → server size

| Measurement (this computer) | Value |
|---|---|
| Live copy, idle (2026-12-11, 8 containers) | ≈ 410 MiB RAM in total (MySQL 219 MiB, each PHP copy 38–48 MiB) |
| Memory limits of the stack (worst case) | ≈ 3.0 GiB (2 × 640 MiB PHP, 900 MiB MySQL, the rest ≤ 256 MiB each) |
| Database on disk | 212 MB (live); 139 MB for the 10,000-person synthetic set |
| Images | 1.01 GB app + 0.13 GB gateway (+ the same again for the rollback copy) |
| 100 simultaneous users (mixed workload, 2 PHP copies) | 206 req/s, p95 34 ms, 0 % errors; CPU ≈ 1.6 cores PHP + ≈ 1 core MySQL |
| 250 simultaneous users | 507 req/s, p95 48–59 ms, 0 % errors; CPU ≈ 5 cores PHP + ≈ 3 cores MySQL |

A university conference rarely has more than 50–100 people active **at the same moment** (deadline evenings,
check-in morning). Therefore:

| | vCPU | RAM | Disk | Handles (from the measurements) |
|---|---|---|---|---|
| Minimum | 2 | 4 GB | 40 GB SSD | ≈ 70–100 simultaneous users; `MYSQL_BUFFER=512M` |
| **Recommended** | **4** | **8 GB** | **80 GB SSD** | ≈ 150–200 simultaneous users, room for an update to build next to the running copy |

Disk: OS 5 GB + images 2.5 GB (+ build cache) + database and binary logs (14 days) + 14 local backups; 40 GB is
enough for years at the current size, 80 GB leaves room for uploaded papers.

## 3. Hosting options and estimated monthly cost

Prices are from third-party price lists of late 2026 (sources at the end); **check them on the provider's order page
before buying**. All include a static public IPv4 (needed for Brevo) and a firewall.

| Provider and plan | Region (latency from Nepal) | Spec | ≈ per month |
|---|---|---|---|
| **Hetzner CX33** (recommended) | Germany/Finland (≈ 150–200 ms) | 4 vCPU (shared), 8 GB, 80 GB | **≈ €9** incl. IPv4 (+ €1.80 optional provider snapshots) |
| Hetzner CPX22 | Singapore (≈ 60–90 ms) | 2 vCPU, 4 GB, 80 GB | ≈ €26–27 (prices rose sharply in 2026) |
| DigitalOcean Basic | Bangalore (≈ 40–60 ms) | 2 vCPU, 4 GB, 80 GB | ≈ $24 |
| Vultr Regular / High Performance | Mumbai or Bangalore | 2 vCPU, 4 GB | ≈ $20–24 (some regions priced differently) |

**Recommendation: Hetzner CX33 in Europe.** It is the only option with the recommended size at the lowest price;
200 ms latency is not noticeable on these pages (each page needs a few requests, all answered in < 60 ms by the
server). Choose an Indian region (DigitalOcean/Vultr, 2 vCPU/4 GB, about $24) if participants on slow mobile
connections in Nepal matter more than the price; the plan is identical.

**Other monthly costs**

| Item | Choice | ≈ per month |
|---|---|---|
| Domain | e.g. `.org`/`.com` at any registrar (≈ $10–15 a year). A university subdomain (e.g. `cms.<university>.edu.np`) costs nothing if the IT office agrees | ≈ $1 |
| Email | Brevo free plan: 300 emails a day. Starter plan (no daily limit) only if more is needed | $0 (≈ $9 if upgraded) |
| Off-site backups | Cloudflare R2 (10 GB free; backups are ≈ 5 MB a day compressed and de-duplicated) or Backblaze B2 | $0 |
| Monitoring | UptimeRobot or Better Stack free plan (`/api/health`, 1–5 min); Healthchecks.io free (backup heartbeat) | $0 |
| **Total** | Hetzner CX33 | **≈ €10–11 (about $11–12)** |
| | Indian region alternative | ≈ $25–26 |

## 4. Domain and DNS

1. Register the domain (or ask the university for a subdomain). Use a registrar with two-factor sign-in.
2. DNS: `A cms.<domain> → <server IPv4>` (and `AAAA` if the server has IPv6). TTL 300 s during the move.
3. Email DNS for the sender domain (section 8): SPF, DKIM and DMARC records exactly as Brevo shows them.
4. Optional: `CAA <domain> 0 issue "letsencrypt.org"` (only Let's Encrypt may issue certificates).

## 5. HTTPS

Caddy obtains and renews the Let's Encrypt certificate by itself (ports 80 and 443 must be reachable, DNS must point
at the server first). HTTP is redirected to HTTPS. The application refuses to start in production without an
`https://` address, and its cookies are then `Secure`, `HttpOnly`, `SameSite=Lax`. The application already sends
`Strict-Transport-Security: max-age=63072000; includeSubDomains` (seen in the rehearsal): once a browser has visited, it
refuses plain HTTP for two years, for the domain **and its subdomains**. Use a domain (or subdomain) dedicated to the
CMS if other subdomains of it still serve plain HTTP.

## 6. Production Docker configuration

`docker compose -p cms -f deploy/scalable/compose.yaml -f deploy/scalable/live.yaml
-f deploy/production/compose.production.yaml --env-file /etc/conference-cms/production.env` (cms.sh runs this).
The overlay changes only:
- adds Caddy (`https` service), ports 80/443;
- removes the gateway's local port (`!reset`), so **nothing but Caddy is published**;
- production settings for the app, worker and scheduler: `NODE_ENV=production`, `APP_URL`/`CLIENT_ORIGIN =
  https://<SITE>`, `TRUST_PROXY=1` (Caddy is the one proxy that sets the client address), Redis rate limits shared
  by both copies, `EMAIL_MODE=brevo`, `EMAIL_RECIPIENTS=open`, an empty allow-list, `BREVO_IP_VERSION=4`;
- MySQL: `root` only from inside the container (`MYSQL_ROOT_HOST=127.0.0.1`; the remote-root restriction from the
  start) and the binary log on (`MYSQL_BINLOG=log-bin=binlog`, 14 days) for point-in-time recovery.
Everything else is identical to the operational copy: resource limits, `cap_drop: ALL`, `no-new-privileges`,
log rotation, health checks, the database name and accounts, the append-only audit log.

## 7. Secure networking and firewall

- **Provider firewall** (Hetzner Cloud Firewall / DO Cloud Firewall): inbound TCP 22, 80, 443 and UDP 443 only;
  everything else dropped. Outbound open (Brevo, Let's Encrypt, updates, backups).
- **ufw on the server** (second layer): `ufw default deny incoming; ufw allow 22/tcp; ufw allow 80/tcp;
  ufw allow 443; ufw enable`. Note: Docker writes its own rules for *published* ports, which ufw does not see; this is
  why the overlay publishes only Caddy's ports. Check after start: `ss -tlnp` must show only 22, 80, 443.
- **SSH:** key only (`PasswordAuthentication no`), `PermitRootLogin prohibit-password` (or a sudo user and `no`),
  `unattended-upgrades` for security updates. The SSH port cannot be limited to your address because your ISP
  changes it.
- **MySQL/Redis/storage:** on the `private` network (`internal: true`): no published port, no internet. Redis has a
  password; MySQL `root` only inside the container; the application account has no schema rights and cannot change
  the audit log.

## 8. Email (Brevo)

1. **Static outbound IP:** the server's IPv4 is fixed for as long as the server exists (no more re-authorising
   when the home ISP changes the address). In Brevo: *Security → Authorised IPs* → add the server's IPv4; keep the
   protection on. Containers send through the server's own address; `BREVO_IP_VERSION=4` forces IPv4.
2. **Verified sender domain:** Brevo *Senders, Domains & Dedicated IPs → Domains → Add* `<domain>`; add the SPF, DKIM
   (and Brevo code) TXT records, plus `DMARC: _dmarc.<domain> TXT "v=DMARC1; p=none; rua=mailto:<you>"` (move to
   `p=quarantine` after a month of clean reports). `MAIL_FROM=Conference CMS <no-reply@<domain>>`.
3. **A new API key** for the server only (Brevo *SMTP & API → API keys*); never reuse this computer's key. It goes
   only into `/etc/conference-cms/production.env` (mode 600).
4. **Public links:** every link in every email (invitations, password reset, receipts, certificates) is built from
   `APP_URL=https://<SITE>`. Invitations already sent from this computer point to `localhost` and do not work for
   others: re-send them from the server after the move (Members → resend). `cms.sh migrate` sets
   `EMAIL_WORKER_NOT_BEFORE` to the migration time, so the server never sends this computer's old queued email.
5. **Only one place may send:** before the server's worker starts, stop this computer's live copy
   (`stop-live.bat`), and keep it stopped (section 12).

## 9. Brevo delivery webhooks

After HTTPS works: Brevo *Transactional → Settings → Webhooks → Add*:
URL `https://<SITE>/api/webhooks/brevo`; events *delivered, hard bounce, soft bounce, blocked, invalid email, error,
spam*; header `Authorization: Bearer <BREVO_WEBHOOK_SECRET>` (generated by `cms.sh secrets`; query-string tokens
stay disabled). Test: send one email to yourself; the Email log should go from "Accepted by provider" to
"Delivered".

## 10. Encrypted off-site backups

| Layer | What | Where | Kept |
|---|---|---|---|
| 1. Daily dump + files + checksums | `cms.sh backup` (cron 02:30 server time) | server `/var/backups/conference-cms` | newest 14 |
| 2. Encrypted copy off the server | restic (AES-256, run as the `restic/restic` container) inside the same `cms.sh backup` run | Cloudflare R2 or Backblaze B2 bucket in another provider | 14 daily, 8 weekly, 6 monthly |
| 3. Point in time | MySQL binary log | server | 14 days |
| 4. Optional | provider snapshots (Hetzner Backups, +20 %) | provider | 7 |

Set-up: create the bucket and an access key limited to it; `/etc/conference-cms/restic.env` (mode 600):
`RESTIC_REPOSITORY=s3:https://<account>.r2.cloudflarestorage.com/<bucket>`, `RESTIC_PASSWORD=<long random>`,
`AWS_ACCESS_KEY_ID=…`, `AWS_SECRET_ACCESS_KEY=…`; then once `docker run --rm --env-file /etc/conference-cms/restic.env
restic/restic:0.17.3 init`. **Keep `RESTIC_PASSWORD` in your password manager too: without it the off-site copy
cannot be read by anyone, including you.**
Cron: `30 2 * * * root cd /srv/conference-cms/app && deploy/production/cms.sh backup >> /var/log/cms-backup.log 2>&1`
and monthly `0 4 1 * * root … cms.sh verify >> /var/log/cms-verify.log 2>&1`.
**Restore test before launch and monthly:** `cms.sh verify` restores the newest backup into a throw-away MySQL without
network and compares tables, triggers, foreign keys and row counts with the running database. Once before launch,
also restore from the **off-site** copy (`restic restore latest --target /tmp/r`, then `cms.sh verify /tmp/r/...`).

## 11. Monitoring and alerts

| Check | Tool (free) | Alert |
|---|---|---|
| `https://<SITE>/api/health` every 1–5 min (checks database and storage) | UptimeRobot or Better Stack | email + phone app after 2 failures |
| Certificate expiry | the same service (SSL monitoring) | 14 days before |
| Daily backup ran and succeeded | Healthchecks.io: `HEALTHCHECK_URL` in production.env; cms.sh pings it only after a good run | when no ping for 26 h |
| Disk space | cron: `df` above 80 % → ping Healthchecks.io's `/fail` URL | email |
| Email failures | Email log (Communication → Email log) and Brevo's own alerts | weekly look |

Prometheus/Grafana (`--profile monitoring`) remain optional; they need someone who looks at them.

## 12. Exact deployment procedure

**A. Prepare (no downtime; this computer stays the operational CMS)**
1. Approve the purchase (section 15). Buy the server (Ubuntu 24.04 LTS, the size in section 2), the domain, set up
   the provider firewall (section 7) and SSH keys.
2. On the server: `apt update && apt -y upgrade && apt -y install git ufw unattended-upgrades ca-certificates curl`;
   ufw as in section 7. Install Docker from **Docker's own repository** (docs.docker.com/engine/install/ubuntu:
   packages `docker-ce docker-ce-cli containerd.io docker-buildx-plugin docker-compose-plugin`), **not** Ubuntu's
   `docker.io docker-compose-v2`: with those (Docker 27.5.1, Compose v2.33.0 on Ubuntu 24.04.5) `cms.sh up` stops at
   `up --wait` with "container …-worker-1 has no healthcheck configured" (the worker's check is disabled on purpose).
   Found in the Linux rehearsal of 2026-12-23 (FV-20); the rehearsal passed with Docker 29.10 and Compose v5.8.1.
   Check: `docker compose version` (v5.x or the version named in LINUX_DEPLOYMENT_VERIFICATION.md).
3. `git clone https://github.com/yukiii20/conference-project /srv/conference-cms/app`; `git checkout php-backend`
   (only after that branch is pushed, with your approval).
4. `mkdir -p /etc/conference-cms && cp deploy/production/production.env.example /etc/conference-cms/production.env
   && chmod 600 /etc/conference-cms/production.env`; set `SITE`, `MAIL_FROM`, `BREVO_API_KEY`, `HEALTHCHECK_URL`.
5. `deploy/production/cms.sh secrets` (random values), `cms.sh init` (MySQL first-start file).
6. DNS `A` record → server; wait until `dig +short cms.<domain>` shows it.
7. Set `EMAIL_WORKER_ENABLED=false` for the rehearsal, then `cms.sh up`. Check: `https://<SITE>/api/health`,
   `ss -tlnp` (only 22/80/443), a certificate from Let's Encrypt.
8. **Rehearsal on the server with a copy of today's data:** copy the newest verified backup folder from this
   computer **without its `config` folder** (it holds this computer's passwords and Brevo key):
   `scp -r %LOCALAPPDATA%\ConferenceCMS\live\backups\<newest>\{database.sql.gz,files.tar.gz,SHA256SUMS.txt}
   server:/root/migrate/`; `cms.sh migrate /root/migrate`; sign in, open each area, `cms.sh backup`,
   `cms.sh verify`, `cms.sh update` and `cms.sh rollback` once each. Then wipe the rehearsal:
   `docker compose -p cms down -v` and repeat step 5's `init`.
9. Restore test from the off-site copy (section 10).

**B. Move (planned window of about 30 minutes; announce it)**
1. This computer: `backup-live.bat`, then `stop-live.bat` (nothing can change any more; no more email from here).
2. Copy that backup (without `config`) to the server; `cms.sh migrate /root/migrate`.
3. Set `EMAIL_WORKER_ENABLED=true` (`EMAIL_WORKER_NOT_BEFORE` was set by migrate), `cms.sh up`.
4. Check: health, sign in as Super Admin and as a convenor, the conference pages, one file download, the Email log.
5. Send one email to yourself (`docker compose -p cms exec app php artisan emails:test --database=conference_cms_local
   --to=<you>`), confirm it **arrived**, and that the webhook marks it Delivered.
6. Re-send the pending invitations from the server so their links use the public address.
7. Switch on the uptime check, the backup cron and the Healthchecks.io heartbeat.
8. Keep this computer's live copy **stopped** (`ConferenceCMS-DockerLive` and `ConferenceCMS-LiveBackup` disabled)
   for two weeks as the fallback, then archive its last backup.

**C. Afterwards:** switch off the old Node site (Render + Vercel from `main`), decide the GitHub default branch,
publish the privacy notice (section 13).

## 13. Rollback

| Situation | Action | Data |
|---|---|---|
| A new code version misbehaves | `cms.sh rollback` (re-tags the `:previous` images kept by `cms.sh update`) | unchanged (updates never change the schema without a reviewed SQL file) |
| A bad change to data (deleted conference, wrong bulk action) | point-in-time recovery to just before it: newest dump + binary log to that moment, rehearsed with `scripts/test-lab/pitr-test.sh`; on the server the same commands run in the MySQL container | restored to the chosen second |
| The server is lost | new server, steps A2–A7, then `cms.sh migrate` with the newest **off-site** backup | ≤ 24 h lost (binary logs on the lost server are lost with it) |
| The move itself fails (step B) | stop the server's containers, start this computer's live copy again (`start-live.bat`); nothing on it was changed | unchanged since step B1 |

## 14. Data migration

What moves: the database `conference_cms_local` (users, conferences, submissions, reviews, registrations, audit log,
email log) and the uploaded files (S3 storage volume), from a verified backup of this computer (restore check
"identical to the live database"). `cms.sh migrate`:
1. checks the SHA-256 of `database.sql.gz` and `files.tar.gz`; refuses a server database that is not empty;
2. loads the dump as MySQL root (tables, data, the 14 triggers incl. the append-only audit log);
3. gives the application account exactly the rights it has here (SELECT, INSERT on all tables; UPDATE, DELETE on
   70 of 71 tables, not `audit_logs` — read from the live copy on 2026-12-11);
4. unpacks the files into the storage volume;
5. sets `EMAIL_WORKER_NOT_BEFORE` so no old queued email is sent, and starts everything.
Passwords of user accounts move as hashes (people keep their passwords); sessions are not valid on the new address,
so everyone signs in once.

**Rehearsed on this computer (2026-12-11, synthetic data only):** a separate project `cms-prodtest` ran the three
compose files in production mode behind Caddy (local certificate, ports 8180/8443), with a dummy Brevo key and the
worker off, then was removed with its volumes. `cms.sh secrets` → `init` → `up` → `migrate` (from the UAT baseline
backup of the test copy) → `backup` → `verify` → `status`:

| Check | Result |
|---|---|
| Start in production mode | all 9 containers healthy; `/api/health` ok over HTTPS; binlog on, 14 days |
| Migration | checksums OK; data, files and accounts restored; old-email cut-off set to the migration time |
| Migrated user signs in with the same password | 200; cookie `HttpOnly; Secure; SameSite=Lax` |
| Cross-origin write | 403 |
| Security headers | HSTS (2 years, subdomains), CSP frame-ancestors/base-uri/object-src, nosniff, SAMEORIGIN, strict referrer |
| Published ports | only Caddy (80, 443 tcp+udp); gateway, MySQL, Redis, storage none |
| MySQL accounts | `root@127.0.0.1`, `root@localhost`, app account, locked owner; **no `root@'%'`** |
| Grants after migrate | UPDATE on 70 tables, none on `audit_logs`; 14 triggers |
| Rate limits | counters in Redis (shared by both copies) |
| `cms.sh backup` / `verify` | OK; restored copy 71 tables, 14 triggers, 148 foreign keys, every row count equal |
| restic (same commands, local repository) | encrypted backup, retention, restore; checksums OK after restore |

**Not rehearsed:** Let's Encrypt (needs a public domain), Brevo delivery and the webhook (needs the real key and
domain), restic to a real S3 bucket, `cms.sh update`/`rollback` (on this computer they would re-tag the live copy's
images; they mirror `scalable.ps1 -Live update/rollback`, which were used for both releases on 2026-12-09). These are
steps A7–A9 on the server.

**Rehearsed on Linux (2026-12-23, synthetic data):** Ubuntu 24.04 userland (Docker CLI 29.10, Compose v5.8) on this
computer's engine, project `cms-rehearsal`, fresh clone: every `cms.sh` command except `update`/`rollback`, including
`schema apply ×5/adopt/verify`, `grants --apply`, `monitor alerts/full/off` and `schedule`. It found and fixed FV-17 (init
folder owner), FV-18 (grants checked one table) and FV-19 (container-stats health check); details in
CONFERENCE_FEATURES_PROGRESS.md checkpoint 24 and FINAL_RELEASE_READINESS_REPORT.md.

## 15. Privacy notice and data erasure

- **Privacy notice** (publish on the site before the first real participant; draft: `PRIVACY_NOTICE_DRAFT.md`): who runs the CMS and how to contact them; what is collected (account, submission, review, registration
  and payment records, check-in, email delivery records, IP address in the audit log); why (running the conference);
  who sees it (organisers with a role; reviewers do not see author names in blind review); processors (the hosting
  provider and its country, Brevo for email, the backup storage provider); how long (section RETENTION_AND_ERASURE.md
  §1: email log 12 months, audit log 24 months, backups 14 days to 6 months); people's rights and how to ask
  (access, correction, erasure).
- **Erasure:** procedure and tool in RETENTION_AND_ERASURE.md §2 (tested on the test copy). **Open item:** the tool
  (`scripts/db-hardening.ps1 erase-person`) is Windows PowerShell; before launch it must be ported to `cms.sh` (same
  SQL) and tested on the test copy, or each request must be run by restoring a backup on this computer, which is
  slow. Off-site backups keep an erased person until they rotate out (≤ 6 months); say so in the notice.

## 16. Decisions and approvals needed (nothing below has been done)

1. Buy: server (recommended Hetzner CX33, ≈ €9/month) and domain (≈ $10–15/year), or a university subdomain.
2. Create: Brevo sender domain + server-only API key; Cloudflare R2 (or B2) bucket; UptimeRobot and Healthchecks.io.
3. Push `php-backend` (the server clones it).
4. The move window (section 12 B) and the notice to users.
5. Switch off the old Node site afterwards.

Sources (prices, late 2026): [Hetzner Cloud pricing (cloudtally.eu)](https://cloudtally.eu/hetzner-cloud-prices),
[Hetzner price increase 2026 (aihostinglab.com)](https://aihostinglab.com/providers/hetzner/price-increase-2026/),
[Hetzner CX vs CPX 2026 (stackfreeks.com)](https://stackfreeks.com/blog/hetzner-review-2026/),
[DigitalOcean India pricing](https://www.digitalpritam.in/digitalocean-vps-india/),
[DigitalOcean s-2vcpu-4gb (cloud-mercato)](https://pcr.cloud-mercato.com/providers/digitalocean/flavors/s-2vcpu-4gb),
[Vultr pricing 2026 (cloudhim.com)](https://www.cloudhim.com/pricing-costs/vultr-pricing).

---

# Addendum (2026-12-11, afternoon): tiers, secrets, releases, CI/CD, capacity

## 17. Three hosting configurations

Capacity figures are **estimates** from this computer's measurements (i9-12900H; a shared cloud vCPU is slower, often
by half) — not guarantees. "Simultaneous users" means people actively clicking at the same moment, not accounts.

| | 1. Demonstration (minimum cost) | 2. Small real conference (**recommended**) | 3. Growing, several conferences |
|---|---|---|---|
| Server | 2 vCPU, 4 GB, 40 GB SSD | 4 vCPU, 8 GB, 80 GB SSD | 8 vCPU, 16 GB, 160 GB SSD (+ volume) |
| Example | Hetzner CX23 (EU) ≈ €5–6; or DO/Vultr 2/4 India ≈ $20–24 | Hetzner CX33 (EU) ≈ €9 | Hetzner CX43/CPX41 class ≈ €18–30 |
| Stack | same; 1 PHP copy (`APP_REPLICAS=1`), `MYSQL_BUFFER=256M`, no Grafana | same; 2 PHP copies, `MYSQL_BUFFER=512M`–`1G`, Grafana on demand | same; 3 copies, `MYSQL_BUFFER=4G`, Grafana always on, provider snapshots |
| Workload (estimate) | rehearsals, UAT, a handful of simultaneous users | one conference, ≈ 100–150 simultaneous users at the deadline peak | several conferences, ≈ 250+ simultaneous users |
| + domain, backups, email, monitoring | ≈ $1 + $0 + $0 + $0 | ≈ $1 + $0 + $0 (Brevo free 300/day) + $0 | ≈ $1 + $1–5 + $9 (Brevo without daily cap) + $0 |
| **≈ per month** | **€6–7** (EU) / $21–25 (India) | **€10–11** | **€30–45** |
| Limits | one copy: updates have a short gap; little memory headroom | one server = single point of failure (2 copies protect against a crashed process, not a failed server) | still one server: real high availability needs a second server and a managed database — out of scope |
| Upgrade path | resize in the provider panel (minutes, reboot) | resize; or move MySQL to a managed database | second server + load balancer (DEPLOYMENT_GUIDE.md option C) |

## 18. Provider comparison (budget, Docker-capable VPS)

| | Hetzner Cloud | DigitalOcean | Vultr |
|---|---|---|---|
| 4 GB / 2 vCPU class | ≈ €5–6 (EU), ≈ €26 (Singapore) | ≈ $24 | ≈ $20–24 |
| 8 GB / 4 vCPU class | ≈ €9 (CX33, EU) | ≈ $48 | ≈ $40–48 |
| Transfer included | 20 TB (EU), 1 TB (SG) | 4–5 TB | 3–5 TB |
| Static IPv4 / IPv6 | yes (IPv4 ≈ €0.50) / yes | yes / yes | yes / yes |
| Regions near Nepal | Singapore (expensive) | Bangalore | Mumbai, Bangalore, Singapore |
| Backups / snapshots | +20 % / per GB | +20 % / per GB | +20 % / per GB |
| Firewall | Cloud Firewall (free) | Cloud Firewall (free) | Firewall groups (free) |
| Notes | cheapest by far in EU; 2026 price rises outside EU | simplest panel, $200 trial credit common | widest India coverage |

Latency: EU ≈ 150–200 ms from Kathmandu, India ≈ 40–60 ms, Singapore ≈ 60–90 ms. Each page needs a few requests
answered in < 60 ms by the server, so EU is usable; choose India if most users are on slow mobile connections.
Prices from late-2026 third-party lists (sources in §16): **check the provider's own page before buying.**

## 19. Production secrets

| Secret | Where on the server | Generated by | Rotation |
|---|---|---|---|
| `SESSION_SECRET` | `/etc/conference-cms/production.env` (root, 0600) | `cms.sh secrets` | rotating signs everyone out; do it only after a suspected leak |
| `DB_PASSWORD`, `MYSQL_ROOT_PASSWORD` | same + inside MySQL | `cms.sh secrets` + `cms.sh init` | change in MySQL (`ALTER USER`) and in the env file together, then `cms.sh up` |
| `REDIS_PASSWORD`, `S3_SECRET` | same | `cms.sh secrets` | change and `cms.sh up` (Redis holds only counters; storage key is read at start) |
| `BREVO_API_KEY` | same | Brevo (server-only key) | new key in Brevo, update, `cms.sh up`, delete old key |
| `BREVO_WEBHOOK_SECRET` | same + Brevo webhook header | `cms.sh secrets` | change both together |
| `RESTIC_PASSWORD` + bucket key | `/etc/conference-cms/restic.env` (0600) **and** the owner's password manager | owner | bucket key: any time; restic password: `restic key add/remove` |
| Grafana admin password | env file (`GRAFANA_PASSWORD`) | owner | Grafana UI |
| SSH keys | owner's computer | owner | add new key, remove old from `authorized_keys` |

Rules (already true in the code): secrets are read from the environment at container start, never built into images
(`.dockerignore` is an allow-list and excludes every `.env*`); the Laravel config cache is written at start inside the container (0600) and
never committed; logs never print secrets (passwords and tokens are not logged; email bodies are not logged). Each
environment has its own values (this computer's live, test copy, lab and the server share nothing). Recovery depends
on: the env file (backed up **outside** the restic repository, in the password manager) and the restic password.
There is no application encryption key to rotate (no encrypted columns; passwords are bcrypt hashes, tokens SHA-256).
Open items from before: rotate the secret pair in pushed commit 609530b if still used anywhere (Render/Aiven) — owner.

## 20. Release and rollback process (server)

1. **Identify:** release = a commit on `php-backend` (tag `release-YYYYMMDD`); image tag = commit id.
2. **Verify before:** CI green (frontend lint/types/tests/build, PHPUnit, route inventory, `composer audit`, image
   build + start + Trivy HIGH/CRITICAL); lab browser suite and contract suite on this computer for larger changes.
3. **Database changes** are reviewed SQL files in `database-schema/changes/` (CONTRIBUTING.md), additive only, applied
   **separately** before the image (`cms.sh backup` first); the old image must still work with the new schema, so a
   rollback of the image never needs a schema rollback.
4. **Release:** `cms.sh update` (backup → keep `:previous` → build → start new copies → health). Short gaps are possible
   while containers are replaced; announce a 5-minute window for releases during a conference. Zero downtime is not
   promised.
5. **After:** health, sign-in as an organiser, Email log, `cms.sh status`; watch alerts for 30 minutes.
6. **Roll back when:** health fails, 5xx above 2 % for 5 minutes, a main workflow broken. `cms.sh rollback`.

| Failure | Rollback |
|---|---|
| Application image | `cms.sh rollback` (previous image; data untouched) |
| Configuration (env) | restore the previous env file copy (`production.env.<date>` kept before each change), `cms.sh up` |
| Database change | additive changes are left in place; if a change is wrong, a reviewed reverse SQL file; data damage → PITR (§13) |
| Email worker | `docker compose … stop worker` (mail waits in the queue, nothing lost), fix, start |
| Gateway / Caddy config | previous image or file, `cms.sh up` |
| Redis | restart; only counters are lost |
| File storage | restore `files.tar.gz` of the last backup into the volume (`cms.sh migrate` logic; manual step) |

## 21. CI/CD (future; nothing activated)

Today (GitHub Actions `ci.yml`, all branches and pull requests, read-only token): frontend lint/types/unit/build;
Node reference types/lint; PHP lint, PHPUnit, route inventory, `composer audit`; production image build, start and
Trivy scan; compose validation. **Note:** `composer audit` reported 13 new advisories (11/24–12/09) against the pushed
lock file, so CI will fail on the next run until the dependency update (local commit) is pushed.
Additions proposed: `npm audit --omit=dev` (frontend); Dependabot alerts + secret scanning (owner's settings);
a manually triggered `release` workflow (`workflow_dispatch`, protected `production` environment with required
reviewer = owner) that builds the image, runs the checks, and only then deploys over SSH with a deploy key limited to
`cms.sh update`. No automatic deployment of branches; pull requests from forks never receive secrets (GitHub default;
keep `pull_request`, never `pull_request_target`). Create the deploy key only when the server exists.

## 22. Capacity assessment (from existing evidence; no new load test)

| Evidence (test copy, 2 copies, this computer) | Value |
|---|---|
| 100 simultaneous simulated users | 206 req/s, p95 34 ms, 0 errors; CPU ≈ 1.6 cores PHP + 1 core MySQL |
| 250 simultaneous simulated users | 507 req/s, p95 48–59 ms, 0 errors; CPU ≈ 5 cores PHP + 3 cores MySQL |
| 10× data (50k users, 200k registrations, 1M audit rows) | key queries still indexed (DATABASE_BENCHMARK_REPORT.md) |

Bottleneck order: PHP CPU first, then MySQL CPU; memory is not the limit (≤ 640 MiB per copy at 250 users). On a
4-vCPU cloud server expect roughly a third to a half of the local throughput. More **copies** help only if CPU is
free (`PhpQueueing` alert with idle CPU); more **CPU** helps when copies are busy; more **memory** helps MySQL once the
database exceeds the buffer pool (today 4.6 MB). Database scaling (managed MySQL, read replicas) is not needed below
several hundred simultaneous users. Requests per second do not translate into a number of people: a reviewer reading a
paper costs little, a deadline-evening upload a lot.
