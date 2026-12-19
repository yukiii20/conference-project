# Project Guidance

## Project overview

This repository contains a conference management platform. The active application is a React/Vite single-page frontend backed by the PHP API in `backend-php/` (a custom HTTP request pipeline on Laravel 12, PHP 8.3 in the image) and MySQL 8. The PHP backend replaced the original TypeScript/Express API after route and contract parity was verified (368/368 canonical routes; `PARITY_REPORT.md`, `MIGRATION_PROGRESS.md`). The Express API in `server/` is kept only as the reference for the Node/PHP contract suite (`backend-php/tests/contract`, `scripts/test-lab/lab.sh contract`). Do not route traffic to it or add features to it.

The operational copy runs in Docker Compose on the owner's Windows computer (`deploy/scalable/compose.yaml` + `deploy/scalable/live.yaml`, project `cms-live`, started by `scripts/scalable.ps1 -Live` and the `*-live.bat` shortcuts; `LIVE_DOCKER.md`). It has an nginx gateway, two PHP-FPM application copies, an e-mail worker, a scheduler, MySQL, Redis, S3-compatible object storage and optional monitoring (Prometheus, Grafana, exporters). The prepared but not deployed public server adds Caddy for HTTPS (`deploy/production/`, `deploy/production/cms.sh`, `PUBLIC_DEPLOYMENT_PLAN.md`). `vercel.json` and `render.yaml` still describe the old Node deployment on the `main` branch. Email goes through Brevo. Check current deployment settings and documentation before changing operational assumptions.

## Technology stack

- Frontend: React 19, TypeScript, Vite, React Router, Zod, Tailwind CSS, Recharts, ZXing QR scanning.
- Active backend: PHP 8.2+ (8.3 in the Docker image), Laravel 12 hosting a custom request pipeline (`App\Http\Kernel`, `Router`, `Routes`), a Zod-compatible validator (`App\Validation\Z`), MySQL through PDO, TCPDF (certificates, badges), chillerlan/php-qrcode, PhpSpreadsheet.
- Backend services: SQL transactions, audit logging, queued email (console/SMTP/Brevo providers), background jobs, local or S3-compatible file storage, Redis for shared rate limits and short-lived live-view caching.
- Runtime: Docker (nginx gateway, PHP-FPM with OPcache, worker, scheduler, MySQL 8.0, Redis 7, versitygw object storage); Prometheus/Grafana optional.
- Other tooling: PHPUnit, Vitest, Playwright, ESLint, k6 load scenarios, the isolated test lab (`scripts/test-lab/`, MySQL on 127.0.0.1:3399).
- Reference only: Node.js/Express/TypeScript under `server/` (contract comparison).

Root and `server/` have separate npm manifests and lockfiles. `backend-php/` has Composer manifests. Install dependencies and run scripts from the appropriate package directory.

## Repository map

- `src/`: React application.
  - `App.tsx`: route composition and lazy-loaded portal areas.
  - `pages/`: public pages and role-specific screens (author, reviewer, convenor, portal, super-admin).
  - `components/`: shared components and UI primitives.
  - `lib/`: API client, auth context, validation, formatting, shared browser utilities.
- `backend-php/`: active API.
  - `app/Http/`: request pipeline (`Kernel.php`, `Router.php`, `Req`/`Res`, `ErrorHandler.php`, `TrustedOrigins.php`). `Routes.php` mounts every module router under its prefix.
  - `app/Http/Middleware/`: authentication and authorization (`Guards`), rate limiting (`RateLimit`, `RateLimitStore`), request validation (`Validate`), conference-ended guard.
  - `app/Modules/<Feature>/`: `<Feature>Routes.php` (routes and validation) and service classes (business logic); some features also have export helpers.
  - `app/Db/`: PDO connection pool and transaction wrapper (`Db::tx`, `Db::txRetry`).
  - `app/Storage/`, `app/Email/`, `app/Jobs/`, `app/Support/` (audit, time zones, CSV, notifications, LiveCache), `app/Validation/`, `app/Auth/`: shared infrastructure.
  - `tests/`: PHPUnit `Unit` and `Feature` suites, Node/PHP `contract` comparison, `cache` (Redis integration), `browser`.
  - `docker/`: nginx, PHP-FPM, PHP and supervisor configuration used by the root `Dockerfile`.
- `server/`: the former Express API, kept for contract comparison (`server/src/modules/<feature>/`, `server/tests/`).
- `deploy/`: Docker Compose stacks (`scalable/` operational copy and test copy, `production/` public server, `vps/` older single-server template) and monitoring configuration (`deploy/scalable/monitoring/`).
- `scripts/`: Windows operations (`scalable.ps1`, `db-hardening.ps1`, backup tasks), the schema-change runner (`db-changes.sh`) and the test lab (`test-lab/`).
- `e2e/`: Playwright browser tests.
- `load/`: k6 load test scenarios and guidance.
- `docs/`: architecture, deployment, roles, operations, and user documentation.
- `database-schema/`: the committed, sanitized database structure (`current_schema.sql`: tables, keys, triggers; no `AUTO_INCREMENT` counters, no data) and non-sensitive reference rows (`reference/*.csv`: roles, permissions, email templates, deadline types). Schema changes go in `database-schema/changes/` as reviewed, additive SQL with a rollback file, listed with checksums in `changes/MANIFEST` and applied one at a time by `scripts/db-changes.sh` (`DATABASE_MIGRATIONS.md`). The application account's rights are defined once in `database-schema/app-privileges.txt`. The local `database/` folder, root `current_schema.sql` and `reference-export/` stay ignored by Git; when present they take precedence for the owner. The application expects MySQL 8+. Do not invent or silently change the database schema.

