# Codebase Audit (Phase 1, read-only)

**Date:** 2026-11-30
**Branch / HEAD:** `php-backend` @ `909bd5a`
**Scope:** React frontend (`src/`), Laravel/PHP backend (`backend-php/`), original Node API (`server/`), configs, tests, docs, local runtime artefacts, and the `conference_cms_php_test` database (read-only `SELECT`s only).
**Status:** Audit only. No application code, configuration, database row or file was changed or deleted. The only file written to the repository is this report.

---

## 0. How this audit was done, and what it could not do

### Method
- I read `AGENTS.md`, `FINAL_MIGRATION_REPORT.md` and `PHP_PRODUCTION_READINESS_BACKLOG.md`, plus the relevant parts of `DEPLOY_PHP.md` and `MIGRATION_PROGRESS.md`.
- I read the core PHP code: the kernel, guards, session, cookies, rate limiting, env loading, storage, email queue and delivery, webhooks, tick, the auth service, and representative module services. I compared the security-sensitive paths against their Node sources.
- I searched by pattern for interpolated SQL, XSS sinks, browser-storage use, debug statements, hardcoded credentials, unreferenced modules and dense code.
- I matched every literal `api.*()` call in `src/` against the 368-route canonical inventory (`backend-php/scripts/canonical_routes.json`).
- I ran read-only queries against `conference_cms_php_test`. The script refused to run unless `DATABASE()` was `conference_cms_php_test`, and it set the session to `READ ONLY`. No credentials were printed.
- I ran `npm audit` (root and `server/`) and `composer audit`. Nothing was auto-fixed.
- I ran the test and static checks that are safe under the project rules (see §8).

### Limitations (please read before relying on this report)
1. **The local stack was not running at audit time.** Only MySQL (port 3306) was listening. Ports 4237, 5276 and 80 had no listeners. Nothing was tested through `http://cms.localhost` or the direct dev address. Phase 5 needs the stack started.
2. **The brief's runtime assumptions do not match the repository.**
   - `backend-php/.env` sets `PORT=4200` and `CLIENT_ORIGIN=http://localhost:5173`. No script or document starts PHP on 4237 with Vite on 5276.
   - In `MIGRATION_PROGRESS.md` (lines ~653 and 659), port 4237 is the PHP contract-test server started with `NODE_ENV=test`. See finding SEC-04.
   - `start.bat` starts the **Node** backend on 4000, not PHP.
3. **The Node test suite was not run.** `server/tests/setup.ts:5` forces `DB_NAME = 'conference_cms_test'`, which the project rules forbid touching.
4. **Playwright and the contract suites were not run.** They need running servers and write fixtures into the shared DB. The latest recorded results are in `FINAL_MIGRATION_REPORT.md`.
5. **This is not a line-by-line audit.** Static analysis covered every core/security file and sampled the module services: about 20k lines of PHP, 30k of Node and 43k of frontend. A finding not listed here is not proof that no issue exists.

---

## 1. Executive summary

- **Critical findings: none confirmed.** No exploitable SQL injection, authentication bypass, path traversal or credential leak was found in tracked code. The core controls are sound (see §3.1).
- **The main risks are operational:**
  - The email queue holds 1,200 synthetic messages and has no recipient safety net.
  - Rate limiting is either off (test mode) or shared by every user (no proxy-aware IP) in the current local topology.
  - The single-origin CORS/CSRF check means the app cannot be used through both `cms.localhost` and the direct dev address at the same time.
  - The pinned Symfony components (mailer, http-kernel, routing, html-sanitizer) have six published advisories. Patch releases fix them.
- **The test database is unsuitable as a baseline.** It holds 1,156 conferences, 825 users, 1,881 live sessions and 601 conferences with no settings row, almost all synthetic.
- **The repository holds about 210 MB of regenerable test/build artefacts.** It also has several overlapping migration documents and some unused framework scaffolding.

### Prioritized issue list

