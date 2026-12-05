# Security Audit (PHP backend, React frontend, local runtime)

**Date:** 2026-12-02 · **Branch:** `php-backend` · **Scope:** the authorized local application and its
isolated test databases only. Builds on `CODEBASE_AUDIT.md` (2026-11-30) and the hardening stages in
`HARDENING_PROGRESS.md`; this file is the consolidated status of every security finding.

This is not a guarantee that no vulnerability remains. Coverage notes are in §4.

## 1. Findings and status

Severity: Critical / High / Medium / Low. "Verified" means a test or live check named in the row passed
after the fix on 2026-12-02.

| ID | Sev | Finding | Fix (commit) | Regression check | Status |
|---|---|---|---|---|---|
| **NEW-01** | **High** | **Vite dev server served any file under the project root** — private submission PDFs (`backend-php/storage-files/private/...`), Laravel/CMS logs, `current_schema.sql`, reference exports, backend source, a 10 MB zip — on 127.0.0.1:5276 and through Apache on http://localhost. Only `.env*` and `.git` were refused. Bypassed every permission check on private uploads for anything able to reach the local ports. | `server.fs` allow-list (`src/`, `public/`, `node_modules/`, `index.html`) + deny list (`9fd969f`) | 13 probes incl. `%62ackend`, `./`, `src/../` variants → 403; app paths 200. `start-cms` re-checks on every start ("Vite refuses to serve files…") | Fixed, verified |
| NEW-02 | High | `react-router` 7.18.4 (shipped in the frontend bundle): GHSA-2rq8-3rm6-2w8f, GHSA-qhgm-jj2j-75wj. The SSR/turbo-stream paths are not used by this SPA, so practical exposure was low, but the package ships. | 7.18.7 via `npm audit fix` (`00b7b27`) | `npm audit`: 0 vulnerabilities (root) | Fixed, verified |
| NEW-03 | Medium | Dev tooling: `cross-spawn` (critical, Windows batch-file injection), `minimatch` (root and Node reference). | Patch versions (`00b7b27`, `b6740ca`) | npm audit; eslint/tsc/build pass | Fixed, verified |
| NEW-04 | Medium | Rate-limit file store lives in the shared system temp dir, so the isolated integration server consumed the real local app's buckets (observed: 429 on admin sign-in after repeated runs). | Integration server gets a private temp dir; limits stay on (`0425634`) | run-integration 63/63 repeatedly | Fixed (test isolation) |
| SEC-01 | High | Symfony advisories (mailer STARTTLS etc.). | 7.4.24 (`40fe7ed`, earlier) | `composer audit` clean (re-run 2026-12-02) | Fixed, verified |
| SEC-02 | High | Rate-limit client IP behind proxies / spoofable `TRUST_PROXY=true`. | Hop-count model, `true` refused (`a0f025f`) | PHPUnit OriginAndProxySecurityTest | Fixed, verified |
| INT-01 | High | Single-origin CSRF check broke one of the two local addresses. | Exact allow-list `CLIENT_ORIGINS` (`a0f025f`) | run-integration [5]; `start-cms` origin self-test (3 accepted, evil 403) | Fixed, verified |
| SEC-04 | High (cond.) | Rate limits off in test mode. | Test mode over HTTP needs `CMS_TEST_SERVER=1`; local stack forced to `development` (`a0f025f`) | PHPUnit; `start-cms` | Fixed, verified |
| EML-01 | High | Nothing prevented dispatch of 1,200 synthetic queued emails. | Recipient allow-list, worker gate + cutoff (`e9edd64`); jobs only on the pinned working DB (`1767800`) | EmailSafetyTest; run-integration [4]; job plan "none (not pinned)" on the test DB | Fixed, verified |
| SEC-03 | Medium | Reset/invitation token race. | Atomic consume (`872da3a`) | run-integration [1] (two concurrent processes) | Fixed, verified |
| SEC-06 | Low | No max password length (bcrypt truncates at 72 bytes). | 72-byte limit, same message client+server; sign-in unaffected (`6e026f4`) | PasswordLengthPolicyTest, validation.test.ts, run-integration [6] | Fixed, verified |
| SEC-07 | Low | Login timing revealed unknown accounts. | Equaliser bcrypt (`872da3a`) | LoginTimingTest | Fixed, verified |
| SEC-08 | Low | Brevo webhook secret accepted in `?token=` (ends up in access logs). | Header only unless `BREVO_WEBHOOK_ALLOW_QUERY_TOKEN=true` (`8f4e660`) | EmailWebhookAuthTest (5) | Fixed, verified |
| SEC-09 | Low | `/api/health` public, unrated, full-table aggregate. | Machine rate limit + index lookups (`38b1649`) | RateLimit headers; start-cms health; EXPLAIN | Fixed, verified |
| SEC-11 | Low | `deploy/backup.sh` passed the DB password on the command line. | 0600 temp option file (`8d96286`); Windows `backup.ps1` same approach (`0425634`) | `bash -n`; backup rehearsal on verify DB, option file gone afterwards | Fixed (Linux script not executed: no Linux host) |
| SEC-12 | Low | JSON-LD injected without escaping `<`. | `serializeJsonLd` (`51634f3`) | jsonLd.test.ts | Fixed, verified |
| SEC-13 | Low | Node console email provider logs full bodies (dev). | Node reference is frozen; PHP logs acknowledgements only | — | Accepted (Node only) |
| SEC-10 | Low | `exceljs → uuid` (Node reference, 2 moderate). | Only fix offered is a semver-major downgrade | — | Accepted (Node reference, not used at runtime) |
| SEC-05 | — | Cross-conference download. | False positive (already enforced) | run-integration [3] | Withdrawn |

