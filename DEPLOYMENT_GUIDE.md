# Deployment Guide

**Status (2026-12-02): the PHP application is prepared for, but not verified in, a production
deployment.** Nothing was deployed. The current public configuration (`vercel.json` → Render) still
points at the **Node** service; changing that is a cutover decision for you (see §6).

## 1. Local vs production — what is and is not ready

| Area | Local (this machine) | Production |
|---|---|---|
| Web server | XAMPP Apache → Vite dev server → PHP built-in server (single-threaded, OPcache on). Fine for one local user. | **Not** the built-in server. Use the Docker image (`backend-php/Dockerfile`: nginx + PHP-FPM + supervisord) or nginx/Apache + PHP-FPM 8.3. Image not built here (no Docker). |
| Frontend | Vite dev server | `npm run build` → static `dist/` (Vercel config exists: SPA fallback, cache and security headers) |
| HTTPS | none (HTTP, loopback only) | required: `NODE_ENV=production` refuses non-https `CLIENT_ORIGIN(S)` and sets `Secure` cookies |
| Database | `conference_cms_local` (once provisioned) | a fresh MySQL 8 database provisioned the same way (schema + reference rows only); never a copy of a test DB (`*test*` names are refused in production) |
| Email | console / mail catcher / allow-listed real provider | SMTP or Brevo with TLS; SPF, DKIM, DMARC on the sender domain; public HTTPS `APP_URL` so links work |
| Workers | scheduler + opt-in email worker started by `start-cms` (only on the pinned working DB) | supervisord `email-worker` and `scheduler` in the image, or cron → `POST /api/internal/tick` with `CRON_SECRET` |
| Files | local disk `backend-php/storage-local` | durable storage (S3-compatible driver or a persistent volume). Render's default disk is ephemeral. |
| Backups | `scripts/local-db/backup.ps1` | `deploy/backup.sh` (cron) + an off-host copy; test restores |

## 2. Environment (production values)

Set in the platform's secret store, never in Git. Template: `backend-php/.env.example`.

```
NODE_ENV=production
APP_URL=https://cms.example.org            # public HTTPS address used in email links
CLIENT_ORIGIN=https://cms.example.org      # exact origin, no trailing slash
CLIENT_ORIGINS=                            # extra exact https origins only if really needed
SESSION_SECRET=<48+ random chars>
DB_HOST=… DB_PORT=3306 DB_NAME=… DB_USER=… DB_PASSWORD=…   (keep DB_DATABASE/DB_USERNAME equal)
DB_SSL=true                                # when the DB is not on the same host
TRUST_PROXY=1                              # number of proxies in front (never "true")
RATE_LIMIT_STORE=apcu                      # required in production
STORAGE_DRIVER=…                           # durable storage
EMAIL_MODE=smtp|brevo, SMTP_* or BREVO_API_KEY, MAIL_FROM, EMAIL_DAILY_LIMIT
EMAIL_ALLOWED_RECIPIENTS=                  # empty in production (or a staging list)
CRON_SECRET=<24+ chars>                    # if an external cron calls /api/internal/tick
BREVO_WEBHOOK_SECRET=<24+ chars>           # sent as "Authorization: Bearer …"
APP_DEBUG=false
```

`Env` refuses to start in production with weak/missing secrets, non-https origins, a `test` database
name, `TRUST_PROXY=true`, a future `EMAIL_VERIFICATION_ENFORCED_FROM`, or without APCu.

## 3. Steps

1. **Database:** create it with a least-privilege app account as in `backend-php/scripts/local-db/provision.ps1`
   (same SQL; adapt names), import the reviewed schema (`scripts/verify-db/prepare-schema.php --out=…`)
   and the reference rows (`scripts/import-reference-data.php`; add your DB name to its allow-list in a
   reviewed change). Create the first administrator with `php artisan cms:create-super-admin --database=<name>`.
2. **API image:** `docker build -t conference-cms-api backend-php` (the `.dockerignore` excludes `.env*`,
   tests, scripts, synthetic storage, SQL dumps and logs). Run with the env above; check
   `supervisorctl status` shows php-fpm, nginx, email-worker, scheduler RUNNING.
3. **Frontend:** `npm ci && npm run build`; host `dist/` with the SPA fallback and the headers in
   `vercel.json`; proxy `/api` and `/files` to the API (same origin, so cookies stay first-party).
4. **Edge:** HTTPS with HSTS; the HTML security headers from `vercel.json` (nosniff, SAMEORIGIN,
   `frame-ancestors`/`base-uri`/`object-src` CSP, Permissions-Policy). The API sets its own headers.
5. **Email:** verify the sender domain (SPF, DKIM, DMARC), send one test to an address you control, confirm
   `email_logs.status='sent'` and receipt.
6. **Backups:** `deploy/backup.sh` daily via cron (reads `backend-php/.env`, password via a 0600 option
   file), plus `REMOTE_BACKUP_DEST`; rehearse a restore into a scratch database.
7. **Monitoring:** poll `GET /api/health` (rate-limited, 60/min per client); alert on `ok=false`,
   `email_queue.failed_24h > 0`, and on supervisor restarts.

## 4. Production gates still open

- Docker image build and run (no Docker here); PHP-FPM behaviour under concurrency.
- k6 performance run on a production-like environment (`load/README.md`).
- TLS, cookie and origin behaviour on the real domain.
- Durable storage with existing objects readable; migration of any existing uploads.
- A rollback drill (below).
- Legacy audience-membership backfill SQL (only if migrating old Node data; see `PARITY_REPORT.md`).

## 5. Database changes in production

Schema changes only as reviewed SQL, tested on `conference_cms_php_verify`, with a rollback script, after a
backup. None were made in this work.

## 6. Cutover and rollback

Follow `DEPLOY_PHP.md` §"Cutover and rollback": record the current Node origin, scheduler and storage;
switch `vercel.json` rewrites to the PHP API; to roll back, point them back to Node, stop PHP workers,
re-enable the Node scheduler. Keep the database and object storage intact either way.