| ID | Sev | Area | Finding |
|---|---|---|---|
| EML-01 | **High** | Email | 1,200 synthetic queued emails; nothing prevents a worker, tick or scheduler from dispatching them; no recipient allow-list or redirect mode |
| SEC-01 | **High** | Dependencies | 6 Symfony advisories (incl. 2× mailer STARTTLS MITM) on locked 7.4.22/7.4.23; patched in 7.4.24 |
| SEC-02 | **High** | Rate limiting | Client IP is the proxy address behind Apache→Vite→PHP (and nginx in the image): every user shares one rate-limit bucket. `TRUST_PROXY=true` would instead trust spoofable leftmost `X-Forwarded-For` |
| INT-01 | **High** | Integration | Origin/CORS check accepts exactly one `CLIENT_ORIGIN`: writes from the second address (direct vs `cms.localhost`) get `403 Cross-origin request blocked.` |
| SEC-04 | **High** (conditional) | Rate limiting | All rate limits are skipped when `NODE_ENV=test`; port 4237 was historically started that way |
| SEC-03 | Medium | Auth | Password-reset token redemption is check-then-act (no row lock, no `used_at IS NULL` on the update): one token can be redeemed twice concurrently. Same in Node |
| SEC-05 | ~~Medium~~ **Withdrawn** | Access control | **False positive (corrected 2026-11-30):** the download path already enforces the session binding, because `SubmissionService::core()` (Node: `loadSubmissionCore()`) asserts it before the author/reviewer branches |
| EML-02 | Medium | Email | Every SMTP transport exception is "uncertain" → marked permanently failed, never retried (incl. connection refused before DATA) |
| EML-03 | Medium | Email | Console mode marks queued rows `sent`: a dev worker run would silently rewrite the 1,200 synthetic rows' history |
| EML-04 | Medium | Email | 300/day quota logic duplicated in 3 services; it is global across all conferences |
| DB-01 | Medium | Database | 601 of 1,156 conferences have no `conference_settings` row (inserted directly by contract seeders) |
| DB-02 | Medium | Database | Test DB is saturated with insert-only synthetic fixtures; breaks unchanged e2e specs (documented) and can't serve as a clean seed |
| DB-03 | Medium | Node | Stale `@app_reason` on pooled connections (documented, reconfirmed in `server/src/db/withTransaction.ts`) |
| DEP-01 | Medium | Deployment | `.dockerignore` omits `storage-files/`, `storage-node-contract/`, `scripts/`: synthetic uploads + fixture tooling get baked into the image |
| DEP-02 | Medium | Deployment | Config drift: `vercel.json`, `render.yaml`, `start.bat`, `LOCAL_SETUP.md` all target Node; no reproducible PHP local start (4237/5276) |
| QA-01 | Medium | Testing | No CI runs any tests (only `.github/workflows/tick.yml`); PHPUnit is 28 tests; Node suite is unrunnable under current DB rules |
| MNT-01 | Medium | Maintainability | 454 PHP lines >200 chars in 54 files (statement-packed one-liners), e.g. `FeedbackService.php`, `AnalyticsService.php` |
| SEC-06 | Low | Auth | No max password length (bcrypt silently truncates at 72 bytes) |
| SEC-07 | Low | Auth | Login timing distinguishes unknown email (no bcrypt) from wrong password |
| SEC-08 | Low | Webhook | Brevo webhook secret accepted in `?token=` query string; shared token, no signature |
| SEC-09 | Low | Info disclosure | `/api/health` is public, unrated, and aggregates `email_logs` on every hit |
| SEC-10 | Low | Dependencies | npm: 7 moderate (root), 9 moderate (server). All dev-tooling except `exceljs→uuid`, whose "fix" is a semver-major downgrade |
| SEC-11 | Low | Secrets hygiene | Literal test secrets/passwords in untracked `server/.migration-admin-node.mjs` and several tracked fixture scripts; `deploy/backup.sh` passes DB password on the command line |
| SEC-12 | Low | XSS (defence in depth) | JSON-LD in `HomePage.tsx` uses `JSON.stringify` without escaping `<` |
| SEC-13 | Low | Logging | Node console email provider prints full bodies (incl. reset links) outside production |
| QA-02 | Low | Tooling | Root `npm run lint` fails: root ESLint config doesn't ignore `backend-php/` |
| PERF-01 | Low | Frontend | Largest chunks (minified, pre-gzip): CheckInPanel 492 kB, ChartPrimitives 394 kB, entry 360 kB, Convenor 288 kB |
| MNT-02 | Low | Maintainability | Unused Laravel scaffolding (`config/mail.php`, `session.php`, `queue.php`, `MAIL_*`/`SESSION_*`/`REDIS_*` env keys, `Controller.php`, `inspire` command) suggests config that has no effect |
| REP-01 | Low | Repo hygiene | ~210 MB of regenerable artefacts; several untracked dirs not covered by `.gitignore` |
| DB-04 | Low | Database | `session_chairs` overlap trigger exists for INSERT only (no BEFORE UPDATE); confirm intended |

---

## 2. Detailed findings: security

### SEC-01 (High): Symfony advisories in locked dependencies
**Evidence:** Running `composer audit` against `backend-php/composer.lock` reports six advisories:
| Package | Locked | Advisory |
|---|---|---|
| symfony/mailer | v7.4.22 | CVE-2026-133751 `require_tls` bypass by MITM; CVE-2026-133755 injected replies after STARTTLS |
| symfony/http-kernel | v7.4.23 | CVE-2026-133743 forwarded headers alter `asset()`/`absolute_url()` |
| symfony/routing | v7.4.23 | CVE-2026-133746, CVE-2026-133754 UrlGenerator host issues |
| symfony/html-sanitizer | v7.4.23 | CVE-2026-133756 meta-refresh URL check (used by `BulkEmailService.php:78-82`) |

**Risk:** The mailer issues apply directly once `EMAIL_MODE=smtp` (`EmailDelivery.php:35-50`). The other three have limited reach because the app does not use Laravel URL generation.
**Action:** Run `composer update symfony/mailer symfony/http-kernel symfony/routing symfony/html-sanitizer --with-dependencies`. This stays within 7.4.x, so it is a patch-level, non-breaking change. Afterwards re-run PHPUnit, route inventory and the email contract scenarios.

### SEC-02 (High): Rate-limit client IP behind proxies
**Evidence:**
- `Kernel.php:296-318` (`clientIp`): when `TRUST_PROXY` is empty, the IP is `REMOTE_ADDR`.
- The local chain is browser → Apache (`httpd-vhosts.conf`, `ProxyPass / http://127.0.0.1:5276/`) → Vite proxy (`vite.config.ts`, `changeOrigin: true`) → PHP. PHP therefore always sees `127.0.0.1`.
- The Docker image (nginx → PHP-FPM) and Render's edge behave the same way.
- With `TRUST_PROXY=true`, line 305 returns the **leftmost** `X-Forwarded-For` value, which the client controls. This matches Express, but it is spoofable.

