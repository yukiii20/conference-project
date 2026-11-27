# PHP Backend Migration Progress

Last updated: 2026-11-27

## Status

**Phase 1 HTTP foundation is verified. The reviewed resume import created the remaining schema in `conference_cms_php_test`; it now contains 71 tables and 14 triggers. Database transaction/trigger/audit verification is paused until the user restores `log_bin_trust_function_creators=OFF`. Phase 2 remains gated on those checks and authoritative audience reference data.** The Node backend and React frontend were not changed.

| Phase | Status | Evidence |
|---|---|---|
| 0 — inventory and migration plan | Complete | Route inventory and migration plan remain in `PHP_MIGRATION_PLAN.md`. |
| 1A — schema review and isolated import | Imported; awaiting verification | Before resume: five expected tables and zero triggers. The reviewed non-destructive resume artifact ran successfully using only `cms_php_test` explicitly against `conference_cms_php_test`; result reported 71 tables and 14 triggers. |
| 1B — Laravel HTTP foundation | Verified | 12 PHPUnit tests / 36 assertions cover HTTP compatibility, connection session initialization, and JSON shapes. |
| 1C — PHP / Composer | Verified | PHP 8.3.37; Composer 2.11.3. All 104 PHP files outside `vendor/` passed `php -l`; `composer validate --no-check-publish --no-interaction` passed. |
| 1D — validation contract probe | Verified for available auth samples | Zod probe: 1,714 generated cases, 1,714 identical Node/PHP results. The full API contract still requires running services and an isolated database. |
| 1E — database connectivity and grants | Verified | Laravel and PDO connected to MySQL 8.0.46 at `127.0.0.1:3306`; principal `cms_php_test` has only global USAGE and grants on `conference_cms_php_test`. |
| 1F — transaction, UTC/collation and health | Partially verified | PHP DB layer confirmed UTC, `utf8mb4_unicode_ci`, transaction state, `@app_user_id` set/cleared; `/api/health` returned 200. Trigger/audit tests are intentionally paused until `log_bin_trust_function_creators` is restored to OFF. |
| 2 — API module migration | Gated | Auth and invitations contracts require transaction/trigger/audit verification and authoritative audience permission rows/mappings. No route is counted as parity-equivalent before contracts pass. |

## Foundation fixes in this checkpoint

- Removed Laravel's `ValidatePostSize` middleware using its actual `Illuminate\\Http` namespace; a regression test checks the global middleware stack.
- Populated the Laravel response adapter's test-visible body and headers while preserving the raw output path for production and avoiding eager consumption of streamed bodies.
- Added database-independent PHPUnit coverage for router registration order, case-insensitive and trailing-slash matching, `HEAD`, malformed route parameters, request validation, error formatting, CORS, origin rejection, and unknown routes.
- PHPUnit uses inert test-only database settings. The foundation test suite does not make a database connection. A temporary empty `.env` was used for the run to avoid Laravel's missing-file warning; it was removed afterward.

## Remaining safe work and blocker

The import was resumed after the user temporarily enabled `log_bin_trust_function_creators`. The pre-import state was exactly five expected tables and zero triggers; the restricted principal executed the reviewed resume file with the target explicitly set to `conference_cms_php_test`. Import output confirmed 71 tables and 14 triggers. As requested, database-backed transaction, trigger, and audit tests are paused until the user restores `log_bin_trust_function_creators=OFF`; do not inspect/change that global variable or proceed with DB tests before confirmation.

Historical reference data is recovered in an ignored local test-only artifact from `database/02_reference_data.sql`, `04_bulk_email.sql`, and `07_super_admin.sql` at `d49a1f6^`; it contains 11 role rows, 22 permission rows, 44 role-permission relationships by source SQL semantics, seven deadline types, and 21 platform email templates. It has not been imported. Current Node source and `audienceMatrix.test.ts` require six additional permission codes absent from the tracked historical SQL: `audience.ask_question`, `audience.download_materials`, `audience.give_feedback`, `audience.moderate`, `audience.view_accepted_abstracts`, and `audience.view_content`. Current source documents an Audience-only user as an `attendee` with confirmed registration; moderator code comments identify convenor/manager privileges and session-chair scope, but no authoritative SQL mapping or audience membership backfill is available in this checkout. The tracked test `audienceSignup.test.ts` expects `database/09_audience.sql`, but that file is absent from the checkout and Git history. Do not infer missing descriptions, role grants, or backfill SQL.

Safe recovery request: obtain the canonical `09_audience.sql`/migration (or a sanitized data-only export made from an owner-approved offline snapshot) that includes the six permission rows, their `role_permissions` rows, and the attendee membership/role backfill. Keep only `INSERT` statements for `permissions`, `role_permissions`, and the specifically documented audience membership tables; exclude DDL, `USE`, database-qualified names, `DELETE`, and unrelated personal data. Review the exported statements and import with `cms_php_test` explicitly targeting `conference_cms_php_test` only, after the user confirms the server variable is OFF. For E2E data, adapt `server/tests/e2eSeed.ts` into deterministic scoped inserts/deletes on the PHP test database only; the existing seed hard-codes `conference_cms_test` and contains broad cleanup, so do not run it unchanged. Never connect to `conference_cms` or `conference_cms_test`.

This continuation fixed MySQL connection initialization by issuing UTC and `SET NAMES` separately. Added DB-independent tests for connection initialization and JSON serialization. Verification passed: 12 PHPUnit tests / 36 assertions; PHP lint passed for 104 files outside `vendor`; Composer validation passed; auth Zod comparison remains 1,714/1,714. Live checks verified scoped grants, connection/session settings, transaction actor set/clear, and `/api/health` 200. Trigger/audit tests and module contracts await approval for the required local MySQL administrative action. Docker, qpdf, and Poppler checks remain outstanding.

## Email timeout safety decision

For a timed-out or connection-lost provider call with unknown delivery outcome, persist a terminal failed record using existing retry fields and an uncertainty message. Do not automatically requeue; return an explicit failed outcome. Definitive provider rejection follows the normal bounded retry policy. This avoids automatic duplicate sends when the provider accepted a message but its response was lost.
