# PHP Migration Production-Readiness Backlog

Last updated: 2026-11-27

This backlog records known readiness gaps and deferred hardening. It does not claim these items are defects in the current Node production service. The Node API remains authoritative until migration and deployment gates pass.

| Priority | Item | Evidence / required follow-up | State |
|---|---|---|---|
| P0 | Incomplete route parity | 102 of 368 inventoried routes are verified; one additional implemented submission upload route is pending its concurrent-upload parity gate. Migrate and contract-test the remaining routes before any cutover discussion. | Open |
| P0 | Remaining module verification | Phases 2–6 are verified, Phase 7 has 12/13 verified routes, and Phase 8 reviews are next. Preserve the historical audience backfill blocker independently. | Open |
| P1 | Profile photo contract | Profile photo upload/download/delete, dimensions, cleanup and invalid input were verified with a fresh authenticated session. The original 401 did not recur; its cause remains unconfirmed and has not been claimed as fixed. | Verified behavior; cause unconfirmed |
| P1 | Legacy audience membership backfill | Canonical `database/09_audience.sql` is absent from tracked source and Git history. Do not infer pending/waitlisted behavior or actor/audit semantics. Obtain authoritative SQL before implementing this legacy-only operation. | Blocked on canonical source |
| P1 | Background worker and email delivery parity | Phase 2 used console/no-worker test processes. Verify actual queue worker retries, duplicate-delivery protection, sender configuration, five scheduled jobs and internal tick as their plan steps are migrated. Never send real mail in tests. | Not verified |
| P1 | Submission file upload concurrency | Sequential uploads, permissions, version effects, storage checksums, PDF/DOCX anonymization and browser upload/download passed. Simultaneous same-kind uploads returned Node 201/500 (MySQL deadlock) and PHP 201/201. Resolve exact parity before counting the upload endpoint. | Open |
| P1 | PDF rendering and remaining exports | qpdf 12.4.2 was used for submission PDF metadata removal. Poppler `pdftoppm` rendering and QR, remaining PDF, Excel and CSV behavior remain outstanding. | Not verified |
| P1 | Deployment artifacts and runtime | Docker/nginx/supervisord build, PHP-FPM behavior, durable file storage, health checks, rollback and deployment documentation remain pending. Do not deploy or switch traffic automatically. | Not verified |
| P2 | Isolated contract test fixture lifecycle | Contract seeders are insert-only and require fresh unique stamps; fixture rows are retained in `conference_cms_php_test`. Preserve the no-delete policy and use new stamps for reruns. | Operational note |
| P2 | Session expiry comparison precision | Contract DB comparison verifies each backend's documented TTL; `TIMESTAMPDIFF(SECOND)` may be one second below the target due to application-clock calculation preceding DB `created_at`. This quantization is bounded to one second and is asserted, not broadly normalized. | Verified behavior |
| P2 | Performance comparison | k6 tooling, representative safe load data and a Node/PHP comparison have not yet been run. | Not verified |

## Security and reliability constraints

The Phase 5 synchronous invitation flow passed in console mode, including redaction of one-time links. Live SMTP and Brevo integration, definitive rejection details, worker retries and recovery still require verification. Console diagnostics record acknowledgement only to keep one-time links out of logs. See `PARITY_REPORT.md` for current endpoint coverage.

- Keep `conference_cms_php_test` as the only migration test database; never use the source database or `conference_cms_test`.
- Keep email mode set to console for tests and ensure test servers do not start background workers.
- Keep the existing Node service authoritative. No traffic switch or deployment is authorized by this migration task.
- Do not change the schema, invent reference data, or weaken authorization to satisfy a contract test.