## 2. Controls verified on 2026-12-02

- **Authentication:** bcrypt cost 12; 32-byte random session tokens stored as SHA-256; `HttpOnly`,
  `SameSite=Lax`, `Secure` in production; admin idle timeout 30 min; sessions revoked on password
  reset/change; lockout after repeated failures; email verification for new accounts; generic responses for
  forgot-password/resend; atomic single-use tokens.
- **Administrator provisioning:** no HTTP setup route, no default password; CLI only, hidden prompt,
  12–72-byte policy, `--database` confirmation, audited without the password; recovery clears lockout and
  revokes sessions, refuses non-admins and suspended admins (run-integration [6], 19 checks).
- **Authorization:** a static sweep of all 364 route definitions found every route either guarded
  (`Guards::…`, by middleware variable or router `use`) or intentionally public. The public ones that serve
  files were read by hand: archive papers need a valid signature + published paper + ended conference;
  report PDF must be published; ticket QR is signed; certificate verification is by unguessable token.
  Object-level checks were sampled (11 by-id write paths in the earlier audit, all scoped by
  `conference_id`); conference binding is enforced on `/api/submissions/*` and `/api/reviewer/*`.
- **CSRF / origins:** exact origin allow-list, Fetch-Metadata refusal, admin view-as is read-only at the
  API (start-cms + run-integration [5]).
- **Database:** working DB principal has no DDL/GRANT, no write grant on `audit_logs`, no access to other
  databases; triggers run as a locked account; test mode cannot use the working DB.
- **Files:** type sniffing (finfo/magic bytes), size caps, traversal-safe keys, private vs public areas,
  PDF/DOCX metadata stripping (qpdf now available to the local server, `6d14a29`).
- **Email:** recipient allow-list outside production, reserved domains refused in production, worker
  cutoff, TLS required in production, stable Message-ID, uncertain sends never auto-retried.
- **Secrets:** pattern scan of tracked files found no credentials; `.env*`, backups, uploads, schema dumps
  are git- and docker-ignored; backup and provisioning scripts never print or pass passwords on command lines.
