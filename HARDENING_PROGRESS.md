# Hardening Progress Report

Tracks implementation of the approved decisions that follow `CODEBASE_AUDIT.md`. Each stage is verified before its local commit. Nothing is pushed.

**Standing constraints:**
- The Node backend (`server/`) stays frozen as the migration reference.
- `conference_cms`, `conference_cms_test` and the existing `conference_cms_php_test` records are not modified.
- No real email is sent.
- XAMPP configuration is unchanged.

## Intentional PHP ≠ Node security differences

| Area | PHP behaviour | Node reference | Stage |
|---|---|---|---|
| Outbound email recipients | Outside production, smtp/brevo deliver only to `EMAIL_ALLOWED_RECIPIENTS` (empty = nobody). In production, reserved domains are refused | No restriction | 1 |
| Email queue worker | Outside production: off unless `EMAIL_WORKER_ENABLED=true` and `EMAIL_WORKER_NOT_BEFORE` is set; older rows are never claimed. Tick reports gated jobs as `skipped` | Always on; tick reports `ok` | 1 |
| Production config | Refuses `NODE_ENV=production` with a `*_test` database | No check | 1 |
| Browser origins | `CLIENT_ORIGIN` + explicit `CLIENT_ORIGINS` allow-list; `Sec-Fetch-Site: cross-site` without Origin rejected on writes | Exactly one origin; no Fetch Metadata check | 3 |
| Client IP | `TRUST_PROXY=true` refused; walk stops at non-IP entries | `true` trusts leftmost XFF | 3 |
| Test mode over HTTP | Requires `CMS_TEST_SERVER=1`, else 503 | Serves normally | 3 |
| Protected DB names | Refuses `conference_cms_test` always, `conference_cms` outside production | No check | 3 |
| Single-use tokens | Reset and invitation tokens consumed atomically inside the transaction | Checked outside the transaction; updated unconditionally | 4 |
| Email verification | Required for accounts created after `EMAIL_VERIFICATION_ENFORCED_FROM` (admins exempt); 2 extra routes | None | 4 |
| Login timing | Unknown, inactive and locked accounts spend one bcrypt check | Return early | 4 |

---

## Stage 0: Audit report: done

- **Commit:** `8903580`
- **Changed files:** `CODEBASE_AUDIT.md`

## Stage 1: Email safety: done

### What changed
- **`backend-php/app/Email/EmailSafety.php` (new): one central policy.**
  - **Recipient guard:**
    - Outside production, a recipient must match `EMAIL_ALLOWED_RECIPIENTS` (exact address or `@domain`, no wildcards, validated at startup). An empty list blocks everyone.
    - In production, the allow-list is optional (for staging), and reserved non-deliverable domains are refused (`example.com|net|org`; `.test`, `.example`, `.invalid`, `.localhost`, `.local`).
  - **Worker gate:**
    - Outside production the worker is off unless `EMAIL_WORKER_ENABLED=true` **and** `EMAIL_WORKER_NOT_BEFORE` is a valid ISO-8601 time.
    - When enabled, only rows with `queued_at >=` that cutoff are claimed or recovered.
    - In production the worker is on unless `EMAIL_WORKER_ENABLED=false`.
- **`EmailDelivery::send`:** every non-console transport (smtp, brevo) calls the guard **before** connecting. A blocked send raises a *permanent* `DeliveryException`, so the row is marked failed at max attempts and never retried. A test-only `fake()` capture transport is available only when `NODE_ENV=test`, and the guard still runs under it.
- **`DeliveryException`:** gained a `permanent` flag. `InlineEmail` treats uncertain *or* permanent failures as final.
- **`EmailWorker::run`/`recover`:** gated, and scoped by the cutoff. They return `false` when the gate blocks them.
- **Paths covered by the gate:**
  - `artisan emails:work` (and `--once`)
  - `POST /api/internal/tick` (jobs `email`, `email_recover`)
  - the scheduler's `email-recovery`
  - the Docker supervisor's `email-worker`
- **`TickRoutes::run`:** a job returning exactly `false` is reported as `skipped`.
- **`routes/console.php`:** `emails:work` exits 0 with a warning when disabled. The unused `inspire` stub command was removed.
- **`docker/supervisord.conf`:** `email-worker` uses `autorestart=unexpected` and `exitcodes=0`, so a disabled worker stays stopped instead of restart-looping.
- **`Env.php`:**
  - Parses and validates `EMAIL_ALLOWED_RECIPIENTS`, `EMAIL_WORKER_ENABLED` and `EMAIL_WORKER_NOT_BEFORE`.
  - Production refuses a database name containing a `test` segment.
