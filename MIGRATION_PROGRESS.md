# PHP Backend Migration Progress

Last updated: 2026-11-27

## Status

**Phase 1 HTTP foundation is verified. Database connection, scope, transaction, timezone/collation, and health checks now pass on `conference_cms_php_test`; schema import is partial because MySQL blocks trigger creation under binary logging. Phase 2 remains gated.** The Node backend and React frontend were not changed.

| Phase | Status | Evidence |
|---|---|---|
| 0 — inventory and migration plan | Complete | Route inventory and migration plan remain in `PHP_MIGRATION_PLAN.md`. |
| 1A — schema review and isolated import | Partial | Reviewed dump: 71 tables, 14 triggers, all 48 Node doctor core tables present by name. Import created five tables, then stopped at the first trigger with MySQL 1419 (`log_bin=ON`, `log_bin_trust_function_creators=OFF`). Resume artifact adds the remaining 66 tables and 14 triggers without drops. |
| 1B — Laravel HTTP foundation | Verified | 12 PHPUnit tests / 36 assertions cover HTTP compatibility, connection session initialization, and JSON shapes. |
| 1C — PHP / Composer | Verified | PHP 8.3.37; Composer 2.11.3. All 104 PHP files outside `vendor/` passed `php -l`; `composer validate --no-check-publish --no-interaction` passed. |
| 1D — validation contract probe | Verified for available auth samples | Zod probe: 1,714 generated cases, 1,714 identical Node/PHP results. The full API contract still requires running services and an isolated database. |
| 1E — database connectivity and grants | Verified | Laravel and PDO connected to MySQL 8.0.46 at `127.0.0.1:3306`; principal `cms_php_test` has only global USAGE and grants on `conference_cms_php_test`. |
| 1F — transaction, UTC/collation and health | Partially verified | PHP DB layer confirmed UTC, `utf8mb4_unicode_ci`, transaction state, `@app_user_id` set/cleared; `/api/health` returned 200. Trigger/audit behavior remains blocked. |
| 2 — API module migration | Gated | Auth and invitations contracts need all tables/triggers plus usable reference rows and fixtures. No route is counted as parity-equivalent before contracts pass. |

## Foundation fixes in this checkpoint

- Removed Laravel's `ValidatePostSize` middleware using its actual `Illuminate\\Http` namespace; a regression test checks the global middleware stack.
- Populated the Laravel response adapter's test-visible body and headers while preserving the raw output path for production and avoiding eager consumption of streamed bodies.
- Added database-independent PHPUnit coverage for router registration order, case-insensitive and trailing-slash matching, `HEAD`, malformed route parameters, request validation, error formatting, CORS, origin rejection, and unknown routes.
- PHPUnit uses inert test-only database settings. The foundation test suite does not make a database connection. A temporary empty `.env` was used for the run to avoid Laravel's missing-file warning; it was removed afterward.

## Remaining safe work and blocker

The schema import failed at line 152 with MySQL 1419 because binary logging is enabled and the restricted principal lacks the privilege/server setting required for trigger creation. It created five tables and no triggers; these partial objects are preserved. The resume artifact skips only those five table definitions and contains no DROP/USE/database creation statements. Enabling `log_bin_trust_function_creators` is a server-global security-sensitive change and has not been made; approval is pending. Historical reference data is recovered in a local test-only artifact from `database/02_reference_data.sql`, `04_bulk_email.sql`, and `07_super_admin.sql` at `d49a1f6^`; current Node permission keys `audience.ask_question`, `audience.download_materials`, `audience.give_feedback`, `audience.moderate`, `audience.view_accepted_abstracts`, and `audience.view_content` are absent from those historical sources, so that seed is not a complete current catalog and has not been imported. The E2E seed hard-codes `conference_cms_test` and includes broad fixture cleanup; do not run it unchanged. Never connect to `conference_cms` or `conference_cms_test`.

This continuation fixed MySQL connection initialization by issuing UTC and `SET NAMES` separately. Added DB-independent tests for connection initialization and JSON serialization. Verification passed: 12 PHPUnit tests / 36 assertions; PHP lint passed for 104 files outside `vendor`; Composer validation passed; auth Zod comparison remains 1,714/1,714. Live checks verified scoped grants, connection/session settings, transaction actor set/clear, and `/api/health` 200. Trigger/audit tests and module contracts await approval for the required local MySQL administrative action. Docker, qpdf, and Poppler checks remain outstanding.

## Email timeout safety decision

For a timed-out or connection-lost provider call with unknown delivery outcome, persist a terminal failed record using existing retry fields and an uncertainty message. Do not automatically requeue; return an explicit failed outcome. Definitive provider rejection follows the normal bounded retry policy. This avoids automatic duplicate sends when the provider accepted a message but its response was lost.
