# Project Guidance

## Project overview

This repository contains a conference management platform. The active application is a React/Vite single-page frontend backed by a TypeScript/Express API and MySQL. The `backend-php/` directory is an incomplete Laravel/PHP migration and is not the backend used by the current deployment. Do not route production traffic to it or assume feature parity without an explicit migration task.

The production configuration is represented by `vercel.json` (frontend and API/file rewrites) and `render.yaml` (Node service). The documented deployment uses MySQL, Brevo email, and an S3-compatible object store where configured. Check current deployment settings and documentation before changing operational assumptions.

## Technology stack

- Frontend: React 19, TypeScript, Vite, React Router, Zod, Tailwind CSS, Recharts, ZXing QR scanning.
- Active backend: Node.js, TypeScript, Express, Zod, MySQL via `mysql2`.
- Backend services: SQL transactions, audit logging, queued email (console/SMTP/Brevo providers), background jobs, local or S3-compatible file storage.
- Other tooling: Vitest, Supertest, Playwright, ESLint, k6 load scenarios.
- Incomplete migration: Laravel 12 / PHP 8.2+ under `backend-php/`; its implementation and tests do not cover the full Node API.

Root and `server/` have separate npm manifests and lockfiles. `backend-php/` has Composer manifests. Install dependencies and run scripts from the appropriate package directory.

## Repository map

- `src/`: React application.
  - `App.tsx`: route composition and lazy-loaded portal areas.
  - `pages/`: public pages and role-specific screens (author, reviewer, convenor, portal, super-admin).
  - `components/`: shared components and UI primitives.
  - `lib/`: API client, auth context, validation, formatting, shared browser utilities.
- `server/src/`: active Express API.
  - `app.ts`, `server.ts`: middleware, route mounting, server startup and background timers.
  - `modules/<feature>/`: route handlers, validation, and service/business logic; some features also have export helpers.
  - `middleware/`: authentication, authorization, rate limiting, request validation, and error handling.
  - `db/`: MySQL connection pool and transaction wrapper.
  - `storage/`, `email/`, `jobs/`, `utils/`: shared infrastructure.
- `server/tests/`: backend unit and integration tests.
- `e2e/`: Playwright browser tests.
- `load/`: k6 load test scenarios and guidance.
- `docs/`: architecture, deployment, roles, operations, and user documentation.
- `backend-php/`: partial migration; inspect its current implementation before relying on any route or service.
- `database-schema/`: the committed, sanitized database structure (`current_schema.sql`: tables, keys, triggers; no `AUTO_INCREMENT` counters, no data) and non-sensitive reference rows (`reference/*.csv`: roles, permissions, email templates, deadline types). Schema changes go in `database-schema/changes/` as reviewed, additive SQL. The local `database/` folder, root `current_schema.sql` and `reference-export/` stay ignored by Git; when present they take precedence for the owner. The application expects MySQL 8+. Do not invent or silently change the database schema.

## Existing features

The current Node application includes public conference discovery and conference pages; sign-up, sign-in, invitations, password reset and profile management; conference and platform administration; role requests and member management; paper submissions and private file handling; peer review, reviewer assignment and decisions; tracks, speakers, committees, announcements and bulk email; programme scheduling, rooms, sessions and calendar feeds; registration, payment receipts, QR tickets and attendance/check-in; certificates and public verification; audience materials, Q&A, feedback, notifications, reports, analytics, publication/archive workflows, and activity/audit logs. Feature availability and permissions are enforced server-side; frontend visibility is not an authorization boundary.

## Architecture and data rules

- The browser calls the Node API through `/api`; public files use `/files`. The frontend API wrapper is in `src/lib/api.ts`.
- Keep HTTP routes and request validation in the relevant `server/src/modules/<feature>/` module, with business logic in its service layer. Reuse shared middleware and utilities instead of implementing parallel auth, validation, email, audit, or storage behavior.
- MySQL is the source of truth. Use parameterized SQL. Preserve foreign keys, uniqueness, checks, triggers, and existing transaction boundaries. Writes that need coordinated audit entries, notifications, or queued email should use the transaction patterns in `server/src/db/withTransaction.ts` and the relevant services.
- Store timestamps in UTC and use conference time zones for date-sensitive behavior. Reuse `server/src/utils/timezone.ts` and `src/lib/datetime.ts`; do not calculate conference-local dates with ad hoc host-local time or UTC string slicing.
- Keep conference scoping and role/permission checks in the backend. Check ownership after loading records where the target conference is not directly established by the route. Do not trust IDs, role claims, or hidden UI controls supplied by the client.
- Private uploads must remain behind permission-checked routes. Use the storage abstraction and existing file validation/sniffing patterns; do not expose private storage paths or accept client-provided storage keys.
- Use the existing email queue/providers for application messages and preserve retry/idempotency behavior in workers and jobs.
- Client and server validation schemas are duplicated in some areas. Keep them aligned and update the schema parity tests when changing shared payload behavior.

## Coding conventions

