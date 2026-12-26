# Public hosting checklist

Prepared 2026-12-23, updated 2026-12-26 (step-by-step: DEPLOYMENT_GUIDE.md Part 1, SERVER_SETUP_GUIDE.md). **Nothing is bought, registered or deployed.** This is the tick list for the day the owner
approves public hosting. The plan of record, with the exact commands, is PUBLIC_DEPLOYMENT_PLAN.md (§ numbers below);
the server tool is `deploy/production/cms.sh`. Every box stays empty until it is done on the real server. Items that
cost money or change external accounts need the owner's approval (marked **$** or **APPROVAL**).

Status key:
- *rehearsed* = run on this computer in an isolated Linux rehearsal (2026-12-23);
- *prepared* = written and reviewed, never run;
- *owner* = only the owner can do it.

## A. Server and operating system

- [ ] **$ APPROVAL** Server: Ubuntu 24.04 LTS, 2 vCPU, 4 GB RAM (8 GB if monitoring runs all the time), 40–80 GB SSD,
      a fixed public IPv4 (needed for Brevo's IP allow-list); provider in another place than the backups (§2–3, §18). *owner*
- [ ] Docker Engine and the Compose plugin from **Docker's own apt repository** (`docker-ce`, `docker-compose-plugin`),
      not Ubuntu's `docker.io`/`docker-compose-v2` (Compose v2.33.0 fails `cms.sh up`: FV-20); tested with Docker 29.10
      and Compose v5.8.1 (§12 step 2). *rehearsed*
- [ ] Automatic start: Docker enabled at boot (`systemctl enable docker`); every service has `restart: unless-stopped`
      (compose files), so the stack returns after a reboot. Test one reboot. *prepared*
- [ ] Time zone UTC; NTP on (`timedatectl`). *prepared*

## B. Server security

- [ ] SSH with keys only; password login off; root login off; a personal sudo user (§7). *prepared*
- [ ] Firewall: provider firewall + `ufw`, inbound only 22, 80, 443 (§7). MySQL, Redis, storage, Prometheus and
      Grafana are never published (they listen on the internal Docker network only; checked in the rehearsal: only
      Caddy publishes a port). *rehearsed (ports)*
- [ ] `unattended-upgrades` for security updates; a monthly reboot window (§7). *prepared*
- [ ] Optional: fail2ban for SSH. *prepared*
- [ ] Production secrets file `/etc/conference-cms/production.env`, mode 600, owned by root; `cms.sh secrets` fills
      every empty random value (§19). *rehearsed*

## C. Domain, DNS and HTTPS

- [ ] **$ APPROVAL** Domain name registered (§4). *owner*
- [ ] **APPROVAL** DNS: `A` record (and `AAAA` if IPv6) for the chosen host name to the server; one canonical host name,
      the other (`www.`) redirected (§4; SEO_PRODUCTION_CHECKLIST.md A). *owner*
- [ ] `SITE=<host name>` in production.env (so `APP_URL` and `CLIENT_ORIGIN` = `https://<host name>`); `cms.sh up`
      refuses a placeholder, local or IP address. *rehearsed (refusal)*
- [ ] HTTPS certificate from Let's Encrypt, obtained and renewed by Caddy automatically (ports 80 and 443 open);
      `http://` redirects to `https://`; HSTS sent (§5). *rehearsed with Caddy's local certificate; Let's Encrypt not yet*
- [x] Caddy image pinned to the tested digest (2.11.9, 2026-12-26); MySQL 8.0.46 and Redis 7.4.12 pinned too; `www.`
      and other names redirect to the canonical address with `SITE_ALIASES` (DOMAIN_DNS_HTTPS_GUIDE.md). *rehearsed*

## D. Web server, application and data services

- [ ] Gateway: the `conference-cms-gateway` image (nginx) behind Caddy, with `TRUST_PROXY=1` (§6). Security headers
      (CSP, HSTS, X-Frame-Options SAMEORIGIN, nosniff, Referrer-Policy) checked through Caddy. *rehearsed*
- [ ] Application images: the verified candidate (DOCKER_RELEASE_PROCEDURE.md table), copied with `docker save` /
      `docker load`, or built on the server from the same commit (then it is a new image: scan it with Trivy first). *prepared*
- [ ] MySQL security: not published; application account least-privilege (`cms.sh grants --apply`: UPDATE 73 /
      DELETE 24, `audit_logs` append-only); root only inside the container; restricted monitoring accounts
      (`cms.sh monitor-accounts`); binary log 14 days for point-in-time recovery (`cms.sh up` sets it). *rehearsed*
- [ ] Redis security: internal network only, password set (`REDIS_PASSWORD` from `cms.sh secrets`), holds only
      rate-limit counters and short caches. *rehearsed*
- [ ] Environment variables: production.env from `deploy/production/production.env.example`. `NODE_ENV=production`,
      `EMAIL_ALLOWED_RECIPIENTS` empty, strong `SESSION_SECRET`/`CRON_SECRET`, `RATE_LIMIT_STORE=redis`,
      `SEO_INDEXING=false` until §H. The application refuses to start with weak or test settings. *rehearsed*
- [ ] Secret management: secrets only in production.env (600) and the owner's password manager (including
      `RESTIC_PASSWORD`); never in Git, chat or e-mail; a new Brevo key for the server (§19). *prepared*