## Existing features

The current application includes public conference discovery and conference pages; sign-up, sign-in, invitations, password reset and profile management; conference and platform administration; role requests and member management; paper submissions and private file handling; peer review, reviewer assignment and decisions; tracks, speakers, committees, announcements and bulk email; programme scheduling, rooms, sessions and calendar feeds; registration, payment receipts, QR tickets and attendance/check-in (including ticket revocation and reissue, session attendance and audited corrections); certificates and public verification (with reissue history); audience materials, live Q&A with moderation, session polls and a projector view; feedback, notifications, reports, analytics, publication/archive workflows, and activity/audit logs. Feature availability and permissions are enforced server-side; frontend visibility is not an authorization boundary.

## Architecture and data rules

- The browser calls the API through `/api`; public files use `/files`. The frontend API wrapper is in `src/lib/api.ts`.
- Keep HTTP routes and request validation in the relevant `backend-php/app/Modules/<Feature>/` routes file, with business logic in its service classes. Reuse shared middleware and utilities instead of implementing parallel auth, validation, email, audit, or storage behavior.
- MySQL is the source of truth. Use parameterized SQL. Preserve foreign keys, uniqueness, checks, triggers, and existing transaction boundaries. Writes that need coordinated audit entries, notifications, or queued email should use `Db::tx` / `Db::txRetry` (`backend-php/app/Db/Db.php`; retry only callbacks whose effects are all inside the database) with `App\Support\Audit`, `App\Support\Notifications` and `App\Email\EmailQueue`. Redis holds only rate-limit counters and short-lived caches, never records.
- Store timestamps in UTC and use conference time zones for date-sensitive behavior. Reuse `backend-php/app/Support/Timezone.php` and `src/lib/datetime.ts`; do not calculate conference-local dates with ad hoc host-local time or UTC string slicing.
- Keep conference scoping and role/permission checks in the backend. Check ownership after loading records where the target conference is not directly established by the route. Do not trust IDs, role claims, or hidden UI controls supplied by the client.
- Private uploads must remain behind permission-checked routes. Use the storage abstraction (`App\Storage\Storage`) and existing file validation/sniffing patterns; do not expose private storage paths or accept client-provided storage keys.
- Use the existing email queue/providers for application messages and preserve retry/idempotency behavior in workers and jobs.
- Client and server validation schemas are duplicated in some areas. Keep them aligned and update the schema parity tests when changing shared payload behavior.
- The API contract the frontend relies on is the one verified against `server/` by the contract suite. Keep it compatible; record intentional differences in `PARITY_REPORT.md` and the feature reports.

## Coding conventions

- Use TypeScript and the existing ESM import style in the frontend, and `declare(strict_types=1)` PHP with the existing namespaces in `backend-php/`. Follow nearby file naming and module patterns.
- Keep feature code with its feature. Prefer small, focused components and service helpers; extract code when a file becomes difficult to understand rather than performing broad, unrelated restructuring.
- Use the shared API client for frontend API calls so cookie credentials, error handling, caching, and upload behavior remain consistent.
- Use shared UI components, design tokens, formatting, money, status, and date helpers where available.
- Validate external inputs at API boundaries with Zod in the frontend and `App\Validation\Z` (`Validate::body` / `Validate::query`) in the backend, and return the established API error shapes. Treat the server as authoritative even when the client performs early validation.
- Preserve accessible labels, keyboard interaction, responsive behavior, and existing role-specific navigation when changing UI.
- Avoid logging credentials, session tokens, password reset/invitation tokens, private file contents, or personal data. Prefer headers over URL query parameters for secrets.
- Do not commit environment files or credentials. Use `.env.example` templates; never inspect or disclose actual secret values while troubleshooting.
- Keep changes scoped to the requested work. Do not change generated assets, lockfiles, schema setup, or unrelated files without a concrete need.

## Important development and security rules