**Risk:** All per-IP limits become global. For example, `auth` allows 20 attempts per 15 minutes for the whole site, and `forgot-ip` allows 5. One attacker, or one busy event check-in, locks everyone out. Setting `TRUST_PROXY=true` instead lets anyone bypass the limits.
**Action:** Document and set a hop count (`TRUST_PROXY=1` or `2` for the real topology) or `loopback`. Never use `true`. Add a test for the hop-count behaviour.

### SEC-04 (High, conditional): Rate limiting disabled in test mode
**Evidence:** `RateLimit.php:28` returns early whenever `Env::isTest()` is true. The PHP contract server on 4237 ran with `NODE_ENV=test`. Test mode also silences console email output (`EmailDelivery.php:27-33`).
**Risk:** If the "running application" on 4237 is that test-mode process, it has no brute-force protection at all.
**Action:** Run the interactive local stack with `NODE_ENV=development`, and keep `test` for automated suites only. Phase 5 should verify which mode is actually in use.

### SEC-03 (Medium): Password-reset (and likely invitation) token race
**Evidence:**
- `backend-php/app/Modules/Auth/AuthService.php:401-420`: the token is `SELECT`ed outside the transaction. Inside the transaction the update is `UPDATE auth_tokens SET used_at = NOW(3) WHERE id = ?`, with no `AND used_at IS NULL` and no affected-row check.
- `server/src/modules/auth/service.ts:552-575` is identical.
- `acceptInvitation` (`AuthService.php:429-445`) uses the same select-then-update shape and needs the same check.

**Risk:** Two concurrent requests with one token both succeed, and the second password wins. Exploiting this requires the attacker to already hold the token, so impact is low, but single-use is not actually enforced.
**Action:** Inside the transaction, either `SELECT … FOR UPDATE`, or update with `WHERE id=? AND used_at IS NULL` and require `affectedRows === 1`. Fix both backends together to keep parity, and add a concurrency regression test.

### SEC-05 (withdrawn: false positive): Session conference binding on submission file download
> **Correction (Stage 4):** This finding was wrong. `SubmissionFiles::download()` calls `SubmissionService::core($submission)` first, and `core()` runs `SessionScope::assertConferenceInSession($row['conference_id'])` (`SubmissionService.php:148`) before either branch, so the `catch` below never sees the wrong-conference error. Node's `loadSubmissionCore()` (`server/src/modules/submissions/service.ts:288`) does the same. A conference-bound session therefore cannot download another conference's files, as approved. The original text is kept below for traceability. The comparable `/api/submissions/*`, `/api/reviewer/*` and `/api/role-requests/*` routes were audited in Stage 4 and enforce the binding the same way (see `HARDENING_PROGRESS.md`).

**Evidence:**
- `SubmissionFiles.php:112-131`. `Guards::assertConferencePermission` first calls `SessionScope::assertConferenceInSession`, which throws `ForbiddenError` (wrong conference). The `catch (ForbiddenError)` swallows that error as well and falls through to the reviewer-assignment check.
- The author branch never checks the session binding at all.
- `Guards::authenticate` only blocks foreign conference IDs that appear in a `/api/conferences/:id` path. This route is `/api/submissions/:sid`.
- Node `server/src/modules/submissions/files.service.ts:155-172` behaves the same way.

**Risk:** A user signed into conference A can download files of a conference-B submission they author or review. They are entitled to that data, but this breaks the documented "a session is bound to one conference" isolation model.
**Action:** Product decision. Either treat this as intended, or call `assertConferenceInSession($sub['conference_id'])` before the branches. Audit the other `/api/submissions/*` and `/api/reviewer/*` routes for the same pattern.

### SEC-06 to SEC-13 (Low)
- **SEC-06:** `AuthValidation.php:51-65` sets no maximum password length. Add `max(72 bytes)` or pre-hash. Keep the client schema in `src/lib/validation.ts` aligned, and update the parity tests.
- **SEC-07:** `AuthService.php:259-264` throws before running bcrypt when the email is unknown. That timing difference enables account enumeration. Verify against a dummy hash.
- **SEC-08:**
  - `EmailWebhookRoutes.php:14-27` accepts `?token=`. Query strings end up in proxy and access logs. Prefer the Bearer header, and document how to configure Brevo with it.
  - `hash_equals` is already used. Good.
- **SEC-09:** `Routes.php:115-140`: `/api/health` is unauthenticated and not rate-limited. It runs `SUM(...)` over all of `email_logs` on every call and exposes queue depth and the storage driver. Add `RateLimit::machine()` and consider gating the detail behind `CRON_SECRET`.
- **SEC-10:**
  - Root: `typescript-eslint` and `minimatch` (moderate, dev-only).
  - Server: the same, plus `exceljs`→`uuid`. `npm audit` suggests `exceljs@3.4.0`, a semver-major **downgrade**. Do not apply it. The vulnerable `uuid` path (v3/v5/v6 with a caller-supplied `buf`) is unlikely to be reachable. Verify, or override `uuid`.