| P1 | MySQL trigger reason session state | Node Schedule writes set `@app_reason` for presentation status changes without clearing the connection-scoped variable; a later unrelated submission transition returned stale `Removed from the programme` in the long-lived contract process. PHP transaction pooling now resets `@app_reason` at transaction boundaries. Re-run differential tests with a fresh Node test process and consider an upstream Node fix outside this migration's authorized file scope. | Open; Node untouched |
| P2 | Review browser gate | Unchanged review bidding Playwright journey is blocked by the React dirty-change dialog when navigating from Tracks to Key dates. The scoped PHP role-request read returned 200 and the page exited loading state. Do not change React/tests; determine whether an already-authorized environment/test prerequisite can make the unchanged flow reproducible. | Open |
| P1 | Announcement publication worker | Due-row publication, audit, author notification, queued email, idempotent repeat, and Laravel every-minute schedule were verified in guarded isolated fixtures. Deployment must still run Laravel's scheduler (`schedule:run` each minute or `schedule:work`); do not assume the hosting environment invokes it. Other original jobs and `/api/internal/tick` remain unported. | Worker verified; deployment invocation pending |
| P1 | Connection-scoped submission status reason | `server/src/modules/submissions/service.ts` sets `@app_reason` in `withdrawSubmission` and `deleteSubmission` without clearing it; `server/src/db/withTransaction.ts` releases the connection without resetting that variable, while the existing `submissions_history_au` trigger reads it for every transition. Review scenario 81 observed `Synthetic withdrawal` on a later Node submit history row while PHP returned `null`, consistent with stale pooled-connection state. This is an original Node reliability/data-attribution defect; Node was not changed. | Open; upstream fix outside migration scope |

## Continuation — 2026-11-29

- PHP tick, batch/recovery, automatic review reminders, and session cleanup are implemented. Verify worker and scheduler supervision, retry/backoff, stale claims, deduplication, announcement publication, session cleanup, and the authenticated tick on a fixture-only dataset. The PHP tick uses a per-instance file lock, with cross-process job deduplication depending on database semantics.
- PHP email delivery retains the existing conservative terminal handling for an uncertain SMTP or Brevo outcome. Node's worker increments and retries general failures. Review and verify this provider behavior before cutover.
- The original Admin anonymization contract writes the prior profile to the immutable audit log. Review retention and audit-log access for privacy requirements before production sign-off.
- Abstract Book and Analytics PDF HTTP and page-size checks passed. Rendered glyphs, layout and text still require comparison, alongside the existing certificate PDF checks.

## Continuation — 2026-11-30

- All 368 canonical routes are now implemented; the large majority are contract- and browser-verified, including the full original `e2e/audience.spec.ts` journey (signup through certificate issuance) passing end-to-end. See `FINAL_MIGRATION_REPORT.md` for the current authoritative summary.
- The internal tick endpoint was live-tested end to end (unset-secret 404, wrong-bearer 401, valid-bearer 200 with all 6 jobs reporting "ok"), closing the "Worker verified; deployment invocation pending" item's verification half — the deployment-invocation half (confirm the hosting environment actually runs `schedule:run`/`schedule:work` or calls `/api/internal/tick`) remains a deployment-time check, not something this local session can verify.
- Found and **fixed** a real PHP-side bug (not a parity gap to track, but recording the fix): `BadgeService::draw()` rendered its QR code as SVG and called TCPDF's `ImageSVG`, which this TCPDF version cannot handle for the installed QR library's default SVG output — every badge PDF request 500'd. Fixed by switching to the same raster-PNG approach the already-working certificate PDF renderer uses.
- New environmental (not functional) finding: `e2e/reviewBidding.spec.ts` and `e2e/submissions.spec.ts` now fail at signup because several hundred synthetic test conferences have accumulated in `conference_cms_php_test` across this migration's contract-test history, triggering an extra "choose a conference" disambiguation screen the unchanged tests don't account for. Confirmed via screenshot; reproducible identically against Node (same underlying data), so not a backend defect. Before the next full browser-regression pass, consider (with explicit approval) pruning old, unreferenced synthetic conference rows, or accept this as a standing environmental limitation of the shared test database.
- The "Connection-scoped submission status reason" (stale `@app_reason`) and "Submission file upload concurrency" (Node deadlock on simultaneous same-kind uploads) items above were independently reproduced again this session with fresh evidence (via direct DB queries and a dedicated concurrency peer server respectively); no new information, both remain accurately described as open, Node-side, out-of-scope-for-this-migration issues.