- [ ] Persistent storage: the named volumes for MySQL data and uploaded files (S3-compatible storage container), on
      the server disk; disk-space alert (§1, §11). *rehearsed*
- [ ] First deployment: `cms.sh init`, `up`, `migrate <backup made here>` (once), `grants --apply`, `monitor-accounts`,
      `health`; then the five schema changes only if the migrated backup predates them (§12, §14). *rehearsed*

## E. E-mail (Brevo)

- [ ] **APPROVAL** Verified sender domain in Brevo with SPF, DKIM and DMARC records in DNS; `MAIL_FROM` on that domain (§8). *owner*
- [ ] A new Brevo API key for the server; the server's fixed IPv4 in Brevo → Security → Authorised IPs (§8). *owner*
- [ ] Only one place sends: stop the worker on this computer before the server's worker starts
      (`EMAIL_WORKER_ENABLED=false` in live.env, restart); `EMAIL_WORKER_NOT_BEFORE` holds old queued mail (§14). *prepared*
- [ ] **APPROVAL ("real e-mail")** Delivery verification: `cms.sh email` (queue, read only), then one test message to the
      owner's own address with `php artisan emails:test`; confirm it **arrived** (inbox, not spam), links use the public
      `https://` address (§8, DEPLOYMENT_GUIDE.md §3.6). *owner*
- [ ] Delivery webhook: `BREVO_WEBHOOK_SECRET` (24+ characters) and the Brevo webhook to
      `https://<host>/api/webhooks/brevo` with a Bearer header (§9). *prepared*

## F. Backups and disaster recovery

- [ ] Daily `cms.sh backup` (database + files + checksums) by `cms.sh schedule` (cron 02:30); weekly `cms.sh verify`
      restore check (Sunday 04:00) (§10). *rehearsed*
- [ ] **$ APPROVAL** Encrypted off-site copy: restic (AES-256) to a Cloudflare R2 or Backblaze B2 bucket at another
      provider; `restic.env` mode 600; retention 14 daily / 8 weekly / 6 monthly (§10). *prepared, not run*
- [ ] Restore test from the **off-site** copy on the server (`restic restore`, then `cms.sh verify`), before launch and
      monthly (§10). *prepared*
- [ ] Point-in-time recovery rehearsal on the server (binary log + backup; DISASTER_RECOVERY.md). *rehearsed on this computer only*
- [ ] Disaster recovery: a written note where the server, DNS, Brevo, bucket and password manager accounts are; a new
      server can be rebuilt from Git + production.env + the off-site backup (§10, DISASTER_RECOVERY.md). *prepared*

## G. Monitoring, alerts, CI/CD and rollback

- [ ] Prometheus + alert rules on the server: `cms.sh monitor alerts` (528 MB; 15 rules); Grafana only when someone
      will look at it (`monitor full`, on 127.0.0.1 through an SSH tunnel) (§11, MONITORING_AND_ALERTING.md §7). *rehearsed*
- [ ] External monitoring: a free uptime check of `https://<host>/api/health` every 1–5 minutes with e-mail/SMS; a
      Healthchecks.io ping after every good backup (`HEALTHCHECK_URL`); `cms.sh health` every 5 minutes by cron (§11). *owner (accounts)*
- [ ] Security alerts: GitHub Dependabot alerts and secret scanning (GitHub settings: **APPROVAL**); monthly
      `composer audit` / `npm audit` and a Trivy scan of the running images; Brevo account notifications; provider
      abuse/billing alerts. *prepared*
- [ ] CI/CD: GitHub Actions already checks every push (GITHUB_INTEGRATION_PLAN.md §1). Deployment stays **manual**
      (`cms.sh update` after review); automatic deployment is not activated (§21). *prepared*
- [ ] Deployment rollback: `cms.sh release` (the scanned images) and `cms.sh rollback [TAG]` (application services only),
      the database rollback order (§13, §20). *rehearsed 2026-12-26 (LINUX_DEPLOYMENT_VERIFICATION.md §5): release ≈ 6 s
      outage, rollback ≈ 7 s (was ~39 s), server restart recovers by itself in 22 s*
- [ ] Load test and a rollback rehearsal on the real server before real users (§22). *prepared*

## H. Before real users and indexing

- [ ] UAT and physical devices signed off (UAT_SIGNOFF_FORM.md).
- [ ] Privacy notice and terms completed and reviewed (PRIVACY_NOTICE_DRAFT.md, TERMS_OF_USE_DRAFT.md); erasure on
      the server: `cms.sh erase-person` (*rehearsed 2026-12-26*).
- [ ] Synthetic data absent from the public server (no `@example.com` accounts, no `e2e-conf`/`uat-*` conferences).
- [ ] Only then: SEO activation (SEO_PRODUCTION_CHECKLIST.md; **APPROVAL** "public indexing").
- [ ] Old Node deployment (Vercel/Render from `main`) switched off or repointed after the move (REMAINING_TASKS.md §7). *owner*