- **SEC-11:**
  - `server/.migration-admin-node.mjs` (untracked) hardcodes a test `SESSION_SECRET`.
  - `backend-php/scripts/verify-*.mjs` and `load/scenario.js` share a synthetic fixture password. This is acceptable for fixtures, but it must never be used for a real account.
  - `deploy/backup.sh:46` passes `--password=` to `mysqldump`, which exposes it in the process list. Use `--defaults-extra-file` or `MYSQL_PWD`.
- **SEC-12:** `src/pages/HomePage.tsx:286-315` embeds conference names in JSON-LD. Scripts inserted via `dangerouslySetInnerHTML` do not execute, but `.replace(/</g, '\\u003c')` is the standard hardening.
- **SEC-13:** `server/src/email/provider.ts:19-25` logs whole emails, including one-time links, in development. This conflicts with the AGENTS.md logging rule. PHP correctly logs only an acknowledgement.

### Informational: verified in the backends, no action needed
- **SQL:** All dynamic SQL in `backend-php/app` builds column and table names from fixed allow-lists. I checked `ManageService.php:52-64`, `AudienceMaterials.php:194`, `SettingsService.php:46`, `SubmissionService.php:248-258`, `AnalyticsService.php`, `CommitteeService.php` and `AdminUserRoutes.php:30-50` (which escapes LIKE input). Every value is a bound parameter.
- **Passwords:** bcrypt (`AuthService.php:58`). Sessions and reset tokens are 32 random bytes, stored as SHA-256 (`Crypto.php`, `Session.php`).
- **Cookies:** `HttpOnly`, `SameSite=Lax`, and `Secure` whenever `NODE_ENV=production` (`Session.php:52`).
- **Sessions:** Admin sessions have a 30-minute idle timeout. All sessions are revoked on password reset and every other session on password change (`AuthService.php:356, 416`). Inactive users and deleted conferences revoke the session (`Session.php:84-115`).
- **Errors:** Raw SQL errors never reach the client (`ErrorHandler.php`). Laravel's debug renderer is bypassed (`bootstrap/app.php` `withExceptions`), so `APP_DEBUG=true` in the local `.env` does not leak traces.
- **Uploads:** Type is detected with `finfo` and magic bytes (`AudienceMaterials.php:24`, `SubmissionFileTypes.php:23`, the receipt services). Size caps apply. Storage keys are guarded against traversal (`Storage.php:60-70`). Public and private storage areas are separate.
- **Email:** Template values are HTML-escaped (`EmailRenderer.php`). Bulk email HTML goes through Symfony HtmlSanitizer with only http/https/mailto links allowed.
- **Secrets in comparisons:** `hash_equals` is used for the tick and webhook secrets.
- **View-as and CSRF:** The view-as guard and the Origin check run before routing for every non-safe method (`Kernel.php:84-95`). Requests without an Origin header pass, which relies on `SameSite=Lax`. That is acceptable.
- **Env validation:** In production it refuses weak `SESSION_SECRET`, non-https origins and missing APCu (`Env.php`).
- **Env templates:** `.env.example`, `server/.env.example` and `backend-php/.env.example` contain no secrets, only placeholders or empty values. All real `.env` files are git-ignored.
- **Tracked files:** The pattern scan (Brevo/AWS/GitHub/Google keys, private keys, DSNs with passwords) found **no** credentials.

---

## 3. Email system findings

### Current state, from the database (read-only)
| status | rows | queued between (UTC) |
|---|---:|---|
| queued | **1,200** | 2026-11-28 10:22 – 2026-11-30 04:27 |
| sent | 132 | 2026-11-27 – 2026-11-30 |
| delivered | 11 | (synthetic webhook fixtures) |
| bounced | 10 | (synthetic webhook fixtures) |
| failed | 10 | (`Synthetic …` messages, missing `migration_fixture_unavailable` template, 3× NULL) |

- **All 1,200 queued recipients are on reserved test domains:** `example.test` 646, `example.com` 502, `example.invalid` 52. This confirms they are synthetic. No real address is queued.
- The largest templates are `account_created` 228, `role_request_approved` 198, `schedule_changed` 102 and `review_reminder` 101. The queue also contains synthetic keys: `retry_contract` 24 and `synthetic.retry` 7.
- There are 30 global `email_templates` rows (`conference_id IS NULL`).
- The health figures (1,200 queued, 7 failed in 24 h) match these rows. They come from contract fixtures, not from real delivery failures.

### Architecture (PHP)
- **Enqueue:** `App\Email\EmailQueue::queue()` inserts a row into `email_logs` inside the caller's transaction (good: atomic with the business write). The subject is rendered at enqueue time.
- **Inline send:** Only invitations send immediately: `ManageInvitationService.php:173` calls `InlineEmail::sendQueued($id)`, which claims that one row atomically (`status='queued'` → `sending`).
- **Worker:** `EmailWorker::run()` claims batches of 20 with `FOR UPDATE SKIP LOCKED`. It retries `failed` rows with backoff `2^attempts` minutes, up to 5 attempts. `recover()` resets `sending` rows older than 10 minutes.
- **Who runs the worker:**
  - `php artisan emails:work` (supervisord `email-worker` in the image)
  - `POST /api/internal/tick`, which includes `email`
  - `schedule:work` runs `email-recovery` every 5 minutes but not the batch itself