- **`.env.example`:** documents the three new keys.
- **Not changed:** the invitation inline send (`InlineEmail::sendQueued`) only claims the row its own request just created. It never touches pre-existing rows, and the recipient guard still applies.

### Verification
- **PHPUnit:** 41/41, 129 assertions. That includes 13 new `EmailSafetyTest` tests covering:
  - blocked recipients on smtp and brevo
  - an empty allow-list
  - lookalike domains
  - production reserved domains
  - wildcard rejection
  - worker gating in development, test and production
  - the cutoff normalisation
  - tick reporting `skipped`
  - `artisan emails:work` exiting 0
  - production refusing a test DB
- **Mutation check:** removing the `assertDeliverable` call makes the suite fail ("Delivery to other@corp.test was not blocked."). The guard was restored afterwards.
- **Live check against `conference_cms_php_test` with the real `.env`:** `artisan emails:work`, `--once`, and `EMAIL_WORKER_ENABLED=true … --once` (no cutoff) all refused. The `email_logs` per-status counts and `MAX(updated_at)` were identical before and after: 1,200 queued, 132 sent, 11 delivered, 10 bounced, 10 failed.
- **Other checks:** `php -l` is clean on every changed file. The route inventory is 368/368.

### Remaining risks
- The guard does not stop a deliberate operator who sets `NODE_ENV=production` against a non-`test`-named copy of the synthetic data. Only the reserved-domain refusal protects in that case. All 1,200 synthetic rows use reserved domains, so they would still be refused.
- The contract scenarios that expected tick `email: ok` in test mode now receive `skipped`. This is an intentional difference, listed in the table above.

## Stage 2: Dependency security: done

### What changed
- **`backend-php/composer.lock` only.** `composer.json` is unchanged.
- **Packages updated** with a pinned partial update (`composer update symfony/mailer:7.4.24 symfony/http-kernel:7.4.24 symfony/routing:7.4.24 symfony/html-sanitizer:7.4.24 symfony/http-foundation:7.4.24 symfony/mime:7.4.24`):

| Package | Before | After | Why |
|---|---|---|---|
| symfony/mailer | v7.4.22 | v7.4.24 | CVE-2026-133751, CVE-2026-133755 |
| symfony/http-kernel | v7.4.23 | v7.4.24 | CVE-2026-133743 |
| symfony/routing | v7.4.23 | v7.4.24 | CVE-2026-133746, CVE-2026-133754 |
| symfony/html-sanitizer | v7.4.23 | v7.4.24 | CVE-2026-133756 |
| symfony/http-foundation | v7.4.23 | v7.4.24 | required by http-kernel 7.4.24 |
| symfony/mime | v7.4.22 | v7.4.24 | required by mailer 7.4.24 |

- **Avoided:** `--with-dependencies` would also have upgraded league/uri, league/uri-interfaces and symfony/var-dumper, so it was not used.
- **npm advisories were deliberately not changed:**
  - Root: 7 moderate. Server: 9 moderate.
  - All are dev tooling except `exceljs→uuid` in the frozen Node server, where npm's only suggested fix is a semver-major downgrade.

### Verification
- `composer audit`: "No security vulnerability advisories found." (it previously reported 6)
- PHPUnit 41/41. `composer validate` passes. Route inventory 368/368.
- The live SMTP transport path is exercised in Stage 5 against a local mail sink.

## Stage 3: Proxy, origin and runtime security: done (unit-verified; live check in Stage 7)

### What changed
- **Origin allow-list** (`app/Http/TrustedOrigins.php`, new; `Kernel.php`):
  - State-changing requests are accepted from `CLIENT_ORIGIN` plus the exact origins in the new `CLIENT_ORIGINS` (comma-separated).
  - Wildcards, paths, trailing slashes and `null` are refused at startup. Entries must be https in production.
  - Origins are compared in browser-normalised form (lowercase, default port dropped).
  - CORS echoes the request origin only when it is approved. Otherwise it sends the canonical `CLIENT_ORIGIN`.
