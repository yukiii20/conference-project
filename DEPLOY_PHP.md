# PHP backend operation and cutover prerequisites

## Local operation

Run the backend with PHP 8.3 and the packages pinned in `backend-php/composer.lock`. Install from `backend-php/` with `composer install --no-interaction`. Use the environment template to create a local, untracked configuration. Configure the existing MySQL 8 schema before starting the application. For migration verification, the only approved target is `conference_cms_php_test` with `cms_php_test` on loopback. Set `DB_NAME` and `DB_USER` explicitly. Check both the connected identity and its restricted grants before running any database-backed test. The Laravel skeleton's setup scripts include schema commands and are unsuitable for this database.

| Setting | Local migration value or purpose |
|---|---|
| `APP_ENV`, `NODE_ENV` | Laravel environment and compatibility API environment. Interactive local use: `development` (see `start-php.ps1`). Contract test servers only: `NODE_ENV=test` **plus** `CMS_TEST_SERVER=1`; without that flag an HTTP server in test mode answers 503, because test mode disables rate limiting. |
| `CLIENT_ORIGINS` | Optional extra exact browser origins, comma-separated (no wildcards), e.g. `http://cms.localhost,http://127.0.0.1:5276`. https-only in production. |
| `TRUST_PROXY` | Number of proxies in front of PHP (e.g. `1` on Render) or their ranges (`loopback`). `true` is refused because it trusts a client-supplied address. |
| `APP_KEY`, `SESSION_SECRET` | Independently generated local secrets. Keep them out of Git, test output, and fixture files. |
| `DB_HOST`, `DB_PORT`, `DB_NAME`, `DB_USER`, `DB_PASSWORD` | Isolated MySQL connection. Production SSL settings require separate validation. |
| `APP_URL`, `CLIENT_ORIGIN` | Frontend URL and exact browser origin, including protocol and port. Keep loopback hostnames consistent. |
| `EMAIL_MODE` | Set to `console` for migration verification. |
| `STORAGE_DRIVER`, `STORAGE_DIR` | Use `local` and a dedicated test storage directory. Production S3-compatible storage requires its approved bucket and credentials. |
| `CRON_SECRET`, `BREVO_WEBHOOK_SECRET` | Set synthetic values only for focused maintenance or webhook tests. Keep both unset for ordinary local API comparisons. |

### Interactive local stack (`start-php.ps1`)

From the repository root, in Windows PowerShell:

```powershell
.\start-php.ps1              # PHP API 127.0.0.1:4237 + Vite 127.0.0.1:5276, via http://cms.localhost
.\start-php.ps1 -CheckOnly   # pre-flight checks only
.\stop-php.ps1               # stops only what start-php.ps1 started
```

**What the script does:**
- Checks for php and node, installed dependencies, `backend-php\.env`, and a safe `DB_NAME` (it refuses `conference_cms` and `conference_cms_test`).
- Checks that MySQL is listening on 3306.
- Checks that both ports are free. If one is taken, it names the owning process and exits.
- Checks whether Apache is listening on 80. It never starts or changes XAMPP.
- Starts the two servers with `NODE_ENV=development`, `CLIENT_ORIGIN=http://cms.localhost`, `CLIENT_ORIGINS=http://cms.localhost,http://127.0.0.1:5276`, `APP_URL=http://cms.localhost` and `EMAIL_WORKER_ENABLED=false`. It clears any `CMS_TEST_SERVER`.
  - These values are passed to the server processes only; `backend-php\.env` and your shell are not changed.
  - No Node backend, email worker or scheduler is started.
- Verifies the result:
  - `/api/health`
  - the frontend
  - a validation-only `POST /api/auth/login` from each approved origin, which must return 400 (not 403)
  - the route through `http://cms.localhost`