- **Providers:** `EmailDelivery.php` handles `console` (acknowledges only, never sends), `smtp` (Symfony EsmtpTransport, 8 s timeout) and `brevo` (HTTP API). Secrets are redacted from Brevo errors, and `_url`/`_link`/`token` fields are redacted from stored template data after a send or a final failure.
- **Delivery tracking:** The Brevo webhook updates delivered and bounced statuses (`EmailWebhookService`).
- **Per-message sends:** Bulk email, feedback invitations and review reminders each check a 300/day quota before queueing.

### Findings
- **EML-01 (High): No safety net against dispatching the synthetic queue.**
  - Any of these would start processing the 1,200 rows: `artisan emails:work`, an authorised tick, or the container's supervisord.
  - With `EMAIL_MODE=smtp` or `brevo` that means about 1,200 sends to non-existent domains. Expect hard bounces, damage to sender reputation, and using up the provider's daily quota.
  - Nothing restricts recipients: there is no allow-list, no redirect-all-to-one-address mode, and no "only process rows queued after X" cutoff.
  - **Recommended (Phase 4):**
    1. Add an env-driven recipient guard, for example `EMAIL_ALLOWED_DOMAINS` / `EMAIL_REDIRECT_TO`, enforced in `EmailDelivery::send` for every mode except production. Production should refuse to start if the guard is set to a catch-all.
    2. Add a `log` or mail-catcher option (for example Mailpit on 1025/8025) so SMTP can be exercised locally without sending.
    3. Never run the worker against `conference_cms_php_test`. When moving to a clean database the problem disappears, so do **not** "fix" these rows by editing them.
- **EML-02 (Medium): SMTP failures are never retried.**
  - `EmailDelivery.php:44-49`: every `TransportExceptionInterface` is treated as an uncertain outcome. `InlineEmail::failed()` then sets `attempts = MAX`, which makes the failure permanent.
  - This covers DNS failures, connection refused, TLS handshake errors and authentication errors, none of which can result in a delivered message.
  - Node retries general failures, as noted in the backlog. This is a parity gap as well as a reliability one.
  - Distinguish "before DATA was accepted" (safe to retry) from "after DATA" (uncertain).
- **EML-03 (Medium): Console mode rewrites history.** `console()` returns success, so a development worker run marks every queued synthetic row as `sent` with `sent_at`. Node does the same by design. A no-op or recipient-guarded mode would be safer for the shared test DB.
- **EML-04 (Medium): The quota is duplicated and global.**
  - The quota is implemented three times: `BulkEmailService.php:20,58`, `FeedbackService.php:111-123` and `ReviewService.php:513`.
  - It counts `queued`, `sending` and `sent` rows since `UTC_DATE()` across **all** conferences. One conference's bulk email can block every other conference's reminders.
  - Transactional email (password reset, invitations) is not counted against the quota, which is good.
  - Centralise it in one service with a configurable `EMAIL_DAILY_LIMIT`.
- **Duplicate prevention:** The atomic claim (`UPDATE … WHERE status='queued'`, `SKIP LOCKED`) prevents double sends within one worker pool. There is no idempotency key per business event, so a retried HTTP request can enqueue twice. Review this per flow in Phase 4.
- **Laravel mail config is unused.** `config/mail.php` and `MAIL_MAILER=log` in `.env` have no effect, because delivery reads `EMAIL_MODE`/`SMTP_*`/`BREVO_*` from `App\Core\Env`. That is confusing for operators (MNT-02). Production SMTP is already fully configurable through env variables with no code changes needed: `EMAIL_MODE`, `SMTP_HOST`, `SMTP_PORT`, `SMTP_SECURE`, `SMTP_USER`, `SMTP_PASS` and `MAIL_FROM`.
- **Flows present in the code (not yet functionally re-verified in this audit):**
  - Account created, password reset, invitations and role-request approved
  - Submission received, decision accepted/rejected, review assigned/reminder/overdue
  - Registration confirmed, payment received, audience ticket
  - Schedule changed, certificate available, feedback invitation, announcement, bulk email
- **Email verification: designed in the schema but not implemented.** `auth_tokens.purpose` includes `'email_verification'` (`current_schema.sql:221`), but no code in `backend-php/app`, `server/src` or `src` issues or redeems such a token, and accounts are active on sign-up. "Email verification bypass" therefore does not apply today, but the feature is incomplete. Confirm whether it is required.

---

## 4. Integration findings (Phase 5 inputs)

- **INT-01 (High): Single trusted origin.**
  - `Kernel.php:88` compares `Origin` to exactly one `CLIENT_ORIGIN`, and line 176 sends that single value as `Access-Control-Allow-Origin`.
  - Through Apache the browser's Origin is `http://cms.localhost`. Directly it is `http://127.0.0.1:5276` or `http://localhost:5276`. Vite's `changeOrigin` rewrites `Host`, not `Origin`.
  - Result: every POST/PATCH/PUT/DELETE from whichever address is not configured fails with 403.
  - The brief asks to test both. **Option:** add an optional comma-separated `CLIENT_ORIGINS` allow-list, used for the Origin check and reflected exactly in CORS. Keep `CLIENT_ORIGIN` as the canonical value for emails and links, and apply the same change in Node if parity matters.
