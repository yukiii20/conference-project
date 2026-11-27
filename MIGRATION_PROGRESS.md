# PHP Backend Migration Progress

Last updated: 2026-11-27

## Status

**Phase 1 is verified against the isolated PHP database and existing PHP suite.** `conference_cms_php_test` has 71 tables and the exact 14 expected triggers; scoped grants, 171 foreign keys, FK enforcement, transaction rollback, trigger actor propagation, audit immutability, UTC, utf8mb4, and DECIMAL serialization passed. Phase 2 remains gated on authoritative reference exports, especially audience permission links and the missing audience backfill definition. The Node backend and React frontend were not changed.

| Phase | Status | Evidence |
|---|---|---|
| 0 — inventory and migration plan | Complete | Route inventory and migration plan remain in `PHP_MIGRATION_PLAN.md`. |
| 1A — schema review and isolated import | Verified | Before resume: five expected tables and zero triggers. Reviewed non-destructive resume ran as `cms_php_test`; `scripts/verify-phase1-database.php` confirmed 71 tables and exact 14-trigger set. |
| 1B — Laravel HTTP foundation | Verified | 12 PHPUnit tests / 36 assertions cover HTTP compatibility, connection session initialization, and JSON shapes. |
| 1C — PHP / Composer | Verified | PHP 8.3.37; Composer 2.11.3. All 104 PHP files outside `vendor/` passed `php -l`; `composer validate --no-check-publish --no-interaction` passed. |
| 1D — validation contract probe | Verified for available auth samples | Zod probe: 1,714 generated cases, 1,714 identical Node/PHP results. The full API contract still requires running services and an isolated database. |
| 1E — database connectivity and grants | Verified | MySQL 8.0.46 at `127.0.0.1:3306`; `SHOW GRANTS` returned only global USAGE and ALL PRIVILEGES scoped to `conference_cms_php_test`. Server trust setting was verified OFF. |
| 1F — transaction, constraints, UTC/collation, audit and health | Verified | 171 FK constraints found with no missing referenced tables; enabled FK enforcement rejected an invalid reference. Transaction rollback left no probe rows. Submission history trigger recorded `@app_user_id`; audit UPDATE/DELETE triggers rejected changes; actor variable was cleared before connection reuse. UTC, utf8mb4/Unicode round-trip, `utf8mb4_unicode_ci`, and DECIMAL strings passed. `/api/health` returned 200. |
| 2 — API module migration | Gated | Auth and invitations contracts require the exported authoritative role/permission catalog and audience mappings/backfill source. No route is counted as parity-equivalent before contracts pass. |

## Foundation fixes in this checkpoint

- Removed Laravel's `ValidatePostSize` middleware using its actual `Illuminate\\Http` namespace; a regression test checks the global middleware stack.
- Populated the Laravel response adapter's test-visible body and headers while preserving the raw output path for production and avoiding eager consumption of streamed bodies.
- Added database-independent PHPUnit coverage for router registration order, case-insensitive and trailing-slash matching, `HEAD`, malformed route parameters, request validation, error formatting, CORS, origin rejection, and unknown routes.
- PHPUnit uses inert test-only database settings. The foundation test suite does not make a database connection. A temporary empty `.env` was used for the run to avoid Laravel's missing-file warning; it was removed afterward.

## Remaining safe work and blocker

The import was resumed after the user temporarily enabled `log_bin_trust_function_creators`. The pre-import state was exactly five expected tables and zero triggers; the restricted principal executed the reviewed resume file with the target explicitly set to `conference_cms_php_test`. Import output confirmed 71 tables and 14 triggers. As requested, database-backed transaction, trigger, and audit tests are paused until the user restores `log_bin_trust_function_creators=OFF`; do not inspect/change that global variable or proceed with DB tests before confirmation.

Historical reference data is recovered in an ignored local test-only artifact from `database/02_reference_data.sql`, `04_bulk_email.sql`, and `07_super_admin.sql` at `d49a1f6^`; it contains 11 role rows, 22 permission rows, 44 role-permission relationships by source SQL semantics, seven deadline types, and 21 platform email templates. It has not been imported. Current Node source and `audienceMatrix.test.ts` require six additional permission codes absent from the tracked historical SQL: `audience.ask_question`, `audience.download_materials`, `audience.give_feedback`, `audience.moderate`, `audience.view_accepted_abstracts`, and `audience.view_content`. Current source documents an Audience-only user as an `attendee` with confirmed registration; moderator code comments identify convenor/manager privileges and session-chair scope, but no authoritative SQL mapping or audience membership backfill is available in this checkout. The tracked test `audienceSignup.test.ts` expects `database/09_audience.sql`, but that file is absent from the checkout and Git history. Do not infer missing descriptions, role grants, or backfill SQL.

Safe recovery request: obtain the canonical `09_audience.sql`/migration (or a sanitized data-only export made from an owner-approved offline snapshot) that includes the six permission rows, their `role_permissions` rows, and the attendee membership/role backfill. Keep only `INSERT` statements for `permissions`, `role_permissions`, and the specifically documented audience membership tables; exclude DDL, `USE`, database-qualified names, `DELETE`, and unrelated personal data. Review the exported statements and import with `cms_php_test` explicitly targeting `conference_cms_php_test` only, after the user confirms the server variable is OFF. For E2E data, adapt `server/tests/e2eSeed.ts` into deterministic scoped inserts/deletes on the PHP test database only; the existing seed hard-codes `conference_cms_test` and contains broad cleanup, so do not run it unchanged. Never connect to `conference_cms` or `conference_cms_test`.

Phase 1 database verification is reproducible with `cd backend-php; php scripts/verify-phase1-database.php`; the script refuses any database except `conference_cms_php_test` and rolls all write probes back. It confirmed MySQL 8.0.46, 71 tables, all 14 expected triggers, exactly 171 FK constraints, scoped grants, `log_bin_trust_function_creators=OFF`, FK enforcement, rollback, audit trigger protection, status history actor propagation and cleanup, UTC, utf8mb4, and DECIMAL(12,2) string compatibility. Node's mysql2 pool does not enable `decimalNumbers`; PHP preserves `1234.50` as a string, matching the existing Node JSON contract.

The full existing PHP suite passed: 12 tests / 36 assertions. PHP lint passed for 105 files outside `vendor`; Composer validation passed. PHPUnit logs the expected malformed-JSON error stack from its error-shape test while passing. The available auth Zod comparison remains 1,714/1,714. The test database remains otherwise empty after rollback probes. Reference export queries and safe Workbench steps are in `PHP_REFERENCE_EXPORT_GUIDE.md`. The missing audience permission link definitions and `09_audience.sql` backfill are still needed before Phase 2's database-backed contracts; no module is marked verified. Docker, qpdf, and Poppler checks remain outstanding.

## Email timeout safety decision

For a timed-out or connection-lost provider call with unknown delivery outcome, persist a terminal failed record using existing retry fields and an uncertainty message. Do not automatically requeue; return an explicit failed outcome. Definitive provider rejection follows the normal bounded retry policy. This avoids automatic duplicate sends when the provider accepted a message but its response was lost.