- Use TypeScript and the existing ESM import style in the frontend and Node server. Follow nearby file naming and module patterns.
- Keep feature code with its feature. Prefer small, focused components and service helpers; extract code when a file becomes difficult to understand rather than performing broad, unrelated restructuring.
- Use the shared API client for frontend API calls so cookie credentials, error handling, caching, and upload behavior remain consistent.
- Use shared UI components, design tokens, formatting, money, status, and date helpers where available.
- Validate external inputs at API boundaries with Zod and return the established API error shapes. Treat the server as authoritative even when the client performs early validation.
- Preserve accessible labels, keyboard interaction, responsive behavior, and existing role-specific navigation when changing UI.
- Avoid logging credentials, session tokens, password reset/invitation tokens, private file contents, or personal data. Prefer headers over URL query parameters for secrets.
- Do not commit environment files or credentials. Use `.env.example` templates; never inspect or disclose actual secret values while troubleshooting.
- Keep changes scoped to the requested work. Do not change generated assets, lockfiles, schema setup, or unrelated files without a concrete need.

## Important development and security rules

- Read the relevant feature code, tests, and documentation before changing behavior. Check route registration order in `server/src/app.ts` when adding routes, especially where literal and parameterized paths overlap.
- Authentication uses server-side sessions represented by an `httpOnly`, `SameSite=Lax` cookie. Do not move session secrets into browser storage or expose session tokens to JavaScript.
- State-changing requests have origin and admin-view-as guards. Preserve these and do not weaken them to make a test or client request pass.
- Apply appropriate rate limits to authentication, upload, public download, and machine-triggered endpoints.
- Keep admin view-as read-only at the API layer, not just in the frontend.
- Do not make private submission files, receipts, or certificates public. Public images and private documents have different access rules.
- Production local storage on an ephemeral Render disk can lose files during restarts or deploys. Confirm durable storage configuration before changing upload behavior or deploying storage changes.
- Background jobs run through server timers and can also be invoked by the protected `/api/internal/tick` endpoint. Preserve authorization and idempotency; verify the deployment scheduler configuration when changing job cadence.
- Never run destructive database commands against production or the operational database. Confirm the target environment before database operations; the canonical structure is `database-schema/current_schema.sql`.
- Allowed in Git: the sanitized structure and the non-sensitive reference rows in `database-schema/`, and synthetic test data (`@example.com` accounts, test fixtures). **Never commit**: real user records, personal email addresses or phone numbers of real people, credentials (passwords, keys, tokens, secrets, `.env` files), password hashes, private documents or uploads, operational database dumps or backups, or screenshots of real data. Example files contain placeholders only.
- The PHP migration is not assumed to be complete. Keep the Node API authoritative unless the user explicitly asks to continue the migration, and require route/contract parity before cutover.

## Useful commands

From the repository root:

- `npm run dev` — frontend development server.
- `npm run build` — frontend TypeScript build and Vite production build.
- `npm run lint` — frontend lint.
- `npm test` — frontend unit tests.

From `server/`:

- `npm run dev` — API development server.
- `npm run build` — API TypeScript build.
- `npm run lint` — API lint.
- `npm test` — backend tests; requires the configured test database and canonical schema.
- `npm run doctor` — inspect backend setup/configuration.

Playwright configuration is in `playwright.config.ts`; k6 guidance is in `load/README.md`. Do not point tests or scripts at production data.

## PHP migration execution guardrails

- `backend-php/` is a migration target; the Node API and React frontend remain authoritative until endpoint and database-effect parity is verified.
- Latest verified PHP migration checkpoint: see `MIGRATION_PROGRESS.md` and `PARITY_REPORT.md` for the current fully-verified endpoint count and source commit; this note is updated far less often than those reports, so always re-read them rather than trusting a specific commit/count written here. Do not count partial response comparisons as route parity.
- Preserve the unresolved historical audience registration backfill blocker separately; it does not block auth/invitations. Continue database tests only against `conference_cms_php_test`; never run schema migrations or connect to `conference_cms` / `conference_cms_test`.
- For PHP migration database work, use only the dedicated `conference_cms_php_test` database and its restricted `cms_php_test` principal. Never connect to `conference_cms` or `conference_cms_test`.
- Do not run Laravel schema migrations. Import only a reviewed copy of the supplied SQL into the dedicated PHP test database; never import a dump while its source database is selected.
- Run module contract tests before proceeding to the next module. Record unverified routes as unverified in `PARITY_REPORT.md`.
- Keep `backend-php/.env` local and untracked, use console email mode for tests, and never push the migration branch.
- Phase 1 and Phase 2 auth/invitation verification passed against `conference_cms_php_test`; its schema and data gates are documented in `MIGRATION_PROGRESS.md` and `PARITY_REPORT.md`. Five authoritative reference exports, including `email_templates_hex.csv`, are imported; the importer validates and decodes HEX template fields. Never commit `reference-export/` itself; its reviewed, non-sensitive contents are mirrored in `database-schema/reference/`. The canonical audience backfill SQL remains unavailable; do not fabricate it. It is not needed for auth/invitation flows that create membership directly, but it is required before claiming parity for legacy audience backfill. The agent must not connect to the source database.