- **Dependencies:** `composer audit` clean; root `npm audit` 0; Node reference 2 moderate (accepted above).
- **Security headers:** every API response carries CSP (`default-src 'none'; frame-ancestors 'none'`…),
  `X-Content-Type-Options: nosniff`, `X-Frame-Options: SAMEORIGIN`, `Referrer-Policy: no-referrer`,
  COOP/CORP and HSTS (ignored by browsers over plain HTTP). The **HTML pages** get headers from
  `vercel.json` in production (nosniff, SAMEORIGIN, frame-ancestors/base-uri/object-src CSP,
  Permissions-Policy, HSTS); the local Vite dev server sends none (local-only exposure). Any other host
  must replicate them (`DEPLOYMENT_GUIDE.md` §4).
- **`APP_KEY`:** not used by any application code (no `Crypt`/`encrypt` calls; Laravel cookies and
  sessions are removed from the middleware stack).

## 3. Secret rotation (procedure; nothing was rotated in this pass)

No secret was found committed. Local secrets were exposed only to this machine. If you want to rotate:
- **`SESSION_SECRET`** (`backend-php\.env`): replace with 48+ random characters, restart the CMS. Effect:
  existing sessions are signed out. Safe at any time.
- **`APP_KEY`:** the application does not use Laravel encryption, cookies or sessions (its own session layer
  uses `SESSION_SECRET`), so rotating it has no data effect; still, do it only together with a restart.
- **Database passwords:** `ALTER USER 'cms_local_app'@'localhost' IDENTIFIED BY '<new>';` as root, then update
  `DB_PASSWORD` in both `backend-php\.env` and `.env.local-db`, restart. Same for `cms_php_test` /
  `cms_php_verify` and their env files.
- **SMTP / Brevo / `CRON_SECRET` / `BREVO_WEBHOOK_SECRET`:** rotate at the provider, update `.env`, restart.

## 4. Not covered / remaining risk

- No dynamic scanner or fuzzing; authorization correctness inside each guarded handler was sampled, not
  proven for all 368 routes.
- The local stack is HTTP-only and uses PHP's single-threaded development server; it is safe only because
  every listener binds to 127.0.0.1 and Apache's vhost has `Require local`. Exposing it to a network is out
  of scope (see `DEPLOYMENT_GUIDE.md`).
- `POST /api/auth/register` still reveals existing accounts with `409 account_exists` (documented UX
  trade-off; rate-limited).
- Backups contain password hashes and personal data; their protection is operational.
- Production configuration (HTTPS, cookies, proxy hop count, CSP at the edge) is prepared but not deployed
  or tested against a real domain.

## 5. Update 2026-12-04: scalable environment and production image

| Check | Result |
|---|---|
| Packages in both images with a known high or critical weakness that has a fix | 0 (about 100 before) |
| Secrets, `.env` files or database dumps in the images | none |
| Composer / frontend npm / old Node reference | 0 / 0 / 2 moderate (accepted, not in the images) |
| Published ports | only 127.0.0.1: 8080, 8025 and, with monitoring, 3000 |
| MySQL, Redis, PHP-FPM, file storage | private network without internet access |
| Containers | application not run as root, no extra privileges |
| Database account | cannot change tables; audit log is add-only |
| Private files | 401 without sign-in; storage refuses unsigned requests (403) |
| Sign-in limit | shared by all copies; stays on if Redis is down (then counted per copy) |
| Production mode over https | `Secure`, `HttpOnly`, `SameSite=Lax` cookie; other origins 403; http redirects to https |
| Windows firewall | unchanged; the 10 rules are disabled, no enabled rule opens 80, 443, 3306, 33060 |

Changed on purpose: a session's "last seen" time is saved at most once a minute, so an administrator can be signed out up to a
minute before the 30 idle minutes are over, never later. In non-production use, the SMTP host name `mail-catcher` counts as a
local catcher; it exists only inside the Docker network.

Accepted: anyone who can use Docker on this computer can read the synthetic environment's passwords.

**Correction 2026-12-05:** the first monitoring setup gave the `cadvisor` container the Docker socket, which allows full
control of Docker; it was described here as read-only, which was wrong. It was replaced by `docker-api`, a proxy that only
lists containers and reads their figures (starting, changing or deleting is refused: checked, 403). It sits on its own network
that only the figures exporter can reach; the application copies cannot (checked). Probes, ports and users:
`docs/evidence/2026-12-05-scalable-checks.txt`.
