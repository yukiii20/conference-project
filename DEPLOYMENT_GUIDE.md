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