- **Frontend → API:** All **294** literal `api.get/post/patch/put/del/upload` calls in `src/` match a canonical route by method and path. **No calls to non-existent routes were found.**
  - 109 canonical routes have no literal call. Most are built dynamically (for example `` `${base}/waive` `` in `PaymentsModal.tsx:122`), are download `href`s, or are machine endpoints (tick, webhook, health, ICS).
  - Proving route-by-route UI coverage needs the runtime check in Phase 5.
- **Route inventory:** `php backend-php/scripts/check-route-inventory.php` reports 368 canonical routes, 368 matching PHP signatures (re-run during this audit).
- **Unverified items carried from the migration reports:**
  - The `remind-all` success path still needs a UTC quota reset.
  - The historical audience backfill SQL is missing (§6).

---

## 5. Database integrity findings (`conference_cms_php_test`, read-only)

| Measure | Value |
|---|---|
| MySQL | 8.0.46, `time_zone=+00:00`, strict `sql_mode` incl. `ONLY_FULL_GROUP_BY`, `STRICT_TRANS_TABLES` |
| Base tables / views | 71 / 0 (all `utf8mb4_0900_ai_ci`) |
| Foreign-key constraints | 148 (77 NO ACTION, 43 SET NULL, 28 CASCADE). The "171 FK references" in the migration report presumably counts columns |
| CHECK constraints | 89 |
| Triggers | 14 (audit-log immutability ×2, room/chair/fee overlap, presentation rules, review/decision locks, submission transition + history) |
| Tables without a PK | 0 |
| FK columns without a leading index | 0 |
| `email_logs` indexes | `(status, queued_at)`, `(conference_id, queued_at)`, `user_id`. Covers the worker and health queries |
| Reference rows | roles 11, permissions 28, role_permissions 51, global email_templates 30 |

- **DB-01 (Medium):**
  - 601 of 1,156 conferences have no `conference_settings` row. The application always creates one (`AdminConferenceLifecycle.php:30`, `server/src/modules/admin/service.ts:117`).
  - The orphans come from contract seeders that insert straight into `conferences` (`backend-php/scripts/seed-*.php|mjs`).
  - `GET`/`PUT` settings on those conferences returns 404 "This conference has no settings row yet."
  - This is a test-data artefact, not a code bug. It is one more reason not to use this DB as a baseline.
- **DB-02 (Medium):**
  - Volume: 1,156 conferences (479 draft), 825 users, 1,976 sessions (1,881 unexpired), about 5,155 immutable audit rows, 1,336 email rows.
  - The `audit_logs` no-delete trigger means a "cleanup" here is impossible without disabling a protection. A fresh database is the right path (§7, step 6), not pruning.
- **DB-03 (Medium, Node):** `withTransaction.ts` never resets `@app_reason`, which `schedule/service.ts` (lines 905, 1012, 1105) and `submissions/service.ts` (lines 624, 660) set. Fix: reset `@app_reason` to NULL at transaction start. This is Node-only; the AGENTS rule keeps Node unchanged unless approved.
- **DB-04 (Low):** `session_chairs_overlap_bi` has no `_bu` counterpart, so an UPDATE can create an overlap. Check the canonical schema for intent before adding anything (do not invent schema).
- **Canonical schema:**
  - `database/` is absent, as AGENTS.md notes.
  - The untracked root `current_schema.sql` (136 KB, dated 2026-11-27) is the only schema dump in the checkout. It is preserved by a standing instruction.
  - A clean initialisation process (§7) needs that schema plus the reference rows above. Synthetic data must be excluded.
- **N+1 queries:** The services sampled batch their child lookups with `IN (?)` (`ScheduleService.php:195-209`, `ReviewService.php:438-444`). A full N+1 sweep belongs in Phase 7, using the MySQL general log or slow-query log against a fixture run.

---

## 6. Remaining migration gaps (from the reports, re-checked where possible)

1. **Review `remind-all` success path:** blocked by the global 300/day quota. Rerun after the UTC day rolls over. Do not alter quota data.
2. **Historical audience registration backfill:** the canonical SQL has never been supplied. Do not fabricate it.
3. **Known Node defects, documented but not fixed:** the `@app_reason` leak (DB-03) and the concurrent same-kind upload deadlock.
4. **Deployment not exercised:**
   - The Docker/PHP-FPM/nginx/supervisord image has never been built or run.
   - No k6 comparison and no rollback rehearsal have been done.
   - The scheduler and worker have not been proven under supervision.
5. **Browser suite flakiness on the polluted DB:** `reviewBidding`, `submissions`, `badges` and `bulkEmail` specs depend on a fresh fixture.
6. **Email parity:** SMTP/Brevo retry semantics differ from Node (EML-02), and live provider testing has not been done.
7. **The PHP backend is not deployable from the repo as-is.** There is no frontend hosting decision for the PHP stack (`vercel.json` rewrites to the Render Node service), and no CSP or other security headers for the SPA outside Vercel (DEP-02).

---

## 7. Proposed file deletion inventory (not executed; needs your approval)

Every candidate was checked for git tracking, `.gitignore` coverage and references in code, config or tests.

