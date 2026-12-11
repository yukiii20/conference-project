# Deployment guide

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
