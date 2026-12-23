# University documentation: what needs updating for the final verified system

Prepared 2026-12-23. **Nothing in `docs/university-submission/` was changed, built or published.** That folder is
untracked. It was last edited on 2026-12-07/08, before:
- the conference features (2026-12-15 … 21);
- the SEO work and the final verification (2026-12-23).

This list says what each document now has to say, and where the verified facts are. The owner (or the student
author) edits the Markdown sources, then rebuilds the Word/PDF files with `docs/university-submission/_tools/build-docs.mjs`
and `convert-word.ps1` (REMAINING_TASKS.md §6.5). Do not publish the folder or push it to GitHub without a decision:
it contains placeholders for personal details (Missing-Information.md P1–P14).

## Verified facts to carry into every document (sources)

| Fact | Value | Source |
|---|---|---|
| Release candidate | commit 533e289 on `conference-features`; images `conference-cms:candidate` sha256:2af64ffe6e19…, gateway sha256:fbed2144ed0a… | FINAL_RELEASE_READINESS_REPORT.md |
| Features added since 12-08 | QR tickets and check-in (camera, upload, code; revoke and reissue; session attendance; audited corrections; exports), certificates with eligibility, public verification, revocation, reissue history and Unicode names, live Q&A with moderation, session polls with a projector view, SEO (indexing off by default) | CONFERENCE_FEATURES_ARCHITECTURE.md, SEO_IMPLEMENTATION_GUIDE.md |
| Database | 79 tables, 24 triggers, 164 foreign keys, 103 CHECK constraints (`database-schema/current_schema.sql`); 7 reviewed schema changes with checksums and rollback files; least-privilege application account (UPDATE on 73 tables, DELETE on 24; audit log append-only) | DATABASE_MIGRATIONS.md, CONFERENCE_FEATURES_DATABASE_REPORT.md |
| API | 368 canonical routes matching the Node contract + 44 documented PHP-only routes (route inventory, exit 0) | PARITY_REPORT.md, CONFERENCE_FEATURES_ARCHITECTURE.md §3 |
| Tests | Totals table (PHPUnit 166, Vitest 231, browser suites in three engines, contract 87/88 + 1 documented difference, feature API 201, Trivy 0/0, Linux rehearsal) | FINAL_RELEASE_READINESS_REPORT.md "Totals" |
| Performance | 10k/50k/100k-user benchmarks: every query ≤ 13 ms after FV-16; 250 simulated users on the 100k data set: 511 req/s, p95 37 ms, p99 52 ms, 0 % errors; public pages LCP 1.84–2.34 s (lab) | DATABASE_BENCHMARK_REPORT.md, FINAL_PERFORMANCE_REPORT.md, SEO_TEST_REPORT.md |
| Defects found by verification | FV-1 … FV-20, SEO-1/3/5, DBE-4 | FINAL_RELEASE_READINESS_REPORT.md "Defects", FINAL_DEPLOYMENT_HANDOVER.md |
| Still open | UAT and physical devices (prepared, not done), public hosting, owner approvals | FINAL_DEPLOYMENT_HANDOVER.md |

## Document by document