### A. Safe to delete: generated, regenerable, unreferenced by code
| Path | Size | Tracked? | Why safe |
|---|---:|---|---|
| `test-results/` | 184 MB | ignored | Playwright output; regenerated each run |
| `playwright-report/` | 12 MB | ignored | Playwright HTML report |
| `test-results-tail/` | 5.2 MB | **untracked, not ignored** | Ad-hoc Playwright output copy |
| `backend-php/tests/browser/*-results*/`, `admin-view-as-php-output/`, `test-results/` (13 dirs) | ~0.3 MB | untracked | Migration browser-run outputs; reports already summarise them |
| `dist/` | 7.5 MB | ignored | Stale (2026-10-30) build; `npm run build` regenerates |
| `frontend-e2e.log`, `vite-e2e.out.log`, `vite-e2e.err.log` | <5 KB | ignored | October run logs |
| `server/tsconfig.tsbuildinfo` | small | ignored | TS incremental cache |
| `backend-php/storage/logs/laravel.log` | 96 KB | ignored | Dev log containing only errors from earlier ad-hoc/fixture queries (e.g. unknown column `failed_login_attempts`, which no tracked code references). Truncate rather than delete |

### B. Needs your decision: user-owned or possibly needed
| Path | Notes / recommendation |
|---|---|
| `Conference_Project_Analysis.zip` (9.6 MB, ignored) | 1,087-file source snapshot from 2026-11-27, including `current_schema.sql` and `.env.example` files. No real `.env` inside. It duplicates git history. **Delete** once you confirm it isn't wanted elsewhere |
| `current_schema.sql` (untracked) | Only schema dump in the checkout; required for a clean DB init. **Keep.** Move it under the ignored `database/` rather than leaving it loose at the root |
| `server/.migration-admin-node.mjs` (untracked) | Node contract-server launcher with a hardcoded test secret; preserved by standing instruction. Keep until the migration closes, then delete |
| `backend-php/storage-files/`, `backend-php/storage-node-contract/`, `server/storage-files/`, `server/storage/`, `server/storage-test-e2e/` | Synthetic uploads **referenced by rows** in the test DB. Deleting them breaks file-backed tests. Keep until the DB is replaced, then delete together. Add them to `.gitignore` / `.dockerignore` now |
| `backend-php/storage/framework/internal-tick.lock` | Runtime lock that the tick re-creates. Add to `backend-php/.gitignore` rather than delete |
| `reference-export/` (ignored) | Authoritative reference rows. **Keep**, never commit |
| `demo-video/work`, `demo-video/output` (ignored, ~300 MB total under `demo-video/`) | Video pipeline output. Your call; tracked sources stay |

### C. Tracked files: keep for now, revisit after migration sign-off
- **Root migration configs:** `.migration-admin.playwright.config.mjs`, `.migration-session-attendance.playwright.config.mjs`, `.migration-submissions.playwright.config.mjs` and `.migration-suggestions.playwright.config.mjs` are used by migration browser runs. Later, move them under `backend-php/tests/browser/`.
- **Migration tooling:** `backend-php/scripts/` (78 files: 22 seeders, 38 verifiers, reconciliation) is needed for parity evidence. Exclude it from the Docker image (DEP-01).
- **Overlapping docs:** `MIGRATION_PROGRESS.md` (218 KB), `PHP_MIGRATION_PLAN.md` (201 KB), `PARITY_REPORT.md` (140 KB), `FINAL_MIGRATION_REPORT.md`, `PHP_PRODUCTION_READINESS_BACKLOG.md` (its first table is stale: "102 of 368") and `FIXES.md`. AGENTS.md points to these, so do not delete. Later, consolidate into one current status doc and archive the rest.
- **Laravel stubs:** `backend-php/app/Http/Controllers/Controller.php` (unreferenced) and the `inspire` command in `routes/console.php`. Removing them is trivial but low value.
- **Laravel config:** Keep `backend-php/config/*.php`; the framework bootstrap and `Log` use some of them. The unused `MAIL_*`, `SESSION_*`, `REDIS_*`, `QUEUE_*` and `CACHE_*` keys in `.env.example` should be removed or annotated as unused (MNT-02).
- **Node backend (`server/`):** Do **not** delete. It is the parity reference and the documented production service.

**Dead-code sweep result:**
- **Frontend:** no unreferenced modules in `src/`.
- **Node:** the 4 `server/src/scripts/*` files appear unreferenced only because they are npm-script entry points, which is legitimate. `server/scripts/migrate-storage.ts` is a thin wrapper, not a duplicate.
- **PHP:** only the stub `Controller.php` is unreferenced.

So broad dead-code removal is **not** warranted. Cleanup should focus on artefacts.

---

## 8. Existing test status (this audit)

| Check | Result |
|---|---|
| PHPUnit (`php vendor/bin/phpunit --do-not-cache-result`) | **28/28 passed, 72 assertions.** It uses a dummy `foundation_test` DB and stubbed tick jobs, so it touches no queue |
| `composer validate --no-check-publish` | valid |
| Route inventory | 368/368 |
| Frontend unit tests (`npx vitest run`) | **138/138 passed** (20 files) |
| Frontend type-check (`tsc -p tsconfig.app.json --noEmit`) | clean |
| Frontend lint (`npx eslint .`) | **2 errors**, both in `backend-php/tests/contract/zod/run-node.ts` (`no-explicit-any`). Root config doesn't ignore `backend-php/` (QA-02) |
| Server type-check / lint | clean / clean |
| Frontend production build (into a scratch dir, not `dist/`) | succeeds (1.3 s); chunk sizes in PERF-01 |
| Node test suite | **not run.** Hard-wired to the forbidden `conference_cms_test` |
| Playwright e2e, contract scenarios | **not run.** Need running servers and write to the shared DB. Last recorded results are in `FINAL_MIGRATION_REPORT.md` |
| `npm audit` / `composer audit` | §2 SEC-01, SEC-10 |