- Prints only non-secret settings. Logs and PIDs go to `.local-run\` (git-ignored).

`start.bat` still starts the Node reference stack and is kept for that purpose.

For interactive local use, prefer `start-php.ps1` over a manual start. To start an isolated **contract test** API on loopback from `backend-php/`:

```powershell
$env:NODE_ENV = 'test'
$env:CMS_TEST_SERVER = '1'
$env:EMAIL_MODE = 'console'
$env:CLIENT_ORIGIN = 'http://127.0.0.1:5276'
php -S 127.0.0.1:4244 -t public public/index.php
```

From the repository root in another terminal, point the unchanged Vite proxy at PHP.

```powershell
$env:VITE_API_PROXY_TARGET = 'http://127.0.0.1:4244'
npm run dev -- --host 127.0.0.1 --port 5276
```

## Verification and workers

- Run `php vendor/bin/phpunit --do-not-cache-result` and `composer validate --no-check-publish` from `backend-php/`.
- Run `php backend-php/scripts/check-route-inventory.php` from the repository root to compare active PHP mounts with the 368 canonical method/path pairs.
- Use `backend-php/scripts/start-node-contract.ts` (run with `tsx`, not plain `node` — it imports `server/src/app.ts` directly from TypeScript source) to start the Node reference without background timers. Run `node backend-php/tests/contract/run.mjs <scenario-file>` from the root with `NODE_BASE`, `PHP_BASE` and `STAMP` set explicitly. **`STAMP` is not the literal run marker** — `run.mjs` appends the scenario's index within its file (`0` for a file with one scenario), so a scenario using `STAMP=foo` actually runs as marker `znfoo0`/`zpfoo0`; seed fixtures with that exact suffixed marker, not the bare `STAMP` value. A handful of scenarios need a second isolated PHP server on `PHP_PEER_BASE` for `concurrentStatuses` steps (e.g. 70, 71, 80, 81) — start a second `php -S` instance against the same database.
- Run `php artisan schedule:list` to inspect the scheduled jobs. The scheduler uses `php artisan schedule:work` or a once-per-minute invocation of `php artisan schedule:run`. The email worker uses `php artisan emails:work` and offers `--once` for a single batch. These commands process all eligible rows. Use an isolated fixture set before running them for verification.
- The external maintenance endpoint is `POST /api/internal/tick` using the Bearer token configured in `CRON_SECRET`. The local Supervisor configuration includes PHP-FPM, Nginx, the email worker and the scheduler. Verify the image and all four supervised processes before cutover.

A `php -S` dev-backend instance left running for many hours across a long session can degrade to the point of returning intermittent 502s through the Vite proxy (observed directly: a healthy `php -S 127.0.0.1:4244` process, after serving admin-portal browser tests for roughly 6 hours, started failing requests until restarted). Before trusting a browser-regression result in a long-running session, restart the dev-backend process and verify no orphaned `chrome.exe`/`php.exe` processes remain from earlier interrupted test runs (killing a background test task via its process manager does not reliably clean up the Chromium children it spawned).

The shared `e2e-conf` fixture inside `conference_cms_php_test` has no usable reset mechanism from within this migration: the original reset-and-rebuild script (`server/tests/e2eSeed.ts`) hardcodes `DB_NAME = 'conference_cms_test'`, a database this migration must never touch, and cannot be pointed elsewhere without editing that original file. Two concrete consequences to expect in a long session: (1) the isolated copy of e2e-conf can be missing baseline data the original specs assume exists (a "General" free registration category, and `e2e-staff`/`e2e-manager`/`e2e-reviewer` fixture accounts/memberships, were all found missing and restored this session via the normal convenor/admin API, copying `e2eSeed.ts`'s own literal values); (2) several original specs are not idempotent against a long-lived reused fixture — re-running `badges.spec.ts` after `e2e-author`'s registration has already been checked in, or `bulkEmail.spec.ts` after more than one bulk send shares its literal test subject, will fail on the *second* run even though the backend performed every action correctly both times. Run each original spec at most once per session where possible, and don't treat a second-run failure on these specific tests as a regression without checking the underlying data first.

Submission metadata stripping uses a qpdf executable resolved via `Symfony\Process\ExecutableFinder` on the **PHP server process's own `PATH`** — not just the shell you happen to be running test commands from. If `php -S ...` was started in a terminal without qpdf on `PATH`, every submission PDF upload 500s with "PDF metadata removal is unavailable," regardless of what's on PATH elsewhere. For local Windows verification, extract the portable `qpdf-12.4.2-msvc64.zip` into ignored workspace storage (`backend-php/storage/framework/testing/qpdf-12.4.2-msvc64/`) and prepend its `bin` directory to `PATH` in the exact command that launches `php -S`. This continuation checked the release asset's SHA-256 `DB87077E683630C1217E0E8F9A20A9749D952AB676E881C3689187763A5DE25D`. Verify the image's qpdf supports the same metadata options before packaging. [qpdf 12.4.2 official release](https://github.com/qpdf/qpdf/releases/tag/v12.4.2)

Install `pypdfium2==5.15.2` into a test-only directory to extract text and render sample documents for comparison. The PDF runtime uses the Composer-pinned TCPDF package and its generated font tables. The image still needs a verified reproducible font asset step. [pypdfium2 release](https://pypi.org/project/pypdfium2/5.15.2/)

## Cutover and rollback

The existing Vercel `/api` and `/files` rewrites and Render Node service remain authoritative. As of 2026-11-30, all 368 canonical routes are implemented and the great majority are contract- and browser-verified (see `FINAL_MIGRATION_REPORT.md` for the current authoritative summary and the remaining open items — principally Review Portal's `remind-all` success path, pending a natural UTC-day email-quota reset, and the historical Audience backfill, a separate data-migration requirement with no canonical source SQL supplied). A cutover still requires: a full, deployed-environment-identical performance comparison (k6, not the local dev-server smoke test recorded here), tested TLS and cookie/origin behavior against the real production domain, confirmed durable storage with read access to existing private and public objects, and a Docker/PHP-FPM/Nginx/Supervisor image rehearsal including a local rollback drill. Verify the PHP image, fonts, storage tooling, and worker supervision before changing either upstream.

Record the current Node origin, worker scheduling, and storage configuration before a future cutover. To roll back, restore both rewrites to the existing Node service, halt PHP maintenance invocations and workers, and re-enable the Node scheduler once PHP jobs have drained. Keep the authoritative database and object storage intact. Confirm health, sign-in, private file access, and queued jobs through Node before closing the rollback.