- **Fetch Metadata:** a state-changing request with no `Origin` but `Sec-Fetch-Site: cross-site` is rejected. Non-browser clients, which send neither header, are unaffected.
- **Client IP** (`Kernel::clientIp`):
  - `TRUST_PROXY=true` is refused by `Env`, because it trusted the client-controlled leftmost `X-Forwarded-For`. If it ever reaches the kernel it is treated as "no proxy".
  - A hop count `N` trusts exactly N proxies; named ranges, IPs and CIDRs walk only through trusted hops.
  - The walk stops at the first non-IP entry.
  - `Kernel::trustProxyError` validates the setting. Render's `TRUST_PROXY=1` stays valid. In the Docker image, nginx talks to PHP-FPM over FastCGI, which adds no hop, so `1` stays correct there.
- **Test-mode refusal:** an HTTP server running `NODE_ENV=test` without `CMS_TEST_SERVER=1` answers 503 for every request. Test mode disables rate limiting. PHPUnit is exempt via `runningUnitTests()`. The webhook contract router sets the flag, and the `DEPLOY_PHP.md` contract-server instructions include it.
- **Protected databases:** `Env` refuses `DB_NAME=conference_cms_test` in every mode, and `conference_cms` outside production.
- **Retired** `backend-php/tests/contract/start-php.sh`. It was an unreferenced early launcher that exported `DB_NAME=conference_cms_test`; it now exits 1 with a pointer to `DEPLOY_PHP.md`.
- **Rate-limit store:** the file store now logs when it cannot open its file. It previously failed open silently.
- **Docs:** `.env.example` and `DEPLOY_PHP.md` document `CLIENT_ORIGINS`, `TRUST_PROXY` and `CMS_TEST_SERVER`.

### Verification
- **PHPUnit 52/52 (197 assertions).** 11 new `OriginAndProxySecurityTest` tests cover:
  - both local origins accepted
  - 7 lookalike and unapproved origins rejected (including `https://cms.localhost`, `http://localhost:5276`, `null`, trailing slash)
  - Fetch Metadata
  - CORS echo
  - the origin parser
  - XFF spoofing with hop counts and named ranges
  - TRUST_PROXY validation
  - test-mode refusal and its opt-in
  - Env refusing the protected DBs and `TRUST_PROXY=true`
- `php -l` clean. Route inventory 368/368.

### Intentional differences from Node (added to the table above)
- Multiple approved origins (Node: one).
- `TRUST_PROXY=true` is refused (Node: accepted).
- Fetch Metadata check (Node: none).
- Test-mode HTTP opt-in (Node: none).

### Remaining risks
- Rate limiting is still skipped entirely under `NODE_ENV=test`, matching Node. Only explicitly flagged test servers can run that way now.

## Stage 4: Authentication and authorization: done (unit-verified; DB-backed tests in Stage 8)