| # | Area | University file(s) | What to update |
|---|---|---|---|
| 1 | System architecture | `07-System-Design-Figures/System-Design-Figures.md` (+ diagrams), `Master-Technical-Report.md` | The Docker stack as verified: nginx gateway, 2 PHP-FPM copies, worker, scheduler, MySQL 8, Redis, S3-compatible storage; Caddy for HTTPS on the public server; optional Prometheus/Grafana. The new feature modules. The SSI asset handling in the gateway (SEO-5). Diagrams: SCALABLE_ARCHITECTURE.md, docs/ARCHITECTURE_DIAGRAMS.md |
| 2 | Database design | `03-Database-Design/Database-Design-Report.md`, `Data-Dictionary.md`, `Keys-Constraints-Triggers-Indexes.md` | New tables and columns of the five changes (attendance, ticket events, certificates and their events, live settings, questions, votes, polls, ballots); new indexes (feature_indexes); the counts above; the migration runner; the two indexes found unused (kept: no measurable gain from removing them). Regenerate from `current_schema.sql` with `_tools/gen_database.py` |
| 3 | ER diagrams | `03-Database-Design` diagrams, `07-System-Design-Figures/diagrams` | Add the feature entities and their relationships to `registrations`, `conference_sessions`, `certificates`, `users` |
| 4 | Data flow diagrams | `06-Data-Flow-Diagrams/Data-Flow-Diagrams.md` (+ `_tools/diagrams_dfd.py`) | New flows: ticket → check-in desk → attendance (+ corrections audit); attendance → certificate eligibility → PDF → public verification; audience question → moderation → display; poll → ballot → results/projector; queued e-mail → worker → provider |
| 5 | Security architecture | `Master-Technical-Report.md` security chapter, `02-Test-Documentation` security tests | Least-privilege grants, root restricted, binary log/PITR, restricted monitoring accounts; signed ticket images; certificate verification without personal data and with rate limits; origin guard and read-only admin view-as on the new routes; noindex on private pages; no secrets in Git (GITHUB_INTEGRATION_PLAN.md §1). Sources: CONFERENCE_FEATURES_SECURITY_REPORT.md, DATABASE_SECURITY_REPORT.md, FINAL_SECURITY_REPORT.md |
| 6 | API documentation | `04-Backend-Design/API-Inventory.md` (`_tools/gen_api.py`, `dump-routes.php`), `Backend-Design-Report.md` | Regenerate the inventory: 368 + 44 routes; describe the feature endpoints and their guards |
| 7 | Testing evidence | `02-Test-Documentation/*`, `10-Testing-Evidence/Evidence-Register.md` (+ logs) | Replace the 12-08 totals with the final ones; add the requirement matrix (1–31) and SEO matrix (S1–S19); list FV defects and fixes; state clearly that UAT and physical-device tests are **prepared, not done** (UAT_SIGNOFF_FORM.md) |
| 8 | Performance benchmarks | `09-Performance-Evaluation/Performance-Evaluation-Report.md` (+ `_tools/charts.py`) | Scenarios B, C, D; the FV-16 before/after (182 ms → 5.7 ms per worker poll at 220k e-mail rows); the 250-user run; export timings (DBE-4); lab Core Web Vitals (lab values, not field data) |
| 9 | Deployment architecture | `Master-Technical-Report.md` deployment chapter | Operational copy on Windows Docker; public plan with Caddy and `cms.sh`; Linux rehearsal results and limitations (LINUX_DEPLOYMENT_VERIFICATION.md); release and rollback procedures (DOCKER_RELEASE_PROCEDURE.md, OPERATIONAL_DATABASE_RELEASE.md) |
| 10 | User manuals | `08-Project-Story` or an appendix; `docs/user-guide.md` | Add QR_ATTENDANCE_GUIDE.md, CERTIFICATE_VERIFICATION_GUIDE.md, LIVE_QA_AND_POLLS_GUIDE.md content (staff, convenor, session chair, attendee) |
| 11 | Project presentation | `11-Viva-Preparation/Presentation-Scripts.md` | New feature demo path (UAT conference); verification numbers; what is deliberately not done yet (public hosting, UAT) |
| 12 | Viva preparation | `11-Viva-Preparation/Viva-Preparation-Guide.md` | Likely questions: why additive schema changes and a runner; least privilege; why the verified image is released by ID rather than rebuilt; how QR tickets resist reuse; Unicode certificate limits; why indexing is off; how failover and rollback were proven |
| 13 | SRS and traceability | `01-SRS/SRS.md`, `02-Test-Documentation/Requirements-Traceability-Matrix.md` | Add the feature and SEO requirements and link each to its test evidence |
| 14 | Generated tables | `_generated/*.md` | Re-run the generators after the sources change |

## Before submission (owner)

1. Supply the placeholders (Missing-Information.md).
2. Edit the Markdown sources above.
3. Rebuild the Word/PDF files and check them by eye.
4. Decide whether the folder is ever committed. It is untracked today and must not reach the public repository with
   personal details.