- Read the relevant feature code, tests, and documentation before changing behavior. Check route registration order in `backend-php/app/Http/Routes.php` and in the module's routes file when adding routes, especially where literal and parameterized paths overlap.
- Authentication uses server-side sessions represented by an `httpOnly`, `SameSite=Lax` cookie. Do not move session secrets into browser storage or expose session tokens to JavaScript.
- State-changing requests have origin and admin-view-as guards (`backend-php/app/Http/Kernel.php`, `TrustedOrigins.php`). Preserve these and do not weaken them to make a test or client request pass.
- Apply appropriate rate limits to authentication, upload, public download, public verification, live-view and machine-triggered endpoints (`App\Http\Middleware\RateLimit`; shared through Redis across application copies).
- Keep admin view-as read-only at the API layer, not just in the frontend.
- Do not make private submission files, receipts, or certificates public. Public images and private documents have different access rules.
- Local storage on an ephemeral disk (for example the old Render service) can lose files during restarts or deploys. Confirm durable storage configuration (the S3-compatible store in Docker) before changing upload behavior or deploying storage changes.
- Background jobs run in the scheduler container (`php artisan schedule:work`), the e-mail worker runs in its own container (`php artisan emails:work`), and jobs can also be invoked by the protected `/api/internal/tick` endpoint (`app/Jobs/TickRoutes.php`). Preserve authorization and idempotency; verify the deployment scheduler configuration when changing job cadence.
- Never run destructive database commands against production or the operational database (the `cms-live` Docker MySQL). Confirm the target environment before database operations; the canonical structure is `database-schema/current_schema.sql`. Apply schema changes only through `scripts/db-changes.sh`, one approved change at a time, after a verified backup. Use the test lab (127.0.0.1:3399) or a separate test copy for everything else. Never touch the unrelated Windows MySQL on port 3306.
- Allowed in Git: the sanitized structure and the non-sensitive reference rows in `database-schema/`, and synthetic test data (`@example.com` accounts, test fixtures). **Never commit**: real user records, personal email addresses or phone numbers of real people, credentials (passwords, keys, tokens, secrets, `.env` files), password hashes, private documents or uploads, operational database dumps or backups, or screenshots of real data. Example files contain placeholders only.
- The PHP backend is authoritative and the Node API is a reference only. Do not reintroduce Node-only behavior. Changing routes or payloads requires the contract comparison and parity records above, and a release to the operational copy requires the owner's approval.

## Useful commands

From the repository root:

- `npm run dev` — frontend development server.
- `npm run build` — frontend TypeScript build and Vite production build.
- `npm run lint` — frontend lint.
- `npm test` — frontend unit tests.

From `backend-php/`:

- `php vendor/bin/phpunit` — backend unit and feature tests (in-memory database, console email; no MySQL needed).
- `composer audit` — dependency advisories.

Test lab and operations (Git Bash / PowerShell, repository root):

- `bash scripts/test-lab/lab.sh up|build|e2e [spec]|contract|down` — isolated MySQL (127.0.0.1:3399), API and browser tests (`scripts/test-lab/README.md`).
- `bash scripts/db-changes.sh … status` — read-only schema-change status (`DATABASE_MIGRATIONS.md`).
- `scripts\scalable.ps1 status` (test copy) / `status-live.bat` (operational copy) — container and health status.

From `server/` (contract reference only):

- `npm run build`, `npm run lint`, `npm test` — the reference API's checks; `npm test` requires the configured test database and canonical schema.
- `npm run doctor` — inspect the reference API's setup/configuration.

Playwright configuration is in `playwright.config.ts`; k6 guidance is in `load/README.md`. Do not point tests or scripts at production data.

## PHP migration execution guardrails

These rules governed the migration and still apply to its dedicated test database and records.

- Endpoint and database-effect parity was verified before the cutover. Keep that evidence current: re-verify changed routes with the contract suite rather than assuming parity.
- Latest verified PHP migration checkpoint: see `MIGRATION_PROGRESS.md` and `PARITY_REPORT.md` for the current fully-verified endpoint count and source commit; this note is updated far less often than those reports, so always re-read them rather than trusting a specific commit/count written here. Do not count partial response comparisons as route parity.
- Preserve the unresolved historical audience registration backfill blocker separately; it does not block auth/invitations. Continue database tests only against `conference_cms_php_test`; never run schema migrations or connect to `conference_cms` / `conference_cms_test`.
- For PHP migration database work, use only the dedicated `conference_cms_php_test` database and its restricted `cms_php_test` principal. Never connect to `conference_cms` or `conference_cms_test`.
- Do not run Laravel schema migrations. Import only a reviewed copy of the supplied SQL into the dedicated PHP test database; never import a dump while its source database is selected.
- Run module contract tests before proceeding to the next module. Record unverified routes as unverified in `PARITY_REPORT.md`.
- Keep `backend-php/.env` local and untracked, use console email mode for tests, and never push a branch without the owner's explicit approval (`php-backend` was published with that approval; `CONTRIBUTING.md`).
- Phase 1 and Phase 2 auth/invitation verification passed against `conference_cms_php_test`; its schema and data gates are documented in `MIGRATION_PROGRESS.md` and `PARITY_REPORT.md`. Five authoritative reference exports, including `email_templates_hex.csv`, are imported; the importer validates and decodes HEX template fields. Never commit `reference-export/` itself; its reviewed, non-sensitive contents are mirrored in `database-schema/reference/`. The canonical audience backfill SQL remains unavailable; do not fabricate it. It is not needed for auth/invitation flows that create membership directly, but it is required before claiming parity for legacy audience backfill. The agent must not connect to the source database.