**Coverage gaps (QA-01):**
- No CI workflow runs tests.
- PHPUnit has no tests for guards, permissions or the rate limiter.
- The security fixes proposed here (SEC-02 to SEC-06) have no regression tests yet.
- The Node suite cannot run without a dedicated test DB that the rules allow.

---

## 9. Other maintainability, performance and deployment notes
- **MNT-01:** Statement-packed PHP, for example `AnalyticsService.php:28` and `FeedbackService.php:112`, with many statements per line. Running `laravel/pint`, which is already a dev dependency, would reformat without changing behaviour. Do it module-by-module, each with a contract re-run, because it touches the verified code. Not urgent.
- **PERF-01:**
  - The largest chunks are CheckInPanel (ZXing) 492 kB, ChartPrimitives (Recharts) 394 kB and the entry chunk 360 kB, all minified and before gzip.
  - Portals are already lazy-loaded (`App.tsx`).
  - Candidates: lazy-load the QR scanner inside CheckInPanel and check what is pulling into the entry chunk.
- **DEP-01:**
  - `backend-php/.dockerignore` needs `storage-files/`, `storage-node-contract/`, `scripts/`, `storage/framework/*.lock` and `tests/browser/*-results*`.
  - The Dockerfile's `COPY . .` would otherwise ship synthetic uploads.
- **DEP-02:**
  - `vercel.json` rewrites `/api` to the Render Node URL, `render.yaml` defines the Node service, and `start.bat` and `LOCAL_SETUP.md` start Node.
  - There is no checked-in way to start the PHP and XAMPP stack the brief describes.
  - Phase 9 should add a PHP local start script (ports and env documented) without changing XAMPP.
- **Background jobs:**
  - Laravel's scheduler (`bootstrap/app.php`) covers announcements, email recovery, review reminders, schedule-change emails and session cleanup. `emails:work` processes the queue.
  - `.github/workflows/tick.yml` calls the tick URL every few minutes if its secrets are set. Do not point it at a PHP instance using the test DB, because of EML-01.

---

## 10. Recommended implementation sequence

Each step is a small, separately committed change, verified by PHPUnit, the route inventory and the relevant contract scenarios before the next one starts.

1. **Safety first (no behaviour change for users):**
   - Add the email recipient guard and a local mail-catcher/log mode (EML-01, EML-03).
   - Fix `.dockerignore` and `.gitignore` (DEP-01, REP-01).
   - Fix the root ESLint ignore (QA-02).
2. **Dependency patch:** Symfony 7.4.24 patch updates (SEC-01). Re-run the full PHP checks.
3. **Local topology correctness:**
   - Optional `CLIENT_ORIGINS` allow-list (INT-01).
   - Documented `TRUST_PROXY` hop count (SEC-02).
   - A PHP local start script running in `development`, not `test` (SEC-04, DEP-02).
   - Then verify writes work through both `cms.localhost` and the direct address.
4. **Auth hardening, with regression tests:**
   - Atomic single-use tokens for reset and invitation (SEC-03).
   - Password max length, client and server, with parity tests (SEC-06).
   - Constant-time unknown-user login (SEC-07).
   - Health endpoint rate limit (SEC-09).
   - Decide SEC-05 (session binding on cross-conference downloads), then implement or document it.
5. **Email reliability:**
   - SMTP retry classification (EML-02).
   - Central configurable quota (EML-04).
   - Webhook header-token documentation (SEC-08).
   - Write `EMAIL_SYSTEM_SETUP.md`.
6. **Clean database initialisation:**
   - Write a reviewed init script from `current_schema.sql` plus the reference rows (roles, permissions, role_permissions, global email_templates, platform_settings defaults, deadline_types). Synthetic data excluded.
   - Rehearse it on a **new, separate** database. Do not switch the app.
   - That database becomes the place where the full Playwright suite and a supervised worker can run safely.
7. **Artefact cleanup** per §7A after you approve, then §7B items you approve.
8. **Phase 5 runtime verification** through both addresses; **Phase 7** profiling (N+1 sweep, bundle splitting); **Phase 9** deployment configs.
9. **Node-side fixes (DB-03, the upload deadlock, SEC-13):** only if you approve touching the parity reference.

---

## 11. Decisions needed from you before Phase 2
1. Approve deletion of §7A artefacts, and say which §7B items to delete.
2. SEC-05: should a conference-bound session be able to download a submission file from another conference it is legitimately attached to?
3. INT-01: is adding an optional multi-origin allow-list acceptable, or should one address be canonical?
4. Should Node receive the same security fixes (SEC-03, SEC-06, SEC-07) to keep parity, or stay frozen?
5. Is an email-verification flow required? The schema has a token purpose for it, but no code implements it (§3).
6. Should I commit this report as a local commit? It is currently uncommitted.
