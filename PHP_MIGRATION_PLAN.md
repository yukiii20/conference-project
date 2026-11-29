# PHP Backend Migration Plan

Status as of 2026-11-30: all 368 canonical routes are implemented (`php backend-php/scripts/check-route-inventory.php` passes with zero missing/unexpected/duplicate). Verification is essentially complete — every module has been contract-tested against the Node reference, including the full original `e2e/audience.spec.ts` and `e2e/agenda.spec.ts`/`e2e/sessionTimer.spec.ts`/`e2e/adminPortal.spec.ts` journeys passing end-to-end. See `FINAL_MIGRATION_REPORT.md` for the authoritative current summary, outstanding items (Review Portal `remind-all`'s success path pending a natural UTC-day quota reset; the historical Audience backfill, which remains a separate, unresolved data-migration requirement with no canonical source SQL available) and exact continuation instructions. Do not trust a specific "N/368" figure quoted in an individual dated entry below as more current than that report. Keep the Node backend and React frontend authoritative in production until an explicit cutover decision is made; never push this branch.
Branch: `php-backend` (created locally for this migration; never push).
Inventory checked against `server/src/app.ts`, all 39 Express route files, middleware, jobs, email, storage, config, `src/lib/api.ts`, React callers, `e2e/`, `load/`, and the files present in `backend-php/`. Historical SQL is available only through Git history. The supplied root `current_schema.sql` was reviewed; its non-destructive resume import and Phase 1 DB verification are complete in the dedicated PHP test database (71 tables, 14 triggers). Five authoritative reference exports are loaded there; the importer decodes the subject/body HEX fields in `email_templates_hex.csv`.

---

## 0. Summary and the main surprises

| Item | What the task assumed | What the code actually has |
|---|---|---|
| Endpoints | about 241 | **368** (366 in routers plus `/api/health` and `/files/public/*`); full table in Appendix A |
| Modules | 29 listed | **39 router modules**. Not in your port list: `invitations`, `agenda`, `sessionTimer`, `abstractBook`, `feedback`, `audience`, `publication`, `archive`, `postConference`, `registration/receipts`, `emailWebhooks`, `jobs/tick` (`/api/internal/tick`), platform analytics (`/api/admin/analytics*`) |
| Background jobs | 4 | **5 plus a tick endpoint**: email worker (with stuck-row recovery), session cleanup, announcement publisher, review reminders, **schedule-change emails**. Also `POST /api/internal/tick`, which runs all of them and is called every 10 min by a GitHub Actions workflow because the Render free plan goes to sleep |
| DECIMAL in JSON | "numbers stay numbers" | mysql2 is used **without** `decimalNumbers`, so DECIMAL columns (amounts) and `SUM()`/`AVG()` results reach the frontend as **strings** (`"1500.00"`). Parity means PHP must also return strings there. PDO does this by default, which helps. |
| Server code size | | about 27,000 lines of TypeScript in `modules/`, 1,590 lines of zod schemas (106 object schemas, 77 refine/transform rules), 86 Vitest files, 23 Playwright spec files (73 tests) |
| Local tooling | | User confirms PHP 8.3.37, Composer 2.11.3 and required PHP extensions are installed, but this shell cannot resolve PHP, Composer, Docker, qpdf, `pdftoppm`, `mysqld`, or `mysql` on `PATH`. k6 availability was not checked. No software was installed. |

The port is large. A realistic estimate is in §9. The rest of this plan explains how to keep the API contract exact while doing it.

---

## Existing PHP implementation audit

`backend-php/` is a partial implementation, not a complete Laravel API:

- Laravel 12 is required in `composer.json` (`php` constraint currently `^8.2`; target runtime for this migration is PHP 8.3.37). `bootstrap/app.php` registers only `routes/web.php`, whose only route is `/` returning the Laravel welcome view. There are no API route registrations in Laravel and no Laravel feature controllers/models/migrations discovered in the inspected tree.
- A parallel custom HTTP stack exists under `app/Http/` (`Router`, `Routes`, request/response, middleware, error handling), with custom DB access under `app/Db/`. It is not wired into Laravel's route lifecycle. The migration should consolidate on Laravel routing/middleware rather than grow two competing HTTP stacks.
- Existing feature code: `app/Modules/Auth/` (service, routes, validation; substantial account/session flows), `Registration/` (registration core and fee helpers), `Audience/Ticket.php`, and `Submissions/DeadlineWindow.php`. These are partial slices and must be compared against the Node contract before reuse.
- Existing shared code includes session/user/scope objects; guards, validation, rate limiting, conference-ended middleware; custom Z-like validation; transaction/DB helpers; audit, crypto, timezone, notification and email queue helpers; local/S3 storage drivers and file sending; PDF/QR/Spreadsheet/Sanitizer Composer dependencies.
- Existing tests include a base TestCase and contract scenario/Zod parity tooling. They do not establish endpoint parity for the full Node API. `backend-php/README.md` is still Laravel scaffold documentation.
- There are no canonical SQL files in `database/` in this checkout. Do not use Laravel schema migrations or alter assumed table definitions/triggers. Obtain the authoritative SQL from the project owner before database-backed implementation or tests.

## 1. Route inventory

The full table of all 368 endpoints (method, full path, module, auth/permission, other middleware, validation schema, and a hint of the response taken from the handler) is in **Appendix A**. It was generated from the source in mount order, so its row order is the order in which Express tries routes.

Columns:
- **Auth / permission**: `public`, `auth` (requireAuth), `admin`, `super-admin`, `conf-perm: <code>` (requireConferencePermission), `conf-role: [...]`, `machine secret`. `+handler check` means the handler or service also calls `assertConferencePermission` or a similar ownership check after loading the record. Those checks are ported together with the service code, not as middleware.
- **Validation**: `body:<schema>` / `query:<schema>`, defined in the module's `validation.ts`. Each schema is ported 1:1 (see §3, zod).
- **Response**: the first `res.json(...)` / file send found in the handler, plus explicit status codes. This is a hint only. The exact response shapes come from **recorded Node responses** in the contract harness (§6), not from hand-written specs.

Routes per module: registration 41 (29 + 12 receipts), audience 36, schedule 30, admin 26, reviews 21, certificates 20, auth 15, submissions 13, conferences 11, members 10, committees 10, archive 10, feedback 9, bulkEmail 9, me 9, supporters 8, agenda 8, speakers 7, announcements 7, publication 7, abstractBook 6, suggestions 6, analytics 6, tracks 5, sessionTimer 4, emails 4, emailTemplates 4, invitations 3, roleRequests 3, platformSettings 3, badges 3, deadlines 2, settings 2, reports 2, postConference 2, dashboard 1, activityLog 1, webhooks 1, tick 1.

### Mount-order rules that must survive the port
1. `conferencesPublicExtrasRouter` (`/public-deadlines`, `/public-track-count`, `/public-stats`) is mounted before `conferencesRouter` (`/public`, `/:slug`), so the literal paths win over `/:slug`.
2. `GET /api/conferences/:slug` matches **any** single segment that comes after it. Every conference-scoped router uses `/:id/...` with two or more segments, so nothing else is shadowed. `manage.routes` uses `/:id/details` for this reason.
3. Inside routers, literal sub-paths are registered before parameter paths (for example `/:id/sessions/detailed`, `/warnings` and `/chair-candidates` come before `/:id/sessions/:sessionId`, and `/:id/members/invitations` before `/:id/members/:membershipId`). The PHP router keeps the same registration order. In Laravel, the **uncached** route collection matches in registration order, so I will not rely on `route:cache` until a test proves the same order with the cache on.
4. `/api/admin` is shared by four routers (platform analytics, admin, admin emails, platform settings admin, suggestions admin), and `/api` by six (certificate verify, platform settings public, suggestions public, agenda, agenda feed, feedback/me). They are registered in the same order.
5. `/api/calendar/:token.ics`: Express reads `:token` up to the literal `.ics`. The PHP route uses `{token}.ics` with a regex constraint.

### Express behaviours the PHP router must copy (or you decide otherwise, see §10)
- Unknown route: Express's own **HTML** 404 (`<!DOCTYPE html>…<pre>Cannot GET /api/x</pre>`), not JSON.
- Routing is **case-insensitive** and ignores a trailing slash (`/api/auth/me/` works).
- `HEAD` is answered by every `GET` route. `OPTIONS` is answered by CORS preflight (204).
- `req.body` is `{}` unless `Content-Type` is JSON, so validation then returns the normal 400 with `fields`.
- Query strings use `qs` parsing: `a=1&a=2` becomes an array. PHP's `$_GET` keeps only the last value, so the PHP side parses the raw query string itself.
- **Malformed JSON and bodies over 100 kb currently return 500** `"Something went wrong. Please try again."`, because `errorHandler` ignores body-parser's `status`. Strict parity means copying this (see §10, decision 3).

---

## 2. Middleware inventory

Global middleware, in this order (app.ts):

| # | Middleware | Behaviour to reproduce |
|---|---|---|
| 1 | `trust proxy` | `TRUST_PROXY`: `"true"`, `"false"`, a hop count (`"1"` on Render) or a name (`loopback`). Sets `req.ip`, which the rate limiters and `auth_sessions.ip_address` use. PHP: derive the client IP from `X-Forwarded-For` using the same hop logic (Laravel `TrustProxies` with explicit settings). |
| 2 | `helmet` 7.2.0 | Defaults plus `crossOriginResourcePolicy: cross-origin` and CSP `default-src 'none'; img-src 'self'; object-src 'none'; frame-ancestors 'none'` merged with helmet's default directives. **The exact header set will be captured from the running Node server in Phase 1** and copied byte for byte, rather than rebuilt from memory. Also removes `X-Powered-By` (PHP: `expose_php=Off`, and nginx `server_tokens off`). |
| 3 | `cors` | `origin: CLIENT_ORIGIN`, `credentials: true`; preflight 204 with the default methods `GET,HEAD,PUT,PATCH,POST,DELETE` and reflected request headers; `Vary: Origin`. |
| 4 | `compression` | gzip when over 1 kb and the client accepts it. PHP: nginx `gzip on; gzip_min_length 1024; gzip_types application/json …`. |
| 5 | `cookie-parser` | Only reads `cms_session`. |
| 6 | `express.json({limit:'100kb'})` | Size limit and the JSON-only rule (see §1). |
| 7 | `requireMatchingOrigin` | For non-GET/HEAD/OPTIONS: if `Origin` is present and not equal to `CLIENT_ORIGIN`, return 403 `Cross-origin request blocked.`. A missing Origin is allowed. |
| 8 | `blockWritesInAdminViewAsMode` | For non-safe methods: if the `x-admin-view-as` header is present, return 403 `This is a read-only admin view. Sign in as the convenor to make changes.`. |

Per-route middleware:

| Middleware | Behaviour |
|---|---|
| `requireAuth` | Resolves the session (§2a). 401 `You must be signed in.`. If the session is bound to a conference and the URL is `/api/conferences/<uuid>/…` for another conference, 403 `You are signed in to a different conference. Sign in at this conference to continue.` with `code: wrong_conference`. Opens the **session scope** (AsyncLocalStorage); PHP uses a request-scoped `SessionScope` service, which is simpler because PHP handles one request per process. |
| `requireAdmin` | requireAuth, plus admin powers only for an **unbound** (admin-login) session where `isPlatformAdmin` is true. Otherwise 403 `Administrator access required.`. |
| `requireSuperAdmin` | requireAdmin plus `isSuperAdmin`, else 403 `Only a super administrator can do this.`. |
| `requireConferencePermission(code, getId=params.id)` | requireAuth. If there is no conference id: 403 `Could not determine which conference this applies to.`. Then `assertConferencePermission`: session-scope check, admin bypass, then the permission set from `getConferencePermissions`, else 403 `You do not have permission to do this.`. |
| `requireConferenceRole(roles)` | Same pattern, with an active `conference_members.role_code IN (...)`. |
| `refuseWhenConferenceEnded` (3 variants) | After auth and before upload parsing: 409 `code: conference_ended` once the conference has ended (resolved from `:id`, `:sid` or `:aid`). |
| `validateBody` / `validateQuery` | zod `safeParse`. On failure: 400 `{ error: { message: 'Please fix the highlighted fields.', fields: { <first path segment>: <first message> } } }`. On success the **parsed (trimmed, lower-cased, defaulted, unknown-keys-stripped) value replaces the body or query**. |
| multer `.single('file')` | Memory storage, `files: 1`, per-route `fileSize` limit. Oversize: 400 `This file is too large.`; other multer errors: 400 `Could not read the uploaded file.`. |
| `errorHandler` | `AppError`: `{error:{message, fields?, code?}}` with its status. MySQL SQLSTATE 45000: 400 with the trigger's own message (some services map it to 409 first via `mapDatabaseError`). errno 1062: 409 `This already exists.`. errno 3819/4025: 400 `One of the values provided is not valid.`. Anything else: 500 `Something went wrong. Please try again.`. |

### 2a. Sessions and passwords (from `modules/auth/session.ts` and `service.ts`)
- Token: 32 random bytes as hex (64 chars). The DB stores `sha256(token)` hex in `auth_sessions.token_hash`.
- TTL: admin 30 min sliding (`last_seen_at` and `expires_at` pushed forward on every request; past idle, the session is revoked); remember-me 30 days; otherwise 12 h.
- Cookie `cms_session`: `httpOnly`, `sameSite=Lax`, `secure` in production, `path=/`; `Max-Age` only for remember-me (otherwise a browser-session cookie). Logout clears it with `path=/`.
- A non-admin session must be bound to an existing, non-deleted conference, otherwise it is revoked. A user who is not `active` has the session revoked.
- Lockout: 5 failures lead to `locked_until = now + 15 min`; success resets `failed_login_count` and sets `last_login_at`.
- bcrypt cost 12. PHP `password_verify` accepts bcryptjs's `$2a$`/`$2b$` hashes. New PHP hashes are `$2y$`, which I checked bcryptjs 2.4.3 also accepts (`node_modules/bcryptjs/dist/bcrypt.js:1293`), so rolling back to Node stays safe for passwords changed under PHP. Both truncate at 72 bytes.
- Tokens in URLs (`generateUrlSafeToken`): base64url characters, exact length. `random_bytes` plus a base64url encoding gives the same character set and length.

---

## 3. Library mapping (Node to PHP)

| Node | Used for | PHP choice | Parity notes |
|---|---|---|---|
| express, express-rate-limit, helmet, cors, compression, cookie-parser | HTTP stack | Laravel 12 routing and middleware (or Slim 4), custom middleware for each item in §2, nginx gzip | Rate limit headers: express-rate-limit 7.5 `standardHeaders: true` sends `RateLimit-Policy`, `RateLimit-Limit`, `RateLimit-Remaining`, `RateLimit-Reset`, and `Retry-After` on 429. Laravel sends `X-RateLimit-*` by default, so I write a small limiter that emits the draft-6 headers. |
| mysql2 | DB | PDO `pdo_mysql`, prepared statements, `ATTR_EMULATE_PREPARES=false`, `ATTR_STRINGIFY_FETCHES=false` | See §6 (JSON parity) for types. `IN (?)` with an array (mysql2 expands it) becomes a helper that generates the right number of placeholders. Never string-built SQL. |
| bcryptjs | passwords | `password_hash`/`password_verify` (cost 12) | See §2a. |
| zod 4.6.7 | validation | **A small zod-compatible schema library written in PHP** (`string()->trim()->min(2,'msg')->email()…`) | 237 fields use zod's **built-in** messages (for example `.max(80)` without a custom message), so errors such as `Too big: expected string to have <=80 characters` must match exactly. Laravel's validator cannot reproduce zod's messages, transforms (trim, lowercase, normalizePhone), defaults, unknown-key stripping or "first message per top-level key". A PHP mirror of the zod API used here (string/number/boolean/enum/array/object/optional/nullable/default/preprocess/refine/superRefine/transform/uuid/email/url/regex) keeps the schemas line-for-line comparable. Each schema gets a test that feeds the same inputs to zod (via a small Node script) and to PHP and compares the messages. |
| nodemailer | SMTP | `symfony/mailer` (SMTP transport; Laravel Mail wraps it) | Same `MAIL_FROM`, host, port and secure settings. `providerMessageId` comes from the Message-ID. |
| fetch to the Brevo API | email | Guzzle / Laravel `Http`, POST `https://api.brevo.com/v3/smtp/email`, 15 s timeout, same JSON body and the same error text `Brevo API error <status>: <body[0..500]>` | |
| pdfkit 0.20 | certificates, programme PDF, abstract book PDF, analytics report PDF, archive/conference report PDF | **TCPDF** (unit `pt`, top-left origin, base-14 core fonts) | pdfkit uses the core Helvetica/Times fonts, and TCPDF ships the same Adobe font metrics, so text widths, line wrapping and positions can match. Only WinAnsi characters work in core fonts in both. Pixel-level identity is not realistic, so the target is a side-by-side visual check (I will render both versions to PNG with poppler `pdftoppm`, which is installed, and show you an overlay/diff). |
| pdf-lib | removing PDF author metadata (anonymised review copies) | **`qpdf` binary** in the Docker image (`--remove-info --remove-metadata`), called with escaped arguments | Free FPDI cannot read PDFs with compressed object streams (most modern PDFs), so it is not a safe choice. Locally on Windows: `scoop install qpdf`. |
| jszip | removing DOCX `docProps/core.xml`/`app.xml` author fields | `ZipArchive` (ext-zip) and DOMDocument | |
| exceljs | xlsx exports (reports, analytics, feedback results, badges, audience) | PhpSpreadsheet | Same sheet names, column order, headers, widths, number formats and file names. Contract tests compare **cell values** after opening the file, because the bytes will differ (zip timestamps, styles.xml). |
| CSV (`utils/csv.ts`) | CSV exports | Native port of `csvCell`/`csvRow`: every cell quoted, formula-injection `'` prefix, Date as an ISO string, the same line endings and BOM handling as each Node route | Byte-identical CSV is the target. |
| qrcode | ticket QR PNG, certificate QR | `chillerlan/php-qrcode` (same error-correction level and margin) | The PNG bytes will differ. The decoded content and the image size can be made equal, and the test decodes both. |
| sharp | image re-encode, EXIF rotate, square photo crop | **Imagick** (ext-imagick): `autoOrient`, `cropThumbnailImage`, PNG/WebP/JPEG q90 | sharp's `position: 'attention'` (saliency crop) has no PHP equivalent. I propose a centre crop, which gives the same dimensions but possibly a slightly different framing (decision 5). Output bytes will differ, and only dimensions and format are compared. |
| file-type | content-based MIME sniffing | Port of the few magic-byte signatures actually used (PNG/JPEG/WEBP/PDF/ZIP-based DOCX/PPTX, etc., from `submissions/fileRules.ts`, `audience/materials.ts`, `receipts.ts`) | `finfo` reports DOCX inconsistently (`application/zip` or `octet-stream`), so a direct signature port gives exact parity. `finfo` is kept as a second check. |
| sanitize-html | email template HTML (allow-list `p br strong em a ul ol li h2 h3`, `a[href]`, schemes http/https/mailto, `discard`); strip-all for platform settings and suggestions | `symfony/html-sanitizer` with the same allow-list; strip-all via a DOM text walk | Entity encoding of the output can differ slightly (for example `&amp;`). Contract tests cover saved templates; any difference is listed in the parity report. |
| multer | multipart | PHP's native `$_FILES` / Laravel `UploadedFile`, with per-route size checks producing the same messages | `upload_max_filesize = 26M`, `post_max_size = 27M` (the biggest route limit is 25 MB). PHP rejects an over-limit upload before the route runs, so a middleware turns `UPLOAD_ERR_INI_SIZE` into the same 400 `This file is too large.`. |
| @aws-sdk/client-s3 | S3/R2 storage driver | `league/flysystem-aws-s3-v3` behind the same `StorageDriver` interface (`put/get/open/exists/delete`, `public`/`private` areas, `assertSafeKey`) | The same keys and paths are stored in the DB, so switching drivers never changes a URL. |
| setInterval timers | jobs | Laravel scheduler (`schedule:work` or cron `schedule:run`) and the tick endpoint | See §4. |
| dotenv and the zod env schema | config | `vlucas/phpdotenv` and a ported env validation with the **same refusal rules** (weak secret in production, https checks, SMTP/Brevo/S3/SSL completeness) | |
| node:crypto | tokens, sha256, timingSafeEqual, randomUUID | `random_bytes`, `hash('sha256')`, `hash_equals`, `ramsey/uuid` (v4) | |
| Intl.DateTimeFormat (18 call sites: ICS, PDFs, emails) | Asia/Kathmandu display | `IntlDateFormatter` (ext-intl) and `DateTimeZone('Asia/Kathmandu')` | ICU versions can differ in small details (comma placement, "Sept" vs "Sep"). Each formatter gets a test fixed against Node's output. `utils/timezone.ts` (`zonedWallTimeToUtc`, `localDateRangeToUtc`, `weekStartKey`, …) is ported with the same tests. |

---

## 4. Background work

| Job | Node timing | What it does | PHP |
|---|---|---|---|
| Email worker | every 10 s; recover stuck rows at start and every 5 min | `SELECT … FOR UPDATE SKIP LOCKED` batch of 20 queued rows, or failed rows with `attempts < 5` and back-off `2^attempts` minutes; mark `sending`; render template; send; then `sent` with `provider_message_id` and redacted `template_data`, or `failed` and `attempts+1`. Rows stuck in `sending` for more than 10 min go back to `queued`. | `php artisan emails:work` long-running loop (sleep 10 s), plus scheduled `emails:recover` every 5 min. The same SQL, so it is safe with two workers (SKIP LOCKED). |
| `sendQueuedEmailNow` (inline send for invites/tests) | Node starts the send and races it against 8 s; it reports `queued` while the still-running send continues. A later failure plus stale-row recovery can produce a duplicate attempt. | Wait for a bounded provider call; do not leave a background send racing the response. If the provider gives a definitive rejection, preserve normal retry policy. If timeout/connection loss makes delivery ambiguous, persist `failed`, raise attempts to the existing retry ceiling, and record “delivery outcome unknown; automatic retry suppressed.” Return a failed outcome with that message. An operator may use the existing explicit retry after checking delivery. This prevents automatic duplicate sends without schema changes, but cannot prove whether a provider accepted a request whose response was lost. |
| Session cleanup | at start, then daily | delete expired/revoked `auth_sessions`, used/expired `auth_tokens` | scheduler `daily()` plus `onOneServer` is not needed because the deletes are idempotent |
| Announcement publisher | every 60 s | `publishDueAnnouncements` | scheduler `everyMinute()->withoutOverlapping()` |
| Review reminders | hourly | `sendDueReminders` (INSERT IGNORE / FOR UPDATE claims) | scheduler `hourly()` |
| Schedule-change emails | every 5 min | `sendScheduleChangeEmails` | scheduler `everyFiveMinutes()` |
| `POST /api/internal/tick` | external cron every 10 min (GitHub Actions) | runs all six steps in order; Bearer `CRON_SECRET` (timing-safe); 404 if unset, 401 if wrong, 202 if a tick is already running | Same endpoint and responses. "Already running" uses an atomic cache lock instead of an in-memory flag, which is more correct with several PHP-FPM workers. |

Hosting needs: one container running **nginx + PHP-FPM + `schedule:work` + `emails:work`** under supervisord (or s6). On the Render free plan the container sleeps, so the existing tick workflow stays the safety net, as it is today. On a VPS: systemd units or supervisord, plus `* * * * * php artisan schedule:run`. On shared hosting: cron `schedule:run` every minute, and the email worker runs as a scheduled `emails:work --once`.

---

## 5. Environment variables

The same names as the Node backend, so the Render dashboard values carry over. Proposed `backend-php/.env.example` (created in Phase 1; no secrets):

```dotenv
# --- App ---
APP_ENV=development            # development | test | production   (replaces NODE_ENV; NODE_ENV is also read for compatibility)
PORT=4000                      # only used by the local dev server (php -S / artisan serve)
CLIENT_ORIGIN=http://localhost:5173
APP_URL=http://localhost:5173  # base for links in emails
TRUST_PROXY=                   # "1" on Render; empty locally
SESSION_SECRET=                # 32+ random chars in production (startup refuses weak values)
LOG_LEVEL=info

# --- Database (same as server/.env) ---
DB_HOST=127.0.0.1
DB_PORT=3306
DB_USER=cms_app
DB_PASSWORD=
DB_NAME=conference_cms
DB_POOL_SIZE=20                # accepted for compatibility; PHP-FPM uses one connection per worker
DB_SSL=false
DB_SSL_CA=
DB_SSL_CA_PATH=

# --- Email ---
EMAIL_MODE=console             # console | smtp | brevo
SMTP_HOST=
SMTP_PORT=465
SMTP_SECURE=true
SMTP_USER=
SMTP_PASS=
MAIL_FROM=
BREVO_API_KEY=
BREVO_WEBHOOK_SECRET=          # 24+ chars; empty = webhook off
CRON_SECRET=                   # 24+ chars; empty = /api/internal/tick returns 404

# --- Storage ---
STORAGE_DRIVER=local           # local | s3 | r2
STORAGE_DIR=                   # default: backend-php/storage (Node used server/storage; point both at the same folder for cut-over)
S3_ENDPOINT=
S3_REGION=
S3_BUCKET=
S3_ACCESS_KEY_ID=
S3_SECRET_ACCESS_KEY=
S3_FORCE_PATH_STYLE=
R2_ACCOUNT_ID=
R2_ACCESS_KEY_ID=
R2_SECRET_ACCESS_KEY=
R2_BUCKET=

# --- Rate limiting (PHP only) ---
RATE_LIMIT_STORE=apcu          # apcu | file
```

The Laravel-specific `APP_KEY` is only needed if Laravel's encrypter is used (it will not be: sessions are our own). If Laravel is chosen it will be generated but not used for anything in the contract.

---

## 6. Risks and the hard parts

1. **JSON parity (highest risk, touches every endpoint).**
   - DATETIME(3): mysql2 returns `Date`, so the JSON is `2026-11-23T04:15:00.000Z` (always 3 decimals, `Z`). PHP converts every DATETIME/TIMESTAMP column to this format. DATE stays `YYYY-MM-DD` (`dateStrings: ['DATE']`). TIME stays a string.
   - Column types come from `PDOStatement::getColumnMeta()` (native type). MySQL **JSON columns and JSON_OBJECT/JSON_ARRAYAGG expressions** are parsed into objects by mysql2. PHP must do the same. I will verify in Phase 1 that `getColumnMeta` reports the JSON type through mysqlnd; if it does not, a per-query cast list is the fallback.
   - Integers (INT, BIGINT, COUNT) come back as numbers, TINYINT(1) as 0/1, DECIMAL/SUM/AVG as **strings**, DOUBLE/FLOAT as numbers.
   - Encoding: `JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE`. Floats with no fraction must print as `5`, not `5.0`. **Empty PHP arrays are ambiguous** (`[]` vs `{}`): every place that returns an object map (for example `fields`, `template_data`, `layout`, permission maps) uses explicit `stdClass`/`ArrayObject`. The contract tests catch any slip.
   - JS `undefined` keys are dropped by `JSON.stringify`, so PHP must drop them too, not output `null`.
2. **`withTransaction` and `@app_user_id`.** There are 194 transaction call sites. The triggers and audit tables read `@app_user_id`, so the PHP helper is the only way to open a transaction: `BEGIN`, `SET @app_user_id = ?`, callback, `COMMIT`/`ROLLBACK`. Because PHP-FPM reuses a persistent connection only if configured to, I will use non-persistent connections, and the helper also resets `@app_user_id = NULL` after commit so a later non-transaction query never inherits a stale actor. Each connection also runs `SET time_zone = '+00:00'` on connect.
3. **Locking.** 75 `SELECT … FOR UPDATE` (some with `SKIP LOCKED`). This is the same SQL on the same connection inside the transaction, so it ports directly. There are concurrency tests for registration capacity, certificate numbers and email claims.
4. **Session scope.** AsyncLocalStorage becomes a request-scoped object. It needs care in the CLI jobs, which must run unbound exactly as in Node.
5. **Validation messages** (see zod row in §3): 237 fields with zod default messages, plus custom `refine`/`superRefine` logic.
6. **Multipart uploads**: PHP rejects over-size uploads before the app sees them (see §3), and a request over `post_max_size` arrives with an empty body. Both cases must still give the Node messages.
7. **Streaming downloads**: `Content-Disposition: attachment; filename="<ascii>"; filename*=UTF-8''<encoded>`, `X-Content-Type-Options: nosniff`, `Cache-Control: private, no-store`, `Content-Length`. Public files: `Cache-Control: public, max-age=3600`, ETag/Last-Modified, 304 on `If-None-Match`, HEAD support, and the 404 JSON `This image is missing from storage…` with `code: file_missing`.
8. **Certificate and PDF layout parity**: see §3 (TCPDF). This is the most visible difference. You will get side-by-side PNGs of every certificate type and of the programme PDF.
9. **Excel parity**: values and layout match; bytes do not.
10. **Time zones**: ICU formatting differences (see §3). Deadline windows use `localDateRangeToUtc`, which is ported with identical tests, including the date-line edge cases already covered in `e2e/nepalTime.ts`.
11. **Rate limits**: express-rate-limit uses an in-memory store per Node process. The PHP equivalent needs a store shared between FPM workers: **APCu** (per container, same behaviour as one Node process) or the file cache. The DB is not an option without a new table, and a schema change is not planned.
12. **Inline email sending with an 8 s timeout**: see §4.
13. **Image crop**: sharp `attention` vs a centre crop (see §3).
14. **Node's 500 on malformed JSON / oversize body**, HTML 404, case-insensitive routes: copy the quirks or fix them (decision 3).
15. **Performance**: PHP-FPM runs one request per worker. Long PDF or Excel generation holds a worker, so `pm.max_children` must be sized (and the DB pool limit, `DB_POOL_SIZE`, behaves as "max connections = FPM workers"). The Aiven free plan caps the whole service at 76 connections, so `pm.max_children` ≤ 20.
16. **Schema changes**: none expected. If one turns out to be unavoidable I will stop and show you the SQL first.

---

## 7. Test and parity strategy

- **Existing contract harness:** `backend-php/tests/contract/run.mjs` replays each `.mjs` scenario against Node (default port 4100) and PHP (default port 4200), comparing status, selected headers, and normalized JSON/text bodies. Existing scenarios are `00-foundation.mjs` and `10-auth.mjs`; the runner does not reset or seed the database, and does not compare downloaded file bytes.
- **Existing database comparison:** `dbcompare.mjs` hardcodes `conference_cms_test` and compares seven selected areas (users, audit, email logs, role requests, members, registrations, sessions) for the scenario run markers. It is a partial comparison, not a complete touched-row/trigger diff. Do not run it until the current canonical test schema is available and the test DB is confirmed isolated.
- **Required contract process:** prepare a fresh isolated fixture before each backend run without changing existing test files; compare raw response bytes for CSV, parsed cell values for spreadsheets, PDF text plus rendered images, QR payload/dimensions, and database effects for every write scenario. Record endpoint-level pass/fail in `PARITY_REPORT.md`. No comparison has been run in this phase.
- **PHPUnit feature tests:** add new module tests without altering existing Node or PHP tests; include parity edge cases from the matching Vitest file where one exists.
- **Playwright:** run unchanged against PHP on port 4200 after the relevant route contracts pass. Do not edit existing specs.
- **Load and visual checks:** run `load/scenario.js` against Node and PHP with a local isolated test DB; report median and p95. Use qpdf and Poppler for PDF metadata/render comparisons. These checks remain pending.

---

## 8. Port order

Infrastructure first, then your order, with the missing modules placed next to their dependencies:

| Step | Contents | Endpoints |
|---|---|---|
| Phase 1 | skeleton, config, DB and transaction helper, JSON serializer, error handler, sessions, permissions, rate limiters, CORS, origin and view-as guards, security headers, `/api/health`, `/files/public/*`, storage driver, logging, Dockerfile, nginx, supervisord, contract harness | 2 |
| 2 | health check (done in Phase 1), **auth**, **invitations** | 18 |
| 3 | me, platformSettings | 12 |
| 4 | conferences (public, public extras, manage including logo/banner) | 11 |
| 5 | roleRequests, members, tracks, deadlines, settings | 22 |
| 6 | committees, speakers, supporters | 25 |
| 7 | submissions (including file rules and anonymisation) | 13 |
| 8 | reviews (including bids and reminders) | 21 |
| 9 | schedule (including programme PDF and ICS), sessionTimer, agenda | 42 |
| 10 | registration and receipts (including QR tickets) | 41 |
| 11 | badges, certificates | 23 |
| 12 | announcements, emails, emailTemplates, bulkEmail, emailWebhooks, the email worker and all jobs, tick | 26 |
| 13 | audience, feedback, abstractBook, publication | 58 |
| 14 | reports, analytics (conference and platform), activityLog, dashboard | 10 |
| 15 | archive, postConference | 12 |
| 16 | admin, suggestions | 32 |
| 17 | full Playwright run, k6, certificate/PDF visual comparison, DEPLOY_PHP.md, final report | |

A commit after each step, on `php-backend` only. No pushes.

### Approved dependency order for the Phase 3 notification browser test

```mermaid
flowchart TD
    Fixtures["e2e-conf published conference<br/>convenor membership, platform admin, global email template"]
    Public["Phase 4: public slug lookup and public conference list"]
    Auth["Phase 2: session, author signup, conference login, admin login"]
    Queue["Existing PHP transaction, audit, template rendering, email queue and notification helpers"]
    Review["Phase 5: list role requests and approve"]
    Logs["Phase 12: conference and admin email-log reads"]
    Me["Phase 3: notification list and single read"]
    Fixtures --> Public --> Auth --> Review
    Fixtures --> Review
    Queue --> Review
    Review --> Logs
    Review --> Me
    Auth --> Logs
    Auth --> Me
```

1. `ConferenceAuthShell` resolves `GET /api/conferences/:slug`; `SignUpForm` also requires `GET /api/conferences/public` to preselect the fixture before its first Continue action. These reads select published, non-deleted data and scope related tracks, deadlines, supporters, public committees and members, speakers, published public announcements, and the abstract setting to that conference.
2. Verified auth routes provide session hydration, `POST /api/auth/register` (pending author request), `POST /api/auth/login` (conference-bound convenor and then author), and `POST /api/auth/admin-login` (unbound platform administrator). Use the existing PHP synthetic `e2e-conf` fixture and authoritative role/permission/template reference rows.
3. The People tab needs `GET /api/conferences/:id/role-requests` and `POST /api/role-requests/:id/approve` with `members.manage`. Approval resolves the target conference, locks the request, changes request status and membership, and writes the audit record, rendered email queue row and notification in one transaction.
4. The Communication and platform administrator views need `GET /api/conferences/:id/email-log` with `email.read` and `GET /api/admin/email-log` with an unbound administrator session. Both paginate explicit public-to-the-view columns and omit template data. The test accepts a queued email, so delivery workers, retry and other communication tabs remain in their original phases.
5. The browser reads and marks the author's notification through Phase 3. The unchanged browser test has also been observed entering the conference picker before preselection finishes. This can happen when Continue is clicked while the public-list request is in flight.

The portal shells request dashboard, deadline and other ancillary data. The relevant views render when those requests fail, as confirmed by the unchanged browser run against PHP, so those modules remain in their original positions. Complete each moved prerequisite's contract and browser checks before counting it. Return to the remaining Phase 4 routes once the Phase 3 gate closes.

### Phase 7 checkpoint and Phase 8 continuation

Submission metadata/workflow routes (11) and private file download are verified. The file upload route passed sequential response, database, storage integrity, format, permissions, PDF/DOCX anonymization and browser checks, but its concurrency gate remains open. In a same-kind simultaneous upload, Node returned one 201 and one generic 500 caused by MySQL `ER_LOCK_DEADLOCK` at `SELECT MAX(version) ... FOR UPDATE`; PHP returned 201 for both. Keep upload pending and retain this discrepancy. Do not modify Node or normalize away the observed failure. Implement Phase 8 review routes that depend on submitted submissions while preserving upload's pending status. Run the unchanged original `e2e/submissions.spec.ts` after the review routes are implemented, because that full browser workflow exercises both submissions and reviews. Phase 7's image rendering comparison also remains pending until Poppler `pdftoppm` is available.

Phase 5 member invite and resend depend on Phase 12's single-row email claim, template rendering, synchronous send and secret redaction. Implement and verify that subset in console mode with the Members module. The batch worker, recovery, retries and delivery-provider integration checks retain their original verification gates.

### Hosting options
| Option | Fit | Notes |
|---|---|---|
| **Docker on Render (recommended)** | The same platform, env vars and tick workflow as today | `php:8.3-fpm` + nginx + supervisord in one image; health check `/api/health`. The free plan has no persistent disk (the R2 limitation you already know about is unchanged). |
| VPS (Ubuntu + nginx + PHP-FPM 8.3) | Most control; real cron and workers | systemd/supervisord units are included in DEPLOY_PHP.md. |
| Shared hosting (cPanel) | Possible but weakest | Needs PHP 8.3 with imagick, intl, zip and `proc_open` for qpdf, which many hosts do not allow. No long-running worker, so cron runs `schedule:run` every minute. |

Required PHP 8.3 extensions: `pdo_mysql`, `mbstring`, `intl`, `fileinfo`, `imagick` (or `gd` as a weaker fallback), `zip`, `xml`/`dom`, `openssl`, `curl`, `apcu`, `bcmath` (exact DECIMAL arithmetic where the services do money sums), `sodium`. System packages: `qpdf`; `poppler-utils` for tests only.

---

## 9. Effort estimate

Shown as focused working days, the way a developer would plan it. I work through it in sessions, and the contract tests decide when a step is done, not the calendar.

| Phase | Estimate |
|---|---|
| Phase 1: foundation, harness, Docker | 4–5 days |
| Steps 2–6: auth through supporters (88 endpoints) | 7–9 days |
| Steps 7–8: submissions and reviews | 5–6 days |
| Steps 9–11: schedule, registration, certificates (PDF/QR work) | 9–11 days |
| Steps 12–13: email system, jobs, audience/feedback/abstract book/publication | 8–10 days |
| Steps 14–16: reports, analytics (xlsx/PDF), archive, admin | 5–7 days |
| Step 17: full e2e, load test, visual comparison, docs | 3–4 days |
| **Total** | **about 41–52 days** |

---

## 10. Approved decisions and remaining prerequisites

1. **Approved:** Laravel 12 with PHP 8.3, 368 routes, Docker on Render, API test port 4200, qpdf, documented centre-crop differences, APCu production and locked file-cache fallback locally.
2. **No reinstall:** PHP and Composer are installed per user. This shell cannot resolve `php` or `composer` from PATH, so runtime verification and Docker builds await making the existing executables visible.
3. **Database gate:** `current_schema.sql` names `conference_cms` in its source header and contains 71 table definitions, 14 triggers with `DEFINER=root@localhost`, no events, and no fixture/reference-data inserts. The reviewed import copy removes table drops/source database references and adapts definers to `CURRENT_USER`; the resume transformation skips only the five pre-existing tables. `cms_php_test` is scoped to `conference_cms_php_test`. `backend-php/scripts/verify-phase1-database.php` confirmed all 71 tables, exact 14 triggers, 171 foreign keys, trust setting OFF, FK enforcement, rollback, trigger/audit behavior, `@app_user_id`, UTC, utf8mb4, and DECIMAL compatibility. Five validated reference exports, including HEX templates, were imported by `backend-php/scripts/import-reference-data.php`. Auth/invitation flows create memberships directly, so historical audience backfill SQL is not a Phase 2 prerequisite; it remains required before claiming legacy audience backfill parity. Never connect to `conference_cms` or `conference_cms_test` from this agent.
3. **Database gate:** `current_schema.sql` names `conference_cms` in its source header and contains 71 table definitions, 14 triggers with `DEFINER=root@localhost`, no events, and no fixture/reference-data inserts. The reviewed import copy removes table drops/source database references and adapts definers to `CURRENT_USER`; the resume transformation skips only the five pre-existing tables. `cms_php_test` is scoped to `conference_cms_php_test`. `backend-php/scripts/verify-phase1-database.php` confirmed all 71 tables, exact 14 triggers, 171 foreign keys, trust setting OFF, FK enforcement, rollback, trigger/audit behavior, `@app_user_id`, UTC, utf8mb4, and DECIMAL compatibility. Five validated reference exports, including HEX templates, were imported by `backend-php/scripts/import-reference-data.php`. Auth/invitation routes (18/18) have passed their contract gate. The missing historical audience SQL is not needed by auth/invitation flows, but it remains required before claiming legacy audience backfill parity. Never connect to `conference_cms` or `conference_cms_test` from this agent.
4. **Remaining tools to verify/provide:** Docker Engine/Desktop; local MySQL 8.0.16+ and `mysql` client only after canonical SQL arrives; Poppler `pdftoppm` for PDF visual comparisons (test-only). Local qpdf 12.4.2 is available and was run for submission file anonymization. The Render image needs Nginx, PHP-FPM, Supervisor, `pdo_mysql`, `intl`, `zip`, `gd`, `imagick`, `apcu`, and Laravel package-required extensions. Do not install software in this phase.
5. **Parity policy:** preserve routing order, error bodies/statuses, headers, serialization, auth/session and permissions. For indeterminate inline email delivery, suppress automatic retry and return an explicit failed outcome; this is an approved exception to the current timeout result.

### Complete rate-limit inventory

All limits emit standard Express `RateLimit-*` headers, no legacy `X-RateLimit-*` headers, and skip in `NODE_ENV=test`. Unless shown otherwise, keys use client IP.

| Policy | Window / limit | Key | Applied routes | 429 message |
|---|---:|---|---|---|
| `authRateLimit` | 15 min / 20 | IP | `POST /api/auth/register`, `/join-conference`, `/login`, `/admin-login`, `/request-role`, `/reset-password`, `/accept-invitation`; `GET /api/invitations/:token`; `POST /api/invitations/:token/accept`, `/decline` | Too many attempts. Please wait a few minutes and try again. |
| `forgotPasswordIpLimit` | 15 min / 5 | IP | `POST /api/auth/forgot-password` (stacked) | Same as auth |
| `forgotPasswordEmailLimit` | 15 min / 5 | normalized body email; IP fallback | Same forgot-password route | Same as auth |
| `uploadRateLimit` | 15 min / 60 | IP | `POST /api/conferences/:id/logo`, `/api/conferences/:id/banner`, `/api/conferences/:id/supporters/:supporterId/logo`, `/api/conferences/:id/speakers/:speakerId/photo`, `/api/conferences/:id/conference-report/pdf`, `/api/conferences/:id/certificate-templates/:templateId/background`, `/api/conferences/:id/certificate-templates/:templateId/signatories/:index/signature`, `/api/conferences/:id/payment-settings/qr`, `/api/conferences/:id/my-registration/receipt`, `/api/conferences/:id/materials`, `/api/me/photo`, `/api/submissions/:sid/files/:kind` | Too many uploads. Please wait a few minutes and try again. |
| `suggestionIpRateLimit` | 10 min / 3 | IP | `POST /api/suggestions` (stacked) | Too many suggestions from this address. Please try again later. |
| `suggestionDailyRateLimit` | 24 hr / 20 | IP | Same suggestion route | Same as suggestion IP |
| `machineEndpointRateLimit` | 1 min / 60 | IP | Every request under `/api/webhooks` and `/api/internal`, before route matching | Too many requests. |
| `emailTriggerRateLimit` | 15 min / 30 | authenticated user ID (`user:<id>`); IP fallback (`ip:<ip>`) | `POST /api/admin/conferences/:id/convenor-invite`, `/api/conferences/:id/members/invite`, `/api/conferences/:id/members/invitations/:invitationId/resend`, `/api/conferences/:id/bulk-email/:bulkEmailId/test`, `/send`, `/api/conferences/:id/post-conference-email/send` | Too many emails sent in a short time. Please wait a few minutes and try again. |
| `qaAskRateLimit` | 10 min / 20 | authenticated user ID; IP fallback | `POST /api/conferences/:id/audience/sessions/:sessionId/questions` | Too many questions in a short time. Please wait a few minutes. |
| `qaVoteRateLimit` | 10 min / 120 | authenticated user ID; IP fallback | `PUT` and `DELETE /api/conferences/:id/audience/questions/:questionId/vote` | Too many votes in a short time. Please wait a few minutes. |
| `publicDownloadRateLimit` | 10 min / 30 | IP | `GET /api/verify/:token/pdf` | Too many downloads. Please try again in a few minutes. |

Mount-level machine limiting also applies to unknown paths. Route-specific limits must remain after the same authentication/permission guards as Node. Existing PHP policy closures currently target the custom `Req`/`Router` stack and are not verified under Laravel.

---
## Appendix A: Endpoint inventory (368)

Two endpoints are defined directly in `app.ts`:

| # | Method | Path | Module | Auth / permission | Other middleware | Validation | Response |
|---|---|---|---|---|---|---|---|
| A1 | GET, HEAD | `/files/public/*` | storage/send | public | (global only) | `assertSafeKey` | stream with ETag/Last-Modified/Cache-Control; 304; 404 JSON `file_missing` |
| A2 | GET | `/api/health` | app | public | | | json `{ ok, uptime_seconds, database, email_queue, storage }` [200/503] |

Router endpoints in mount order (generated from the source):

| # | Method | Path | Module | Auth / permission | Other middleware | Validation (schema) | Response (from handler) |
|---|---|---|---|---|---|---|---|
| 1 | POST | `/api/webhooks/brevo` | emailWebhooks/routes | machine secret | machineEndpointRateLimit |  | json { message: 'Not found.' } [404,401] |
| 2 | POST | `/api/internal/tick` | jobs/tick | machine secret | machineEndpointRateLimit |  | json { message: 'Not found.' } [404,401,202] |
| 3 | POST | `/api/auth/register` | auth/routes | public | authRateLimit | body:registerSchema | json { message: "Account created. The conference's convenor must approve it [201] |
| 4 | POST | `/api/auth/join-conference` | auth/routes | public | authRateLimit | body:joinConferenceSchema | json { signed_in: false, message: 'Request sent. You can sign in at ${confe [201] |
| 5 | POST | `/api/auth/login` | auth/routes | public | authRateLimit | body:loginSchema | json { user: profile, roles, conference: sessionConferenceDto(conference) } |
| 6 | POST | `/api/auth/admin-login` | auth/routes | public | authRateLimit | body:adminLoginSchema | json { user: profile, roles, conference: null } |
| 7 | POST | `/api/auth/logout` | auth/routes | public |  |  | json { message: 'Signed out.', conference_slug: conferenceSlug } |
| 8 | GET | `/api/auth/me` | auth/routes | auth |  |  | json await meResponse(req.user!) |
| 9 | GET | `/api/auth/session` | auth/routes | public |  |  | json { user: null, roles: [], isAdmin: false, isSuperAdmin: false, conferen |
| 10 | GET | `/api/auth/my-conferences` | auth/routes | auth |  |  | json { current_conference_id: req.user!.conferenceId, conferences: conferen |
| 11 | POST | `/api/auth/switch-conference` | auth/routes | auth +handler check |  | body:switchConferenceSchema | json { user: profile, roles: rolesRows, conference: sessionConferenceDto(co |
| 12 | POST | `/api/auth/request-role` | auth/routes | auth | authRateLimit | body:requestRoleSchema | json { message: 'You are registered for ${conference.name}. Switch to it to [201] |
| 13 | PATCH | `/api/auth/profile` | auth/routes | auth |  | body:updateProfileSchema | json { user: profile } |
| 14 | POST | `/api/auth/change-password` | auth/routes | auth |  | body:changePasswordSchema | json { message: 'Password updated.' } |
| 15 | POST | `/api/auth/forgot-password` | auth/routes | public | forgotPasswordIpLimit, forgotPasswordEmailLimit | body:forgotPasswordSchema | json { message: "If an account exists for this email, we've sent a reset li |
| 16 | POST | `/api/auth/reset-password` | auth/routes | public | authRateLimit | body:resetPasswordSchema | json { message: 'Password updated. You can now sign in.' } |
| 17 | POST | `/api/auth/accept-invitation` | auth/routes | public | authRateLimit | body:acceptInvitationSchema | json { user: null, roles: [], conference: null, signed_in: false } |
| 18 | GET | `/api/invitations/:token` | invitations/routes | public | authRateLimit |  | json { invitation: await getInvitationByToken(req.params.token!) } |
| 19 | POST | `/api/invitations/:token/accept` | invitations/routes | public | authRateLimit | body:acceptSchema | json { user: profile, roles, conference: { id: conference.id, slug: confere |
| 20 | POST | `/api/invitations/:token/decline` | invitations/routes | public | authRateLimit |  | json await declineInvitationByToken(req.params.token!, auditContextFrom(req |
| 21 | GET | `/api/conferences/public-deadlines` | conferences/publicExtras.routes | public |  | query:deadlinesQuerySchema | json { deadlines: rows } |
| 22 | GET | `/api/conferences/public-track-count` | conferences/publicExtras.routes | public |  |  | json { count: Number((rows as Array<{ count: number }>)[0]?.count ?? 0) } |
| 23 | GET | `/api/conferences/public-stats` | conferences/publicExtras.routes | public |  |  | json { conferences: Number(row.conferences ?? 0), submissions: Number(row.s |
| 24 | GET | `/api/conferences/public` | conferences/routes | public |  |  | json { conferences } |
| 25 | GET | `/api/conferences/:slug` | conferences/routes | public |  |  | json result |
| 26 | GET | `/api/conferences/:id/details` | conferences/manage.routes | conf-perm: conference.manage |  |  | json { conference: await getConferenceForManagement(req.params.id!) } |
| 27 | PATCH | `/api/conferences/:id` | conferences/manage.routes | conf-perm: conference.manage |  | body:updateConferenceSchema | json { message: 'Conference updated.' } |
| 28 | POST | `/api/conferences/:id/logo` | conferences/manage.routes | conf-perm: conference.manage | uploadRateLimit, imageUpload(LOGO_MAX_BYTES) |  | json { path: relativePath } |
| 29 | DELETE | `/api/conferences/:id/logo` | conferences/manage.routes | conf-perm: conference.manage |  |  | json { message: 'Removed.' } |
| 30 | POST | `/api/conferences/:id/banner` | conferences/manage.routes | conf-perm: conference.manage | uploadRateLimit, imageUpload(BANNER_MAX_BYTES) |  | json { path: relativePath } |
| 31 | DELETE | `/api/conferences/:id/banner` | conferences/manage.routes | conf-perm: conference.manage |  |  | json { message: 'Removed.' } |
| 32 | GET | `/api/conferences/:id/role-requests` | roleRequests/routes | auth |  | query:listRoleRequestsQuerySchema | json { requests } |
| 33 | GET | `/api/conferences/:id/deadlines` | deadlines/routes | conf-perm: deadline.manage |  |  | json { deadlines } |
| 34 | PUT | `/api/conferences/:id/deadlines` | deadlines/routes | conf-perm: deadline.manage |  | body:updateDeadlinesSchema | json { message: 'Key dates saved.' } |
| 35 | GET | `/api/conferences/:id/tracks` | tracks/routes | conf-perm: conference.manage |  |  | json { tracks } |
| 36 | POST | `/api/conferences/:id/tracks` | tracks/routes | conf-perm: conference.manage |  | body:createTrackSchema | json result [201] |
| 37 | POST | `/api/conferences/:id/tracks/reorder` | tracks/routes | conf-perm: conference.manage |  | body:reorderTracksSchema | json { message: 'Tracks reordered.' } |
| 38 | PATCH | `/api/conferences/:id/tracks/:trackId` | tracks/routes | conf-perm: conference.manage |  | body:updateTrackSchema | json { message: 'Track updated.' } |
| 39 | PATCH | `/api/conferences/:id/tracks/:trackId/deactivate` | tracks/routes | conf-perm: conference.manage |  | body:setActiveSchema | json { message: 'Track updated.' } |
| 40 | GET | `/api/conferences/:id/supporters` | supporters/routes | conf-perm: conference.manage |  |  | json { supporters } |
| 41 | POST | `/api/conferences/:id/supporters` | supporters/routes | conf-perm: conference.manage |  | body:createSupporterSchema | json result [201] |
| 42 | POST | `/api/conferences/:id/supporters/reorder` | supporters/routes | conf-perm: conference.manage |  | body:reorderSupportersSchema | json { message: 'Supporters reordered.' } |
| 43 | PATCH | `/api/conferences/:id/supporters/:supporterId` | supporters/routes | conf-perm: conference.manage |  | body:updateSupporterSchema | json { message: 'Supporter updated.' } |
| 44 | PATCH | `/api/conferences/:id/supporters/:supporterId/active` | supporters/routes | conf-perm: conference.manage |  | body:setActiveSchema | json { message: 'Supporter updated.' } |
| 45 | DELETE | `/api/conferences/:id/supporters/:supporterId` | supporters/routes | conf-perm: conference.manage |  |  | json { message: 'Supporter deleted.' } |
| 46 | POST | `/api/conferences/:id/supporters/:supporterId/logo` | supporters/routes | conf-perm: conference.manage | uploadRateLimit, imageUpload(LOGO_MAX_BYTES) |  | json { path: relativePath } |
| 47 | DELETE | `/api/conferences/:id/supporters/:supporterId/logo` | supporters/routes | conf-perm: conference.manage |  |  | json { message: 'Removed.' } |
| 48 | GET | `/api/conferences/:id/rooms` | schedule/routes | conf-perm: schedule.manage |  |  | json { rooms: await listRooms(req.params.id!) } |
| 49 | POST | `/api/conferences/:id/rooms` | schedule/routes | conf-perm: schedule.manage |  | body:roomSchema | json await createRoom(req.user!.id, req.params.id!, req.body) [201] |
| 50 | PATCH | `/api/conferences/:id/rooms/:roomId` | schedule/routes | conf-perm: schedule.manage |  | body:roomSchema | json { message: 'Room updated.' } |
| 51 | PATCH | `/api/conferences/:id/rooms/:roomId/status` | schedule/routes | conf-perm: schedule.manage |  | body:setRoomStatusSchema | json { message: 'Room updated.' } |
| 52 | GET | `/api/conferences/:id/schedule-slots` | schedule/routes | conf-perm: schedule.manage |  |  | json { slots: await listScheduleSlots(req.params.id!) } |
| 53 | POST | `/api/conferences/:id/schedule-slots` | schedule/routes | conf-perm: schedule.manage |  | body:scheduleSlotSchema | json await createScheduleSlot(req.user!.id, req.params.id!, req.body) [201] |
| 54 | PATCH | `/api/conferences/:id/schedule-slots/:slotId` | schedule/routes | conf-perm: schedule.manage |  | body:scheduleSlotSchema | json { message: 'Slot updated.' } |
| 55 | DELETE | `/api/conferences/:id/schedule-slots/:slotId` | schedule/routes | conf-perm: schedule.manage |  |  | json { message: 'Slot deleted.' } |
| 56 | POST | `/api/conferences/:id/schedule-slots/copy-day` | schedule/routes | conf-perm: schedule.manage |  | body:copyDaySchema | json await copyScheduleDay(req.user!.id, req.params.id!, req.body) |
| 57 | GET | `/api/conferences/:id/sessions/public` | schedule/routes | public |  |  | json { schedule } |
| 58 | GET | `/api/conferences/:id/sessions/public/:sessionId/ics` | schedule/routes | public |  |  | file/stream (text/calendar; charset=utf-8) |
| 59 | GET | `/api/conferences/:id/sessions/public/programme.pdf` | schedule/routes | public |  |  | file/stream (application/pdf) |
| 60 | GET | `/api/conferences/:id/sessions` | schedule/routes | conf-perm: schedule.manage |  |  | json { sessions: await listSessions(req.params.id!) } |
| 61 | GET | `/api/conferences/:id/sessions/detailed` | schedule/routes | conf-perm: schedule.manage |  |  | json { sessions: await getConvenorSchedule(req.params.id!) } |
| 62 | GET | `/api/conferences/:id/sessions/warnings` | schedule/routes | conf-perm: schedule.manage |  |  | json await getScheduleWarnings(req.params.id!) |
| 63 | GET | `/api/conferences/:id/sessions/schedulable-submissions` | schedule/routes | conf-perm: schedule.manage |  |  | json { submissions: await listSchedulableSubmissions(req.params.id!, trackI |
| 64 | GET | `/api/conferences/:id/sessions/chair-candidates` | schedule/routes | conf-perm: schedule.manage |  |  | json { candidates: await listChairCandidates(req.params.id!) } |
| 65 | POST | `/api/conferences/:id/sessions` | schedule/routes | conf-perm: schedule.manage |  | body:sessionSchema | json await createSession(req.user!.id, req.params.id!, req.body) [201] |
| 66 | GET | `/api/conferences/:id/sessions/:sessionId` | schedule/routes | conf-perm: schedule.manage |  |  | json { session } |
| 67 | PATCH | `/api/conferences/:id/sessions/:sessionId` | schedule/routes | conf-perm: schedule.manage |  | body:sessionSchema | json { message: 'Session updated.' } |
| 68 | DELETE | `/api/conferences/:id/sessions/:sessionId` | schedule/routes | conf-perm: schedule.manage |  |  | json { message: 'Session deleted.' } |
| 69 | POST | `/api/conferences/:id/sessions/:sessionId/chairs` | schedule/routes | conf-perm: schedule.manage |  | body:sessionChairSchema | json { message: 'Chair assigned.' } [201] |
| 70 | DELETE | `/api/conferences/:id/sessions/:sessionId/chairs/:userId` | schedule/routes | conf-perm: schedule.manage |  |  | json { message: 'Chair removed.' } |
| 71 | POST | `/api/conferences/:id/sessions/:sessionId/presentations/papers` | schedule/routes | conf-perm: schedule.manage |  | body:addPaperPresentationSchema | json await addPaperPresentation(req.user!.id, req.params.id!, req.params.se [201] |
| 72 | POST | `/api/conferences/:id/sessions/:sessionId/presentations/speakers` | schedule/routes | conf-perm: schedule.manage |  | body:addSpeakerPresentationSchema | json await addSpeakerPresentation(req.user!.id, req.params.id!, req.params. [201] |
| 73 | DELETE | `/api/conferences/:id/sessions/:sessionId/presentations/:presentationId` | schedule/routes | conf-perm: schedule.manage |  |  | json { message: 'Removed from the programme.' } |
| 74 | POST | `/api/conferences/:id/sessions/:sessionId/presentations/reorder` | schedule/routes | conf-perm: schedule.manage |  | body:reorderPresentationsSchema | json { message: 'Reordered.' } |
| 75 | PATCH | `/api/conferences/:id/sessions/:sessionId/presentations/:presentationId/mark` | schedule/routes | auth +handler check |  | body:markPresentationSchema | json { message: 'Updated.' } |
| 76 | GET | `/api/conferences/:id/sessions/:sessionId/chair-view` | schedule/routes | auth +handler check |  |  | json { session } |
| 77 | GET | `/api/conferences/:id/my-presentations` | schedule/routes | auth |  |  | json { presentations: await getMyPresentations(req.params.id!, req.user!.id |
| 78 | GET | `/api/conferences/:id/sessions/:sessionId/timer` | sessionTimer/routes | auth +handler check |  |  | json await getTimerData(req.params.id!, req.params.sessionId!) |
| 79 | GET | `/api/conferences/:id/timer-defaults` | sessionTimer/routes | conf-perm: schedule.manage |  |  | json await getTimerDefaults(req.params.id!) |
| 80 | PUT | `/api/conferences/:id/timer-defaults` | sessionTimer/routes | conf-perm: schedule.manage |  | body:timerDefaultsSchema | json await updateTimerDefaults(req.user!.id, req.params.id!, req.body, audi |
| 81 | PUT | `/api/conferences/:id/sessions/:sessionId/timer-settings` | sessionTimer/routes | conf-perm: schedule.manage |  | body:sessionTimingSchema | json { message: 'Saved.' } |
| 82 | GET | `/api/conferences/:id/abstract-book` | abstractBook/routes | conf-perm: schedule.manage |  |  | json await getAbstractBookStatus(req.params.id!) |
| 83 | POST | `/api/conferences/:id/abstract-book/generate` | abstractBook/routes | conf-perm: schedule.manage |  | body:generateBookSchema | json { book: await generateBook(req.user!.id, req.params.id!, req.body, aud |
| 84 | PATCH | `/api/conferences/:id/abstract-book/publish` | abstractBook/routes | conf-perm: schedule.manage |  | body:publishBookSchema | json { message: req.body.is_published ? 'Published on the conference page.' |
| 85 | GET | `/api/conferences/:id/abstract-book/download` | abstractBook/routes | conf-perm: schedule.manage |  |  | file/stream |
| 86 | GET | `/api/conferences/:id/abstract-book/public` | abstractBook/routes | public |  |  | json await getPublicBookInfo(req.params.id!) |
| 87 | GET | `/api/conferences/:id/abstract-book/public.pdf` | abstractBook/routes | public |  |  | file/stream |
| 88 | GET | `/api/conferences/:id/feedback-survey` | feedback/routes | conf-perm: conference.manage |  |  | json await getSurveyAdmin(req.params.id!) |
| 89 | PUT | `/api/conferences/:id/feedback-survey` | feedback/routes | conf-perm: conference.manage |  | body:saveSurveySchema | json await saveSurvey(req.user!.id, req.params.id!, req.body, auditContextF |
| 90 | PATCH | `/api/conferences/:id/feedback-survey/open` | feedback/routes | conf-perm: conference.manage |  | body:setOpenSchema | json await setSurveyOpen(req.user!.id, req.params.id!, req.body.is_open, au |
| 91 | POST | `/api/conferences/:id/feedback-survey/invite` | feedback/routes | conf-perm: conference.manage |  |  | json await sendInvitations(req.user!.id, req.params.id!, auditContextFrom(r |
| 92 | GET | `/api/conferences/:id/feedback-survey/results` | feedback/routes | conf-perm: conference.manage |  |  | json await getResults(req.params.id!) |
| 93 | GET | `/api/conferences/:id/feedback-survey/results.xlsx` | feedback/routes | conf-perm: conference.manage |  |  | file/stream (application/vnd.openxmlformats-officedocument.spreadsheetml.sheet) |
| 94 | GET | `/api/conferences/:id/feedback-survey/form` | feedback/routes | auth |  |  | json await getSurveyForm(req.params.id!, req.user!.id) |
| 95 | POST | `/api/conferences/:id/feedback-survey/responses` | feedback/routes | auth |  | body:submitResponseSchema | json await submitResponse(req.params.id!, req.user!.id, req.body) [201] |
| 96 | GET | `/api/conferences/:id/settings` | settings/routes | conf-role: [convenor] |  |  | json { settings: await getSettings(req.params.id!) } |
| 97 | PATCH | `/api/conferences/:id/settings` | settings/routes | conf-role: [convenor] |  | body:updateSettingsSchema | json { message: 'Settings saved.' } |
| 98 | GET | `/api/conferences/:id/author-form` | submissions/routes | auth |  |  | json await getAuthorFormData(req.user!.id, req.params.id!) |
| 99 | GET | `/api/conferences/:id/my-submissions` | submissions/routes | auth |  |  | json { submissions: await listMySubmissions(req.user!.id, req.params.id!) } |
| 100 | POST | `/api/conferences/:id/submissions` | submissions/routes | auth | refuseWhenConferenceEnded | body:createSubmissionSchema | file/stream; json result [201] |
| 101 | GET | `/api/conferences/:id/submissions` | reviews/routes | auth |  | query:listSubmissionsQuerySchema | json { submissions } |
| 102 | GET | `/api/conferences/:id/submissions/:sid` | reviews/routes | auth |  |  | json await getSubmissionOverviewDetail(req.user!.id, req.params.id!, req.pa |
| 103 | GET | `/api/conferences/:id/reviewers` | reviews/routes | auth |  |  | json { error: { message: 'submission_id is required.' } } [400] |
| 104 | POST | `/api/conferences/:id/submissions/:sid/assignments` | reviews/routes | auth |  | body:assignReviewerSchema | json result [201] |
| 105 | DELETE | `/api/conferences/:id/assignments/:aid` | reviews/routes | auth |  | body:cancelAssignmentSchema | json { message: 'Assignment cancelled.' } |
| 106 | POST | `/api/conferences/:id/conflicts` | reviews/routes | auth |  | body:addConflictSchema | json result [201] |
| 107 | POST | `/api/conferences/:id/auto-assign/preview` | reviews/routes | auth |  | body:autoAssignPreviewSchema | json await previewAutoAssign(req.user!.id, req.params.id!, req.body) |
| 108 | POST | `/api/conferences/:id/auto-assign/confirm` | reviews/routes | auth |  | body:autoAssignConfirmSchema | json await confirmAutoAssign(req.user!.id, req.params.id!, req.body) [201] |
| 109 | GET | `/api/conferences/:id/reviewers-pending` | reviews/routes | auth |  |  | json { reviewers: await listReviewersWithPendingReviews(req.user!.id, req.p |
| 110 | POST | `/api/conferences/:id/reviewers/:reviewerId/remind` | reviews/routes | auth |  |  | json await sendManualReminder(req.user!.id, req.params.id!, req.params.revi |
| 111 | POST | `/api/conferences/:id/remind-all` | reviews/routes | auth |  |  | json await sendAllPendingReminders(req.user!.id, req.params.id!) |
| 112 | POST | `/api/conferences/:id/submissions/:sid/decisions` | reviews/routes | auth |  | body:decisionSchema | json { message: 'Decision recorded.' } [201] |
| 113 | GET | `/api/conferences/:id/email-log` | emails/routes | auth |  | query:listEmailLogQuerySchema | json await listEmailLogForConference(req.user!.id, req.params.id!, req.quer |
| 114 | POST | `/api/conferences/:id/email-log/:logId/retry` | emails/routes | auth |  |  | json { message: 'Email queued for another attempt.' } |
| 115 | GET | `/api/conferences/:id/dashboard` | dashboard/routes | conf-perm: conference.view_internal |  |  | json await getDashboard(req.params.id!) |
| 116 | GET | `/api/conferences/:id/members` | members/routes | conf-perm: members.manage |  | query:listMembersQuerySchema | json { members: await listMembers(req.params.id!, req.query as never) } |
| 117 | POST | `/api/conferences/:id/members/invite` | members/routes | conf-perm: members.manage | emailTriggerRateLimit | body:inviteMemberSchema | json await inviteMember(req.user!.id, req.params.id!, req.body, auditContex [201] |
| 118 | GET | `/api/conferences/:id/members/invitations` | members/routes | conf-perm: members.manage |  |  | json { invitations: await listInvitations(req.params.id!) } |
| 119 | POST | `/api/conferences/:id/members/invitations/:invitationId/resend` | members/routes | conf-perm: members.manage | emailTriggerRateLimit |  | json await resendInvitation(req.user!.id, req.params.id!, req.params.invita |
| 120 | DELETE | `/api/conferences/:id/members/invitations/:invitationId` | members/routes | conf-perm: members.manage |  |  | json { message: 'Invitation cancelled.' } |
| 121 | PATCH | `/api/conferences/:id/members/:membershipId/role` | members/routes | conf-perm: members.manage |  | body:changeRoleSchema | json { message: 'Role changed.' } |
| 122 | PATCH | `/api/conferences/:id/members/:membershipId/max-review-load` | members/routes | conf-perm: members.manage |  | body:setMaxReviewLoadSchema | json { message: 'Saved.' } |
| 123 | DELETE | `/api/conferences/:id/members/:membershipId` | members/routes | conf-perm: members.manage |  |  | json { message: 'Member removed.' } |
| 124 | GET | `/api/conferences/:id/members/:userId/reviewer-tracks` | members/routes | conf-perm: members.manage |  |  | json { track_ids: await listReviewerTracks(req.params.id!, req.params.userI |
| 125 | PUT | `/api/conferences/:id/members/:userId/reviewer-tracks` | members/routes | conf-perm: members.manage |  | body:setReviewerTracksSchema | json { message: 'Saved.' } |
| 126 | GET | `/api/conferences/:id/committees/user-lookup` | committees/routes | conf-perm: committee.manage |  |  | json { user: email ? await lookupUserByEmail(email) : null } |
| 127 | GET | `/api/conferences/:id/committees` | committees/routes | conf-perm: committee.manage |  |  | json { committees: await listCommittees(req.params.id!) } |
| 128 | POST | `/api/conferences/:id/committees` | committees/routes | conf-perm: committee.manage |  | body:createCommitteeSchema | json await createCommittee(req.user!.id, req.params.id!, req.body) [201] |
| 129 | POST | `/api/conferences/:id/committees/reorder` | committees/routes | conf-perm: committee.manage |  | body:reorderCommitteesSchema | json { message: 'Committees reordered.' } |
| 130 | PATCH | `/api/conferences/:id/committees/:committeeId` | committees/routes | conf-perm: committee.manage |  | body:updateCommitteeSchema | json { message: 'Committee updated.' } |
| 131 | DELETE | `/api/conferences/:id/committees/:committeeId` | committees/routes | conf-perm: committee.manage |  |  | json { message: 'Committee deleted.' } |
| 132 | POST | `/api/conferences/:id/committees/:committeeId/members` | committees/routes | conf-perm: committee.manage |  | body:createCommitteeMemberSchema | json await addCommitteeMember(req.user!.id, req.params.id!, req.params.comm [201] |
| 133 | POST | `/api/conferences/:id/committees/:committeeId/members/reorder` | committees/routes | conf-perm: committee.manage |  | body:reorderCommitteeMembersSchema | json { message: 'Members reordered.' } |
| 134 | PATCH | `/api/conferences/:id/committees/:committeeId/members/:memberId` | committees/routes | conf-perm: committee.manage |  | body:updateCommitteeMemberSchema | json { message: 'Member updated.' } |
| 135 | DELETE | `/api/conferences/:id/committees/:committeeId/members/:memberId` | committees/routes | conf-perm: committee.manage |  |  | json { message: 'Member removed.' } |
| 136 | GET | `/api/conferences/:id/speakers` | speakers/routes | conf-perm: conference.manage |  |  | json { speakers: await listSpeakers(req.params.id!) } |
| 137 | POST | `/api/conferences/:id/speakers` | speakers/routes | conf-perm: conference.manage |  | body:createSpeakerSchema | json await createSpeaker(req.user!.id, req.params.id!, req.body) [201] |
| 138 | POST | `/api/conferences/:id/speakers/reorder` | speakers/routes | conf-perm: conference.manage |  | body:reorderSpeakersSchema | json { message: 'Speakers reordered.' } |
| 139 | PATCH | `/api/conferences/:id/speakers/:speakerId` | speakers/routes | conf-perm: conference.manage |  | body:updateSpeakerSchema | json { message: 'Speaker updated.' } |
| 140 | DELETE | `/api/conferences/:id/speakers/:speakerId` | speakers/routes | conf-perm: conference.manage |  |  | json { message: 'Speaker deleted.' } |
| 141 | POST | `/api/conferences/:id/speakers/:speakerId/photo` | speakers/routes | conf-perm: conference.manage | uploadRateLimit, imageUpload(PHOTO_MAX_BYTES) |  | json { path: relativePath } |
| 142 | DELETE | `/api/conferences/:id/speakers/:speakerId/photo` | speakers/routes | conf-perm: conference.manage |  |  | json { message: 'Removed.' } |
| 143 | GET | `/api/conferences/:id/announcements` | announcements/routes | conf-perm: announcement.manage |  |  | json { announcements: await listAnnouncements(req.params.id!) } |
| 144 | POST | `/api/conferences/:id/announcements` | announcements/routes | conf-perm: announcement.manage |  | body:createAnnouncementSchema | json await createAnnouncement(req.user!.id, req.params.id!, req.body) [201] |
| 145 | PATCH | `/api/conferences/:id/announcements/:announcementId` | announcements/routes | conf-perm: announcement.manage |  | body:updateAnnouncementSchema | json { message: 'Announcement updated.' } |
| 146 | POST | `/api/conferences/:id/announcements/:announcementId/publish` | announcements/routes | conf-perm: announcement.manage |  |  | json { message: 'Announcement published.' } |
| 147 | POST | `/api/conferences/:id/announcements/:announcementId/archive` | announcements/routes | conf-perm: announcement.manage |  |  | json { message: 'Announcement archived.' } |
| 148 | DELETE | `/api/conferences/:id/announcements/:announcementId` | announcements/routes | conf-perm: announcement.manage |  |  | json { message: 'Announcement deleted.' } |
| 149 | GET | `/api/conferences/:id/bulk-email` | bulkEmail/routes | conf-perm: communication.bulk_email |  |  | json { bulk_emails: await listBulkEmails(req.params.id!) } |
| 150 | GET | `/api/conferences/:id/bulk-email/:bulkEmailId` | bulkEmail/routes | conf-perm: communication.bulk_email |  |  | json await getBulkEmailDetail(req.params.id!, req.params.bulkEmailId!) |
| 151 | POST | `/api/conferences/:id/bulk-email/recipients-preview` | bulkEmail/routes | conf-perm: communication.bulk_email |  | body:previewRecipientsSchema | json await previewRecipients(req.params.id!, req.body.groups) |
| 152 | POST | `/api/conferences/:id/bulk-email/content-preview` | bulkEmail/routes | conf-perm: communication.bulk_email |  | body:previewContentSchema | json await previewContent(req.params.id!, req.body) |
| 153 | POST | `/api/conferences/:id/bulk-email` | bulkEmail/routes | conf-perm: communication.bulk_email |  | body:saveDraftSchema | json await createDraft(req.user!.id, req.params.id!, req.body) [201] |
| 154 | PATCH | `/api/conferences/:id/bulk-email/:bulkEmailId` | bulkEmail/routes | conf-perm: communication.bulk_email |  | body:saveDraftSchema | json { message: 'Draft saved.' } |
| 155 | DELETE | `/api/conferences/:id/bulk-email/:bulkEmailId` | bulkEmail/routes | conf-perm: communication.bulk_email |  |  | json { message: 'Draft deleted.' } |
| 156 | POST | `/api/conferences/:id/bulk-email/:bulkEmailId/test` | bulkEmail/routes | conf-perm: communication.bulk_email | emailTriggerRateLimit |  | json { message: 'Test email queued — check your inbox shortly.' } |
| 157 | POST | `/api/conferences/:id/bulk-email/:bulkEmailId/send` | bulkEmail/routes | conf-perm: communication.bulk_email | emailTriggerRateLimit |  | json await sendBulkEmail(req.user!.id, req.params.id!, req.params.bulkEmail |
| 158 | GET | `/api/conferences/:id/email-templates` | emailTemplates/routes | conf-perm: conference.manage |  |  | json { templates: await listEmailTemplates(req.params.id!) } |
| 159 | GET | `/api/conferences/:id/email-templates/:templateKey/preview` | emailTemplates/routes | conf-perm: conference.manage |  |  | json await previewEmailTemplate(req.params.id!, req.params.templateKey!) |
| 160 | POST | `/api/conferences/:id/email-templates/:templateKey` | emailTemplates/routes | conf-perm: conference.manage |  | body:saveEmailTemplateSchema | json { message: 'Template saved.' } |
| 161 | POST | `/api/conferences/:id/email-templates/:templateKey/reset` | emailTemplates/routes | conf-perm: conference.manage |  |  | json { message: 'Reset to the platform default.' } |
| 162 | GET | `/api/conferences/:id/reports/:kind/csv` | reports/routes | conf-perm: report.view +handler check |  |  | file/stream (text/csv; charset=utf-8) |
| 163 | GET | `/api/conferences/:id/reports/:kind/xlsx` | reports/routes | conf-perm: report.view +handler check |  |  | file/stream (application/vnd.openxmlformats-officedocument.spreadsheetml.sheet) |
| 164 | GET | `/api/conferences/:id/activity-log` | activityLog/routes | conf-perm: audit.read |  | query:activityLogQuerySchema | json await listActivityLog(req.params.id!, req.query as never) |
| 165 | GET | `/api/conferences/:id/registration-categories/public` | registration/routes | public |  |  | json options |
| 166 | GET | `/api/conferences/:id/registration-categories` | registration/routes | auth |  |  | json { categories: await listCategories(req.params.id!) } |
| 167 | POST | `/api/conferences/:id/registration-categories` | registration/routes | conf-perm: registration.manage |  | body:registrationCategorySchema | json await createCategory(req.user!.id, req.params.id!, req.body, auditCont [201] |
| 168 | PATCH | `/api/conferences/:id/registration-categories/:categoryId` | registration/routes | conf-perm: registration.manage |  | body:registrationCategorySchema | json { message: 'Category updated.' } |
| 169 | GET | `/api/conferences/:id/registration-fees` | registration/routes | conf-perm: registration.read_all |  |  | json { fees: await listFees(req.params.id!) } |
| 170 | POST | `/api/conferences/:id/registration-categories/:categoryId/fees` | registration/routes | conf-perm: registration.manage |  | body:registrationFeeSchema | json await createFee(req.user!.id, req.params.id!, req.params.categoryId!,  [201] |
| 171 | PATCH | `/api/conferences/:id/registration-fees/:feeId` | registration/routes | conf-perm: registration.manage |  | body:registrationFeeSchema | json { message: 'Price updated.' } |
| 172 | DELETE | `/api/conferences/:id/registration-fees/:feeId` | registration/routes | conf-perm: registration.manage |  |  | json { message: deactivated ? 'Price switched off (people already registere |
| 173 | GET | `/api/conferences/:id/registrations/:registrationId/payments` | registration/routes | conf-perm: payment.read_all |  |  | json await listPayments(req.params.id!, req.params.registrationId!) |
| 174 | POST | `/api/conferences/:id/registrations/:registrationId/payments` | registration/routes | conf-perm: payment.manage |  | body:paymentSchema | json await recordPayment(req.user!.id, req.params.id!, req.params.registrat [201] |
| 175 | POST | `/api/conferences/:id/registrations/:registrationId/payments/:paymentId/void` | registration/routes | conf-perm: payment.manage |  | body:reasonSchema | json { message: 'Payment voided.' } |
| 176 | POST | `/api/conferences/:id/registrations/:registrationId/waive` | registration/routes | conf-perm: registration.manage |  | body:reasonSchema | json { message: 'Fee waived.' } |
| 177 | GET | `/api/conferences/:id/my-registration` | registration/routes | auth |  |  | json { registration: await getMyRegistration(req.params.id!, req.user!.id)  |
| 178 | GET | `/api/conferences/:id/my-registration/qr.png` | registration/routes | auth |  |  | file/stream (image/png) |
| 179 | POST | `/api/conferences/:id/register` | registration/routes | auth | refuseWhenConferenceEnded | body:registerSchema | json await register(req.params.id!, req.user!.id, req.body.category_id, aud [201] |
| 180 | DELETE | `/api/conferences/:id/my-registration` | registration/routes | auth | refuseWhenConferenceEnded |  | json { message: 'Registration cancelled.' } |
| 181 | GET | `/api/conferences/:id/registrations` | registration/routes | conf-perm: registration.read_all |  |  | json await listRegistrations(req.params.id!, { search, status, categoryId,  |
| 182 | GET | `/api/conferences/:id/registrations/export.csv` | registration/routes | conf-perm: registration.read_all |  |  | file/stream (text/csv; charset=utf-8) |
| 183 | PATCH | `/api/conferences/:id/registrations/:registrationId/confirm` | registration/routes | conf-perm: registration.manage |  |  | json { message: 'Registration confirmed.' } |
| 184 | DELETE | `/api/conferences/:id/registrations/:registrationId` | registration/routes | conf-perm: registration.manage |  |  | json { message: 'Registration cancelled.' } |
| 185 | GET | `/api/conferences/:id/registrations/search` | registration/routes | auth +handler check |  |  | json { registrations: [] } |
| 186 | GET | `/api/conferences/:id/registrations/lookup` | registration/routes | conf-perm: attendance.record |  | query:checkinLookupQuerySchema | json result |
| 187 | POST | `/api/conferences/:id/checkin` | registration/routes | conf-perm: attendance.record | refuseWhenConferenceEnded | body:checkinSchema | json await checkinByQrToken(req.user!.id, req.params.id!, req.body.qr_token |
| 188 | POST | `/api/conferences/:id/checkin/manual` | registration/routes | conf-perm: attendance.record | refuseWhenConferenceEnded | body:manualCheckinSchema | json await checkinByRegistrationId(req.user!.id, req.params.id!, req.body.r |
| 189 | POST | `/api/conferences/:id/checkin/:registrationId/checkout` | registration/routes | conf-perm: attendance.record |  |  | json { message: 'Checked out.' } |
| 190 | GET | `/api/conferences/:id/attendance/dashboard` | registration/routes | conf-perm: attendance.record |  |  | json await getAttendanceDashboard(req.params.id!) |
| 191 | GET | `/api/conferences/:id/attendance/recent` | registration/routes | conf-perm: attendance.record |  |  | json { checkins: await listRecentCheckins(req.params.id!) } |
| 192 | POST | `/api/conferences/:id/sessions/:sessionId/checkin` | registration/routes | auth +handler check | refuseWhenConferenceEnded | body:sessionCheckinSchema | json await sessionCheckinByQrToken(req.user!.id, req.params.id!, req.params |
| 193 | POST | `/api/conferences/:id/sessions/:sessionId/checkin/manual` | registration/routes | auth +handler check | refuseWhenConferenceEnded | body:manualSessionCheckinSchema | json await sessionCheckinByRegistrationId( req.user!.id, req.params.id!, re |
| 194 | GET | `/api/conferences/:id/my-ticket` | audience/routes | auth |  |  | json ticket |
| 195 | POST | `/api/conferences/:id/my-ticket/email` | audience/routes | auth +handler check |  |  | json { message: 'Your ticket is on its way to your email.' } |
| 196 | GET | `/api/conferences/:id/audience/programme` | audience/routes | conf-perm: audience.view_content |  |  | json await getAudienceProgramme(req.params.id!, req.user!.id) |
| 197 | GET | `/api/conferences/:id/audience/speakers` | audience/routes | conf-perm: audience.view_content |  |  | json { speakers: await getAudienceSpeakers(req.params.id!) } |
| 198 | POST | `/api/conferences/:id/audience/sessions/:sessionId/join-online` | audience/routes | conf-perm: audience.view_content | refuseWhenConferenceEnded |  | json result |
| 199 | GET | `/api/conferences/:id/audience/sessions/:sessionId/questions` | audience/routes | conf-perm: audience.view_content |  |  | json await listAudienceQuestions(req.params.id!, req.params.sessionId!, req |
| 200 | POST | `/api/conferences/:id/audience/sessions/:sessionId/questions` | audience/routes | conf-perm: audience.ask_question | refuseWhenConferenceEnded, qaAskRateLimit | body:askQuestionSchema | json { id, message: 'Your question has been posted.' } [201] |
| 201 | PUT | `/api/conferences/:id/audience/questions/:questionId/vote` | audience/routes | conf-perm: audience.ask_question | refuseWhenConferenceEnded, qaVoteRateLimit |  | json await setVote(req.params.id!, req.params.questionId!, req.user!.id, tr |
| 202 | DELETE | `/api/conferences/:id/audience/questions/:questionId/vote` | audience/routes | conf-perm: audience.ask_question +handler check | refuseWhenConferenceEnded, qaVoteRateLimit |  | json await setVote(req.params.id!, req.params.questionId!, req.user!.id, fa |
| 203 | GET | `/api/conferences/:id/sessions/:sessionId/questions/moderate` | audience/routes | auth +handler check |  |  | json await listModeratorQuestions(req.params.id!, req.params.sessionId!, pa |
| 204 | PATCH | `/api/conferences/:id/sessions/:sessionId/questions/:questionId` | audience/routes | auth +handler check |  | body:moderateQuestionSchema | json { message: 'Updated.' } |
| 205 | DELETE | `/api/conferences/:id/sessions/:sessionId/questions/:questionId` | audience/routes | auth +handler check |  |  | json { message: 'Question deleted.' } |
| 206 | GET | `/api/conferences/:id/audience/feedback` | audience/routes | conf-perm: audience.give_feedback |  |  | json await getMyFeedback(req.params.id!, req.user!.id) |
| 207 | PUT | `/api/conferences/:id/audience/feedback` | audience/routes | conf-perm: audience.give_feedback |  | body:conferenceFeedbackSchema |  |
| 208 | PUT | `/api/conferences/:id/audience/sessions/:sessionId/rating` | audience/routes | conf-perm: audience.give_feedback |  | body:sessionRatingSchema |  |
| 209 | GET | `/api/conferences/:id/audience-feedback` | audience/routes | auth |  |  | json await getFeedbackSummary(req.params.id!, scope, parseFeedbackFilters(r |
| 210 | GET | `/api/conferences/:id/audience-feedback/export.csv` | audience/routes | auth |  |  | file/stream (text/csv; charset=utf-8) |
| 211 | PATCH | `/api/conferences/:id/audience-feedback/:kind/:itemId` | audience/routes | conf-perm: audience.moderate |  | body:moderateFeedbackSchema | json { message: 'Updated.' } |
| 212 | DELETE | `/api/conferences/:id/audience-feedback/:kind/:itemId` | audience/routes | conf-perm: audience.moderate |  |  | json { message: 'Feedback deleted.' } |
| 213 | GET | `/api/conferences/:id/audience-settings` | audience/routes | conf-perm: conference.manage |  |  | json { settings: await readAudienceSettings(req.params.id!) } |
| 214 | PUT | `/api/conferences/:id/audience-settings` | audience/routes | conf-perm: conference.manage |  | body:audienceSettingsSchema | json { message: 'Audience settings saved.', settings: await readAudienceSet |
| 215 | GET | `/api/conferences/:id/materials` | audience/routes | conf-perm: conference.manage |  |  | json { materials: await listMaterials(req.params.id!) } |
| 216 | POST | `/api/conferences/:id/materials` | audience/routes | conf-perm: conference.manage | uploadRateLimit, materialUpload |  | json { error: { message: issue?.message ?? 'Check the form.', fields: { [fi [400,201] |
| 217 | PATCH | `/api/conferences/:id/materials/:materialId` | audience/routes | conf-perm: conference.manage |  | body:updateMaterialSchema | json { message: 'Saved.' } |
| 218 | DELETE | `/api/conferences/:id/materials/:materialId` | audience/routes | conf-perm: conference.manage |  |  | json { message: 'File deleted.' } |
| 219 | GET | `/api/conferences/:id/materials/:materialId/download` | audience/routes | conf-perm: conference.manage |  |  | file/stream |
| 220 | GET | `/api/conferences/:id/audience/materials` | audience/routes | conf-perm: audience.download_materials |  |  | json { materials: await listAudienceMaterials(req.params.id!) } |
| 221 | GET | `/api/conferences/:id/audience/materials/:kind/:itemId/download` | audience/routes | conf-perm: audience.download_materials |  |  | file/stream |
| 222 | GET | `/api/conferences/:id/submissions/:submissionId/audience-consent` | audience/routes | auth |  |  | json await getAudienceConsent(req.user!.id, req.params.id!, req.params.subm |
| 223 | PUT | `/api/conferences/:id/submissions/:submissionId/audience-consent` | audience/routes | auth |  | body:consentSchema | json { message: 'Saved.', ...(await getAudienceConsent(req.user!.id, req.pa |
| 224 | GET | `/api/conferences/:id/audience/abstracts` | audience/routes | conf-perm: audience.view_accepted_abstracts |  |  | json await listAcceptedAbstracts(req.params.id!, parseAbstractFilters(req.q |
| 225 | GET | `/api/conferences/:id/abstracts/public` | audience/routes | public |  |  | json await listAcceptedAbstracts(req.params.id!, parseAbstractFilters(req.q |
| 226 | GET | `/api/conferences/:id/audience/certificate-progress` | audience/routes | conf-perm: audience.view_content |  |  | json await getCertificateProgress(req.params.id!, req.user!.id) |
| 227 | GET | `/api/conferences/:id/audience-report` | audience/routes | conf-perm: report.view |  |  | json await getAudienceReport(req.params.id!) |
| 228 | GET | `/api/conferences/:id/audience-report/export.csv` | audience/routes | conf-perm: report.view |  |  | file/stream (text/csv; charset=utf-8) |
| 229 | GET | `/api/conferences/:id/audience-report/questions.csv` | audience/routes | conf-perm: report.view |  |  | file/stream (text/csv; charset=utf-8) |
| 230 | GET | `/api/conferences/:id/publication-info/public` | publication/routes | public |  |  | json { publication: await getPublicPublicationInfo(req.params.id!) } |
| 231 | GET | `/api/conferences/:id/publication-info` | publication/routes | conf-perm: conference.manage |  |  | json { publication: await getPublicationInfo(req.params.id!) } |
| 232 | PUT | `/api/conferences/:id/publication-info` | publication/routes | conf-perm: conference.manage |  | body:publicationInfoSchema | json { message: 'Publication information saved.' } |
| 233 | GET | `/api/conferences/:id/paper-publications` | publication/routes | conf-perm: submission.read_all |  |  | json { papers: await listPaperPublications(req.params.id!) } |
| 234 | GET | `/api/conferences/:id/submissions/:sid/publication` | publication/routes | conf-perm: submission.read_all |  |  | json { publication: await getPaperPublication(req.params.id!, req.params.si |
| 235 | PUT | `/api/conferences/:id/submissions/:sid/publication` | publication/routes | conf-perm: submission.manage |  | body:paperPublicationSchema | json { message: 'Publication saved.' } |
| 236 | POST | `/api/conferences/:id/paper-publications/publish-all` | publication/routes | conf-perm: submission.manage |  | body:publishAllSchema | json { published, message: published === 1 ? '1 paper marked as published.' |
| 237 | GET | `/api/conferences/:id/archive` | archive/routes | public |  |  | json await getPublicArchive(req.params.id!) |
| 238 | GET | `/api/conferences/:id/archive/papers/:sid/file` | archive/routes | public |  |  | file/stream |
| 239 | GET | `/api/conferences/:id/archive/report.pdf` | archive/routes | public |  |  | file/stream |
| 240 | GET | `/api/conferences/:id/conference-report` | archive/routes | conf-perm: conference.manage |  |  | json { report: await getReport(req.params.id!) } |
| 241 | PUT | `/api/conferences/:id/conference-report` | archive/routes | conf-perm: conference.manage |  | body:reportTextSchema | json { message: 'Report saved.' } |
| 242 | POST | `/api/conferences/:id/conference-report/pdf` | archive/routes | conf-perm: conference.manage | uploadRateLimit, reportUpload |  | json { message: 'PDF uploaded.' } [201] |
| 243 | DELETE | `/api/conferences/:id/conference-report/pdf` | archive/routes | conf-perm: conference.manage |  |  | json { message: 'PDF removed.' } |
| 244 | GET | `/api/conferences/:id/conference-report/pdf` | archive/routes | conf-perm: conference.manage |  |  | file/stream |
| 245 | POST | `/api/conferences/:id/conference-report/publish` | archive/routes | conf-perm: conference.manage |  |  | json { message: 'Report published.' } |
| 246 | POST | `/api/conferences/:id/conference-report/unpublish` | archive/routes | conf-perm: conference.manage |  |  | json { message: 'Report unpublished.' } |
| 247 | GET | `/api/conferences/:id/post-conference-email` | postConference/routes | conf-perm: communication.bulk_email |  |  | json await getPostConferenceState(req.params.id!) |
| 248 | POST | `/api/conferences/:id/post-conference-email/send` | postConference/routes | conf-perm: communication.bulk_email | emailTriggerRateLimit | body:saveDraftSchema | json await sendPostConferenceEmail(req.user!.id, req.params.id!, req.body) [201] |
| 249 | GET | `/api/conferences/:id/payment-settings` | registration/receipts.routes | conf-perm: registration.read_all |  |  | json await getPaymentSettings(req.params.id!) |
| 250 | PUT | `/api/conferences/:id/payment-settings` | registration/receipts.routes | conf-perm: registration.manage |  | body:paymentSettingsSchema | json { message: 'Payment instructions saved.' } |
| 251 | POST | `/api/conferences/:id/payment-settings/qr` | registration/receipts.routes | conf-perm: registration.manage | uploadRateLimit, withUpload(qrUpload, 'The image must be 2 MB or smaller.') |  | json { message: 'Payment QR uploaded.' } [201] |
| 252 | DELETE | `/api/conferences/:id/payment-settings/qr` | registration/receipts.routes | conf-perm: registration.manage |  |  | json { message: 'Payment QR removed.' } |
| 253 | GET | `/api/conferences/:id/payment-info/public` | registration/receipts.routes | public |  |  | json await getPublicPaymentInfo(req.params.id!) |
| 254 | GET | `/api/conferences/:id/payment-info/qr` | registration/receipts.routes | public |  |  | file/stream |
| 255 | POST | `/api/conferences/:id/my-registration/receipt` | registration/receipts.routes | auth | refuseWhenConferenceEnded, uploadRateLimit, withUpload(receiptUpload, 'The receipt must be 5 MB or smaller.') |  | json { message: 'Receipt uploaded. The organisers will confirm your registr [201] |
| 256 | GET | `/api/conferences/:id/my-registration/receipt` | registration/receipts.routes | auth |  |  | file/stream |
| 257 | GET | `/api/conferences/:id/registrations/:registrationId/receipt` | registration/receipts.routes | conf-perm: registration.manage |  |  | file/stream |
| 258 | POST | `/api/conferences/:id/registrations/:registrationId/reject` | registration/receipts.routes | conf-perm: registration.manage |  | body:rejectSchema | json { message: 'Receipt rejected. The participant was emailed the reason.' |
| 259 | POST | `/api/conferences/:id/registrations/bulk-confirm` | registration/receipts.routes | conf-perm: registration.manage |  | body:bulkConfirmSchema | json { confirmed, failed } |
| 260 | GET | `/api/conferences/:id/registrations/:registrationId/ticket-qr.png` | registration/receipts.routes | public |  |  | file/stream (image/png) |
| 261 | GET | `/api/conferences/:id/registrations/badges` | badges/routes | conf-perm: attendance.record |  | query:badgeFilterQuerySchema | json { candidates: await listBadgeCandidates(req.params.id!, req.query as n |
| 262 | GET | `/api/conferences/:id/registrations/badges.pdf` | badges/routes | conf-perm: attendance.record |  | query:badgeFilterQuerySchema | file/stream (application/pdf) |
| 263 | GET | `/api/conferences/:id/registrations/:registrationId/badge.pdf` | badges/routes | conf-perm: attendance.record |  |  | file/stream (application/pdf) |
| 264 | GET | `/api/conferences/:id/analytics` | analytics/routes | conf-perm: report.view |  | query:dateRangeQuerySchema | json await getConvenorAnalytics(req.params.id!, req.query as never) |
| 265 | GET | `/api/conferences/:id/analytics/report.pdf` | analytics/routes | conf-perm: report.view |  | query:dateRangeQuerySchema | file/stream (application/pdf) |
| 266 | GET | `/api/conferences/:id/analytics/report.xlsx` | analytics/routes | conf-perm: report.view |  | query:dateRangeQuerySchema | file/stream (application/vnd.openxmlformats-officedocument.spreadsheetml.sheet); json await getPlatformAnalytics(req.query as never) |
| 267 | GET | `/api/admin/analytics` | analytics/routes | admin |  | query:dateRangeQuerySchema | json await getPlatformAnalytics(req.query as never) |
| 268 | GET | `/api/admin/analytics/report.pdf` | analytics/routes | admin |  | query:dateRangeQuerySchema | file/stream (application/pdf) |
| 269 | GET | `/api/admin/analytics/report.xlsx` | analytics/routes | admin |  | query:dateRangeQuerySchema | file/stream (application/vnd.openxmlformats-officedocument.spreadsheetml.sheet) |
| 270 | GET | `/api/conferences/:id/certificate-templates` | certificates/routes | conf-perm: certificate.manage |  |  | json { templates: await listTemplates(req.params.id!) } |
| 271 | POST | `/api/conferences/:id/certificate-templates` | certificates/routes | conf-perm: certificate.manage |  | body:certificateTemplateSchema | json await createTemplate(req.user!.id, req.params.id!, req.body, auditCont [201] |
| 272 | PATCH | `/api/conferences/:id/certificate-templates/:templateId` | certificates/routes | conf-perm: certificate.manage |  | body:certificateTemplateSchema | json { message: 'Template updated.' } |
| 273 | POST | `/api/conferences/:id/certificate-templates/:templateId/background` | certificates/routes | conf-perm: certificate.manage | uploadRateLimit, imageUpload(BACKGROUND_MAX_BYTES) |  | json await setTemplateBackground(req.user!.id, req.params.id!, req.params.t |
| 274 | DELETE | `/api/conferences/:id/certificate-templates/:templateId/background` | certificates/routes | conf-perm: certificate.manage |  |  | json { message: 'Removed.' } |
| 275 | POST | `/api/conferences/:id/certificate-templates/:templateId/signatories/:index/signature` | certificates/routes | conf-perm: certificate.manage | uploadRateLimit, imageUpload(SIGNATURE_MAX_BYTES) |  | json { message: 'Signature uploaded.' } |
| 276 | DELETE | `/api/conferences/:id/certificate-templates/:templateId/signatories/:index/signature` | certificates/routes | conf-perm: certificate.manage |  |  | json { message: 'Removed.' } |
| 277 | POST | `/api/conferences/:id/certificate-templates/preview.pdf` | certificates/routes | conf-perm: certificate.manage |  | body:previewDraftSchema | file/stream (application/pdf) |
| 278 | GET | `/api/conferences/:id/certificate-templates/:templateId/preview.pdf` | certificates/routes | conf-perm: certificate.manage |  |  | file/stream (application/pdf) |
| 279 | GET | `/api/conferences/:id/certificates/preview` | certificates/routes | conf-perm: certificate.manage |  |  | json await previewEligibleCount(req.params.id!, parsed.data.certificate_typ |
| 280 | POST | `/api/conferences/:id/certificates/generate` | certificates/routes | conf-perm: certificate.manage |  | body:generateCertificatesSchema | json await generateCertificates(req.user!.id, req.params.id!, req.body.cert |
| 281 | POST | `/api/conferences/:id/certificates/best-paper` | certificates/routes | conf-perm: certificate.manage |  | body:issueBestPaperSchema | json await issueBestPaperCertificates(req.user!.id, req.params.id!, req.bod |
| 282 | POST | `/api/conferences/:id/certificates/speaker` | certificates/routes | conf-perm: certificate.manage |  | body:issueSpeakerCertificateSchema | json await issueSpeakerCertificate(req.user!.id, req.params.id!, req.body.s |
| 283 | POST | `/api/conferences/:id/certificates/release-now` | certificates/routes | conf-perm: certificate.manage |  |  | json { message: 'Certificates released.', released: result.released } |
| 284 | GET | `/api/conferences/:id/certificates` | certificates/routes | conf-perm: certificate.manage |  |  | json { certificates: await listCertificates(req.params.id!) } |
| 285 | PATCH | `/api/conferences/:id/certificates/:certificateId/revoke` | certificates/routes | conf-perm: certificate.manage |  | body:revokeCertificateSchema | json { message: 'Certificate revoked.' } |
| 286 | GET | `/api/conferences/:id/my-certificates` | certificates/routes | auth |  |  | json { certificates: await listMyCertificates(req.params.id!, req.user!.id) |
| 287 | GET | `/api/conferences/:id/certificates/:certificateId/download` | certificates/routes | auth +handler check |  |  | file/stream (application/pdf); json { result } |
| 288 | GET | `/api/verify/:token/pdf` | certificates/routes | public | publicDownloadRateLimit |  |  |
| 289 | GET | `/api/verify/:token` | certificates/routes | public |  |  | json { result } |
| 290 | GET | `/api/submissions/:sid` | submissions/routes | auth |  |  | json await getSubmissionDetail(req.user!.id, req.params.sid!) |
| 291 | PATCH | `/api/submissions/:sid` | submissions/routes | auth | refuseWhenSubmissionConferenceEnded | body:updateSubmissionSchema | json await getSubmissionDetail(req.user!.id, req.params.sid!) |
| 292 | POST | `/api/submissions/:sid/submit` | submissions/routes | auth | refuseWhenSubmissionConferenceEnded |  | json await getSubmissionDetail(req.user!.id, req.params.sid!) |
| 293 | POST | `/api/submissions/:sid/withdraw` | submissions/routes | auth | refuseWhenSubmissionConferenceEnded | body:withdrawSubmissionSchema | json await getSubmissionDetail(req.user!.id, req.params.sid!) |
| 294 | DELETE | `/api/submissions/:sid` | submissions/routes | auth | refuseWhenSubmissionConferenceEnded |  | json { message: 'Submission deleted.' } |
| 295 | POST | `/api/submissions/:sid/authors` | submissions/routes | auth | refuseWhenSubmissionConferenceEnded | body:addAuthorSchema | json result [201] |
| 296 | PATCH | `/api/submissions/:sid/authors/:aid` | submissions/routes | auth | refuseWhenSubmissionConferenceEnded | body:updateAuthorSchema | json { message: 'Author updated.' } |
| 297 | DELETE | `/api/submissions/:sid/authors/:aid` | submissions/routes | auth | refuseWhenSubmissionConferenceEnded |  | json { message: 'Author removed.' } |
| 298 | POST | `/api/submissions/:sid/files/:kind` | submissions/routes | auth | refuseWhenSubmissionConferenceEnded, uploadRateLimit, upload |  | json result [201] |
| 299 | GET | `/api/submissions/:sid/files/:fileId/download` | submissions/routes | auth |  |  | file/stream |
| 300 | GET | `/api/reviewer/bids` | reviews/routes | auth |  | query:listBiddableQuerySchema | json await listBiddableSubmissions(req.user!.id, conference_id, filters) |
| 301 | PUT | `/api/reviewer/bids/:sid` | reviews/routes | auth | refuseWhenSubmissionConferenceEnded | body:upsertBidSchema | json { message: 'Bid saved.' } |
| 302 | GET | `/api/reviewer/assignments` | reviews/routes | auth |  |  | json { assignments: await listMyAssignments(req.user!.id, conferenceId) } |
| 303 | GET | `/api/reviewer/assignments/:aid` | reviews/routes | auth |  |  | json await getAssignmentDetail(req.user!.id, req.params.aid!) |
| 304 | POST | `/api/reviewer/assignments/:aid/accept` | reviews/routes | auth | refuseWhenAssignmentConferenceEnded |  | json { message: 'Assignment accepted.' } |
| 305 | POST | `/api/reviewer/assignments/:aid/decline` | reviews/routes | auth | refuseWhenAssignmentConferenceEnded | body:reviewerAssignmentActionSchema | json { message: 'Assignment declined.' } |
| 306 | POST | `/api/reviewer/assignments/:aid/conflict` | reviews/routes | auth | refuseWhenAssignmentConferenceEnded | body:reviewerAssignmentActionSchema | json { message: 'Conflict declared.' } |
| 307 | PUT | `/api/reviewer/assignments/:aid/review` | reviews/routes | auth | refuseWhenAssignmentConferenceEnded | body:saveReviewDraftSchema | json { message: 'Draft saved.' } |
| 308 | POST | `/api/reviewer/assignments/:aid/review/submit` | reviews/routes | auth | refuseWhenAssignmentConferenceEnded | body:submitReviewSchema | json { message: 'Review submitted.' } |
| 309 | POST | `/api/role-requests/:id/approve` | roleRequests/routes | auth |  |  | json { message: 'Request approved.' } |
| 310 | POST | `/api/role-requests/:id/reject` | roleRequests/routes | auth |  | body:rejectRoleRequestSchema | json { message: 'Request rejected.' } |
| 311 | GET | `/api/platform-settings` | platformSettings/routes | public |  |  | json { settings } |
| 312 | POST | `/api/suggestions` | suggestions/routes | public | suggestionIpRateLimit, suggestionDailyRateLimit | body:createSuggestionSchema | file/stream (text/csv; charset=utf-8); json { ok: true } |
| 313 | GET | `/api/me/agenda-conferences` | agenda/routes | auth |  |  | json { conferences: keepBoundConferenceRows(conferences, (c) => c.id) } |
| 314 | GET | `/api/conferences/:id/my-agenda` | agenda/routes | auth |  |  | json await getMyAgenda(req.params.id!, req.user!.id) |
| 315 | GET | `/api/conferences/:id/my-agenda.ics` | agenda/routes | auth |  |  | file/stream (text/calendar; charset=utf-8) |
| 316 | PUT | `/api/conferences/:id/my-agenda/:sessionId` | agenda/routes | auth |  |  | json { message: 'Added to your agenda.' } |
| 317 | DELETE | `/api/conferences/:id/my-agenda/:sessionId` | agenda/routes | auth |  |  | json { message: 'Removed from your agenda.' } |
| 318 | GET | `/api/conferences/:id/my-agenda-feed` | agenda/routes | auth |  |  | json await getFeedUrl(req.params.id!, req.user!.id) |
| 319 | POST | `/api/conferences/:id/my-agenda-feed/reset` | agenda/routes | auth |  |  | file/stream (text/calendar; charset=utf-8); json await resetFeedToken(req.params.id!, req.user!.id, auditContextFrom(re |
| 320 | GET | `/api/calendar/:token.ics` | agenda/routes | public |  |  | file/stream (text/calendar; charset=utf-8) |
| 321 | GET | `/api/me/feedback` | feedback/routes | auth |  |  | json { surveys: keepBoundConferenceRows(surveys, (s) => s.conference_id) } |
| 322 | GET | `/api/admin/conferences` | admin/routes | admin |  | query:listConferencesQuerySchema | json { conferences } |
| 323 | POST | `/api/admin/conferences` | admin/routes | admin |  | body:createConferenceSchema | json { id: result.id } [201] |
| 324 | GET | `/api/admin/conferences/:id/stats` | admin/routes | admin |  |  | json await getConferenceStats(req.params.id!) |
| 325 | POST | `/api/admin/conferences/:id/publish` | admin/routes | admin |  |  | json { message: 'Conference published.' } |
| 326 | POST | `/api/admin/conferences/:id/unpublish` | admin/routes | admin |  |  | json { message: 'Conference unpublished.' } |
| 327 | POST | `/api/admin/conferences/:id/view-as` | admin/routes | admin |  |  | json result |
| 328 | POST | `/api/admin/conferences/:id/convenor` | admin/routes | admin |  | body:appointConvenorSchema | json { message: 'Convenor appointed.' } |
| 329 | POST | `/api/admin/conferences/:id/convenor-invite` | admin/routes | admin | emailTriggerRateLimit | body:convenorInviteSchema | json result |
| 330 | GET | `/api/admin/users` | admin/routes | admin |  | query:listUsersQuerySchema | json await listUsers(req.query as never) |
| 331 | GET | `/api/admin/users/:id` | admin/routes | admin |  |  | json await getUserDetail(req.params.id!) |
| 332 | POST | `/api/admin/users/:id/suspend` | admin/routes | admin |  |  | json { message: 'User suspended.' } |
| 333 | POST | `/api/admin/users/:id/deactivate` | admin/routes | admin |  |  | json { message: 'User deactivated.' } |
| 334 | POST | `/api/admin/users/:id/reactivate` | admin/routes | admin |  |  | json { message: 'User reactivated.' } |
| 335 | POST | `/api/admin/users/:id/unlock` | admin/routes | admin |  |  | json { message: 'User unlocked.' } |
| 336 | POST | `/api/admin/users/:id/reset-password` | admin/routes | admin |  |  | json { message: 'A password reset link has been sent to this user.' } |
| 337 | POST | `/api/admin/users/:id/anonymize` | admin/routes | admin |  |  | json { message: 'User anonymised.' } |
| 338 | GET | `/api/admin/admins` | admin/routes | admin |  |  | json { admins: await listPlatformAdmins() } |
| 339 | POST | `/api/admin/admins` | admin/routes | super-admin |  | body:grantAdminSchema | json { message: 'Administrator access granted.' } |
| 340 | DELETE | `/api/admin/admins/:id` | admin/routes | super-admin |  |  | json { message: 'Administrator access removed.' } |
| 341 | POST | `/api/admin/admins/:id/super` | admin/routes | super-admin |  |  | json { message: 'Super administrator access granted.' } |
| 342 | DELETE | `/api/admin/admins/:id/super` | admin/routes | super-admin |  |  | json { message: 'Super administrator access removed.' } |
| 343 | POST | `/api/admin/conferences/:id/archive` | admin/routes | admin |  |  | json { message: 'Conference archived.' } |
| 344 | POST | `/api/admin/conferences/:id/restore` | admin/routes | admin |  |  | json { message: 'Conference restored.' } |
| 345 | GET | `/api/admin/dashboard` | admin/routes | admin |  |  | json await getDashboardCounts() |
| 346 | GET | `/api/admin/audit-log` | admin/routes | admin |  | query:auditLogQuerySchema | json await listAuditLog(req.query as never) |
| 347 | GET | `/api/admin/audit-log/export.csv` | admin/routes | admin |  | query:auditLogQuerySchema | file/stream (text/csv; charset=utf-8) |
| 348 | GET | `/api/admin/email-log` | emails/routes | admin |  | query:listEmailLogQuerySchema | json await listEmailLogForAdmin(req.query as never) |
| 349 | POST | `/api/admin/email-log/:id/retry` | emails/routes | admin |  |  | json { message: 'Email queued for another attempt.' } |
| 350 | GET | `/api/admin/platform-settings` | platformSettings/routes | admin |  |  | json { settings: await getPlatformSettings() } |
| 351 | PATCH | `/api/admin/platform-settings` | platformSettings/routes | super-admin |  | body:platformSettingsSchema | json { settings } |
| 352 | GET | `/api/admin/suggestions/export.csv` | suggestions/routes | admin |  | query:exportSuggestionsQuerySchema | file/stream (text/csv; charset=utf-8) |
| 353 | GET | `/api/admin/suggestions` | suggestions/routes | admin |  | query:listSuggestionsQuerySchema | json await listSuggestions(req.query as never) |
| 354 | GET | `/api/admin/suggestions/:id` | suggestions/routes | admin |  |  | json { suggestion } |
| 355 | PATCH | `/api/admin/suggestions/:id` | suggestions/routes | admin |  | body:updateSuggestionSchema | json { suggestion } |
| 356 | DELETE | `/api/admin/suggestions/:id` | suggestions/routes | admin |  |  | json { message: 'Suggestion deleted.' } |
| 357 | GET | `/api/me/profile` | me/routes | auth |  |  | json { user: await getMyProfile(req.user!.id) } |
| 358 | PATCH | `/api/me/profile` | me/routes | auth |  | body:updateMyProfileSchema | json { user: await getMyProfile(req.user!.id) } |
| 359 | POST | `/api/me/photo` | me/routes | auth | uploadRateLimit, imageUpload(PHOTO_MAX_BYTES) |  | json { path: relativePath } |
| 360 | DELETE | `/api/me/photo` | me/routes | auth |  |  | json { message: 'Removed.' } |
| 361 | GET | `/api/me/notifications` | me/routes | auth |  |  | json { notifications: await listMyNotifications(req.user!.id, unreadOnly) } |
| 362 | POST | `/api/me/notifications/:id/read` | me/routes | auth |  |  | json { message: 'Marked read.' } |
| 363 | POST | `/api/me/notifications/read-all` | me/routes | auth |  |  | json { message: 'All notifications marked read.' } |
| 364 | GET | `/api/me/chair-sessions` | me/routes | auth |  |  | json { sessions: keepBoundConferenceRows(sessions, (s) => s.conference_id)  |
| 365 | GET | `/api/me/certificates` | me/routes | auth |  |  | json { certificates: keepBoundConferenceRows(certificates, (c) => c.confere |
| 366 | GET | `/api/announcements/public` | announcements/routes | public |  |  | json { announcements: rows } |

## Appendix B: Database-query source inventory

The active Node API uses parameterized SQL embedded in TypeScript query/service helpers; there is no checked-in Laravel migration/schema source to port. `withTransaction.ts` owns transaction lifecycle and `@app_user_id`; the same-connection `SELECT ... FOR UPDATE`, `SKIP LOCKED`, `INSERT IGNORE`, and upsert/claim patterns must be preserved. Static search of `server/src/**/*.ts` found 71 query-bearing files and 1,064 SQL operation-keyword occurrences (including comments and repeated SQL fragments, so this is not a count of distinct statements). It also found 108 locking/claim keyword occurrences. The complete source-file list is grouped below; route-to-module mapping is in Appendix A.

| Query area | Query-bearing source files |
|---|---|
| Shared infrastructure | `server/src/db/pool.ts`, `withTransaction.ts`; `middleware/auth.ts`, `conferenceEnded.ts`; `utils/audit.ts`, `conferenceEnded.ts`, `email.ts`, `health.ts`, `notifications.ts`, `sampleRecipient.ts`; `email/worker.ts`; `jobs/cleanup.ts`, `tick.ts`; `scripts/createAdmin.ts`, `doctor.ts` |
| Accounts and permissions | `modules/auth/routes.ts`, `session.ts`, `service.ts`; `roleRequests/service.ts`; `invitations/service.ts`; `members/service.ts`; `me/service.ts`; `admin/service.ts` |
| Conference and setup | `modules/conferences/service.ts`, `publicExtras.routes.ts`, `manage.service.ts`; `deadlines/service.ts`; `tracks/service.ts`; `settings/service.ts`; `platformSettings/service.ts`; `committees/service.ts`; `speakers/service.ts`; `supporters/service.ts` |
| Submissions, reviews and programme | `modules/submissions/service.ts`, `files.service.ts`; `reviews/service.ts`, `reminders.ts`; `schedule/service.ts`, `routes.ts`; `sessionTimer/service.ts`; `agenda/service.ts`; `abstractBook/service.ts` |
| Registration, payments and certificates | `modules/registration/service.ts`, `fees.service.ts`, `receipts.ts`; `badges/service.ts`; `certificates/service.ts` |
| Communications and audience | `modules/announcements/service.ts`, `routes.ts`; `bulkEmail/service.ts`; `emails/service.ts`; `emailTemplates/service.ts`; `emailWebhooks/service.ts`; `postConference/service.ts`; `audience/access.ts`, `abstracts.ts`, `certificateProgress.ts`, `feedback.ts`, `materials.ts`, `programme.ts`, `qa.ts`, `report.ts`, `scheduleChanges.ts`, `ticket.ts`, `ticketService.ts` |
| Reporting, archive and publication | `modules/activityLog/service.ts`; `analytics/service.ts`, `routes.ts`; `dashboard/service.ts`; `archive/service.ts`; `publication/service.ts`; `feedback/service.ts`; `suggestions/service.ts` |

This inventory identifies where to review/port each query but cannot validate columns, keys, checks, triggers, or completeness without the current canonical SQL. No PHP schema or replacement query may be inferred from these source references alone.

### Phase 8 continuation checkpoint — 2026-11-28

Six of the 21 review operations have contract and database-effect evidence, but remain pending the full module browser gate. Continue implementing bidding, auto assignment, reminders, decisions, and reviewer portal workflows in `ReviewService.php` and `ReviewRoutes.php`. Do not count these six in fully verified coverage until the unchanged review browser flow and the remaining applicable module gates pass. Phase 7's same-kind upload concurrency discrepancy remains independently pending.

## Resume checkpoint — Phase 8 review module

Review routes and service methods for the complete route group are present, including the interrupted reviewer-portal edit and initial auto-assignment, decision and reminder implementations. Only the original six-route 28/28 contract and their five DB comparisons have passed; endpoint coverage remains 102/368 until mandatory module contracts, DB effects, authorization/concurrency tests and relevant unchanged browser tests pass. Review methods added later in this checkpoint are explicitly unverified. Begin with differential tests for bidding/portal and auto-assignment, then decisions/reminders. Keep the Phase 7 concurrent file-upload discrepancy and Poppler rendering gate open. Do not commit the partial Reviews module.

### Phase 8 checkpoint update

Contract scenarios 80/81 currently pass 28/28 and 35/35 with DB effects matched, including bidding, auto-assign, review submission, decisions, individual/all reminders and assignment state. All 21 Review routes have baseline response coverage. The unchanged review bidding browser test is flaky at existing Key dates UI navigation/render (retry passed once; retry-disabled attempt failed), so the module remains pending and no endpoint count or commit is advanced. Complete full negative authorization/concurrency checks and stabilize verification without changing React or original Playwright expectations.

## Schedule continuation checkpoint

Rooms and time slots (including copy-day) have a PHP implementation and pass scenario 90 (21/21) plus DB effect comparison. This is partial Phase 9 work and does not advance endpoint coverage. Remaining sessions, chairs, presentations, programme, ICS/PDF, session timer and agenda are untouched.

Phase 8 remains pending on the unchanged browser gate. The full submissions test fails before API calls because the unchanged frontend shows a “Discard changes?” dialog on navigation from Tracks to Key dates. Do not change React or original Playwright tests. The independent Phase 7 upload race and missing Poppler rendering gate also remain open.

### Schedule continuation update - 2026-11-28

The earlier checkpoint saying all sessions remained untouched is superseded: room/slot management, session read routes, and session creation now exist, and chair assign/remove routes are implemented. The 29-step seeded differential and test-DB effect comparison passed for only the former tested set; chair writes and all session update/delete, presentation, programme export, timer and agenda operations remain pending. The whole Schedule module stays partial and contributes zero fully verified endpoints until its full gates pass.

Schedule continuation update 2 - 2026-11-28: session update/delete and chair assign/remove are now implemented. Current seeded room/session/slot/chair scenario passes 37/37 with DB audit/effect comparisons. Registered-Audience schedule-change fanout is implemented but not yet exercised with attendee registration fixtures. Presentation operations, ICS/PDF, timer, Agenda, and unchanged browser coverage still block closing Phase 9; endpoint coverage remains 102/368.

Agenda dependency update - 2026-11-28: Added PHP account agenda and ICS/feed routes for the programme dependency. Scenario 90 now passes 47/47 with DB checks for feed token creation/reset and agenda item cleanup. Valid-token feed rendering, authorization/resource isolation, chair/presenter/registration-derived entries, overlapping clashes, email batch behavior and agenda browser gates remain unverified. No endpoint count change.

Agenda verification update - 2026-11-28: Scenario 90 passes 50/50, including token rotation, stale/invalid feed denial, personal ICS, and public session ICS. Test DB comparison verifies the feed token length/format, scoped reset audit, and cleanup of agenda stars. Agenda/Schedule module browser gates, chair/presenter/registration-derived items and schedule-change batch worker remain pending. Continue with presentations and timer/PDF dependencies; no count increase.

Session timer dependency update - 2026-11-28: Four timer routes now exist and scenario 90 passes 55/55 with defaults, overrides, invalid input, and audit DB comparison. Timer data currently tested with no talks; presentation state and unchanged browser timer test remain pending. No verified endpoint count change.

Phase 9 continuation update - 2026-11-28: scenario 90 passes 64/64 with DB parity across Schedule, speaker presentations, timer defaults/overrides, agenda feeds, ICS, PDF metadata, and notification/audit effects. Added presentation add/reorder/mark/remove. The PDF is an A4 one-page artifact in the tested fixture; WinAnsi transliteration means Unicode parity and multi-page rendering are pending. Paper presentation/submission workflow, audience fanout and batch emails, and unchanged browser tests remain. No count increase or commit.
\n\n## Dependency-aware browser execution order update (2026-11-28)\n\nThe unchanged UI browser gates call shared dashboard/portal data before reaching programme features. The demonstrated dependency order is: (1) authentication/session, (2) Dashboard + Analytics JSON + ActivityLog + PostConference state reads for the convenor landing page, or Feedback-me + personal-registration reads for the author portal, then (3) Schedule/Agenda/SessionTimer. Implementing these narrow read prerequisites before closing Phase 9 was explicitly approved by the user. Each route preserves its Node permission/auth checks. Dashboard and ActivityLog have only their respective JSON list/read endpoints; Analytics only its JSON route; Feedback only the me-list read; Registration only the personal-registration read; PostConference only state GET. The remaining routes in those feature modules stay unimplemented and are not counted. Browser gates passed for the original programme, agenda and session timer tests and the existing nine-route PHP me browser contract. Do not treat this prerequisite adjustment as a verification bypass.\n
## Dependency-order checkpoint - 2026-11-28

The unchanged programme, agenda, and session-timer browser flows require dashboard, analytics JSON, activity-log, post-conference email state, personal feedback, and personal registration GETs. Those PHP read prerequisites were added and scenario 91 passed 16/16; unchanged browser specs passed (timer 2/2, agenda 2/2, programme 1/1). The nine-route Phase 3 `me` browser contract passed 1/1. These prerequisite slices do not complete their wider modules.

The Schedule-change email batch worker is now implemented and tested independently against fresh synthetic `conference_cms_php_test` fixtures. Scenario 90 passed 69/69, all 23 DB effects matched, and the dedicated verifier passed timing, recipient filtering, queue effects, transaction lock skipping, idempotency, and disabled-setting behavior. Keep this as an implemented/verified worker core, not full job/tick parity: the other five original tick jobs are not ported, so `/api/internal/tick` remains pending.
### Agenda overlap evidence - 2026-11-28

The unchanged-source agenda logic selects only published public-schedule sessions, then adds them when starred, chaired, or presented/co-authored by the user. Reason ordering is `presenting`, `chair`, `starred`; clash comparisons treat end-to-start contact as non-overlap. The PHP path now passes a differential overlapping-session fixture with reciprocal clash IDs. Registration affects `/api/me/agenda-conferences` eligibility, but there is no registration agenda reason in the Node implementation. Continue direct fixture coverage for chair/presenter reasons and retain module-wide/browser gates.
### Agenda dependency verification - 2026-11-28

Automatic Agenda reason contract now covers `presenting` and `chair` in addition to `starred`, plus reciprocal overlaps. The fixture authors and chairs authenticate through ordinary session flow and belong to the target conference. Published-state filtering is preserved. Do not infer registration as a session reason.
### PDF verification state - 2026-11-28

Multi-page metadata now compares at four pages for a 120-session fixture. For non-WinAnsi input, preserve observed Node behavior only after exact stream parity is understood; do not treat a 200 status or equal page count as content parity. PHP iconv warning-to-exception was fixed with a Windows-1252 mbstring fallback, but the fallback glyph output currently differs from Node and the PDF route remains pending.
## Dependency-aware continuation order - 2026-11-28

The unchanged review bidding browser flow requires the following narrow chain: `conference public lookup -> auth/signup/session -> role request list/approval -> track create -> abstract deadline and review settings -> submissions create/submit -> reviewer bids -> auto-assignment preview/confirm -> pending reviewer list -> individual manual reminder`. Email view rendering/queue and notification writes are side effects of approval/review operations. Review contracts also need fresh test fixtures and no test-DB cleanup that violates the no-delete safeguard. No full registration, payment, bulk-mail, or audience migration is justified solely by this browser test.

The review bidding Playwright flow is blocked at a client navigation guard: after track creation, clicking Key dates leaves the browser on Tracks with a `Discard changes?` dialog. The source React and original test are protected and remain unchanged. Contract scenarios 80/81 are incomplete (27/30 and 35/38): the long-lived Node contract service carried `@app_reason='Removed from the programme'` from Schedule into later submission transitions, and the bulk reminder fixture hit the existing daily email quota. PHP transaction connection cleanup now clears `@app_reason`; no coverage credit is given. Continue independent modules while leaving the review module pending its browser/API/DB/security gates.
```mermaid
flowchart LR
  A[Public conference lookup] --> B[Signup and session]
  B --> C[Role request list and approval]
  C --> D[Track creation]
  D --> E[Abstract deadline and review settings]
  E --> F[Submission create and submit]
  F --> G[Reviewer bid]
  G --> H[Auto assignment preview and confirm]
  H --> I[Pending reviewer list]
  I --> J[Individual reminder]
  C -. approval email and notification effects .-> K[Email queue and notifications]
  J -. reminder email and audit effects .-> K
```
## Announcements implementation checkpoint - 2026-11-28

The seven Announcements endpoints are now migrated and verified, bringing verified route coverage to 109/368. The implementation uses existing permission, validation, transaction, audit, email queue, notification and JSON/date helpers. Differential scenario 100 passed 27/27 and DB comparisons matched announcement lifecycle rows, scoped audit records, author-only notification fanout and queued email. The unchanged convenor portal desktop page/tab navigation check passed 1/1.

Scheduled publication is implemented and connected to Laravel's every-minute scheduler. Node and PHP workers each passed guarded isolated due-row, audit/notification/email and repeat-idempotency verification. Laravel `schedule:list` and actual `schedule:run` checks passed. This completes the announcement publisher only; `/api/internal/tick` remains absent until its other jobs are ported and verified.

Current checkpoint supersedes the earlier 102/368 summary above. Next: commit the scoped verified Announcements batch after final regression, then continue the remaining route inventory. Reviews stay pending on an unchanged-client navigation blocker; do not edit React/E2E files or lower verification requirements.
### Current continuation checkpoint - Email Templates verified - 2026-11-28

Branch: php-backend. Source baseline: 7c9adbe. Verified endpoints: 113/368 (31.0%); Email Templates adds four fully verified routes to the prior 109. Email Templates PHP implementation is present in EmailTemplateRoutes.php and EmailTemplateService.php. No changes to the original Node backend, React frontend, original Playwright tests, or database schema.

Verification evidence: scenario 93 passed 12/12 Node/PHP contract steps; DB comparison matched the per-backend template-save audit; verify-email-template-effects.mjs independently confirmed sanitized content, one scoped save audit, override deletion with one reset audit, and idempotent no-op reset. The unchanged convenor URL redirect Playwright check passed 1/1. PHPUnit passed 25 tests / 62 assertions, PHP lint passed, Composer validation passed. Email delivery remained in test/console mode.

Historical audience backfill is still blocked on canonical SQL. Other current blockers and partial modules remain as detailed in earlier dated entries; do not add endpoint credit for Reviews, Schedule, Agenda, SessionTimer, or PDF work until their gates pass. The previous profile photo 401 cause remains unconfirmed.

Next: commit only the verified Email Templates source, scenario 93, the Email Templates additions to dbcompare.mjs, verify-email-template-effects.mjs, and these three migration reports. Preserve all unrelated dirty and untracked files. Then continue the next independent incomplete module from the canonical 368-route inventory. Do not rerun Email Templates tests unless a source change or regression requires it.
Source checkpoint commit: a931d7a (Verify PHP email template management). The module is committed locally on php-backend; no push was made. Coverage remains 113/368.
### Continuation state override - 2026-11-28

The latest verified source/documentation commits are `a931d7a` and `f71952c`; verified coverage is **113/368**. This checkpoint supersedes the older phase-count summary above. Email retry POST routes and the three Badge routes have partial PHP implementations in the workspace, all pending mandatory verification and excluded from coverage. Badge PDF verification is currently blocked by the installed TCPDF dependency missing its `helvetica.json` font data; contract fixture authorization also needs a valid synthetic `attendance.record` role in the approved PHP test database. Continue only against `conference_cms_php_test`; do not use a reference process until its launcher verifies that same database and console email mode. See the latest dated entries in `MIGRATION_PROGRESS.md` and `PARITY_REPORT.md` for evidence and next steps.
Badge scenario 94's initial failed assertions used a slug instead of the UUID required by `:id`; the corrected scenario passes 9/9 Node/PHP comparisons for its read and failure cases. Keep all three Badge endpoints pending because successful PDF and database-effect verification have not passed. The package font generator is blocked on a stalled remote source download; see the latest progress checkpoint.
### Email retry verification checkpoint - 2026-11-28

Email module verification is complete: all four endpoints are now covered, including both retry writes. The retry verifier passed contract, authorization, conference scoping, audit/database effects, failed-only conflict, and multi-process concurrency checks using the restricted PHP test DB and console mail mode. Fully verified endpoint coverage is now 115/368. Create a scoped local checkpoint for the two Email retry route/service changes, the guarded verifier, and migration documentation; do not stage partial Badges or unrelated changes.
Latest verified checkpoint commit: `730b5ff` (`Verify PHP email retry routes`); branch `php-backend`, 115/368 fully verified endpoints. Badge source and scenario 94 remain uncommitted/pending the successful PDF and print-effect gates.
### Reports verification checkpoint - 2026-11-28

Reports is complete for its two canonical routes and all six report kinds. CSV and XLSX semantic differential checks passed, including authorization/isolation and formula-safe output. Fully verified endpoint coverage is now 117/368. The XLSX parser in the migration contract harness summarizes sheet structure and values rather than comparing ZIP bytes. See the dated progress/parity entries for precise coverage and permission-matrix limits. Next continue the remaining canonical inventory; do not stage pending Badge PDF code with a verified module.
Reports checkpoint committed locally as `60525d1` (`Verify PHP report exports`). Current branch `php-backend`; latest verified source commit `60525d1`; fully verified endpoints **117/368**. The checkpoint includes only Reports implementation, migration-specific XLSX contract support/scenario, the idempotent synthetic formula fixture seeder, and migration documentation. No push was made. Partial Badges remain uncommitted and excluded.
## Current verified status - 2026-11-28

118/368 API endpoints are fully verified (32.07%); latest verified source checkpoint before this documentation update is `4ba23c8`. Dated entries below retain module evidence. Suggestions has partial implementation but remains uncredited and uncommitted. Email Webhooks (`POST /api/webhooks/brevo`) is verified through scenario 97 and synthetic DB checks. The historical audience backfill remains unresolved. Continue with independent unimplemented modules and preserve all pending work.

## Email Webhooks verification

The one canonical Email Webhooks endpoint is implemented and verified. Scenario 97 passed 7/7 contract requests; guarded DB checks verified delivered/bounced transitions and idempotency. A synthetic secret was used only in loopback contract workers, and no Brevo provider was contacted. See the latest progress/parity entry for details.
Local verification checkpoint: `357c736` (`Verify PHP Brevo webhook endpoint`). Branch `php-backend`; verified coverage **118/368**; no push.
## Publication verification checkpoint - 2026-11-28

Publication is fully implemented and verified for all seven canonical routes. Scenario 98 passed 27/27 differential requests; guarded database effects passed for settings, individual and bulk paper states, eligibility exclusions and audit attribution. Concurrent publish-all calls matched Node/PHP and produced one effective publisher plus one no-op. PHPUnit 25/62, Composer validation, targeted PHP lint and harness syntax checks pass. Coverage is 125/368 (33.97%). No original Node/React/Playwright edits or schema changes. Source is ready for a scoped local commit; continue with remaining independent modules after checkpointing.
Publication source checkpoint committed locally as `d2c788f` (`Verify PHP publication workflows`). Branch `php-backend`; fully verified coverage **125/368**; no push. The checkpoint contains only the verified Publication module, its guarded synthetic fixtures/effect and concurrency verifiers, contract scenario 98, and migration documentation.
## Archive implementation checkpoint - 2026-11-28

Dependency-aware order: Publication is verified and supplies the paper publication state used by Archive. Archive PHP routes/services are implemented after Publication and use the existing conference-session, presentation, submission-file, report, private-storage, audit and conference-ended infrastructure. Scenario 99 passed 30/30 response comparisons plus guarded DB/file effect verification for the exercised paths. The ten Archive endpoints remain pending and uncredited because successful report-PDF removal was not exercised under the no-destructive-operations safeguard. Verified endpoint coverage stays **125/368**. Continue with independent modules; do not stage or commit the partial Archive module as verified work.

### BulkEmail continuation — 2026-11-29

All nine BulkEmail handlers are implemented in PHP but the module remains pending full verification. The isolated differential scenario now passes **23/23** requests against Node and PHP, including list/detail, both previews, draft create/update, permission/authentication behavior, safe test-message queueing, and quota/no-recipient send failures. The guarded DB verifier passed for `conference_cms_php_test`: sanitized draft state, four draft audit events, exactly one queued test email per backend to `.invalid`, and no recipient rows or draft state changes after rejected sends. PHPUnit passed 25 tests / 62 assertions, Composer validation passed, PHP lint and scenario syntax checks passed.

The contract harness originally interpreted `{{first_name}}` email-template placeholders as its own scenario-variable syntax, silently truncating those test inputs. A migration-test-only escaped-token syntax now preserves and exercises the original Node template rendering behavior; this was a harness correction, not an application behavior change. A fresh run with the escaped tokens passed 23/23. Current daily email-log usage is 504, above the original 300-message cap; both implementations correctly reject sending and no quota was altered. Successful send effects and successful draft deletion remain unverified; no endpoints are credited and no commit was created. Synthetic fixture rows and queued `.invalid` test messages are retained. Historical audience backfill remains independently unresolved.

Next: use an approved, non-destructive way to verify send success without changing quota semantics (or keep send pending); do not delete fixtures or alter quota rows. Continue other independent modules. Source checkpoint remains `dd4e31f`; fully verified coverage remains 125/368. Preserve all unrelated staged, modified and untracked workspace files.

### Synthetic deletion and quota continuation — 2026-11-29

BulkEmail deletion now has positive API/database evidence. Scenario 99 passed **30/30** against Node/PHP in the isolated test configuration, including author denial, cross-conference session denial (403), a fixture-owned draft GET/delete success (200), repeat delete and subsequent read (404). The guarded verifier confirmed the unique draft row is absent and exactly one `bulk_email.draft_delete` audit records its original subject. No unrelated rows were removed. The earlier 23/23 run and test-email/draft evidence remain valid. Successful sending is still unverified; no BulkEmail endpoint credit or commit.

Quota scope was confirmed from both original `server/src/modules/bulkEmail/service.ts` and PHP: global across all conferences, counting queued/sending/sent `email_logs` with `queued_at >= UTC_DATE()`; it is a UTC-day window. A guarded read-only breakdown found 508 counted logs, mostly synthetic `.example.test`, `.example.com`, and `.invalid` fixture recipients across unrelated previously verified flows. I did not alter or delete these records. A fresh conference cannot isolate quota. The dedicated fixture seeder now creates an independent conference with 350 uniquely identified `.invalid` author recipients; the contract checks its over-limit failure before any queued message side effects and then attempts a one-recipient send on the primary synthetic conference. The send currently remains blocked because the active UTC quota window is over limit; rerun after natural UTC rollover. No quota enforcement, timestamps, or global state were changed.

The Suggestions scenario now also exercises authorized deletion of its own newly created synthetic row: author deletion denial, admin deletion success, repeat delete and read-after-delete 404. Scenario 96 passed **21/21** and the guarded effect check confirmed the row removal and ordered immutable read/update/delete audit evidence. The unchanged Suggestions browser gate remains pending (the prior mobile viewport assertion failed); endpoint coverage remains **125/368**. Existing Node, React and original Playwright files remain unchanged. Latest verified commit remains `dd4e31f`; no commit is created for these pending modules. Next: after UTC rollover, run the full BulkEmail scenario/effect verifier with a fresh marker, then continue remaining independent modules and preserve the Suggestions browser failure as pending.

### Suggestions module fully verified - 2026-11-29

All six canonical Suggestions endpoints are now fully verified, increasing coverage from 125 to **131/368 (35.60%)**. Scenario 96 passed **21/21** Node/PHP requests for public create/honeypot/validation, admin list/detail/CSV/update/delete, anonymous and author denial, missing records, authorized synthetic deletion, repeated deletion and read-after-delete. The guarded DB verifier passed: sanitization/read/update/delete audit data and admin actor attribution match; deleted rows are absent; honeypot rows do not persist. It also confirmed a single queued `new_suggestion` digest covering the two independent synthetic Node/PHP submissions in the shared DB. Delivery remained local console/mock only.

The unchanged original Suggestions Playwright spec passed **2/2** against the PHP API through the existing frontend proxy, including the 390px viewport check (the earlier viewport failure did not recur). PHPUnit passed 25 tests / 62 assertions; Composer validation and targeted PHP lint passed. No Node source, React source, original test, schema or operational data was changed. This supersedes the earlier pending-browser note. The verified source checkpoint is ready for a narrowly scoped local commit; no push.

Archive remains implemented but pending its synthetic PDF removal gate. An attempt to add the positive DELETE contract case was rejected by automatic approval review as destructive/outside the interpreted authorization scope. No alternative deletion was attempted; retain Archive unverified and continue only through approved paths. BulkEmail still has successful send pending the natural global UTC quota rollover; its over-quota transaction failure passed, but the current daily usage prevents a below-cap send. Historical audience backfill remains unresolved.

### Continuation checkpoint - 2026-11-29

Latest verified local commit is 685129c (Verify PHP suggestions workflows), with 131/368 fully verified endpoints. Suggestions is committed; earlier pending-commit wording is superseded. BulkEmail success remains pending the natural UTC quota reset. The original global quota is queued/sending/sent email_logs since UTC_DATE(); a fresh synthetic 350-recipient conference verified rejection without send side effects. The natural-reset watcher is active. Review signup-picker browser verification, PHP qpdf-dependent submission uploads and Archive synthetic PDF deletion remain unverified blockers; details are in MIGRATION_PROGRESS.md and PARITY_REPORT.md. No blockers justify modifying original source/tests, database schema or operational data.

### Activity Log continuation - 2026-11-29

ActivityLog's one GET handler remains pending full verification. The corrected synthetic scenario matched 11/13 requests; the remaining comparisons concern generated auto-increment audit IDs and the harness's unsupported dynamic variable substitution in expected JSON. An attempted weakening of the actor attribution assertion was rejected by automatic review and was not retried. Keep the scenario uncommitted and do not count the endpoint until a comparison preserves actor verification.

### BulkEmail verification checkpoint - 2026-11-29

BulkEmail is fully verified at all nine routes. Scenario 99 passed 40/40 after natural UTC quota reset. Original global quota behavior remains unchanged: 350 eligible synthetic recipients exceeded the 300-message daily cap with zero send side effects; a one-recipient synthetic send below the cap succeeded. Recipient selection, sent-draft immutability, concurrent send winner/conflict behavior, API draft deletion and audit evidence matched Node/PHP. The guarded effect verifier passed; unchanged original Playwright test passed 1/1 in console mode. PHPUnit 25 tests / 62 assertions, Composer validation, PHP lint and relevant JS syntax checks passed. Verified endpoint coverage is now 140/368. See MIGRATION_PROGRESS.md for the precise effects and the ActivityLog test-harness blocker.

Latest verified source checkpoint: de73581 (Verify PHP bulk email workflows), branch php-backend, 140/368 fully verified endpoints. BulkEmail is committed. Next continue with unblocked independent modules; ActivityLog, Archive, Reviews, Schedule/Agenda/Timer and Submission file/PDF work remain pending their documented gates. Historical audience backfill remains unresolved pending canonical SQL.

### SessionTimer endpoint checkpoint - 2026-11-29

Four SessionTimer endpoints are fully verified: timer data, timer defaults read/update, and session timing update. Evidence: scenario 90 82/82; all 23 guarded scheduleResources database groups matched; scenario 103 authorization differential 17/17; unchanged SessionTimer browser tests 2/2; PHPUnit 25/62; Composer and lint passed. A confirmed PHP wrong-conference error-body mismatch was corrected in `ScheduleService::assertCanManageAttendance` to match the original Node permission-check order while continuing to reject unauthorized requests. This shared Schedule source remains uncommitted because the broader Schedule/Programme browser and PDF gates are incomplete.

Coverage is 144/368. Agenda browser tests passed 2/2. The unchanged Programme browser test remains pending: current date placed the session on Nov 29 while the conference UI selected Nov 28, consistent with the E2E seed using database CURDATE and the browser using Kathmandu local time. Do not count Schedule/Programme routes from this run. Keep Unicode/multipage PDF fidelity pending.

## Dependency-order update — 2026-11-29

Badge attendance browser workflows depend on registration being open, category options being available, and the author receiving a confirmed registration/ticket. Implemented the original public registration-options and authenticated registration routes as narrow prerequisites before Badge completion. These prerequisites are contract- and database-effect verified on isolated synthetic conference pairs. The shared original E2E fixture currently has a closed registration deadline, so no dates were changed and the Badge browser gate remains pending. Badge PDF generation is independently blocked by missing generated TCPDF font assets; no font-generation/download command was run.

## Continuation checkpoint — 2026-11-29

Latest verified source commit: `dccfa31` on `php-backend`; current verified coverage: **145/368**. Platform `GET /api/admin/analytics` is now implemented and fully verified (contract 8/8, unchanged browser test 1/1); Analytics PDF/XLSX exports and the remaining five routes are still pending. Reviews gained additional successful differential evidence (scenarios 80 30/30 and 81 38/38 with guarded DB comparisons 5/5 and 6/6), but its unchanged browser gate remains pending and no endpoint credit was added. ActivityLog contract remains blocked; the automatic reviewer rejected a proposed test edit because it removed actor-attribution assertions, and no workaround was attempted.

Continue from the current worktree without resetting: Feedback and Registration/Badges are partial and uncommitted; TCPDF Helvetica generation and qpdf/Poppler paths need already-approved available assets or separate approval; Archive positive delete gate remains blocked; historical audience backfill remains unresolved. Do not stage unrelated workspace changes or claim module completion from API-only evidence.
## Analytics XLSX endpoints verified — 2026-11-29

Added PHP Excel exports for conference and platform analytics. The migration contract parser now optionally inspects every workbook sheet for migration scenarios while retaining existing first-sheet summaries; existing Reports regression scenario 95 passed **20/20** after this tooling change. Expanded scenario 106 passed **18/18** Node/PHP comparisons, including all 9 conference and 4 platform worksheet names, dimensions, widths, header styles and cell values, matching response headers, anonymous and unauthorized denial, cross-conference denial, and invalid date rejection. The endpoint reads are side-effect-free. Changed PHP files lint cleanly, Composer validation passed, and PHPUnit passed **25 tests / 62 assertions**.

This adds two fully verified endpoints and raises verified coverage to **147/368 (39.95%)**. The unchanged platform analytics browser flow had already passed 1/1 in this checkpoint. Both Analytics PDF endpoints remain pending because PHP TCPDF cannot load the package's generated Helvetica core font data; the conference Analytics browser test cannot complete its export sequence while that PDF route is blocked. Analytics is still a partial module; no 100% completion claim. The XLSX source and parser/test updates are committed separately from unrelated workspace changes; documentation updates remain in the worktree.

Latest continuation: retain Feedback, Registration/Badges, Reviews, ActivityLog, Archive and PDF-dependent work at their documented statuses. Do not attempt another ActivityLog test edit after the explicit automatic-review rejection. Keep the historical audience backfill unresolved.
## Latest recovery checkpoint — 2026-11-29

Branch `php-backend`; latest verified source commit `2c9838d`; fully verified coverage **148/368 (40.22%)**. Analytics JSON (conference and platform) and both XLSX exports are verified. The PHP migration browser test `backend-php/tests/browser/analytics-json.spec.ts` passed 1/1; the unchanged platform analytics test passed 1/1. Reports scenario 95 regression passed 20/20; Analytics scenario 106 passed 18/18 with all worksheet rows, widths, bold header, and sheet order compared. PHPUnit 25/62, Composer validation and targeted PHP lint pass.

Remaining Analytics routes: conference and platform PDF exports (not implemented/verified; generated TCPDF Helvetica asset is missing). Other active blockers are unchanged: Feedback generic browser-console 404s, registration fixture window, Badge PDF fonts, Reviews signup UI/browser, ActivityLog attribution-comparison gate (automatic review rejected the test weakening attempt), Archive approved-delete gate, submission qpdf, and missing canonical historical audience backfill. Resume with an independent safe module; do not repeat completed API contract runs unnecessarily.

### Dependency-order adjustment - Audience feedback read

The unchanged convenor Feedback page requests GET /api/conferences/:id/audience-feedback before the survey tab is usable. The route had no PHP implementation, so the read endpoint was migrated ahead of the broader audience module. It is independently verified (Node/PHP scenario 107 11/11; migration browser slice 1/1; no database writes). Keep the remainder of Feedback pending until its original browser gate can run against an appropriate synthetic state; do not alter response-locked survey questions or delete prior fixture data to force the test.


### Audience dependency checkpoint - 2026-11-29

Dependency-aware read routes now include organiser feedback summary/export and settings plus audience speaker and programme reads. Each route has isolated contract/security coverage and a focused PHP-proxy browser check. Preserve them as independently verified routes; continue with accepted abstracts and remaining Audience functionality. The historical audience registration backfill SQL is still unavailable and remains separate from these route checks.


### Accepted abstracts implementation order - 2026-11-29

Accepted abstracts reads reuse the existing submission/track/author tables and are independently verified ahead of broader audience materials and audience report endpoints. Visibility switches are enforced: audience abstracts require the enabled setting and permission; public abstracts additionally require a non-draft published conference and public setting. Continue with remaining Audience read and feedback/moderation routes; never infer the missing historical audience registration backfill from this read functionality.

## Continuation checkpoint - 2026-11-29

Recovered current state from branch `php-backend`: latest fully verified source checkpoint is `6dcb814`; the inventory records 160/368 endpoints fully verified. Although the user-provided baseline cited 125/368 and a BulkEmail quota blocker, repository evidence is newer: commit `de73581` already verified all nine BulkEmail routes after the original global UTC-day quota rolled over naturally. Its report records successful one-recipient send, 350-recipient over-quota rejection without side effects, synthetic draft API deletion and audit effects, Node/PHP contract 40/40, unchanged browser test 1/1, and local console delivery. No quota or timestamps were altered. Do not repeat or reset that work.

Audience Q&A is still partial. `GET /api/conferences/:id/audience/sessions/:sessionId/questions` and moderator-list `GET /api/conferences/:id/sessions/:sessionId/questions/moderate` have PHP implementations. Migration contract scenario 115 passed 12/12 against the current Node service and PHP worker (authorization, no-store success behavior, missing-session errors and response shapes). PHP lint, PHPUnit (25 tests / 62 assertions) and Composer validation passed. Fixture data did not contain representative question rows, so anonymous author serialization, hidden/deleted filtering, voted flags, ordering, and populated moderator data remain pending; the original full Audience browser journey also remains pending. These routes receive no endpoint credit. Audience Q&A ask/vote/moderation mutations are not implemented here. Current fully verified total remains 160/368.

Current uncommitted Q&A files are `backend-php/app/Http/Kernel.php`, `backend-php/app/Modules/Audience/AudienceRoutes.php`, `backend-php/app/Modules/Audience/AudienceQuestions.php`, and `backend-php/tests/contract/scenarios/115-audience-questions-read.mjs`; preserve them and unrelated existing dirty workspace files. Next: create fresh uniquely identifiable Q&A fixtures only in `conference_cms_php_test`, then verify populated read results and moderator authorization/effects; implement remaining Q&A ask, vote and moderation routes in original dependency order with transaction, session scope, rate limit, validation and audit parity. Keep all affected endpoints pending until their contract, security, database and required browser gates pass. Historical audience backfill remains unresolved.
## Audience question submission implementation - 2026-11-29

Added a PHP `POST /api/conferences/:id/audience/sessions/:sessionId/questions` path following original ordering: permission guard, conference-ended guard, per-user Q&A rate limit, sanitizing/validating request schema, confirmed-registration and session-window checks, presentation/session validation, user-row lock, per-session question cap, conference-wide 15-second gap, then insert inside an actor-scoped transaction. Contract scenario 115 now passes 17/17 including unauthenticated and non-permitted denial behavior. The current fixture lacks a registered account with `audience.ask_question` on an open synthetic session, so the new handler's success, validation, registration, session-window, limits, transaction and concurrency paths remain unverified. The endpoint and overall Q&A module receive no coverage credit. `AudienceQuestions::ask` is implemented but pending; vote and moderate/delete mutations remain absent. No commit.
## Audience Q&A vote implementation checkpoint - 2026-11-29

The PHP Q&A service now also contains PUT/DELETE vote operations and route guards matching the original sequence: `audience.ask_question` permission, conference-ended rejection, per-user vote rate limiting, confirmed registration, scoped question/session checks, hidden/deleted/own-question restrictions, Q&A time window, row lock, idempotent vote insert/delete and atomic vote-count update. Scenario 115 passes **20/20** for the covered authorization and read cases; it does not exercise a permitted registered attendee through vote success or database effects. New ask/vote routes and service paths remain **implemented but unverified**, including validation, successful writes, transaction rollback and concurrency. No Q&A endpoint credit is added and no commit is created. PHPUnit remains 25/62, Composer validation and PHP lint pass. Next: create a fresh registered attendee fixture and open session in the approved PHP test DB, verify ask/vote mutations and all moderation changes against Node, then rerun the complete Audience browser journey only when every prerequisite route it invokes is present. Maintain overall verified count at 160/368.
## Dependency-order update - Audience journey - 2026-11-29

The unchanged Audience browser journey requires the following order: registration-category management -> room/session setup -> attendee signup/registration -> agenda and Audience programme -> Q&A submission/moderation -> join-online attendance -> session/conference feedback -> conference materials -> manual check-in -> certificate generation and release. PHP route implementations were added for category management, join-online, Audience feedback, conference materials, and manual check-in to unblock the original flow. They remain pending full contract/effects/security verification, with no endpoint credit.

The current browser gate reaches the certificate-generation request and receives 404 because the PHP certificate module/routes are absent. Inspect the original certificate routes/service, port the eligibility/transaction/release behavior, and rerun the unchanged test. Do not bypass PDF verification. The installed TCPDF font package lacks generated Helvetica core metrics; its documented build script downloads font sources and clears its target directory, so do not run it under current safeguards. Continue independent modules if this blocks certificate work. Fully verified coverage remains 160/368; historical audience backfill remains unresolved.
## Execution-order checkpoint - 2026-11-29

Audience verification has completed its Q&A success, authorization and mutation checks and migration-specific moderator/browser checks. Dependency ordering now reaches category administration, registration/ticket, agenda, Audience programme, Q&A, online attendance, feedback, materials, manual check-in, then certificates. Do not close the unchanged Audience browser gate until certificate issuance and release are implemented and real generated PDF content/storage behavior is verified.

Certificate generation is currently blocked by two evidenced gaps: there is no PHP `CertificateRoutes` implementation (the mount is conditional on that class), and the installed TCPDF dependency cannot render Helvetica without `vendor/tecnickcom/tc-lib-pdf-font/target/fonts/helvetica.json`. Its build script downloads fonts and clears generated font targets; it was not run. Submission-file PDF verification is separately blocked by absent `qpdf` required by the current metadata sanitizer. Continue independent modules and keep these endpoints pending.

Latest additional paired scenario results and discrepancies are appended to `MIGRATION_PROGRESS.md` and `PARITY_REPORT.md`. Keep coverage at 160/368. No commits were created because the newly run modules lack complete applicable effect/browser gates. Historical audience backfill remains unresolved.
## Independent module continuation - 2026-11-29

Follow-up contract evidence is recorded in `MIGRATION_PROGRESS.md` and `PARITY_REPORT.md`: Reviews assignments, Reports exports, Publication, platform Analytics, and Audience read/abstract slices passed their listed paired scenarios; Analytics browser UI passed 1/1. These results do not clear unexercised endpoints or the remaining module-level gates. Email webhook verification is blocked by the unchanged reference service returning 404 when `BREVO_WEBHOOK_SECRET` is unset; use only a synthetic local test secret if both isolated services can be configured without changing tracked or production configuration.

Continue unrelated module work. Keep certificate issuance and PDF output pending until an approved usable renderer/font asset path is available; keep Submission PDF upload pending until an approved metadata-stripping path exists. Do not install system dependencies, download fonts, or weaken metadata/privacy expectations. Current fully verified endpoint count remains 160/368; latest source commit remains `6dcb814`.
Reviews follow-up: scenario 80 assignment path passes 30/30; scenario 81 reviewer portal remains pending (36/38) because the original Node service leaks connection-scoped `@app_reason` from withdraw/delete and its status-history trigger consumes that stale value on a later submission. This root cause is recorded in the production-readiness backlog; do not alter Node within this migration. Preserve PHP connection-state cleanup and resolve how to represent original behavior in isolated differential fixtures without weakening checks. Dashboard 91, reports 95, suggestions 96 rerun and publication 98 passed their listed contract scenarios. Verified coverage remains 160/368.
## Archive verification update - 2026-11-29

Archive is now closed as a verified module: scenario 99 30/30, scenario 117 12/12, and guarded paired report database/file/audit effects passed. A dedicated Node reference process used explicit isolated test DB, console email mode and the synthetic contract storage root, resolving the earlier fixture-only missing-file difference without modifying Node source or tracked configuration. All 10 Archive routes meet applicable gates; current fully verified coverage is **170/368**. Preserve the Archive local commit as a separate checkpoint and continue with the Audience certificate dependency and other independent modules. Historical audience backfill remains unresolved.
Archive is verified and checkpointed in local commit `43431c5`; fully verified coverage is **170/368**. Continue independent modules from the existing inventory and return to the Audience certificate dependency after a safe PDF renderer/font path is available. Preserve remaining dirty work. Historical audience backfill remains unresolved.
## Continuation checkpoint: Announcements evidence - 2026-11-29

The already-counted Announcements module (seven routes plus its scheduled publisher) has supplemental verification: scenario 100 27/27, paired announcement DB effects 4/4, paired scheduled publisher DB effects 4/4, one-row publication and repeat idempotency. This adds no endpoint credit; the inventory remains 170/368 and latest local source commit is `43431c5`. Dedicated test processes were API-only with console email and have been stopped. Continue independent modules. Audience Q&A is implemented and contract/DB/browser-slice verified, but its mandatory unchanged full Audience browser journey remains pending because PHP certificate generation is absent and TCPDF cannot load its generated Helvetica core font asset. Submission PDF metadata stripping remains blocked on unavailable qpdf. Do not bypass these gates or alter original source/tests.
## ActivityLog continuation checkpoint - 2026-11-29

The existing ActivityLog implementation from `dc99151` is now fully verified after fixing a migration contract-runner limitation: expected JSON assertions now resolve saved fixture variables with strict type preservation. Scenario 102 passes **15/15**, retaining actor attribution assertions and normalizing only generated numeric audit-row IDs; the unchanged SessionTimer browser suite passes **2/2** through PHP. Add one verified endpoint; total **171/368**. Local verification commit `c296189`. No Node, React, or original Playwright test changes. Continue with the next safe independent module and preserve the certificate/PDF, qpdf, Reviews status-history, and historical audience-backfill blockers unless new evidence resolves them.
## Feedback dependency and verification-order note — 2026-11-29

Feedback Survey verification depends on authenticated convenor and eligible chair fixtures, session-chair eligibility, existing conference room/session CRUD, local email queue capture, and XLSX generation. These existing dependencies were exercised with paired synthetic conferences and console email mode; no unrelated dependencies were added. Scenario 104 and the fresh-fixture migration-specific browser journey clear this module's API, data-effect and browser evidence gates. The original unchanged E2E feedback spec remains an overall regression concern because it is bound to the already-used `e2e-conf` fixture; do not delete/reset that fixture. Historical audience backfill remains an independent unresolved requirement.

## Current continuation checkpoint — 2026-11-29

Latest local commit: `bd1fec4` (`Verify PHP feedback survey workflows`), branch `php-backend`, **180/368 fully verified endpoints**. Feedback is verified; Q&A API/mutation/database evidence passes but its coverage remains pending the unchanged full Audience browser gate because PHP certificate generation is absent and the TCPDF Helvetica metadata is unavailable. Do not reset the shared `e2e-conf` fixture to rerun the original Feedback browser test. Continue on independent modules; historical audience backfill remains unresolved.

## Registration fee continuation — 2026-11-29

Four fee CRUD endpoints are verified and committed at `3abd8d1`; total verified coverage is **184/368**. The next adjacent Registration batch is category list/create/update and manual check-in, which are already partially implemented in the worktree but need paired API, effects, authorization and applicable browser verification. Payment, receipt, registration administration, attendance and certificate routes remain to reconcile from the canonical Node inventory. Keep Audience Q&A pending its full browser journey until the PHP certificate prerequisite is safely available.

## Checkpoint update — registration categories and manual check-in

At `a15c3ec`, category list/create/update and manual check-in are verified (scenario 119, guarded DB effects, authorization, lint, Composer and PHPUnit). Total: 188/368. The next work is to reconcile/verify remaining Registration routes (QR check-in, lookup, checkout/recent attendance, payment/receipt, cancellations and badges as inventory identifies) and proceed independently through schedule, submissions, reviews, audience, reports and administration. Do not claim the Audience module's full browser gate until certificate generation works; historical backfill remains separately blocked.
## Checkpoint update — manual registration payments

At commit `421313a`, payment list/record/void/waive routes are contract and DB-effect verified, adding four fully verified routes (192/368). Evidence is scenario 120 (27/27), guarded paired fixture verification, authorization/error cases, queued local email, notification and audit effects, PHPUnit 25/62, lint and Composer validation. Next: continue the canonical route inventory, prioritizing independent registration administration, attendance, badge PDF dependencies, and the existing Schedule/Reviews/Submissions work. Do not stage unrelated dirty changes. A dedicated concurrent-payment stress case, full unchanged Playwright suite, certificate/TCPDF font and qpdf blockers remain pending; keep historical audience backfill separate and unresolved.
## Checkpoint update — attendance desk routes

At `7569e2a`, registration search, code/QR lookup, QR check-in, checkout, attendance dashboard and recent check-ins are implemented and fully verified (scenario 121 34/34, guarded paired DB effects, migration browser 1/1, PHPUnit 25/62, lint and Composer). Coverage is **198/368**. Continue with remaining canonical Registration operations and other safe unblocked modules. The full original Playwright suite, PDF/font/qpdf dependent routes, unresolved Reviews history discrepancy, and historical audience backfill remain outstanding; do not stage unrelated workspace changes or count partial modules.
### Registration lifecycle completion — 2026-11-29
The dependency-aware registration batch now includes self-cancellation, organiser confirmation/cancellation, and the signed ticket QR image endpoint. Scenario 122 and its guarded database verifier passed. Overall verification is 202/368; see MIGRATION_PROGRESS.md and PARITY_REPORT.md for evidence. Continue with independent registration receipt and certificate dependencies; do not count any pending endpoints.

### Registration payment settings implementation
Four payment-settings/public payment-info routes are now verified; scenario 123 passed 13/13 with guarded paired test-database effects. The remaining receipt and payment QR routes are pending and must not be included in endpoint counts. Overall verified coverage is 206/368. Continue receipt upload/rejection/bulk-confirm and other independent modules.

### Payment QR upload/removal verification
Scenarios and guarded DB/file effects now verify payment QR upload, access, removal and repeat removal. Together with settings/public info, six endpoints in this receipt-settings slice are fully verified. Overall: 208/368. Other receipt workflow endpoints remain pending.

### Private registration receipt upload/retrieval
The three receipt upload and private retrieval routes passed paired contract and guarded DB verification (scenario 124, 12/12); binary response bytes matched. Coverage is 211/368. Rejection and bulk-confirm receipt routes remain pending.

### Registration bulk confirmation
Bulk confirmation is verified by scenario 125 (10/10) and paired guarded effects. Adds one endpoint; total is 212/368. Receipt rejection remains pending. Commit 1d74d2f has a documented contract-runner scope exception: pre-existing diffs were included and safe restoration was auto-review rejected; preserve the current runner file.

### Registration receipts complete
All receipt and payment-settings routes are now implemented and fully verified, including upload/removal, private receipt ownership, organiser rejection, attendee reupload, bulk confirmation, and signed ticket QR. Scenario 126 passed 17/17 and guarded effects matched; the existing GET /my-registration boolean serialization mismatch was corrected without double-counting the already verified endpoint. Overall 213/368.

## Current continuation checkpoint — 2026-11-29
Branch php-backend; source commit 635cdc1; 213/368 endpoints fully verified. Registration receipt and payment-settings routes are complete. Continue independent pending modules without redoing completed work. Keep Audience certificate/PDF, Schedule PDF/browser, Submission qpdf, Reviews history mismatch, contract-runner commit scope exception, and historical audience backfill explicitly pending.

### Dependency-order checkpoint - PostConference send - 2026-11-29

PostConference POST send was implemented after the BulkEmail dependency was verified. It reuses the original `saveDraftSchema`, `communication.bulk_email` conference permission, `emailTriggerRateLimit`, BulkEmail draft creation/send/delete, conference-ended helper, transaction wrapper and audit helper. Contract scenarios 127/128 and guarded effects verification passed; the send route is fully verified and raises coverage to 214/368. Synthetic fixture helper scripts require the restricted `conference_cms_php_test` identity and only update newly created marker-owned conference dates. Continue with an independent unverified module; preserve existing dirty work and keep historical audience backfill unresolved.
Checkpoint supersession: the verified PostConference send work described above is committed locally as `3270540` (`Verify post-conference email workflow`). Branch `php-backend`; current verified endpoint coverage **214/368**. Root reports retain pre-existing unrelated uncommitted work; no broad staging or push was performed. Next continue from `3270540`, preserving the pending Audience, Schedule/PDF, Submission/qpdf, Reviews and other separately recorded blockers. Historical audience backfill remains unresolved.
### Certificate template management slice - 2026-11-29

Implemented only the three independent JSON/template routes: GET list, POST create, and PATCH update. Scenario 129 passed 14/14 Node/PHP comparisons for defaults/coercion, validation, authentication, conference session isolation, active-template uniqueness, updates, not-found behavior, and response serialization. Guarded DB verification matched both synthetic fixture pairs' template rows and actor-attributed create/update audit sequence. PHPUnit **25/62**, Composer validation, changed-file PHP lint, and whitespace checks passed. The first dedicated PHP run exposed that `Routes` unconditionally invokes `CertificateRoutes::publicRouter()`; adding an inert public mount preserved the prior not-implemented 404 behavior for public certificate routes while allowing the implemented routes to load. No PDF route or certificate issuance/release behavior is claimed. This adds three fully verified endpoints: **217/368 (59.0%)**. No original template-specific browser test exists; the unchanged Audience/browser certificate journey remains blocked pending the full certificate module and valid PDF renderer assets. Implementation remains pending a narrow commit. Continue from `3270540`; preserve all unrelated work and historical audience backfill blocker.
### Certificate eligibility preview slice - 2026-11-29

Added `GET /api/conferences/:id/certificates/preview` for the five automatic certificate types. Scenario 130 passed **8/8** Node/PHP comparisons, covering unauthenticated denial, missing/invalid type, staff eligibility and already-issued counts, empty presentation eligibility, and cross-conference denial. The fixture uses only two synthetic staff memberships and one synthetic issued certificate per independent test conference; the endpoint is read-only. Together with the template routes, four certificate JSON endpoints are now fully verified. The remaining certificate template binary routes, generation/issuance, release, list/revoke, recipient downloads, public verification and PDFs remain unimplemented or pending. Coverage: **218/368 (59.24%)**. PHPUnit **25/62**, Composer, PHP lint, and `git diff --check` passed. Source changes await a narrow local commit. No PDF/browser parity is claimed.
### Certificate template assets verified - 2026-11-29

The four certificate background/signature routes are fully verified: upload and removal for template backgrounds and signatory signatures. Scenario 131 passed **22/22** paired Node/PHP comparisons, including invalid image/index, missing template, unauthenticated upload, cross-conference denial, file content type/dimensions for both backends, repeat removal, and 404 after the public asset was removed. The guarded effect check matched cleared database paths and signature slots plus the exact actor-attributed audit sequence. PHP storage and image processing use existing abstractions; no schema change. Together with template CRUD and eligibility preview, **8 certificate endpoints** are now fully verified and total coverage is **222/368 (60.33%)**. The remaining 12 certificate endpoints and full Audience certificate browser journey remain pending because generation/release/download require the unavailable TCPDF core-font asset and unimplemented issuance behavior. PHPUnit **25/62**, Composer validation, PHP lint, scenario syntax, and whitespace checks pass. The certificate asset code and migration-only image-comparison harness change await a narrow local commit; continue from `01fb222` and preserve all other workspace changes.

### Recovery checkpoint — 2026-11-29

Latest local source commit: 806072 (Verify certificate template asset workflows), branch php-backend. Fully verified endpoint coverage is **222/368 (60.33%)**: PostConference send (+1) and Certificate template CRUD, eligibility preview, background/signature upload/removal (+8) are verified and locally committed. Certificate eligibility, issuance, release, personal/admin listing, revoke, public verify and PDF routes remain incomplete or pending; TCPDF font assets remain an evidence-based blocker for PDF parity. Scenario 131 passed 22/22 and guarded file/DB checks; PHPUnit 25 tests / 62 assertions, Composer validation, PHP lint, Node syntax, and staged diff checks passed. Other dirty workspace files were preserved and excluded. Continue with non-PDF certificate list/revoke/verification routes where synthetic fixtures support exact parity; keep historical audience backfill unresolved.


### Certificate listing, recipient visibility and revoke verification — 2026-11-29

Checkpoint supersedes the prior certificate asset recovery note: latest local source commit 18c4e87 (Verify certificate listing and revocation), branch php-backend, **226/368 fully verified endpoints (61.41%)**. Four additional certificate endpoints are verified: management list, revoke, recipient list, and public token verification. Paired scenario 132 passed **20/20** on isolated marker-owned certificate rows. It verifies unauthenticated and permission failures, conference isolation, unreleased recipient visibility, exact public valid/revoked/null results, invalid reason, missing row, successful revoke, repeat revoke rejection, and normalized response fields. Guarded DB verification found the expected final state and exactly one convenor-attributed reason audit per paired synthetic record. PHPUnit **25/62**, Composer validation, changed-file PHP lint, scenario syntax, and whitespace checks passed. Historical audience backfill, certificate issue/release/PDF flows, and the TCPDF font metadata dependency remain unresolved. Continue with independent endpoints; don’t stage unrelated work.


### Certificate release workflow verified — 2026-11-29

Latest local source commit 67526a5 (Verify certificate release notifications), branch php-backend; fully verified coverage **227/368 (61.68%)**. POST /api/conferences/:id/certificates/release-now now matches the original release gate: it opens the certificate deadline using database time, queues at most one local certificate_available message and in-app notification per issued recipient, and records each release attempt in an actor-attributed audit row. Paired scenario 133 passed **11/11**, covering auth, conference permission/session scope, initial hidden recipient state, first release count 1, idempotent repeat count 0, released recipient visibility, and public verification downloadability. Guarded paired DB checks confirmed deadline, exactly one queued message and notification per certificate, and ordered audit counts/actors. PHPUnit **25/62**, Composer validation, changed-file PHP lint, scenario syntax, and whitespace checks passed. No real mail was sent. Certificate generation, revoke/list are now verified, but PDF routes and the unchanged Audience certificate journey still depend on the unavailable TCPDF font asset and issuance parity. Historical audience backfill remains separate and unresolved; continue independently.


### Email webhook verification gate cleared — 2026-11-29

The existing Brevo webhook implementation (source commit 357c736) is now fully verified after configuring only synthetic secrets in temporary local test app processes. The Node app factory (without server.ts timers) and isolated PHP test server were restricted to conference_cms_php_test; scenario 97 passed **7/7** and guarded effects verification matched delivery, terminal bounce, reason, idempotency and ignored-event behavior for four marker-owned .invalid email-log rows. This restores the endpoint to fully verified coverage, now **228/368 (62.0%)**. Console-only mode was used; no provider call or actual mail delivery occurred. The temporary app servers were stopped. An earlier full-server startup attempt started the console worker and processed queued rows in the isolated test database; it was stopped immediately, no mail was delivered externally, and this setup should not be repeated. Use createApp() without server.ts timers for webhook reference tests. Latest source commit remains 67526a5; webhook source was already committed at 357c736, so no implementation commit was needed. Historical audience backfill and all other pending gates remain unresolved.


### Platform admin read endpoints — partial implementation — 2026-11-29

Implemented PHP reads for GET /api/admin/conferences/:id/stats and GET /api/admin/admins. Paired scenario 134 passed **10/10** against the unchanged Node reference, including unauthenticated 401, convenor 403, nonexistent conference 404, and successful admin responses. PHPUnit **25 tests / 62 assertions**, Composer validation, changed-file PHP lint, scenario syntax, and whitespace checks passed. Both are read-only; no DB write effects are expected. They remain **contract verified / full verification pending** because the broader unchanged Admin portal gate and remaining Admin routes have not been ported and verified; therefore fully verified coverage remains **228/368**. New PHP route/scenario files are uncommitted and not staged. Synthetic marker pair znadminread1230 / zpadminread1230 is used; do not reuse. Continue migrating Admin read prerequisites and related safe routes before closing the platform-admin browser gate. Historical audience backfill remains unresolved.

## Recovery order note — 2026-11-29

Keep Audience Q&A implementation pending its unchanged full Audience browser gate. That browser journey depends on PHP certificate issuance/generation and certificate-ready retrieval/PDF delivery; do not bypass the sequence or create synthetic certificates through direct inserts to simulate the API. The current PHP certificate router has no `POST /:id/certificates/generate` route, and the vendored TCPDF font metadata directory is absent, so certificate/PDF parity is a real prerequisite. The full Audience run also encountered an unresolved test-only Vite proxy/origin error before reaching its first login flow; diagnose only with the standard origin guard intact. In parallel, Admin GET users/detail contract work is implemented and pending the Admin browser/module gate (scenario 135 8/8; no full credit). Continue unrelated modules while preserving these pending dependencies.

### Browser origin diagnosis and Admin follow-up - 2026-11-29
The earlier `Cross-origin request blocked` result was caused by the migration-only browser config using `localhost` while Vite was bound to `127.0.0.1`; name resolution selected a different listener whose CORS response was for another origin. `.migration-admin.playwright.config.mjs` now uses `http://127.0.0.1:5276`, and the PHP test server receives the same exact `CLIENT_ORIGIN`. Through that proxy, the configured origin reaches PHP's normal authentication response (401 for a synthetic nonexistent identity), while `Origin: http://attacker.invalid` is rejected with 403. Origin validation remains enabled. The unchanged Audience journey now passes its login/registration/ticket/programme/Q&A/moderation/feedback/materials/check-in steps and stops at the original certificate-generation request with 404: `POST /api/conferences/:id/certificates/generate` is not implemented. Audience remains pending; no endpoint count changes.

The unchanged Admin view-as read-only browser test passed 1/1, and the unchanged Admin responsive-screen tests passed 7/7. PHP Admin user list/detail source is split into `AdminUserRoutes.php` and mounted from `Routes.php`; scenario 135's historical paired comparison is 8/8. A safe DB-only diagnostic confirmed the seeded admin account is active with zero failed attempts and not locked, but a subsequent PHP-only login attempt returned no usable HTTP status; no retry or account mutation was made. Therefore the newly split list/detail routes remain implemented/contract-verified but not fully verified, and total stays **228/368**. The original tests were not modified.

Certificate/PDF generation remains blocked: TCPDF 7.0.24's installed font package lacks its generated Helvetica JSON assets; the package builder downloads external font sources and deletes its target directory. It was not run. No untrusted assets, vendor patches, or machine-wide changes were made. Next: obtain or approve a trusted, canonical TCPDF core-font asset source, then implement and verify generation/release/download before retrying the unchanged Audience journey. Continue independent routes meanwhile. Historical audience backfill remains unresolved.

### Admin user reads verified; TCPDF font build approval boundary - 2026-11-29
The Admin login investigation found no PHP authentication defect. The earlier 500 came from a shell-quoted `curl` body that arrived as malformed JSON (`{email:e2e-admin...}`); a UTF-8 JSON payload file sent the exact same fixture login successfully. The isolated PHP service at `127.0.0.1:4237` used the approved `conference_cms_php_test` database and `cms_php_test` principal, and its process-local `CLIENT_ORIGIN` matched `http://127.0.0.1:5276`. Login returned 200 with the normal `cms_session`; logout returned 200. No password/account changes were made.

The Admin user read slice is now fully verified: scenario 135 passed **9/9** paired Node/PHP comparisons with both processes explicitly confined to `conference_cms_php_test` and test mode, covering anonymous 401, convenor 403, invalid status/page, filtered list/count/pagination, detail and membership serialization, missing-user 404, and safe response fields. A PHP-only assertion additionally confirmed the list omits password/token/secret properties. Existing unchanged Admin browser results remain view-as 1/1 and responsive screens 7/7 (including Users tab); no React or original Playwright test changed. The two read endpoints add 2 to verified coverage: **230/368 (62.50%)**. PHP lint, Composer validation, PHPUnit **25 tests / 62 assertions**, scenario syntax and `git diff --check` passed. A narrow local source commit is recorded separately.

TCPDF inspection: installed `tecnickcom/tcpdf` **7.0.24** depends on `tecnickcom/tc-lib-pdf-font` **4.9.3**. Composer package archives do not ship generated font assets; the upstream README says the JSON assets must exist under `vendor/tecnickcom/tc-lib-pdf-font/target/fonts/`, and the TCPDF facade resolves `K_PATH_FONTS` there. The original certificate renderer uses Helvetica/Helvetica-Bold/Helvetica-Oblique or Times core families depending on the template; preserving those families and their metrics is required. No compatible generated Helvetica JSON/AFM assets were found elsewhere in installed vendor packages. Official upstream generation command: `php vendor/tecnickcom/tc-lib-pdf-font/util/build_fonts.php` (from `backend-php/`). It installs util dependencies, downloads font sources from official upstream GitHub repositories, deletes/recreates `vendor/tecnickcom/tc-lib-pdf-font/target/fonts/`, then converts them. The target directory is currently absent, but the builder is still destructive when rerun and executes package installation/conversion tooling; it was not run. Approval is required before that step. Exact scope: generated assets under that vendor target plus builder utility dependencies under the package's util area; security risk is executing downloaded upstream package/conversion code and replacing generated assets. Expected result: core Helvetica/Times metadata needed by the renderer plus other font families. No vendor source was patched, no alternate font substituted, and no machine-wide setting changed.

Continue certificate routes whose behavior can be independently verified without rendering; keep issuance/download/PDF and the dependent unchanged Audience browser gate pending until approved, trusted font assets are generated and visually/structurally verified. Historical audience backfill remains unresolved.
Checkpoint supersession: local commit `c802ea8` (`Verify PHP admin user reads`) is now the latest source commit on `php-backend`. Verified endpoint count is **230/368**. It contains only the Admin user read mount/class and scenario 135; unrelated dirty work remains uncommitted and unstaged.

### Admin account lifecycle implementation started - pending verification - 2026-11-29
Added a separate PHP router for the original Admin `suspend`, `deactivate`, `reactivate`, and `unlock` endpoints. The port follows Node's row-lock and transaction boundaries, prevents self-locking, protects administrator accounts from non-super-admin suspension, preserves last active admin/super-admin protections, revokes active sessions on suspend/deactivate, resets lockout fields on reactivation/unlock, and records actor-attributed audit rows. Route class and mount pass PHP lint; Composer validation and PHPUnit (25 tests / 62 assertions) pass. No contract, authorization, or guarded database effect scenario has run for these mutations, so they are **implemented but unverified**, add no endpoint credit, and remain uncommitted. Next verification must create a fresh uniquely marked synthetic target, exercise the normal APIs, restore its active state, and compare status/session/audit effects under the existing approved DB guards. Preserve this separate from the verified Admin user read commit `c802ea8`.
Follow-up smoke check: with the PHP server's connected DB verified as `conference_cms_php_test`/`cms_php_test`, an unauthenticated POST to the new suspend route returned 401. This confirms route registration and authentication enforcement only; successful authorized state changes, last-admin guards, revocation, and audit effects remain pending and receive no endpoint credit.


## Current execution checkpoint — 2026-11-29

This checkpoint supersedes the dated summary at the top of this historical plan: latest verified source commit is c802ea8 on php-backend, and fully verified API coverage is **230/368**. The approved TCPDF builder generated 71 font assets (0 errors/0 skipped). Certificate issuance scenario 138 passed 11/11 with guarded database/file effects; preview scenario 139 passed 5/5; public PDF regeneration scenario 140 passed 2/2. A duplicate-key error handling defect and MySQL JSON-object renderer type defect were corrected. Certificate success paths and visual/text parity remain pending; no endpoints were added to fully verified coverage. The unchanged Audience browser journey currently fails the same mobile Q&A overflow assertion on both Node and PHP. PHPUnit 25/62, PHP lint and Composer validation pass. Continue from the current dirty worktree; preserve all unrelated changes and do not commit the partial certificate module. Historical audience backfill remains unresolved.
### Follow-up verification checkpoint — 2026-11-29

Latest verified commit remains `c802ea8`; fully verified endpoint coverage remains **230/368**. The previous Admin lifecycle discrepancy was a stale expected session count: a read-only query, guarded to `conference_cms_php_test` / `cms_php_test`, showed the older paired fixture had three revoked sessions after repeated scenario runs, and the exact-state verifier passed for both Node and PHP. A fresh uniquely marked fixture then passed scenario 136 **17/17**, its role request was approved through the normal API, and scenario 137 passed **9/9**. A separate guarded database comparison confirmed both backends ended active with one active session, one revoked session, and matching actor-attributed lifecycle audit counts (suspend 2, deactivate 1, reactivate 3, unlock 1). These mutation endpoints remain implemented but **not fully verified**: self-lock, admin-target/super-admin restrictions, last-active-admin/super-admin guards, and their failure-side database invariants still need paired coverage. No coverage credit or commit was added.

Certificate evidence remains as previously recorded: 138 (11/11), 139 (5/5), 140 (2/2), and guarded issuance/file effects passed. Visual/text parity and best-paper/speaker and release-notification branches remain pending. The unchanged Audience browser test remains blocked by the shared Q&A horizontal-overflow assertion reproduced on Node and PHP; do not change React or original test expectations. The TCPDF builder has already been run under the user's approval; 71 assets were generated. Historical audience backfill remains unresolved.

The PHP Admin read slice is committed in `c802ea8`. Current worktree contains unrelated pre-existing dirty and untracked files; preserve them. No new commit was created. Continue with focused certificate business-path verification and independent modules, then update coverage only after their mandatory gates pass.

### Review portal and certificate award continuation — 2026-11-29

Using the guarded Node/PHP contract servers at `127.0.0.1:4102` and `127.0.0.1:4237`, fresh paired Review Portal fixtures passed **37/38** scenario 81 checks. The only failing success assertion is `remind-all`: both backends return the original over-quota rejection because the global UTC-day email quota is already exhausted. No quota data or timestamps were changed. The read-only DB comparison showed matching Node/PHP bid, assignment, review and reminder rows; audit and queued-email expected totals remain incomplete because that send did not occur. Keep Review Portal pending until a natural quota reset allows the success path and complete effects comparison. An earlier attempt accidentally used the default ports 4100/4200 and is not verification evidence.

Added migration contract scenario 141 for the certificate best-paper and linked-speaker routes. It passed **10/10** Node/PHP comparisons for issuance, idempotent repeats, invalid submission and listing. A fail-closed read-only checker, confined to `conference_cms_php_test` / `cms_php_test`, confirmed each backend stored two issued award certificates, correct source links, actor-attributed issuance audits, no premature email side effects, and private stored files beginning with `%PDF-`. This is partial certificate evidence only; keep the certificate module and Audience browser journey pending visual/text parity, release-notification and remaining download/security cases. The unchanged Audience browser journey still fails the shared Q&A overflow assertion on Node and PHP. Fully verified coverage remains **230/368**; no source commit or endpoint credit was added. Historical audience backfill remains unresolved.

### Certificate release notification checkpoint — 2026-11-29

On fresh paired synthetic fixtures, certificate scenario 142 passed **8/8** with the Node service at `127.0.0.1:4102` and PHP at `127.0.0.1:4237`, both in test mode and with matching `CLIENT_ORIGIN`. Release returned 2, the repeated release returned 0, and issuing a linked speaker certificate after release returned true once and false on retry. A fail-closed database/file check confirmed three issued certificates per backend, three queued `certificate_available` emails, three certificate notifications, actor-attributed release audits with counts 2 and 0, one actor-attributed late issue audit, and a private generated `%PDF-` file. No real email was sent. An earlier mismatched-origin run is excluded from evidence; fresh marker fixtures were used for the passing run.

Certificate verification remains incomplete overall because generated PDF text/visual parity, remaining download and failure/security cases, and other route branches still need verification. Review Portal remains pending at 37/38: the only uncovered path is successful `remind-all`, blocked by the exhausted global UTC-day quota. Fully verified coverage remains **230/368** and no new source commit or endpoint credit was added. Preserve all synthetic records and existing dirty work; historical audience backfill remains unresolved.

### Certificate recipient download continuation — 2026-11-29

Added migration scenario 143 for recipient certificates. With paired released fixtures and matching Node/PHP origin/test configuration, it passed **6/6**: the signed-in recipient sees only their own released certificates, the public verification token reports a valid downloadable certificate, owner-only download succeeds, and the public verification PDF route succeeds. Both PDF responses matched one-page layout. A guarded file/DB check confirmed the normal download regenerated and persisted one private PDF for the selected certificate on each backend. The PHP contract runner now normalizes only a well-formed 32-hex `verification_token` value, while the test uses the actual per-backend value in subsequent verification/download requests; tokens were not printed.

This adds partial certificate verification evidence only. Certificate text/visual parity and remaining authorization, revocation and failure paths remain outstanding, so the module remains pending and coverage remains **230/368**. Review Portal scenario 81 remains pending successful `remind-all` after the global UTC-day email quota resets naturally. No commit was created.

## AUTHORITATIVE RECOVERY CHECKPOINT — 2026-11-29 (supersedes earlier status summaries)

### Repository and Git

- Branch: `php-backend`.
- Latest source commit: `c802ea8` (`Verify PHP admin user reads`). Recent preceding migration checkpoints include `67526a5`, `18c4e87`, `b806072` and `01fb222`.
- Fully verified API endpoints: **230/368 (62.50%)**. This continuation added no endpoint credit. The other 138 endpoints include unimplemented, partial and implemented-but-pending work; implementation coverage has not been reconciled to a reliable aggregate.
- No staged changes and no new commit from this continuation. No push.
- Preserve all existing worktree changes. Tracked dirty files include `AGENTS.md`, these three root reports, `PHP_PRODUCTION_READINESS_BACKLOG.md`, PHP Kernel/route files, Audience and Certificate route/service files, migration contract runner/database comparison/schedule scenario files, and root/server package lockfiles. Untracked work includes PHP Admin, Agenda, Audience, Badges, Certificate, Reviews, Schedule, SessionTimer and Submission modules; PHP Docker files; nested migration docs; migration scripts/scenarios/browser tests and outputs; local storage outputs; `.migration-*` test configuration; `server/.migration-admin-node.mjs`; and `current_schema.sql`. The Admin read routes in `c802ea8` are committed; the certificate scenarios 141-143, their contract-runner normalization, and the remaining PHP migration work are uncommitted. Do not broadly stage, restore, clean, or discard anything. `current_schema.sql` remains untouched and must not be staged.

### Latest implementation and verification evidence

- Admin user list/detail: committed in `c802ea8`; scenario 135 passed 9/9. Coverage 230/368 includes these two endpoints.
- Admin suspend/deactivate/reactivate/unlock: implemented but not fully verified. Fresh paired scenarios 136 and 137 passed 17/17 and 9/9. Guarded DB checks matched active final state, one active and one revoked session, and actor-attributed audit counts (suspend 2, deactivate 1, reactivate 3, unlock 1). Self-lock, admin-target/super-admin protection, last-active-admin/super-admin guards and their failure-side DB invariants remain pending. No endpoint credit or commit.
- Certificate scenarios: 138 passed 11/11, 139 passed 5/5, 140 passed 2/2, 141 passed 10/10, 142 passed 8/8, and 143 passed 6/6. Guarded checks confirmed issuance/source links, audit attribution, release idempotency and notifications, local queued email only, recipient/public verification, owner download, private PDF regeneration and valid PDF headers/layout. Scenario 143 uses the actual per-backend verification token in follow-up requests; contract comparison normalizes only well-formed 32-hex `verification_token` response values. No tokens are recorded here. The certificate module remains pending PDF text/visual parity and remaining applicable failure/security checks; none of these scenarios added endpoint credit.
- Review Portal scenario 81 passed 37/38 on the guarded paired servers. The only pending success assertion is `remind-all`: both applications enforce the global 300-message UTC-day quota and the current test window is exhausted. Contract DB effects matched for existing bid/assignment/review/reminder rows; full audit/email effect verification awaits a successful send. Do not alter quota rules, records or timestamps. Retry only after natural UTC-day rollover using a fresh marker.
- Audience Q&A contract scenarios and migration moderator checks passed as previously recorded. The unchanged full Audience browser journey remains pending: Node and PHP both hit the same mobile Q&A horizontal-overflow assertion before completing the journey. Do not change React or original Playwright tests or bypass this gate. The canonical historical audience backfill remains independently unresolved; do not invent rules or SQL.
- Previous checks: PHPUnit **25 tests / 62 assertions**, Composer validation, changed-file PHP lint, JS syntax checks and `git diff --check` passed. This continuation reran `git diff --check` and syntax checks for the new contract support/scenarios. Do not describe the complete original Playwright suite or full PDF visual parity as passed.

### Safety and environment

Use only `conference_cms_php_test` with restricted principal `cms_php_test` for DB work. Preserve fail-closed target/grant checks. Never connect to `conference_cms`, `conference_cms_test`, production or other operational systems; never alter schema or global MySQL state. Preserve original Node backend, React frontend and original Playwright tests. Use test mode, matching local origins, controlled API-only test processes, and console/mock email; never send live email or payments. Do not expose credentials/tokens, discard workspace changes, bypass verification, push or deploy. The official TCPDF font builder was run under the user's approval and generated 71 assets with no errors or skips; do not rerun its directory-replacing builder without reviewing its effects and obtaining any required approval.

### Exact continuation steps

1. Start by rechecking branch, `git status`, staged diff and latest commit. Preserve every existing dirty/untracked file and synthetic fixture; do not repeat completed module work.
2. For Review Portal, after natural UTC quota rollover, provision fresh uniquely marked synthetic conference fixtures through the guarded fixture process, then run `backend-php/tests/contract/scenarios/81-review-portal.mjs` with `NODE_BASE=http://127.0.0.1:4102`, `PHP_BASE=http://127.0.0.1:4237`, test mode and identical allowed origin. Run `backend-php/tests/contract/dbcompare.mjs <nodeRun> <phpRun> reviewPortal`; require the send, audit, reminder and email effects to match before considering credit.
3. Complete the outstanding Admin mutation edge cases using only newly created synthetic targets and normal application APIs; verify failed operations leave status, sessions and audits unchanged. Keep these endpoints pending until those checks pass.
4. Continue certificate text/visual parity and any remaining route error/security cases using existing local tools. Do not install system dependencies or modify vendor source without authorization. Keep certificates pending until all mandatory checks pass.
5. Keep the unchanged Audience browser gate pending while the shared overflow assertion fails on both backends. Continue other independent inventory items; do not alter original tests or frontend to force a pass.
6. Reconcile remaining routes against the canonical 368 inventory, update implementation and full-verification counts separately, and update these reports only with evidence. Commit locally only narrowly scoped work whose mandatory verification gate passed; never push.
7. Keep historical audience backfill separate and unresolved until canonical evidence is supplied. Do not claim migration completion while any mandatory verification remains pending.


## Implementation reconciliation — 2026-11-29

The worktree registers all 368 canonical routes, including Abstract Book, Analytics PDF, and internal tick. Continue verification using the unchanged Node reference and current progress/parity records. Compare print text and layout independently of the page metrics already checked. Exercise database effects and concurrent writes on newly marked fixtures. Scope worker tests so global jobs cannot affect rows belonging to previous scenarios.


## Current continuation gate — 2026-11-29

All 368 signatures reconcile without extras or duplicate mounts in `backend-php/scripts/check-route-inventory.php`. The owner registration QR clears its module gate in `44934df`; full parity is **231/368**. `012c100` records the guarded contract-storage path fix. Follow the latest progress, parity and final reports for the remaining gates and exact commands.