### Correction to the audit
- **SEC-05 was a false positive.** I've corrected it in `CODEBASE_AUDIT.md`.
- `SubmissionFiles::download()` already calls `SubmissionService::core()`, which asserts the session's conference binding before the author/reviewer branches. Node's `loadSubmissionCore()` does the same.
- The approved behaviour (a conference-bound session cannot reach another conference's files; admin sessions are unbound) was **already in force**, so no code change was needed.

### Conference isolation audit (comparable endpoints)
- **Routes outside `/api/conferences/:id`, which the path-based guard doesn't cover:**
  - `/api/submissions/*`: every `:sid` route resolves through `core()` or `forAuthor()`, and `:id` routes through `assertMember()`. All of them assert the binding.
  - `/api/reviewer/*`: `loadOwnAssignment` and the bids routes assert it; `/assignments` uses `effectiveConferenceFilter`.
  - `/api/role-requests/:id/*`: `Guards::assertConferencePermission`, which includes the binding.
  - `/api/me/*`, feedback "mine", agenda: filtered with `keepBoundConferenceRows` or the bound-conference SQL scope.
- **Nested IDs under `/api/conferences/:id` (IDOR):** I sampled 11 by-id write paths: announcements, Q&A moderation, ratings/feedback moderation, members, registration fees, rooms, materials, committees, receipts and audience consent. Each loads the row with `AND conference_id = ?` (usually `FOR UPDATE`) before the unscoped `UPDATE … WHERE id = ?`. No IDOR was found. This was a sample, not an exhaustive proof.

### What changed
- **Atomic single-use tokens** (`AuthService.php`, new private `consumeToken`):
  - Password reset and invitation acceptance now consume the token first, inside the transaction, with `UPDATE … WHERE id=? AND used_at IS NULL AND expires_at > NOW(3)`. Anything other than exactly one affected row rolls back with the usual "invalid or has expired" error.
  - A concurrent second request with the same token can no longer succeed.
- **Email verification** (new `app/Modules/Auth/EmailVerification.php`; existing schema, no migration):
  - **Tokens:** 32 random bytes, stored as SHA-256 only, valid 24 h, consumed atomically (`FOR UPDATE` plus a conditional update). A new link invalidates the account's older links.
  - **Who must verify:** accounts created at or after `EMAIL_VERIFICATION_ENFORCED_FROM` (default `2026-12-01T00:00:00Z`; production refuses a future value).
  - **Not locked out:**
    - All 825 existing accounts in `conference_cms_php_test` predate the default cutoff, so they are unaffected.
    - Platform administrators are always exempt, and the admin login path is untouched.
    - Following an invitation, password-reset or verification link marks the address verified.
  - **Enforcement:**
    - Conference sign-in returns `403 email_not_verified` after a correct password (audited as a login refusal). Join-with-existing-account also returns it.
    - Sign-up creates no session until the address is confirmed and responds with `verification_required: true`.
  - **New PHP-only routes:**
    - `POST /api/auth/verify-email` (`{token}`; auth rate limit).
    - `POST /api/auth/resend-verification` (`{email, conference?}`): always the same generic response, a 60 s per-account cooldown, and rate limits of 5 per 15 min per IP plus 3 per 15 min per email.
  - **Email:** the `email_verification` template has a built-in default body, so no reference-data row is needed; an admin may still add one. It is delivered after the response is flushed, so timing reveals nothing, and through the Stage 1 safety guards.
  - **Frontend:**
    - New `/verify-email` page. Confirming takes a click, so link scanners can't spend the token.
    - The sign-in form shows "Send a new confirmation link" on `email_not_verified`.
    - The sign-up form shows the server's confirm-your-email message.
- **Account-enumeration review:**
  - **Fixed:** login, admin login and join-with-existing-account now spend one bcrypt check (`TIMING_EQUALISER_HASH`, cost 12) for unknown, inactive or locked accounts. Previously they returned early, so response time revealed which emails had accounts.
  - **Already sound:** forgot-password and resend-verification return generic messages, with email sending moved after the response.
  - **Accepted, documented:** `POST /auth/register` returns `409 account_exists`. The sign-up UI relies on it to offer "join with your existing account". It is rate-limited (auth, 20 per 15 min per IP). Removing it would need a UX redesign.
- **Route inventory script:** now accepts exactly the two documented PHP-only routes and still fails on any other extra route.

### Verification
- **PHPUnit 59/59 (211 assertions).** New `EmailVerificationPolicyTest` covers:
  - grandfathered accounts
  - new accounts must verify
  - admins exempt
  - default cutoff
  - production refusing a future or invalid cutoff
  - escaping in the built-in email
  - `LoginTimingTest` (the equaliser hash is bcrypt at `BCRYPT_COST`)
- **Route inventory:** 368/368 canonical plus 2 documented PHP-only routes.
- **Frontend:** `tsc` clean, `eslint src` clean, vitest 138/138, production build succeeds.
- **Pending for Stage 8, against the isolated DB:**
  - concurrent reset-token redemption
  - verify-token single use and expiry
  - unverified login refusal versus legacy-account login
  - resend cooldown
  - the cross-conference download refusal

### Remaining risks
- SEC-06 (password maximum length / bcrypt 72-byte truncation) is not yet addressed, because it changes client-visible validation in both schemas.
- Contract scenarios that sign up a *new* account and expect an immediate session will now differ from Node. This is intentional. Run them with `EMAIL_VERIFICATION_ENFORCED_FROM` set after the run, and record that as a test configuration.

## Stage 5: Email reliability: done

### What changed
- **Failure classification** (`EmailDelivery`):
  - **SMTP:**
    - The connection is opened explicitly first (`start()`). A connect, TLS or login failure is *transient*, because nothing was handed over.
    - An explicit 4xx reply is *transient*. An explicit 5xx reply is *permanent*.
    - A link lost after handover is *uncertain*, so it is never retried, which prevents duplicates.
    - This replaces the previous rule, which made every transport error final (EML-02).
  - **Brevo:**
    - A connect failure is transient. A timeout after the request was sent is uncertain.
    - HTTP 429, 5xx, 401 and 403 are transient. Other 4xx are permanent.
    - API keys and tokens are redacted from stored errors.
- **Retries:** bounded at 5 attempts with exponential backoff (2, 4, 8, 16 min), using the existing worker query. Permanent and uncertain failures go straight to the maximum.
- **Duplicate prevention:**
  - The existing atomic claim stays (`SKIP LOCKED`, conditional `queued→sending`).
  - Uncertain outcomes are never auto-retried.
  - SMTP now sends a stable `Message-ID: <cms-email-<email_logs.id>@<sender domain>>`, so manual retries are recognisable as the same message.
- **TLS:** the new `SMTP_REQUIRE_TLS` (default `true` in production) refuses a session that did not negotiate TLS. Outside production, SMTP login is optional, so an unauthenticated local catcher works. Production still requires `SMTP_USER` and `SMTP_PASS`.
- **Central quota:**
  - New `App\Email\EmailQuota`, configured by `EMAIL_DAILY_LIMIT` (default 300).
  - It replaces three hard-coded copies in `BulkEmailService`, `FeedbackService` and `ReviewService::remindAll`.
  - Response field names and messages are unchanged; the limit number in messages now comes from config.
  - It stays platform-wide, because provider caps apply to the sending account.
- **Safe local mail catcher:** new `backend-php/scripts/dev/smtp-sink.php`. It is loopback-only, writes `.eml` files, never relays, and offers failure-injection modes.
- **Template and workflow review:**
  - Every template key the code queues resolves to a template row or a built-in default.
  - Four DB templates (`attendance_confirmed`, `deadline_reminder`, `full_paper_reminder`, `registration_received`) are unused by both backends and kept as reference data.
  - Documented in `EMAIL_SYSTEM_SETUP.md` §5.
- **Pre-existing bug fixed:** `backend-php/.env.example` line 1 had an unquoted `APP_NAME=Conference Management System`, which Laravel's dotenv rejects. A `.env` copied from the template would not boot. Quoted it, and verified the template now parses with zero `Env` issues.
- **Docs:** new `EMAIL_SYSTEM_SETUP.md` covers architecture, the classification table, guards, catcher usage, verification, workflows, production SMTP/Brevo configuration and a checklist. `.env.example` documents `EMAIL_DAILY_LIMIT`, `EMAIL_VERIFICATION_ENFORCED_FROM`, `SMTP_*` and `SMTP_REQUIRE_TLS`.

### Verification
- **PHPUnit 68/68 (248 assertions).** The new `SmtpDeliveryTest` (9 tests) runs real SMTP conversations against the sink on a random loopback port. It covers:
  - delivery with the stable Message-ID
  - a blocked recipient never connects
  - 451 at RCPT is retried
  - 451 after DATA is retried
  - 550 is final
  - a closed port is retried
  - a dropped link after DATA is uncertain
  - `SMTP_REQUIRE_TLS` refuses a plaintext server, and nothing is written
  - the Brevo status table
- No sink processes were left running.
- `composer audit` is clean. Route inventory 368/368 plus 2.
- No email was sent anywhere except the loopback sink inside the tests.

### Remaining risks
- A DB-backed worker test (claim → sink → `sent`; transient → `attempts+1`; final → `attempts=5`) needs a database, so it runs in Stage 8 against the isolated DB.
- Password-reset email is queued rather than inline, so in development it arrives only when the worker is enabled with a cutoff. Production is unaffected.
- No idempotency key exists per business event. A client retrying the same HTTP request can still enqueue twice for flows without their own uniqueness constraint.

## Stage 6: Repository cleanup: done

See `CLEANUP_REPORT.md` for the full inventory.

### What changed
- **Deleted the approved §7A artefacts (≈209 MB):** `test-results/`, `playwright-report/`, `test-results-tail/`, stale `dist/`, 13 migration browser-output folders, three old logs and `server/tsconfig.tsbuildinfo`. All were untracked or ignored generated output, re-checked before deletion. `laravel.log` was truncated.
- **Preserved all §7B items**, now ignored where appropriate: the schema dump, the Node helper, synthetic storage and the zip.
- **`.dockerignore`:** synthetic storage, migration scripts, test files, SQL dumps, locks and logs are excluded (DEP-01). Verified with a context simulation, because Docker isn't installed.
- **`.gitignore`s:** env backups, synthetic storage, runtime locks, catcher output and browser-run output.
- **`eslint.config.js`:** ignores `backend-php/` (QA-02).

### Verification
- `npm run lint` exit 0 (it previously failed with 2 errors).
- The Docker-context simulation found none of `.env`, `tests/`, `scripts/`, `storage-files/` or `storage-node-contract/`.
- `git status` after cleanup shows only the intended config changes. §7B files still exist on disk.

### Noted
- An untracked `backend-php/.env.before-origin-fix` appeared during the session. It was not created here and was not opened; it is now ignored.
- `backend-php/.env` was also changed today outside this work: `PORT=4237`, `CLIENT_ORIGIN=http://localhost`. It was left as is; Stage 7's start script supplies the origins through the process environment.

## Stage 7: Local application startup: done

### What changed
- **New `start-php.ps1` (Windows PowerShell 5.1 compatible) and `stop-php.ps1`.** Usage is documented in `DEPLOY_PHP.md` §"Interactive local stack".
- **Pre-flight checks:**
  - tools and dependencies
  - `.env` present, with refusal of the Node reference DB names
  - MySQL on 3306
  - **port conflicts**: the owning process is named, with secrets redacted from its command line, and the script exits 1
  - Apache on 80 (warns only; XAMPP is never started or changed)
- **Starts:** PHP `-S 127.0.0.1:4237` and Vite `127.0.0.1:5276 --strictPort`, with `NODE_ENV=development` (never test), both approved origins, `APP_URL=http://cms.localhost` and `EMAIL_WORKER_ENABLED=false`. No Node backend, email worker or scheduler.
- **How settings reach the servers:** they go into the new processes' environment block only. Neither `backend-php\.env` nor the caller's session is modified, and nothing secret is printed.
- **Post-start checks:** health, frontend, the origin self-test from both approved origins (a validation-only request that writes nothing to the DB), and the route through `cms.localhost` when on the default ports.
- **`stop-php.ps1`:** stops only the recorded processes, and only if each PID still runs the same command.
- **`.gitignore`:** `/.local-run/`.

### Bug found and fixed while verifying
- With `Start-Process`, the server processes inherited the caller's output pipe. Any caller that captured the script's output (a pipe, CI, `$x = …`) then waited forever, even though the script had exited.
- Clearing the inherit flag on the standard handles was **not** enough (tested; it still hung).
- The servers are now created through WMI `Win32_Process.Create` with an explicit environment block, so they inherit no handles. Each is wrapped in `cmd.exe` for log redirection, and stop uses `taskkill /T`.

### Verification
- **Conflict detection (`-CheckOnly`) while the user's own stack held 4237/5276:** exit 1, naming `php.exe -S 127.0.0.1:4237 …` and `node … vite.js --port 5276`.
- **Full run on side-by-side ports 4238/5277**, so the user's running stack was never touched:
  - API healthy (DB 3 ms, worker off, 1,200 queued untouched)
  - frontend up
  - writes accepted from `http://cms.localhost` and `http://127.0.0.1:5277` (HTTP 400 from validation)
- **Additional live probes against that instance:**

| Request | Result |
|---|---|
| through the Vite proxy with either approved origin | 400 |
| `Origin: http://evil.example` | 403 |
| `Origin: https://cms.localhost` | 403 |
| no Origin with `Sec-Fetch-Site: cross-site` | 403 |
| write with `X-Admin-View-As` | 403 |
| CORS echo for the direct origin | `http://127.0.0.1:5277` |

- **Piped-output run:** completes with exit 0 (previously hung).
- **Stop:** frees both ports with 0 orphan processes; the user's processes on 4237/5276 are unaffected.

### Observed on the user's currently running stack (not changed)
- It was started with `php artisan serve --port=4237`, reading `backend-php\.env` (`CLIENT_ORIGIN=http://localhost`).
- A validation-only write from `Origin: http://cms.localhost` through `http://cms.localhost` returns **403**. That is the INT-01 symptom.
- Restarting with `.\stop-…` your processes, then `.\start-php.ps1`, fixes it. Not done here, to avoid interrupting your session.
