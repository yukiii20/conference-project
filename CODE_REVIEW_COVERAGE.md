# Code review coverage

(in progress)

| Scope | Files | Directly reviewed | % files | Lines | Lines reviewed | % lines | full | targeted | earlier-full | earlier-partial | not reviewed |
|---|---:|---:|---:|---:|---:|---:|---:|---:|---:|---:|---:|
| backend | 243 | 243 | 100.0 % | 26403 | 26403 | 100.0 % | 214 | 19 | 10 | 0 | 0 |
| frontend | 261 | 72 | 27.6 % | 45786 | 14014 | 30.6 % | 32 | 38 | 2 | 4 | 185 |
| database | 19 | 0 | 0.0 % | 3782 | 0 | 0.0 % | 0 | 0 | 0 | 0 | 19 |
| configuration | 8 | 0 | 0.0 % | 166 | 0 | 0.0 % | 0 | 0 | 0 | 0 | 8 |
| infrastructure | 27 | 0 | 0.0 % | 2626 | 0 | 0.0 % | 0 | 0 | 0 | 0 | 27 |
| automation | 26 | 0 | 0.0 % | 2218 | 0 | 0.0 % | 0 | 0 | 0 | 0 | 26 |
| **total active** | **584** | **315** | **53.9 %** | **80981** | **40417** | **49.9 %** | | | | | |

Other: excluded 68, retired 275, test 327

### backend (243 files)

| File | Module | Lines | Status | Method | Issues discovered | Fixes applied | Related tests | Pending verification |
|---|---|---:|---|---|---|---|---|---|
| `backend-php/app/Modules/AbstractBook/AbstractBookPdf.php` | AbstractBook | 240 | targeted | TCPDF rendering of the grouped data read for injection/size issues (text cells only) | none |  | contract abstract-book PDF |  |
| `backend-php/app/Modules/AbstractBook/AbstractBookRoutes.php` | AbstractBook | 41 | full | every line read (audit batch 3) | Info: session sub-headings in the book are formatted in Asia/Kathmandu, not the conference time zone |  | contract abstract-book scenarios |  |
| `backend-php/app/Modules/AbstractBook/AbstractBookService.php` | AbstractBook | 246 | full | every line read (audit batch 3) | Info: session sub-headings in the book are formatted in Asia/Kathmandu, not the conference time zone |  | contract abstract-book scenarios |  |
| `backend-php/app/Modules/ActivityLog/ActivityLogRoutes.php` | ActivityLog | 25 | full | every line read (audit batch 3) | none |  | contract activity-log scenarios |  |
| `backend-php/app/Modules/ActivityLog/ActivityLogService.php` | ActivityLog | 22 | full | every line read (audit batch 3) | none |  | contract activity-log scenarios |  |
| `backend-php/app/Modules/Admin/AdminAuditLog.php` | Admin | 72 | full | every line read (audit batch 3) | none (search escaped, page validated; role changes super-admin only, serialised, last-admin guards) |  | contract admin scenarios, SuperAdminPasswordPolicyTest |  |
| `backend-php/app/Modules/Admin/AdminConferenceLifecycle.php` | Admin | 117 | full | every line read (audit batch 3) | none (search escaped, page validated; role changes super-admin only, serialised, last-admin guards) |  | contract admin scenarios, SuperAdminPasswordPolicyTest |  |
| `backend-php/app/Modules/Admin/AdminConvenors.php` | Admin | 124 | full | every line read (audit batch 3) | none (search escaped, page validated; role changes super-admin only, serialised, last-admin guards) |  | contract admin scenarios, SuperAdminPasswordPolicyTest |  |
| `backend-php/app/Modules/Admin/AdminDashboard.php` | Admin | 58 | full | every line read (audit batch 3) | none (search escaped, page validated; role changes super-admin only, serialised, last-admin guards) |  | contract admin scenarios, SuperAdminPasswordPolicyTest |  |
| `backend-php/app/Modules/Admin/AdminPlatformRoles.php` | Admin | 122 | full | every line read (audit batch 3) | none (search escaped, page validated; role changes super-admin only, serialised, last-admin guards) |  | contract admin scenarios, SuperAdminPasswordPolicyTest |  |
| `backend-php/app/Modules/Admin/AdminRoutes.php` | Admin | 185 | full | every line read (audit batch 3) | CR-14 Low (input validation): conference timezone accepted any string, so an unknown zone was stored and every later date calculation for that conference threw (500); start/end dates accepted any string (DB error 500 instead of a field message) | CR-14: time zone must be a known identifier; dates must be real YYYY-MM-DD days | contract conference/admin scenarios | plan steps 6, 21 |
| `backend-php/app/Modules/Admin/AdminUserMutationRoutes.php` | Admin | 208 | full | every line read (audit batch 3) | CR-12 Low (privacy): anonymising a user cleared photo_path but left the photo publicly served; CR-13 Low (authorization): any administrator could reactivate an administrator a super administrator had locked (lockAccount requires a super admin); Info: anonymisation keeps the old values in the audit log (known P1) | CR-12: the user's own avatar deleted after commit; CR-13: same super-admin rule as lockAccount | contract 136-admin-user-lifecycle | plan steps 6, 21 |
| `backend-php/app/Modules/Admin/AdminUserRoutes.php` | Admin | 69 | full | every line read (audit batch 3) | none (search escaped, page validated; role changes super-admin only, serialised, last-admin guards) |  | contract admin scenarios, SuperAdminPasswordPolicyTest |  |
| `backend-php/app/Modules/Admin/SuperAdminProvisioner.php` | Admin | 176 | full | every line read (audit batch 3) | none (search escaped, page validated; role changes super-admin only, serialised, last-admin guards) |  | contract admin scenarios, SuperAdminPasswordPolicyTest |  |
| `backend-php/app/Modules/Agenda/AgendaRoutes.php` | Agenda | 32 | full | every line read (audit batch 3) | none (ICS text escaped; feed needs 64-hex token; public views use the published schedule without online links; PDF strings escaped) |  | contract agenda/feed/session-timer/programme PDF scenarios |  |
| `backend-php/app/Modules/Agenda/AgendaService.php` | Agenda | 104 | full | every line read (audit batch 3) | none (ICS text escaped; feed needs 64-hex token; public views use the published schedule without online links; PDF strings escaped) |  | contract agenda/feed/session-timer/programme PDF scenarios |  |
| `backend-php/app/Modules/Agenda/Ics.php` | Agenda | 61 | full | every line read (audit batch 3) | none (ICS text escaped; feed needs 64-hex token; public views use the published schedule without online links; PDF strings escaped) |  | contract agenda/feed/session-timer/programme PDF scenarios |  |
| `backend-php/app/Modules/Analytics/AnalyticsExport.php` | Analytics | 77 | full | every line read (audit batch 3) | none (TCPDF/XLSX from aggregates only; strings written as text) |  | contract analytics XLSX/PDF scenarios |  |
| `backend-php/app/Modules/Analytics/AnalyticsPdf.php` | Analytics | 92 | full | every line read (audit batch 3) | none (TCPDF/XLSX from aggregates only; strings written as text) |  | contract analytics XLSX/PDF scenarios |  |
| `backend-php/app/Modules/Analytics/AnalyticsRoutes.php` | Analytics | 59 | full | every line read (audit batch 3) | CR-15 Low (availability/validation): the analytics date range was unbounded (one array entry per day; 0001..9999 built millions and exhausted the worker) and an impossible date (2026-13-45) threw (500) | CR-15: real calendar dates required; range capped at 3 years (1,096 days) | contract 106-platform-analytics | plan steps 6, 21 |
| `backend-php/app/Modules/Analytics/AnalyticsService.php` | Analytics | 121 | full | every line read (audit batch 3) | CR-15 Low (availability/validation): the analytics date range was unbounded (one array entry per day; 0001..9999 built millions and exhausted the worker) and an impossible date (2026-13-45) threw (500) | CR-15: real calendar dates required; range capped at 3 years (1,096 days) | contract 106-platform-analytics | plan steps 6, 21 |
| `backend-php/app/Modules/Announcements/AnnouncementRoutes.php` | Announcements | 83 | full | every line read (audit batch 3) | none |  | contract 100-announcements |  |
| `backend-php/app/Modules/Announcements/AnnouncementService.php` | Announcements | 199 | full | every line read (audit batch 3) | CR-18 Medium (data exposure): the public announcement feed (no sign-in, home page) listed every published announcement of every conference, including ones addressed only to reviewers, staff or the audience, and those of draft/archived conferences | CR-18: public feed limited to audience 'all' of published, non-archived conferences (same rule as the conference page) | contract 100-announcements | plan steps 6, 21; PARITY note |
| `backend-php/app/Modules/Archive/ArchiveRoutes.php` | Archive | 76 | full | every line read (audit batch 3) | none (HMAC-signed, expiring paper links; only published papers of ended conferences; report PDF public only when published) |  | contract archive scenarios, verify-archive-effects.mjs |  |
| `backend-php/app/Modules/Archive/ArchiveService.php` | Archive | 159 | full | every line read (audit batch 3) | none (HMAC-signed, expiring paper links; only published papers of ended conferences; report PDF public only when published) |  | contract archive scenarios, verify-archive-effects.mjs |  |
| `backend-php/app/Modules/Audience/AudienceContent.php` | Audience | 272 | full | every line read (audit batch 3) | none (moderator/chair scoping, anonymity respected, feedback one per person, materials only for confirmed registrants with author consent) |  | contract audience scenarios, verify-audience-*.php |  |
| `backend-php/app/Modules/Audience/AudienceMaterials.php` | Audience | 260 | full | every line read (audit batch 3) | none (moderator/chair scoping, anonymity respected, feedback one per person, materials only for confirmed registrants with author consent) |  | contract audience scenarios, verify-audience-*.php |  |
| `backend-php/app/Modules/Audience/AudienceQuestions.php` | Audience | 428 | earlier-full | line by line 2026-12-19 | B-3 moderation last-writer-wins (Low, accepted) |  | feature API suite, contract 15/15 | plan steps 12, 14-16 |
| `backend-php/app/Modules/Audience/AudienceReport.php` | Audience | 115 | full | every line read (audit batch 3) | CR-20 Low (logic): the audience report's 'certificate eligible' ignored required-for-certificate sessions, so organisers could see 'eligible' for someone the certificate rules refuse; Info: the questions CSV names askers of anonymous questions (documented moderator view, B-9) | CR-20: same grouped evidence as issuance (CertificateEligibility::participationEvidenceMap) | contract audience-report scenarios | plan steps 6, 21 |
| `backend-php/app/Modules/Audience/AudienceRoutes.php` | Audience | 553 | full | every line read (audit batch 3) | none (moderator/chair scoping, anonymity respected, feedback one per person, materials only for confirmed registrants with author consent) |  | contract audience scenarios, verify-audience-*.php |  |
| `backend-php/app/Modules/Audience/AudienceSettings.php` | Audience | 59 | full | every line read (audit batch 3) | none (moderator/chair scoping, anonymity respected, feedback one per person, materials only for confirmed registrants with author consent) |  | contract audience scenarios, verify-audience-*.php |  |
| `backend-php/app/Modules/Audience/Ticket.php` | Audience | 188 | full | every line read (audit batch 3) | Info: resend limit counted without a lock (a few extra e-mails at most) |  | contract audience ticket scenarios |  |
| `backend-php/app/Auth/Session.php` | Auth | 141 | full | every line read (audit batch 1) | none |  | EmailVerificationPolicyTest |  |
| `backend-php/app/Auth/SessionScope.php` | Auth | 120 | full | every line read (audit batch 1) | none |  | EmailVerificationPolicyTest |  |
| `backend-php/app/Auth/SessionUser.php` | Auth | 21 | full | every line read (audit batch 1) | none |  | EmailVerificationPolicyTest |  |
| `backend-php/app/Modules/Auth/AuthRoutes.php` | Auth | 264 | full | every line read (audit batch 1) | CR-1 Low: /change-password had no rate limit (bcrypt per request, wrong current password not counted) | CR-1: RateLimit::changePassword() per user 10/15 min | contract 10-auth (limits off in test mode) | plan steps 6, 21 |
| `backend-php/app/Modules/Auth/AuthService.php` | Auth | 703 | full | every line read (audit batch 1) | DBE-1 lost update (fixed 7226705); CR-5 Info: any platform admin is super admin while no super_admin exists (bootstrap by design); CR-6 Info: forgot-password does DB+email work only for existing accounts (timing; rate-limited 5/15 min per IP and e-mail) | DBE-1 | FailedLoginCounterTest, LoginTimingTest, contract 10-auth | plan step 6 |
| `backend-php/app/Modules/Auth/AuthValidation.php` | Auth | 228 | full | every line read (audit batch 1) | CR-4 Info: PATCH /api/auth/profile turns an omitted text field into NULL (Node contract; the frontend uses /api/me/profile, which keeps omitted fields) |  | PasswordLengthPolicyTest |  |
| `backend-php/app/Modules/Auth/EmailVerification.php` | Auth | 187 | full | every line read (audit batch 1) | none |  | EmailVerificationPolicyTest |  |
| `backend-php/app/Modules/Badges/BadgeRoutes.php` | Badges | 39 | full | every line read (audit batch 3) | Info: badges selected by ids are not limited to confirmed registrations (check-in still refuses them); the 'speaker' role filter can never match (no such member role; Node parity) |  | contract registration-badges scenarios |  |
| `backend-php/app/Modules/Badges/BadgeService.php` | Badges | 143 | full | every line read (audit batch 3) | Info: badges selected by ids are not limited to confirmed registrations (check-in still refuses them); the 'speaker' role filter can never match (no such member role; Node parity) |  | contract registration-badges scenarios |  |
| `backend-php/app/Modules/BulkEmail/BulkEmailRoutes.php` | BulkEmail | 43 | full | every line read (audit batch 3) | Info: convenors can override platform templates for their conference (incl. verification/invitation bodies; sanitised allow-list); Info: createDraft returns the newest draft id of the conference (two drafts in the same millisecond could swap ids) |  | contract email-template and bulk-email scenarios, verify-bulk-email-effects.mjs |  |
| `backend-php/app/Modules/BulkEmail/BulkEmailService.php` | BulkEmail | 185 | full | every line read (audit batch 3) | Info: convenors can override platform templates for their conference (incl. verification/invitation bodies; sanitised allow-list); Info: createDraft returns the newest draft id of the conference (two drafts in the same millisecond could swap ids) |  | contract email-template and bulk-email scenarios, verify-bulk-email-effects.mjs |  |
| `backend-php/app/Modules/Certificates/CertificateEligibility.php` | Certificates | 130 | full | every line read (audit batch 3) | Info: PDFs are written inside the issuing transaction (a rollback leaves orphaned private files); whole-conference generation runs in one long transaction holding the certificate counter |  | feature API suite (simultaneous issuance), verify-certificate-issuance.mjs |  |
| `backend-php/app/Modules/Certificates/CertificateIssuanceService.php` | Certificates | 279 | full | every line read (audit batch 3) | Info: PDFs are written inside the issuing transaction (a rollback leaves orphaned private files); whole-conference generation runs in one long transaction holding the certificate counter |  | feature API suite (simultaneous issuance), verify-certificate-issuance.mjs |  |
| `backend-php/app/Modules/Certificates/CertificatePdf.php` | Certificates | 206 | targeted | asset loading (public area only), text via TCPDF cells, verification link/local band read | none |  | PdfFontsTest, pdf-qr.mjs | plan step 18 (PDF checklist) |
| `backend-php/app/Modules/Certificates/CertificateRoutes.php` | Certificates | 131 | earlier-full | line by line 2026-12-19; signature_path schema re-read in audit batch 3 (CR-19 is enforced in the service) | CR-19 (see CertificateService) |  | feature API suite |  |
| `backend-php/app/Modules/Certificates/CertificateService.php` | Certificates | 252 | full | every line read (audit batch 3) | CR-19 Medium (integrity, cross-conference): template create/update stored any client-sent signatories[].signature_path, and replacing/removing that signature deleted the named public file (another conference's logo, any avatar); signature updates read the template outside the transaction (lost update) | CR-19: only paths under certificates/<conference>/signatures/ are kept or deleted; template row read FOR UPDATE on the transaction connection | contract certificate-template scenarios, verify-certificate-template-assets.php | plan steps 6, 21 |
| `backend-php/app/Modules/Committees/CommitteeRoutes.php` | Committees | 95 | full | every line read (audit batch 3) | Info: committee user-lookup lets staff with committee.manage confirm any active platform account by e-mail (name + e-mail; Node parity) |  | contract committee scenarios |  |
| `backend-php/app/Modules/Committees/CommitteeService.php` | Committees | 183 | full | every line read (audit batch 3) | Info: committee user-lookup lets staff with committee.manage confirm any active platform account by e-mail (name + e-mail; Node parity) |  | contract committee scenarios |  |
| `backend-php/app/Modules/Conferences/ConferenceRoutes.php` | Conferences | 35 | full | every line read (audit batch 3) | none (public queries exclude drafts and archived; shared cache holds public data only; image paths server-generated) |  | contract conference scenarios |  |
| `backend-php/app/Modules/Conferences/ManageRoutes.php` | Conferences | 67 | full | every line read (audit batch 3) | none (public queries exclude drafts and archived; shared cache holds public data only; image paths server-generated) |  | contract conference scenarios |  |
| `backend-php/app/Modules/Conferences/ManageService.php` | Conferences | 98 | full | every line read (audit batch 3) | none (public queries exclude drafts and archived; shared cache holds public data only; image paths server-generated) |  | contract conference scenarios |  |
| `backend-php/app/Modules/Conferences/ManageValidation.php` | Conferences | 69 | full | every line read (audit batch 3) | CR-14 Low (input validation): conference timezone accepted any string, so an unknown zone was stored and every later date calculation for that conference threw (500); start/end dates accepted any string (DB error 500 instead of a field message) | CR-14: time zone must be a known identifier; dates must be real YYYY-MM-DD days | contract conference/admin scenarios | plan steps 6, 21 |
| `backend-php/app/Modules/Conferences/PublicConferenceService.php` | Conferences | 79 | full | every line read (audit batch 3) | none (public queries exclude drafts and archived; shared cache holds public data only; image paths server-generated) |  | contract conference scenarios |  |
| `backend-php/app/Modules/Conferences/PublicExtrasRoutes.php` | Conferences | 51 | full | every line read (audit batch 3) | none (public queries exclude drafts and archived; shared cache holds public data only; image paths server-generated) |  | contract conference scenarios |  |
| `backend-php/app/Core/AppError.php` | Core | 19 | full | every line read (audit batch 2) | none |  | PHPUnit (HttpFoundation, Database foundation) |  |
| `backend-php/app/Core/BadRequestError.php` | Core | 14 | full | every line read (audit batch 2) | none |  | PHPUnit (HttpFoundation, Database foundation) |  |
| `backend-php/app/Core/BodyParseError.php` | Core | 10 | full | every line read (audit batch 2) | none |  | PHPUnit (HttpFoundation, Database foundation) |  |
| `backend-php/app/Core/ConflictError.php` | Core | 13 | full | every line read (audit batch 2) | none |  | PHPUnit (HttpFoundation, Database foundation) |  |
| `backend-php/app/Core/DbError.php` | Core | 23 | full | every line read (audit batch 2) | none |  | PHPUnit (HttpFoundation, Database foundation) |  |
| `backend-php/app/Core/Env.php` | Core | 349 | full | every line read (audit batch 2) | none |  | PHPUnit (HttpFoundation, Database foundation) |  |
| `backend-php/app/Core/Errors.php` | Core | 22 | full | every line read (audit batch 2) | none |  | PHPUnit (HttpFoundation, Database foundation) |  |
| `backend-php/app/Core/ForbiddenError.php` | Core | 13 | full | every line read (audit batch 2) | none |  | PHPUnit (HttpFoundation, Database foundation) |  |
| `backend-php/app/Core/Js.php` | Core | 21 | full | every line read (audit batch 2) | none |  | PHPUnit (HttpFoundation, Database foundation) |  |
| `backend-php/app/Core/JsNumber.php` | Core | 88 | full | every line read (audit batch 2) | none |  | PHPUnit (HttpFoundation, Database foundation) |  |
| `backend-php/app/Core/JsString.php` | Core | 86 | full | every line read (audit batch 2) | none |  | PHPUnit (HttpFoundation, Database foundation) |  |
| `backend-php/app/Core/Json.php` | Core | 120 | full | every line read (audit batch 2) | none |  | PHPUnit (HttpFoundation, Database foundation) |  |
| `backend-php/app/Core/NotFoundError.php` | Core | 13 | full | every line read (audit batch 2) | none |  | PHPUnit (HttpFoundation, Database foundation) |  |
| `backend-php/app/Core/UnauthorizedError.php` | Core | 13 | full | every line read (audit batch 2) | none |  | PHPUnit (HttpFoundation, Database foundation) |  |
| `backend-php/app/Modules/Dashboard/DashboardRoutes.php` | Dashboard | 20 | full | every line read (audit batch 3) | none (conference-scoped, locked, audited; convenor/author/attendee roles protected) |  | contract member/role-request/settings/track/deadline scenarios |  |
| `backend-php/app/Modules/Dashboard/DashboardService.php` | Dashboard | 43 | earlier-full | full read 2026-12-20 (database review) | 16 small conference-scoped queries (accepted) |  |  |  |
| `backend-php/app/Db/Connection.php` | Db | 286 | full | every line read (audit batch 2; tx/txRetry 2026-12-19) | none |  | DatabaseFoundationTest, FailedLoginCounterTest |  |
| `backend-php/app/Db/Db.php` | Db | 163 | full | every line read (audit batch 2; tx/txRetry 2026-12-19) | none |  | DatabaseFoundationTest, FailedLoginCounterTest |  |
| `backend-php/app/Db/Result.php` | Db | 15 | full | every line read (audit batch 2; tx/txRetry 2026-12-19) | none |  | DatabaseFoundationTest, FailedLoginCounterTest |  |
| `backend-php/app/Modules/Deadlines/DeadlineRoutes.php` | Deadlines | 48 | full | every line read (audit batch 3) | none (conference-scoped, locked, audited; convenor/author/attendee roles protected) |  | contract member/role-request/settings/track/deadline scenarios |  |
| `backend-php/app/Modules/Deadlines/DeadlineService.php` | Deadlines | 64 | full | every line read (audit batch 3) | none (conference-scoped, locked, audited; convenor/author/attendee roles protected) |  | contract member/role-request/settings/track/deadline scenarios |  |
| `backend-php/app/Email/DeliveryException.php` | Email | 31 | full | every line read (audit batch 2) | none (placeholder values HTML-escaped; links redacted after send/final failure; uncertain outcomes never retried; key redacted) |  | BrevoDeliveryTest, SmtpDeliveryTest, EmailSafetyTest, EmailRendererTest |  |
| `backend-php/app/Email/EmailDelivery.php` | Email | 266 | full | every line read (audit batch 2) | none (placeholder values HTML-escaped; links redacted after send/final failure; uncertain outcomes never retried; key redacted) |  | BrevoDeliveryTest, SmtpDeliveryTest, EmailSafetyTest, EmailRendererTest |  |
| `backend-php/app/Email/EmailHealth.php` | Email | 121 | full | every line read (audit batch 2) | none (placeholder values HTML-escaped; links redacted after send/final failure; uncertain outcomes never retried; key redacted) |  | BrevoDeliveryTest, SmtpDeliveryTest, EmailSafetyTest, EmailRendererTest |  |
| `backend-php/app/Email/EmailQueue.php` | Email | 72 | full | every line read (audit batch 2) | none (placeholder values HTML-escaped; links redacted after send/final failure; uncertain outcomes never retried; key redacted) |  | BrevoDeliveryTest, SmtpDeliveryTest, EmailSafetyTest, EmailRendererTest |  |
| `backend-php/app/Email/EmailQuota.php` | Email | 52 | full | every line read (audit batch 2) | none (placeholder values HTML-escaped; links redacted after send/final failure; uncertain outcomes never retried; key redacted) |  | BrevoDeliveryTest, SmtpDeliveryTest, EmailSafetyTest, EmailRendererTest |  |
| `backend-php/app/Email/EmailRenderer.php` | Email | 83 | full | every line read (audit batch 2) | none (placeholder values HTML-escaped; links redacted after send/final failure; uncertain outcomes never retried; key redacted) |  | BrevoDeliveryTest, SmtpDeliveryTest, EmailSafetyTest, EmailRendererTest |  |
| `backend-php/app/Email/EmailSafety.php` | Email | 202 | earlier-full | line by line, FINAL_ENGINEERING_REVIEW.md §4 (2026-12-19) | none open (B-1 fixed there) |  | feature API suite 198/199, PHPUnit | plan steps 12, 14-16 |
| `backend-php/app/Email/InlineEmail.php` | Email | 151 | full | every line read (audit batch 2) | none (placeholder values HTML-escaped; links redacted after send/final failure; uncertain outcomes never retried; key redacted) |  | BrevoDeliveryTest, SmtpDeliveryTest, EmailSafetyTest, EmailRendererTest |  |
| `backend-php/app/Modules/EmailTemplates/EmailTemplateRoutes.php` | EmailTemplates | 36 | full | every line read (audit batch 3) | Info: convenors can override platform templates for their conference (incl. verification/invitation bodies; sanitised allow-list); Info: createDraft returns the newest draft id of the conference (two drafts in the same millisecond could swap ids) |  | contract email-template and bulk-email scenarios, verify-bulk-email-effects.mjs |  |
| `backend-php/app/Modules/EmailTemplates/EmailTemplateService.php` | EmailTemplates | 155 | full | every line read (audit batch 3) | Info: convenors can override platform templates for their conference (incl. verification/invitation bodies; sanitised allow-list); Info: createDraft returns the newest draft id of the conference (two drafts in the same millisecond could swap ids) |  | contract email-template and bulk-email scenarios, verify-bulk-email-effects.mjs |  |
| `backend-php/app/Modules/EmailWebhooks/EmailWebhookRoutes.php` | EmailWebhooks | 40 | full | every line read (audit batch 3; earlier 2026-11-30 core read) | none (bearer secret, constant-time compare, query token only when allowed, idempotent status moves) |  | EmailWebhookAuthTest |  |
| `backend-php/app/Modules/EmailWebhooks/EmailWebhookService.php` | EmailWebhooks | 48 | full | every line read (audit batch 3; earlier 2026-11-30 core read) | none (bearer secret, constant-time compare, query token only when allowed, idempotent status moves) |  | EmailWebhookAuthTest |  |
| `backend-php/app/Modules/Emails/EmailLogService.php` | Emails | 263 | full | every line read (audit batch 3) | Info: conference staff with email.read can retry a failed e-mail (a write under a read permission; Node parity; one-time links refused) |  | contract 34/50/153 email log scenarios |  |
| `backend-php/app/Modules/Emails/EmailRoutes.php` | Emails | 72 | full | every line read (audit batch 3) | Info: conference staff with email.read can retry a failed e-mail (a write under a read permission; Node parity; one-time links refused) |  | contract 34/50/153 email log scenarios |  |
| `backend-php/app/Modules/Feedback/FeedbackRoutes.php` | Feedback | 68 | full | every line read (audit batch 3) | none (eligibility checked, unique response, anonymous answers hidden in results, invitations within quota) |  | contract 50 feedback scenarios |  |
| `backend-php/app/Modules/Feedback/FeedbackService.php` | Feedback | 217 | full | every line read (audit batch 3) | none (eligibility checked, unique response, anonymous answers hidden in results, invitations within quota) |  | contract 50 feedback scenarios |  |
| `backend-php/app/Http/AfterResponse.php` | Http | 36 | full | every line read (audit batch 2) | none |  | CompatibilityKernelTest, OriginAndProxySecurityTest, HttpFoundationTest, security probe 38/38 |  |
| `backend-php/app/Http/Controllers/Controller.php` | Http | 8 | full | every line read (audit batch 2) | none |  | CompatibilityKernelTest, OriginAndProxySecurityTest, HttpFoundationTest, security probe 38/38 |  |
| `backend-php/app/Http/Controllers/LegacyApiBridgeController.php` | Http | 25 | full | every line read (audit batch 2) | none |  | CompatibilityKernelTest, OriginAndProxySecurityTest, HttpFoundationTest, security probe 38/38 |  |
| `backend-php/app/Http/CookieJar.php` | Http | 54 | full | every line read (audit batch 2) | none |  | CompatibilityKernelTest, OriginAndProxySecurityTest, HttpFoundationTest, security probe 38/38 |  |
| `backend-php/app/Http/ErrorHandler.php` | Http | 78 | full | every line read (audit batch 2) | none |  | CompatibilityKernelTest, OriginAndProxySecurityTest, HttpFoundationTest, security probe 38/38 |  |
| `backend-php/app/Http/JsonObject.php` | Http | 26 | full | every line read (audit batch 2) | none |  | CompatibilityKernelTest, OriginAndProxySecurityTest, HttpFoundationTest, security probe 38/38 |  |
| `backend-php/app/Http/Kernel.php` | Http | 396 | full | every line read (audit batch 2) | none |  | CompatibilityKernelTest, OriginAndProxySecurityTest, HttpFoundationTest, security probe 38/38 |  |
| `backend-php/app/Http/LegacyApiResponse.php` | Http | 35 | full | every line read (audit batch 2) | none |  | CompatibilityKernelTest, OriginAndProxySecurityTest, HttpFoundationTest, security probe 38/38 |  |
| `backend-php/app/Http/Middleware/ConferenceEndedGuard.php` | Http | 51 | full | every line read (audit batch 2) | none |  | CompatibilityKernelTest, OriginAndProxySecurityTest, HttpFoundationTest, security probe 38/38 |  |
| `backend-php/app/Http/Middleware/Guards.php` | Http | 129 | full | every line read (audit batch 2) | none |  | CompatibilityKernelTest, OriginAndProxySecurityTest, HttpFoundationTest, security probe 38/38 |  |
| `backend-php/app/Http/Middleware/RateLimit.php` | Http | 170 | full | every line read (audit batch 1) | CR-1 (new limiter) | CR-1 |  | plan step 6 |
| `backend-php/app/Http/Middleware/RateLimitStore.php` | Http | 114 | earlier-full | line by line, FINAL_ENGINEERING_REVIEW.md §4 (2026-12-19) | none open (B-1 fixed there) |  | feature API suite 198/199, PHPUnit | plan steps 12, 14-16 |
| `backend-php/app/Http/Middleware/RunAfterResponse.php` | Http | 27 | full | every line read (audit batch 2) | none |  | CompatibilityKernelTest, OriginAndProxySecurityTest, HttpFoundationTest, security probe 38/38 |  |
| `backend-php/app/Http/Middleware/Validate.php` | Http | 35 | full | every line read (audit batch 2) | none |  | CompatibilityKernelTest, OriginAndProxySecurityTest, HttpFoundationTest, security probe 38/38 |  |
| `backend-php/app/Http/Output.php` | Http | 69 | full | every line read (audit batch 2) | none |  | CompatibilityKernelTest, OriginAndProxySecurityTest, HttpFoundationTest, security probe 38/38 |  |
| `backend-php/app/Http/QueryString.php` | Http | 101 | full | every line read (audit batch 2) | none |  | CompatibilityKernelTest, OriginAndProxySecurityTest, HttpFoundationTest, security probe 38/38 |  |
| `backend-php/app/Http/Req.php` | Http | 156 | full | every line read (audit batch 2) | none |  | CompatibilityKernelTest, OriginAndProxySecurityTest, HttpFoundationTest, security probe 38/38 |  |
| `backend-php/app/Http/Res.php` | Http | 93 | full | every line read (audit batch 2) | none |  | CompatibilityKernelTest, OriginAndProxySecurityTest, HttpFoundationTest, security probe 38/38 |  |
| `backend-php/app/Http/Router.php` | Http | 136 | full | every line read (audit batch 2) | none |  | CompatibilityKernelTest, OriginAndProxySecurityTest, HttpFoundationTest, security probe 38/38 |  |
| `backend-php/app/Http/Routes.php` | Http | 191 | full | every line read (audit batch 2) | none |  | CompatibilityKernelTest, OriginAndProxySecurityTest, HttpFoundationTest, security probe 38/38 |  |
| `backend-php/app/Http/TrustedOrigins.php` | Http | 80 | full | every line read (audit batch 2) | none |  | CompatibilityKernelTest, OriginAndProxySecurityTest, HttpFoundationTest, security probe 38/38 |  |
| `backend-php/app/Http/UploadError.php` | Http | 14 | full | every line read (audit batch 2) | none |  | CompatibilityKernelTest, OriginAndProxySecurityTest, HttpFoundationTest, security probe 38/38 |  |
| `backend-php/app/Http/UploadedFile.php` | Http | 22 | full | every line read (audit batch 2) | none |  | CompatibilityKernelTest, OriginAndProxySecurityTest, HttpFoundationTest, security probe 38/38 |  |
| `backend-php/app/Modules/Invitations/InvitationRoutes.php` | Invitations | 69 | full | every line read (audit batch 1) | none |  | EmailVerificationPolicyTest |  |
| `backend-php/app/Modules/Invitations/InvitationService.php` | Invitations | 204 | full | every line read (audit batch 1) | CR-3 Medium: accepting a conference invitation did not mark the address verified, so an account created by the invitation was refused 'not confirmed' at its next sign-in | CR-3: EmailVerification::markVerified in the accept transaction | contract invitations scenarios, email-verify.mjs | plan steps 6, 21 |
| `backend-php/app/Modules/Invitations/ManageInvitationService.php` | Invitations | 185 | full | every line read (audit batch 1) | none |  | EmailVerificationPolicyTest |  |
| `backend-php/app/Jobs/EmailWorker.php` | Jobs | 170 | full | every line read (audit batch 2; claim loop 2026-12-20) | DBE-5 (Informational, earlier); tick lock is per instance, jobs idempotent (SKIP LOCKED claims, row locks) |  | InternalTickTest, EmailSafetyTest | plan step 24 (bench 18) |
| `backend-php/app/Jobs/ScheduleChangeEmails.php` | Jobs | 59 | full | every line read (audit batch 2; claim loop 2026-12-20) | DBE-5 (Informational, earlier); tick lock is per instance, jobs idempotent (SKIP LOCKED claims, row locks) |  | InternalTickTest, EmailSafetyTest | plan step 24 (bench 18) |
| `backend-php/app/Jobs/SessionCleanup.php` | Jobs | 18 | earlier-full | full read 2026-12-20 (database review) | DBE-6 full-scan daily DELETE (Informational) |  |  | plan step 24 (bench 19) |
| `backend-php/app/Jobs/TickRoutes.php` | Jobs | 76 | full | every line read (audit batch 2; claim loop 2026-12-20) | DBE-5 (Informational, earlier); tick lock is per instance, jobs idempotent (SKIP LOCKED claims, row locks) |  | InternalTickTest, EmailSafetyTest | plan step 24 (bench 18) |
| `backend-php/app/Modules/Live/LiveRoutes.php` | Live | 144 | earlier-full | line by line, FINAL_ENGINEERING_REVIEW.md §4 (2026-12-19) | none open (B-1 fixed there) |  | feature API suite 198/199, PHPUnit | plan steps 12, 14-16 |
| `backend-php/app/Modules/Live/PollService.php` | Live | 315 | earlier-full | line by line, FINAL_ENGINEERING_REVIEW.md §4 (2026-12-19) | none open (B-1 fixed there) |  | feature API suite 198/199, PHPUnit | plan steps 12, 14-16 |
| `backend-php/app/Modules/Live/SessionLiveSettings.php` | Live | 94 | full | every line read (audit batch 3) | none |  | feature API suite |  |
| `backend-php/app/Modules/Me/MeRoutes.php` | Me | 120 | full | every line read (audit batch 1) | CR-2 Medium: photo_path is client-settable (PATCH /api/auth/profile), and POST/DELETE /api/me/photo deleted the previous photo_path from public storage: any public file (conference logo, speaker photo, other avatars) could be deleted by a signed-in user | CR-2: only keys under avatars/<own user id>/ are deleted | contract 31-me-photo | plan steps 6, 21 |
| `backend-php/app/Modules/Members/MemberRoutes.php` | Members | 77 | full | every line read (audit batch 3) | none (conference-scoped, locked, audited; convenor/author/attendee roles protected) |  | contract member/role-request/settings/track/deadline scenarios |  |
| `backend-php/app/Modules/Members/MemberService.php` | Members | 150 | full | every line read (audit batch 3) | none (conference-scoped, locked, audited; convenor/author/attendee roles protected) |  | contract member/role-request/settings/track/deadline scenarios |  |
| `backend-php/app/Modules/PlatformSettings/PlatformSettingsRoutes.php` | PlatformSettings | 44 | full | every line read (audit batch 3) | none |  | contract platform-settings/suggestion/post-conference/publication scenarios, verify-suggestions-effects.mjs |  |
| `backend-php/app/Modules/PlatformSettings/PlatformSettingsService.php` | PlatformSettings | 72 | full | every line read (audit batch 3) | Info: the default support_email is a hard-coded Gmail address (public contact, not a secret; owner to confirm it is the intended project mailbox) |  | contract platform-settings scenarios | owner confirmation |
| `backend-php/app/Modules/PostConference/PostConferenceRoutes.php` | PostConference | 24 | full | every line read (audit batch 3) | none |  | contract platform-settings/suggestion/post-conference/publication scenarios, verify-suggestions-effects.mjs |  |
| `backend-php/app/Modules/PostConference/PostConferenceService.php` | PostConference | 61 | full | every line read (audit batch 3) | none |  | contract platform-settings/suggestion/post-conference/publication scenarios, verify-suggestions-effects.mjs |  |
| `backend-php/app/Providers/AppServiceProvider.php` | Providers | 24 | full | every line read | none (empty provider) |  |  |  |
| `backend-php/app/Modules/Publication/PublicationRoutes.php` | Publication | 57 | full | every line read (audit batch 3) | none |  | contract platform-settings/suggestion/post-conference/publication scenarios, verify-suggestions-effects.mjs |  |
| `backend-php/app/Modules/Publication/PublicationService.php` | Publication | 93 | full | every line read (audit batch 3) | none |  | contract platform-settings/suggestion/post-conference/publication scenarios, verify-suggestions-effects.mjs |  |
| `backend-php/app/Modules/Registration/AttendanceAdmin.php` | Registration | 383 | full | every line read (2026-12-19 parts + audit batch 3 remainder) | B-1 (fixed bb73eff); none new |  | feature API suite | plan step 12 |
| `backend-php/app/Modules/Registration/AttendanceTickets.php` | Registration | 169 | earlier-full | line by line, FINAL_ENGINEERING_REVIEW.md §4 (2026-12-19) | none open (B-1 fixed there) |  | feature API suite 198/199, PHPUnit | plan steps 12, 14-16 |
| `backend-php/app/Modules/Registration/Fees.php` | Registration | 59 | full | every line read (audit batch 3) | none |  | contract registration/receipt/payment scenarios |  |
| `backend-php/app/Modules/Registration/ReceiptRoutes.php` | Registration | 46 | full | every line read (audit batch 3) | Info: bulk-confirm returns each failure's exception message (an unexpected DB error's text would reach staff); Info: the ticket resend limit (3/h) is counted without a lock |  | contract registration/receipt/payment scenarios, verify-registration-*.php |  |
| `backend-php/app/Modules/Registration/ReceiptSettingsService.php` | Registration | 72 | full | every line read (audit batch 3) | none |  | contract registration/receipt/payment scenarios |  |
| `backend-php/app/Modules/Registration/RegistrationAttendanceRoutes.php` | Registration | 131 | full | every line read (audit batch 3) | none |  | contract registration/receipt/payment scenarios |  |
| `backend-php/app/Modules/Registration/RegistrationAttendanceService.php` | Registration | 279 | earlier-full | line by line 2026-12-19; DBE-2 lookup re-read 2026-12-20 | DBE-2 non-sargable ticket-code lookup (Low) | DBE-2 fixed (7226705) | contract 121, feature API suite | plan steps 12, 21, 24 |
| `backend-php/app/Modules/Registration/RegistrationCore.php` | Registration | 235 | full | every line read (audit batch 3) | CR-11 Low: an attendee removed by the organisers could register again through POST /:id/register (only the sign-up path refused) and receive a valid ticket; Info: GET registration-categories creates the default category on first read (Node parity) | CR-11: removal check in registerInTransaction (both paths) | contract registration scenarios | plan steps 6, 21; PARITY note |
| `backend-php/app/Modules/Registration/RegistrationDirectory.php` | Registration | 97 | full | every line read (audit batch 3) | none |  | contract registration/receipt/payment scenarios |  |
| `backend-php/app/Modules/Registration/RegistrationFeeRoutes.php` | Registration | 47 | full | every line read (audit batch 3) | none |  | contract registration/receipt/payment scenarios |  |
| `backend-php/app/Modules/Registration/RegistrationFeeService.php` | Registration | 105 | full | every line read (audit batch 3) | none |  | contract registration/receipt/payment scenarios |  |
| `backend-php/app/Modules/Registration/RegistrationLifecycleRoutes.php` | Registration | 35 | full | every line read (audit batch 3) | none |  | contract registration/receipt/payment scenarios |  |
| `backend-php/app/Modules/Registration/RegistrationLifecycleService.php` | Registration | 127 | full | every line read (audit batch 3) | none |  | contract registration/receipt/payment scenarios |  |
| `backend-php/app/Modules/Registration/RegistrationPaymentRoutes.php` | Registration | 36 | full | every line read (audit batch 3) | none |  | contract registration/receipt/payment scenarios |  |
| `backend-php/app/Modules/Registration/RegistrationPaymentService.php` | Registration | 116 | full | every line read (audit batch 3) | none |  | contract registration/receipt/payment scenarios |  |
| `backend-php/app/Modules/Registration/RegistrationReceiptService.php` | Registration | 90 | full | every line read (audit batch 3) | none |  | contract registration/receipt/payment scenarios |  |
| `backend-php/app/Modules/Registration/RegistrationRoutes.php` | Registration | 65 | full | every line read (audit batch 3) | none |  | contract registration/receipt/payment scenarios |  |
| `backend-php/app/Modules/Reports/ReportRoutes.php` | Reports | 55 | full | every line read (audit batch 3; queries 2026-12-20) | DBE-4 uncapped report exports (Low, earlier); reviewer names/confidential comments only with review.read_all; formula escaping |  | contract reports scenarios | plan step 26 |
| `backend-php/app/Modules/Reports/ReportService.php` | Reports | 127 | full | every line read (audit batch 3; queries 2026-12-20) | DBE-4 uncapped report exports (Low, earlier); reviewer names/confidential comments only with review.read_all; formula escaping |  | contract reports scenarios | plan step 26 |
| `backend-php/app/Modules/Reviews/ReviewRoutes.php` | Reviews | 154 | full | every line read (audit batch 3; flows 2026-12-20) | Info: a declined/cancelled reviewer can still read the assignment detail (title, abstract, file list; downloads need an active assignment; Node parity); Info: single-reviewer manual reminders are not checked against the daily e-mail quota (remind-all is) |  | contract reviews scenarios; F1 query parity test (12-08) |  |
| `backend-php/app/Modules/Reviews/ReviewService.php` | Reviews | 699 | full | every line read (audit batch 3; flows 2026-12-20) | Info: a declined/cancelled reviewer can still read the assignment detail (title, abstract, file list; downloads need an active assignment; Node parity); Info: single-reviewer manual reminders are not checked against the daily e-mail quota (remind-all is) |  | contract reviews scenarios; F1 query parity test (12-08) |  |
| `backend-php/app/Modules/RoleRequests/RoleRequestRoutes.php` | RoleRequests | 43 | full | every line read (audit batch 3) | none (conference-scoped, locked, audited; convenor/author/attendee roles protected) |  | contract member/role-request/settings/track/deadline scenarios |  |
| `backend-php/app/Modules/RoleRequests/RoleRequestService.php` | RoleRequests | 174 | full | every line read (audit batch 3) | none (conference-scoped, locked, audited; convenor/author/attendee roles protected) |  | contract member/role-request/settings/track/deadline scenarios |  |
| `backend-php/app/Modules/Schedule/ProgrammePdf.php` | Schedule | 67 | full | every line read (audit batch 3) | none (ICS text escaped; feed needs 64-hex token; public views use the published schedule without online links; PDF strings escaped) |  | contract agenda/feed/session-timer/programme PDF scenarios |  |
| `backend-php/app/Modules/Schedule/ScheduleRoutes.php` | Schedule | 87 | full | every line read (audit batch 3) | CR-16 Low (cross-conference isolation): a session could reference another conference's time slot (slot FK not scoped by conference); CR-17 Low/Medium (authorization): a session chair could mark presentations of other sessions as presented/absent (route checked the path session, the service ignored it), which moves papers to 'presented' | CR-16: slot must belong to the conference; CR-17: presentation must belong to the authorised session | contract 90-schedule-resources, 149 session attendance | plan steps 6, 21 |
| `backend-php/app/Modules/Schedule/ScheduleService.php` | Schedule | 555 | full | every line read (audit batch 3) | CR-16 Low (cross-conference isolation): a session could reference another conference's time slot (slot FK not scoped by conference); CR-17 Low/Medium (authorization): a session chair could mark presentations of other sessions as presented/absent (route checked the path session, the service ignored it), which moves papers to 'presented' | CR-16: slot must belong to the conference; CR-17: presentation must belong to the authorised session | contract 90-schedule-resources, 149 session attendance | plan steps 6, 21 |
| `backend-php/app/Modules/SessionTimer/SessionTimerRoutes.php` | SessionTimer | 29 | full | every line read (audit batch 3) | none (ICS text escaped; feed needs 64-hex token; public views use the published schedule without online links; PDF strings escaped) |  | contract agenda/feed/session-timer/programme PDF scenarios |  |
| `backend-php/app/Modules/SessionTimer/SessionTimerService.php` | SessionTimer | 49 | full | every line read (audit batch 3) | none (ICS text escaped; feed needs 64-hex token; public views use the published schedule without online links; PDF strings escaped) |  | contract agenda/feed/session-timer/programme PDF scenarios |  |
| `backend-php/app/Modules/Settings/SettingsRoutes.php` | Settings | 68 | full | every line read (audit batch 3) | none (conference-scoped, locked, audited; convenor/author/attendee roles protected) |  | contract member/role-request/settings/track/deadline scenarios |  |
| `backend-php/app/Modules/Settings/SettingsService.php` | Settings | 74 | full | every line read (audit batch 3) | none (conference-scoped, locked, audited; convenor/author/attendee roles protected) |  | contract member/role-request/settings/track/deadline scenarios |  |
| `backend-php/app/Modules/Speakers/SpeakerRoutes.php` | Speakers | 64 | full | every line read (audit batch 3) | none (photos/logos under server keys; scoped and locked) |  | contract speaker/supporter scenarios |  |
| `backend-php/app/Modules/Speakers/SpeakerService.php` | Speakers | 121 | full | every line read (audit batch 3) | none (photos/logos under server keys; scoped and locked) |  | contract speaker/supporter scenarios |  |
| `backend-php/app/Storage/FileSend.php` | Storage | 108 | full | every line read (audit batch 2) | none (keys checked by assertSafeKey in every driver call; public area holds only re-encoded raster images; private files private, no-store) |  | contract file scenarios, security probe |  |
| `backend-php/app/Storage/ImageOrientation.php` | Storage | 111 | full | every line read (audit batch 2) | none (keys checked by assertSafeKey in every driver call; public area holds only re-encoded raster images; private files private, no-store) |  | contract file scenarios, security probe |  |
| `backend-php/app/Storage/LocalDriver.php` | Storage | 88 | full | every line read (audit batch 2) | none (keys checked by assertSafeKey in every driver call; public area holds only re-encoded raster images; private files private, no-store) |  | contract file scenarios, security probe |  |
| `backend-php/app/Storage/PublicImage.php` | Storage | 43 | full | every line read (audit batch 2) | none (keys checked by assertSafeKey in every driver call; public area holds only re-encoded raster images; private files private, no-store) |  | contract file scenarios, security probe |  |
| `backend-php/app/Storage/RasterImage.php` | Storage | 75 | full | every line read (audit batch 2) | CR-8 Medium (availability): images up to 268M pixels were decoded by GD (~4 B/pixel in PHP memory); a tiny high-compression PNG pushed a worker to memory_limit 512M and two concurrent uploads exceeded the 640 MB container (any signed-in user via /api/me/photo) | CR-8: refuse > 25 MP from the header before decoding | RasterImagePixelLimitTest, contract 31-me-photo | plan step 6; PARITY note |
| `backend-php/app/Storage/S3Driver.php` | Storage | 113 | full | every line read (audit batch 2) | none (keys checked by assertSafeKey in every driver call; public area holds only re-encoded raster images; private files private, no-store) |  | contract file scenarios, security probe |  |
| `backend-php/app/Storage/Storage.php` | Storage | 104 | full | every line read (audit batch 2) | none (keys checked by assertSafeKey in every driver call; public area holds only re-encoded raster images; private files private, no-store) |  | contract file scenarios, security probe |  |
| `backend-php/app/Storage/StorageDriver.php` | Storage | 24 | full | every line read (audit batch 2) | none (keys checked by assertSafeKey in every driver call; public area holds only re-encoded raster images; private files private, no-store) |  | contract file scenarios, security probe |  |
| `backend-php/app/Storage/StoredObject.php` | Storage | 26 | full | every line read (audit batch 2) | none (keys checked by assertSafeKey in every driver call; public area holds only re-encoded raster images; private files private, no-store) |  | contract file scenarios, security probe |  |
| `backend-php/app/Modules/Submissions/DeadlineWindow.php` | Submissions | 39 | full | every line read (audit batch 3) | none (magic-byte sniffing, server-generated private keys, versioning under lock, reviewer access only with an active assignment, anonymised names in blind modes) |  | contract 71-submission-files (concurrent uploads) |  |
| `backend-php/app/Modules/Submissions/DocumentMetadata.php` | Submissions | 137 | full | every line read (audit batch 3) | CR-10 Low/Medium (availability): Office metadata stripping decompressed every XML part into memory without a size check (zip bomb from an author upload) | CR-10: refuse documents with a part > 64 MB before reading | contract submission-files scenarios | plan steps 6, 21 |
| `backend-php/app/Modules/Submissions/SubmissionAuthors.php` | Submissions | 145 | full | every line read (audit batch 3) | none (magic-byte sniffing, server-generated private keys, versioning under lock, reviewer access only with an active assignment, anonymised names in blind modes) |  | contract 71-submission-files (concurrent uploads) |  |
| `backend-php/app/Modules/Submissions/SubmissionFileTypes.php` | Submissions | 65 | full | every line read (audit batch 3) | none (magic-byte sniffing, server-generated private keys, versioning under lock, reviewer access only with an active assignment, anonymised names in blind modes) |  | contract 71-submission-files (concurrent uploads) |  |
| `backend-php/app/Modules/Submissions/SubmissionFiles.php` | Submissions | 158 | full | every line read (audit batch 3) | none (magic-byte sniffing, server-generated private keys, versioning under lock, reviewer access only with an active assignment, anonymised names in blind modes) |  | contract 71-submission-files (concurrent uploads) |  |
| `backend-php/app/Modules/Submissions/SubmissionRoutes.php` | Submissions | 112 | full | every line read (audit batch 3) | none (magic-byte sniffing, server-generated private keys, versioning under lock, reviewer access only with an active assignment, anonymised names in blind modes) |  | contract 71-submission-files (concurrent uploads) |  |
| `backend-php/app/Modules/Submissions/SubmissionService.php` | Submissions | 403 | full | every line read (audit batch 3) | CR-9 Low (race): the per-author submission limit was counted without a lock, so simultaneous creates could exceed it; Info: review comments are shown to authors as soon as submitted when authors_see_review_comments (product setting, Node parity) | CR-9: author row locked (FOR UPDATE) before counting | contract submissions scenarios | plan steps 6, 21 |
| `backend-php/app/Modules/Suggestions/SuggestionRoutes.php` | Suggestions | 76 | full | every line read (audit batch 3) | none |  | contract platform-settings/suggestion/post-conference/publication scenarios, verify-suggestions-effects.mjs |  |
| `backend-php/app/Modules/Suggestions/SuggestionService.php` | Suggestions | 124 | full | every line read (audit batch 3) | none |  | contract platform-settings/suggestion/post-conference/publication scenarios, verify-suggestions-effects.mjs |  |
| `backend-php/app/Support/Audit.php` | Support | 43 | full | every line read (audit batch 2) | none (CSV formula escaping, random tokens, constant-time compare) |  | PHPUnit, contract |  |
| `backend-php/app/Support/ConferenceEnded.php` | Support | 52 | full | every line read (audit batch 2) | CR-7 Info: a conference 'ends' at 24:00 Asia/Kathmandu on end_date, not in its own timezone (documented product rule, same in Node and src/lib/conferenceEnded.ts); affects only non-Nepal conferences on their last day |  | contract post-conference scenarios | owner decision if non-Nepal conferences are hosted |
| `backend-php/app/Support/Crypto.php` | Support | 90 | full | every line read (audit batch 2) | none (CSV formula escaping, random tokens, constant-time compare) |  | PHPUnit, contract |  |
| `backend-php/app/Support/Csv.php` | Support | 28 | full | every line read (audit batch 2) | none (CSV formula escaping, random tokens, constant-time compare) |  | PHPUnit, contract |  |
| `backend-php/app/Support/DateInput.php` | Support | 35 | full | every line read (audit batch 2) | none (CSV formula escaping, random tokens, constant-time compare) |  | PHPUnit, contract |  |
| `backend-php/app/Support/LiveCache.php` | Support | 123 | full | every line read (2026-12-19 error paths, 2026-12-20 keys/TTL, audit batch 3 remainder) | none (fails open to MySQL; per-conference key namespaces; stampede lock) |  | LiveCacheTest | plan step 9 (real Redis) |
| `backend-php/app/Support/LiveCacheStore.php` | Support | 14 | full | every line read (audit batch 2) | none (CSV formula escaping, random tokens, constant-time compare) |  | PHPUnit, contract |  |
| `backend-php/app/Support/Log.php` | Support | 40 | full | every line read (audit batch 2) | none (CSV formula escaping, random tokens, constant-time compare) |  | PHPUnit, contract |  |
| `backend-php/app/Support/MemoryLiveCacheStore.php` | Support | 56 | full | every line read (audit batch 2) | none (CSV formula escaping, random tokens, constant-time compare) |  | PHPUnit, contract |  |
| `backend-php/app/Support/Notifications.php` | Support | 33 | full | every line read (audit batch 2) | none (CSV formula escaping, random tokens, constant-time compare) |  | PHPUnit, contract |  |
| `backend-php/app/Support/Phone.php` | Support | 22 | full | every line read (audit batch 2) | none (CSV formula escaping, random tokens, constant-time compare) |  | PHPUnit, contract |  |
| `backend-php/app/Support/RedisLiveCacheStore.php` | Support | 41 | full | every line read (audit batch 2) | none (CSV formula escaping, random tokens, constant-time compare) |  | PHPUnit, contract |  |
| `backend-php/app/Support/SharedCache.php` | Support | 45 | full | every line read (audit batch 2) | none (CSV formula escaping, random tokens, constant-time compare) |  | PHPUnit, contract |  |
| `backend-php/app/Support/Timezone.php` | Support | 75 | full | every line read (audit batch 2) | none (CSV formula escaping, random tokens, constant-time compare) |  | PHPUnit, contract |  |
| `backend-php/app/Modules/Supporters/SupporterRoutes.php` | Supporters | 66 | full | every line read (audit batch 3) | none (photos/logos under server keys; scoped and locked) |  | contract speaker/supporter scenarios |  |
| `backend-php/app/Modules/Supporters/SupporterService.php` | Supporters | 127 | full | every line read (audit batch 3) | none (photos/logos under server keys; scoped and locked) |  | contract speaker/supporter scenarios |  |
| `backend-php/app/Modules/Tracks/TrackRoutes.php` | Tracks | 50 | full | every line read (audit batch 3) | none (conference-scoped, locked, audited; convenor/author/attendee roles protected) |  | contract member/role-request/settings/track/deadline scenarios |  |
| `backend-php/app/Modules/Tracks/TrackService.php` | Tracks | 113 | full | every line read (audit batch 3) | none (conference-scoped, locked, audited; convenor/author/attendee roles protected) |  | contract member/role-request/settings/track/deadline scenarios |  |
| `backend-php/app/Validation/AnySchema.php` | Validation | 20 | full | every line read (audit batch 2) | none; ObjectSchema drops undeclared keys (mass-assignment safe); Z::any() passes values through (checked per use in modules) |  | PHPUnit validation/contract schema parity |  |
| `backend-php/app/Validation/ArraySchema.php` | Validation | 78 | full | every line read (audit batch 2) | none; ObjectSchema drops undeclared keys (mass-assignment safe); Z::any() passes values through (checked per use in modules) |  | PHPUnit validation/contract schema parity |  |
| `backend-php/app/Validation/BooleanSchema.php` | Validation | 23 | full | every line read (audit batch 2) | none; ObjectSchema drops undeclared keys (mass-assignment safe); Z::any() passes values through (checked per use in modules) |  | PHPUnit validation/contract schema parity |  |
| `backend-php/app/Validation/CatchSchema.php` | Validation | 26 | full | every line read (audit batch 2) | none; ObjectSchema drops undeclared keys (mass-assignment safe); Z::any() passes values through (checked per use in modules) |  | PHPUnit validation/contract schema parity |  |
| `backend-php/app/Validation/DefaultSchema.php` | Validation | 27 | full | every line read (audit batch 2) | none; ObjectSchema drops undeclared keys (mass-assignment safe); Z::any() passes values through (checked per use in modules) |  | PHPUnit validation/contract schema parity |  |
| `backend-php/app/Validation/EnumSchema.php` | Validation | 24 | full | every line read (audit batch 2) | none; ObjectSchema drops undeclared keys (mass-assignment safe); Z::any() passes values through (checked per use in modules) |  | PHPUnit validation/contract schema parity |  |
| `backend-php/app/Validation/Messages.php` | Validation | 115 | targeted | issue-message formatting read (forIssue, parsedType) | none |  | contract error-shape comparisons |  |
| `backend-php/app/Validation/NullableSchema.php` | Validation | 23 | full | every line read (audit batch 2) | none; ObjectSchema drops undeclared keys (mass-assignment safe); Z::any() passes values through (checked per use in modules) |  | PHPUnit validation/contract schema parity |  |
| `backend-php/app/Validation/NumberSchema.php` | Validation | 106 | full | every line read (audit batch 2) | none; ObjectSchema drops undeclared keys (mass-assignment safe); Z::any() passes values through (checked per use in modules) |  | PHPUnit validation/contract schema parity |  |
| `backend-php/app/Validation/ObjectSchema.php` | Validation | 105 | full | every line read (audit batch 2) | none; ObjectSchema drops undeclared keys (mass-assignment safe); Z::any() passes values through (checked per use in modules) |  | PHPUnit validation/contract schema parity |  |
| `backend-php/app/Validation/OptionalSchema.php` | Validation | 28 | full | every line read (audit batch 2) | none; ObjectSchema drops undeclared keys (mass-assignment safe); Z::any() passes values through (checked per use in modules) |  | PHPUnit validation/contract schema parity |  |
| `backend-php/app/Validation/Payload.php` | Validation | 52 | full | every line read (audit batch 2) | none; ObjectSchema drops undeclared keys (mass-assignment safe); Z::any() passes values through (checked per use in modules) |  | PHPUnit validation/contract schema parity |  |
| `backend-php/app/Validation/PipeSchema.php` | Validation | 29 | full | every line read (audit batch 2) | none; ObjectSchema drops undeclared keys (mass-assignment safe); Z::any() passes values through (checked per use in modules) |  | PHPUnit validation/contract schema parity |  |
| `backend-php/app/Validation/Schema.php` | Validation | 173 | full | every line read (audit batch 2) | none; ObjectSchema drops undeclared keys (mass-assignment safe); Z::any() passes values through (checked per use in modules) |  | PHPUnit validation/contract schema parity |  |
| `backend-php/app/Validation/StringSchema.php` | Validation | 185 | full | every line read (audit batch 2) | none; ObjectSchema drops undeclared keys (mass-assignment safe); Z::any() passes values through (checked per use in modules) |  | PHPUnit validation/contract schema parity |  |
| `backend-php/app/Validation/TransformSchema.php` | Validation | 29 | full | every line read (audit batch 2) | none; ObjectSchema drops undeclared keys (mass-assignment safe); Z::any() passes values through (checked per use in modules) |  | PHPUnit validation/contract schema parity |  |
| `backend-php/app/Validation/UnionSchema.php` | Validation | 49 | full | every line read (audit batch 2) | none; ObjectSchema drops undeclared keys (mass-assignment safe); Z::any() passes values through (checked per use in modules) |  | PHPUnit validation/contract schema parity |  |
| `backend-php/app/Validation/Z.php` | Validation | 113 | full | every line read (audit batch 2) | none; ObjectSchema drops undeclared keys (mass-assignment safe); Z::any() passes values through (checked per use in modules) |  | PHPUnit validation/contract schema parity |  |
| `backend-php/.editorconfig` | bootstrap / config / entry | 18 | targeted | scanned: stock Laravel config; debug default false; secrets only from env | none |  |  |  |
| `backend-php/.env.example` | bootstrap / config / entry | 118 | targeted | scanned: stock Laravel config; debug default false; secrets only from env | none |  |  |  |
| `backend-php/.gitattributes` | bootstrap / config / entry | 11 | targeted | scanned: stock Laravel config; debug default false; secrets only from env | none |  |  |  |
| `backend-php/artisan` | bootstrap / config / entry | 18 | targeted | scanned: stock Laravel config; debug default false; secrets only from env | none |  |  |  |
| `backend-php/bootstrap/app.php` | bootstrap / config / entry | 74 | full | every line read (audit batch 2) | none (Laravel session/CSRF/cookie middleware removed on purpose; the compatibility kernel owns them; exceptions rendered by it, so APP_DEBUG cannot leak) |  | CompatibilityKernelTest |  |
| `backend-php/bootstrap/providers.php` | bootstrap / config / entry | 7 | full | every line read (audit batch 2) | none (Laravel session/CSRF/cookie middleware removed on purpose; the compatibility kernel owns them; exceptions rendered by it, so APP_DEBUG cannot leak) |  | CompatibilityKernelTest |  |
| `backend-php/composer.json` | bootstrap / config / entry | 91 | targeted | scanned: stock Laravel config; debug default false; secrets only from env | none |  |  |  |
| `backend-php/config/app.php` | bootstrap / config / entry | 126 | targeted | scanned: stock Laravel config; debug default false; secrets only from env | none |  |  |  |
| `backend-php/config/auth.php` | bootstrap / config / entry | 117 | targeted | scanned: stock Laravel config; debug default false; secrets only from env | none |  |  |  |
| `backend-php/config/cache.php` | bootstrap / config / entry | 117 | targeted | scanned: stock Laravel config; debug default false; secrets only from env | none |  |  |  |
| `backend-php/config/database.php` | bootstrap / config / entry | 184 | targeted | scanned: stock Laravel config; debug default false; secrets only from env | none |  |  |  |
| `backend-php/config/filesystems.php` | bootstrap / config / entry | 80 | targeted | scanned: stock Laravel config; debug default false; secrets only from env | none |  |  |  |
| `backend-php/config/logging.php` | bootstrap / config / entry | 132 | targeted | scanned: stock Laravel config; debug default false; secrets only from env | none |  |  |  |
| `backend-php/config/mail.php` | bootstrap / config / entry | 118 | targeted | scanned: stock Laravel config; debug default false; secrets only from env | none |  |  |  |
| `backend-php/config/queue.php` | bootstrap / config / entry | 129 | targeted | scanned: stock Laravel config; debug default false; secrets only from env | none |  |  |  |
| `backend-php/config/services.php` | bootstrap / config / entry | 38 | targeted | scanned: stock Laravel config; debug default false; secrets only from env | none |  |  |  |
| `backend-php/config/session.php` | bootstrap / config / entry | 217 | targeted | scanned: stock Laravel config; debug default false; secrets only from env | none |  |  |  |
| `backend-php/public/.htaccess` | bootstrap / config / entry | 25 | full | every line read (audit batch 2) | none (Laravel session/CSRF/cookie middleware removed on purpose; the compatibility kernel owns them; exceptions rendered by it, so APP_DEBUG cannot leak) |  | CompatibilityKernelTest |  |
| `backend-php/public/index.php` | bootstrap / config / entry | 12 | full | every line read (audit batch 2) | none (Laravel session/CSRF/cookie middleware removed on purpose; the compatibility kernel owns them; exceptions rendered by it, so APP_DEBUG cannot leak) |  | CompatibilityKernelTest |  |
| `backend-php/routes/console.php` | bootstrap / config / entry | 277 | targeted | operator commands read (database confirmation, hidden password prompt, test-mode refusal); worker loop read 2026-12-20 | none |  | SuperAdminPasswordPolicyTest |  |
| `backend-php/routes/web.php` | bootstrap / config / entry | 13 | full | every line read (audit batch 2) | none (Laravel session/CSRF/cookie middleware removed on purpose; the compatibility kernel owns them; exceptions rendered by it, so APP_DEBUG cannot leak) |  | CompatibilityKernelTest |  |

### frontend (261 files)

| File | Module | Lines | Status | Method | Issues discovered | Fixes applied | Related tests | Pending verification |
|---|---|---:|---|---|---|---|---|---|
| `index.html` | app shell | 40 | not-reviewed |  |  |  |  |  |
| `src/App.tsx` | app shell | 288 | targeted | route table read (every portal behind a guard; public pages listed) | none |  | e2e |  |
| `src/index.css` | app shell | 617 | not-reviewed |  |  |  |  |  |
| `src/main.tsx` | app shell | 34 | full | every line read (audit batch 4) | none (display guards only; the server enforces every permission; idle sign-out cleans up listeners/timers; next= limited to /super-admin) |  | e2e super-admin, Vitest superAdminGuard |  |
| `src/vite-env.d.ts` | app shell | 9 | not-reviewed |  |  |  |  |  |
| `src/components/AppShell.tsx` | components | 432 | targeted | risk sinks read in context (React elements only; JSON-LD serialised by lib/jsonLd; window.open sets opener=null; storage holds UI preferences/timer state only; page_url shown as text) | none |  | e2e |  |
| `src/components/AppShellSkeleton.tsx` | components | 36 | not-reviewed |  |  |  |  |  |
| `src/components/Avatar.tsx` | components | 28 | not-reviewed |  |  |  |  |  |
| `src/components/CommandPalette.tsx` | components | 188 | not-reviewed |  |  |  |  |  |
| `src/components/ConferenceBadgeAnimation.tsx` | components | 344 | not-reviewed |  |  |  |  |  |
| `src/components/ConferenceEndedNotice.tsx` | components | 11 | not-reviewed |  |  |  |  |  |
| `src/components/ConferenceSwitcher.tsx` | components | 190 | targeted | risk sinks read in context (React elements only; JSON-LD serialised by lib/jsonLd; window.open sets opener=null; storage holds UI preferences/timer state only; page_url shown as text) | none |  | e2e |  |
| `src/components/EmailLogTab.tsx` | components | 740 | targeted | risk sinks read in context: e-mail previews are sandbox='' srcDoc iframes; PDF preview is a re-typed blob; map iframe is a staff-set https URL (cross-origin, no sandbox: Info) | Info: the venue map iframe has no sandbox attribute (location_map_url is https-only and set by the convenor) |  | e2e |  |
| `src/components/ErrorBoundary.tsx` | components | 58 | not-reviewed |  |  |  |  |  |
| `src/components/FileViewerModal.tsx` | components | 133 | full | every line read (audit batch 4) | CR-21 Medium (stored XSS, one click): docx-preview copied every hyperlink target of an author's Word file into href outside React; with no script-src in the page CSP a javascript: link ran in the convenor's/reviewer's session when clicked. PDFs are re-typed application/pdf, images use <img> | CR-21: only http(s)/mailto/# links kept, external links open without opener | docxLinks.test.ts | plan steps 2-4, 14-16 (manual: preview a DOCX with a javascript: link) |
| `src/components/HelpMenu.tsx` | components | 71 | not-reviewed |  |  |  |  |  |
| `src/components/ImageUpload.tsx` | components | 294 | targeted | upload/remove requests, size/type checks, preview URL lifecycle read | CR-24 Low (admin view-as): the only two writes outside the API client did not send X-Admin-View-As, so an administrator in read-only 'View as' could change or remove images; Info: they do not clear the 20 s GET cache | CR-24: view-as header added to both requests | e2e admin view-as | plan steps 2-4, 14 |
| `src/components/Markdown.tsx` | components | 76 | targeted | risk sinks read in context (React elements only; JSON-LD serialised by lib/jsonLd; window.open sets opener=null; storage holds UI preferences/timer state only; page_url shown as text) | none |  | e2e |  |
| `src/components/NotificationBell.tsx` | components | 152 | not-reviewed |  |  |  |  |  |
| `src/components/PageLoading.tsx` | components | 10 | not-reviewed |  |  |  |  |  |
| `src/components/PlatformAnalyticsTab.tsx` | components | 151 | not-reviewed |  |  |  |  |  |
| `src/components/PortalHeader.tsx` | components | 141 | not-reviewed |  |  |  |  |  |
| `src/components/ProtectedRoute.tsx` | components | 55 | full | every line read (audit batch 4) | none (display guards only; the server enforces every permission; idle sign-out cleans up listeners/timers; next= limited to /super-admin) |  | e2e super-admin, Vitest superAdminGuard |  |
| `src/components/SafeImage.tsx` | components | 41 | not-reviewed |  |  |  |  |  |
| `src/components/ScrollToTop.tsx` | components | 18 | not-reviewed |  |  |  |  |  |
| `src/components/SessionExpiredNotice.tsx` | components | 66 | not-reviewed |  |  |  |  |  |
| `src/components/SlowRequestBanner.tsx` | components | 27 | not-reviewed |  |  |  |  |  |
| `src/components/SuggestionsAdminTab.tsx` | components | 468 | targeted | risk sinks read in context (React elements only; JSON-LD serialised by lib/jsonLd; window.open sets opener=null; storage holds UI preferences/timer state only; page_url shown as text) | none |  | e2e |  |
| `src/components/SuperAdminRoute.tsx` | components | 246 | full | every line read (audit batch 4) | none (display guards only; the server enforces every permission; idle sign-out cleans up listeners/timers; next= limited to /super-admin) |  | e2e super-admin, Vitest superAdminGuard |  |
| `src/components/abstractBook/usePublicAbstractBook.ts` | components | 28 | not-reviewed |  |  |  |  |  |
| `src/components/agenda/StarButton.tsx` | components | 46 | not-reviewed |  |  |  |  |  |
| `src/components/agenda/useAgendaStars.ts` | components | 65 | not-reviewed |  |  |  |  |  |
| `src/components/analytics/ChartPrimitives.tsx` | components | 199 | not-reviewed |  |  |  |  |  |
| `src/components/attendance/AttendanceDashboard.tsx` | components | 32 | not-reviewed |  |  |  |  |  |
| `src/components/attendance/AttendanceInsights.tsx` | components | 451 | not-reviewed |  |  |  |  |  |
| `src/components/attendance/CheckInPanel.tsx` | components | 807 | earlier-full | line by line 2026-12-19 (F-1 fixed there) | F-1 camera left on (fixed bb73eff) | F-1 | e2e checkinMethods | plan steps 2-4, 14-16, 20 |
| `src/components/attendance/FeesSection.tsx` | components | 257 | not-reviewed |  |  |  |  |  |
| `src/components/attendance/PaymentSettingsSection.tsx` | components | 133 | not-reviewed |  |  |  |  |  |
| `src/components/attendance/PaymentsModal.tsx` | components | 258 | not-reviewed |  |  |  |  |  |
| `src/components/attendance/PrintBadgesPanel.tsx` | components | 184 | not-reviewed |  |  |  |  |  |
| `src/components/attendance/RecentCheckins.tsx` | components | 54 | not-reviewed |  |  |  |  |  |
| `src/components/attendance/RegistrationsList.tsx` | components | 491 | not-reviewed |  |  |  |  |  |
| `src/components/audience/AcceptedAbstractsList.tsx` | components | 126 | not-reviewed |  |  |  |  |  |
| `src/components/audience/CertificateProgressCard.tsx` | components | 91 | not-reviewed |  |  |  |  |  |
| `src/components/audience/PublicAcceptedAbstracts.tsx` | components | 35 | not-reviewed |  |  |  |  |  |
| `src/components/auth/AudienceCategoryPicker.tsx` | components | 144 | not-reviewed |  |  |  |  |  |
| `src/components/auth/AuthShell.tsx` | components | 87 | not-reviewed |  |  |  |  |  |
| `src/components/auth/ConferenceAuthShell.tsx` | components | 354 | not-reviewed |  |  |  |  |  |
| `src/components/auth/ConferenceChooser.tsx` | components | 169 | not-reviewed |  |  |  |  |  |
| `src/components/auth/SignInForm.tsx` | components | 172 | not-reviewed |  |  |  |  |  |
| `src/components/auth/SignUpForm.tsx` | components | 549 | not-reviewed |  |  |  |  |  |
| `src/components/feedback/GiveFeedbackCard.tsx` | components | 36 | not-reviewed |  |  |  |  |  |
| `src/components/feedback/useMyFeedback.ts` | components | 34 | not-reviewed |  |  |  |  |  |
| `src/components/landing/BackToTopButton.tsx` | components | 34 | not-reviewed |  |  |  |  |  |
| `src/components/landing/FaqAccordion.tsx` | components | 55 | not-reviewed |  |  |  |  |  |
| `src/components/landing/LandingFooter.tsx` | components | 143 | not-reviewed |  |  |  |  |  |
| `src/components/landing/LandingHeader.tsx` | components | 168 | not-reviewed |  |  |  |  |  |
| `src/components/landing/Reveal.tsx` | components | 102 | not-reviewed |  |  |  |  |  |
| `src/components/landing/SuggestionBox.tsx` | components | 211 | not-reviewed |  |  |  |  |  |
| `src/components/landing/home/CommunitySection.tsx` | components | 104 | not-reviewed |  |  |  |  |  |
| `src/components/landing/home/ConferenceDiscovery.tsx` | components | 328 | targeted | risk sinks read in context (React elements only; JSON-LD serialised by lib/jsonLd; window.open sets opener=null; storage holds UI preferences/timer state only; page_url shown as text) | none |  | e2e |  |
| `src/components/landing/home/ContactSection.tsx` | components | 79 | not-reviewed |  |  |  |  |  |
| `src/components/landing/home/HomeHero.tsx` | components | 312 | not-reviewed |  |  |  |  |  |
| `src/components/landing/home/JourneyTimeline.tsx` | components | 116 | not-reviewed |  |  |  |  |  |
| `src/components/landing/home/NewsAndDates.tsx` | components | 126 | not-reviewed |  |  |  |  |  |
| `src/components/landing/home/ProductShowcase.tsx` | components | 259 | not-reviewed |  |  |  |  |  |
| `src/components/landing/home/RolesSection.tsx` | components | 170 | not-reviewed |  |  |  |  |  |
| `src/components/landing/home/homeData.ts` | components | 134 | not-reviewed |  |  |  |  |  |
| `src/components/live/PollManager.tsx` | components | 247 | earlier-partial | 2026-12-19 moderation/poll forms (depth not recorded) |  |  | e2e conferenceFeatures | line-by-line read |
| `src/components/submissions/AudienceConsentCard.tsx` | components | 85 | not-reviewed |  |  |  |  |  |
| `src/components/superAdminGuard.ts` | components | 46 | full | every line read (audit batch 4) | none (display guards only; the server enforces every permission; idle sign-out cleans up listeners/timers; next= limited to /super-admin) |  | e2e super-admin, Vitest superAdminGuard |  |
| `src/components/ui/Alert.tsx` | components | 33 | not-reviewed |  |  |  |  |  |
| `src/components/ui/Badge.tsx` | components | 20 | not-reviewed |  |  |  |  |  |
| `src/components/ui/Button.tsx` | components | 84 | not-reviewed |  |  |  |  |  |
| `src/components/ui/Card.tsx` | components | 29 | not-reviewed |  |  |  |  |  |
| `src/components/ui/DataTable.tsx` | components | 767 | targeted | risk sinks read in context (React elements only; JSON-LD serialised by lib/jsonLd; window.open sets opener=null; storage holds UI preferences/timer state only; page_url shown as text) | none |  | e2e |  |
| `src/components/ui/EmptyState.tsx` | components | 58 | not-reviewed |  |  |  |  |  |
| `src/components/ui/FormField.tsx` | components | 70 | not-reviewed |  |  |  |  |  |
| `src/components/ui/Icon.tsx` | components | 31 | not-reviewed |  |  |  |  |  |
| `src/components/ui/Input.tsx` | components | 88 | not-reviewed |  |  |  |  |  |
| `src/components/ui/Menu.tsx` | components | 222 | not-reviewed |  |  |  |  |  |
| `src/components/ui/Modal.tsx` | components | 213 | not-reviewed |  |  |  |  |  |
| `src/components/ui/PageHeader.tsx` | components | 23 | not-reviewed |  |  |  |  |  |
| `src/components/ui/PasswordInput.tsx` | components | 43 | not-reviewed |  |  |  |  |  |
| `src/components/ui/Popover.tsx` | components | 101 | not-reviewed |  |  |  |  |  |
| `src/components/ui/Spinner.tsx` | components | 37 | not-reviewed |  |  |  |  |  |
| `src/components/ui/StatCard.tsx` | components | 80 | not-reviewed |  |  |  |  |  |
| `src/components/ui/Table.tsx` | components | 135 | not-reviewed |  |  |  |  |  |
| `src/components/ui/Tabs.tsx` | components | 49 | not-reviewed |  |  |  |  |  |
| `src/components/ui/Toast.tsx` | components | 92 | not-reviewed |  |  |  |  |  |
| `src/components/ui/Tooltip.tsx` | components | 80 | not-reviewed |  |  |  |  |  |
| `src/components/ui/UploadProgress.tsx` | components | 39 | not-reviewed |  |  |  |  |  |
| `src/components/ui/dismissGuard.ts` | components | 19 | not-reviewed |  |  |  |  |  |
| `src/components/ui/icons.tsx` | components | 54 | not-reviewed |  |  |  |  |  |
| `src/components/ui/index.ts` | components | 22 | not-reviewed |  |  |  |  |  |
| `src/components/ui/overlay.ts` | components | 222 | not-reviewed |  |  |  |  |  |
| `src/content/site.ts` | content | 217 | not-reviewed |  |  |  |  |  |
| `src/content/team.ts` | content | 26 | not-reviewed |  |  |  |  |  |
| `src/lib/adminViewAsContext.tsx` | lib | 17 | full | every line read (audit batch 4) | none (effects cancel their requests; object URLs revoked; meta tag removed on unmount) |  | Vitest unit tests |  |
| `src/lib/api.ts` | lib | 300 | full | every line read (audit batch 4) | none (cookies only, no tokens in JS; view-as header on every write incl. uploads; GET cache cleared on every write, sign-in/out and 401; markdown links restricted to http(s)/mailto; JSON-LD escaped) |  | Vitest api/markdown/jsonLd tests | plan steps 2-4 |
| `src/lib/audienceFiles.ts` | lib | 23 | full | every line read (audit batch 4) | none (effects cancel their requests; object URLs revoked; meta tag removed on unmount) |  | Vitest unit tests |  |
| `src/lib/audienceProgramme.ts` | lib | 77 | full | every line read (audit batch 4) | Info: dates are shown in Asia/Kathmandu by design (CR-7, platform rule) |  | Vitest datetime tests |  |
| `src/lib/authContext.tsx` | lib | 188 | full | every line read (audit batch 4) | CR-22 Low (privacy, shared devices): signing out left the offline ticket copy (QR check-in credential, name, e-mail) in localStorage; the next person opening that ticket page saw/used it | CR-22: sign-out removes every saved ticket (forgetSavedTickets) | forgetSavedTickets.test.ts | plan steps 2-4 |
| `src/lib/certificateProgress.ts` | lib | 37 | full | every line read (audit batch 4) | Info: dates are shown in Asia/Kathmandu by design (CR-7, platform rule) |  | Vitest datetime tests |  |
| `src/lib/chartTheme.ts` | lib | 54 | full | every line read (audit batch 4) | none (effects cancel their requests; object URLs revoked; meta tag removed on unmount) |  | Vitest unit tests |  |
| `src/lib/color.ts` | lib | 106 | full | every line read (audit batch 4) | none (effects cancel their requests; object URLs revoked; meta tag removed on unmount) |  | Vitest unit tests |  |
| `src/lib/conferenceEnded.ts` | lib | 22 | full | every line read (audit batch 4) | Info: dates are shown in Asia/Kathmandu by design (CR-7, platform rule) |  | Vitest datetime tests |  |
| `src/lib/conferenceEndedContext.tsx` | lib | 31 | full | every line read (audit batch 4) | none (effects cancel their requests; object URLs revoked; meta tag removed on unmount) |  | Vitest unit tests |  |
| `src/lib/countries.ts` | lib | 174 | targeted | logic read (display truncated at ~60 lines; tails are lookup tables/types) | none |  | Vitest unit tests |  |
| `src/lib/dataTable.ts` | lib | 141 | targeted | logic read (display truncated at ~60 lines; tails are lookup tables/types) | none |  | Vitest unit tests |  |
| `src/lib/datetime.ts` | lib | 85 | full | every line read (audit batch 4) | Info: dates are shown in Asia/Kathmandu by design (CR-7, platform rule) |  | Vitest datetime tests |  |
| `src/lib/dirtyTracker.ts` | lib | 113 | full | every line read (audit batch 4) | none (effects cancel their requests; object URLs revoked; meta tag removed on unmount) |  | Vitest unit tests |  |
| `src/lib/docxLinks.ts` | lib | 25 | full | every line read (audit batch 4, new file) | CR-21 fix | CR-21: link sanitiser for rendered Word documents | docxLinks.test.ts | plan steps 2-4, 14-16 |
| `src/lib/download.ts` | lib | 59 | full | every line read (audit batch 4) | none (cookies only, no tokens in JS; view-as header on every write incl. uploads; GET cache cleared on every write, sign-in/out and 401; markdown links restricted to http(s)/mailto; JSON-LD escaped) |  | Vitest api/markdown/jsonLd tests | plan steps 2-4 |
| `src/lib/humanize.ts` | lib | 83 | targeted | logic read (display truncated at ~60 lines; tails are lookup tables/types) | none |  | Vitest unit tests |  |
| `src/lib/imageCrop.ts` | lib | 38 | full | every line read (audit batch 4) | none (effects cancel their requests; object URLs revoked; meta tag removed on unmount) |  | Vitest unit tests |  |
| `src/lib/jsonLd.ts` | lib | 17 | full | every line read (audit batch 4) | none (cookies only, no tokens in JS; view-as header on every write incl. uploads; GET cache cleared on every write, sign-in/out and 401; markdown links restricted to http(s)/mailto; JSON-LD escaped) |  | Vitest api/markdown/jsonLd tests | plan steps 2-4 |
| `src/lib/markdown.ts` | lib | 193 | full | every line read (audit batch 4) | none (cookies only, no tokens in JS; view-as header on every write incl. uploads; GET cache cleared on every write, sign-in/out and 401; markdown links restricted to http(s)/mailto; JSON-LD escaped) |  | Vitest api/markdown/jsonLd tests | plan steps 2-4 |
| `src/lib/money.ts` | lib | 8 | full | every line read (audit batch 4) | none (effects cancel their requests; object URLs revoked; meta tag removed on unmount) |  | Vitest unit tests |  |
| `src/lib/noindex.ts` | lib | 14 | full | every line read (audit batch 4) | none (effects cancel their requests; object URLs revoked; meta tag removed on unmount) |  | Vitest unit tests |  |
| `src/lib/platformSettings.ts` | lib | 33 | full | every line read (audit batch 4) | none (effects cancel their requests; object URLs revoked; meta tag removed on unmount) |  | Vitest unit tests |  |
| `src/lib/prefetch.ts` | lib | 27 | full | every line read (audit batch 4) | none (effects cancel their requests; object URLs revoked; meta tag removed on unmount) |  | Vitest unit tests |  |
| `src/lib/qrDecode.ts` | lib | 69 | full | every line read (audit batch 4) | none (effects cancel their requests; object URLs revoked; meta tag removed on unmount) |  | Vitest unit tests |  |
| `src/lib/qrImageDecode.ts` | lib | 89 | full | every line read (audit batch 4) | none (effects cancel their requests; object URLs revoked; meta tag removed on unmount) |  | Vitest unit tests |  |
| `src/lib/relativeTime.ts` | lib | 28 | full | every line read (audit batch 4) | none (effects cancel their requests; object URLs revoked; meta tag removed on unmount) |  | Vitest unit tests |  |
| `src/lib/roles.ts` | lib | 74 | full | every line read (audit batch 4) | none (effects cancel their requests; object URLs revoked; meta tag removed on unmount) |  | Vitest unit tests |  |
| `src/lib/sessionTimer.ts` | lib | 113 | targeted | logic read (display truncated at ~60 lines; tails are lookup tables/types) | none |  | Vitest unit tests |  |
| `src/lib/status.ts` | lib | 122 | targeted | logic read (display truncated at ~60 lines; tails are lookup tables/types) | none |  | Vitest unit tests |  |
| `src/lib/storage.ts` | lib | 30 | full | every line read (audit batch 4) | none (cookies only, no tokens in JS; view-as header on every write incl. uploads; GET cache cleared on every write, sign-in/out and 401; markdown links restricted to http(s)/mailto; JSON-LD escaped) |  | Vitest api/markdown/jsonLd tests | plan steps 2-4 |
| `src/lib/submissionDisplay.ts` | lib | 50 | targeted | logic read (display truncated at ~60 lines; tails are lookup tables/types) | none |  | Vitest unit tests |  |
| `src/lib/submissionFiles.ts` | lib | 95 | targeted | logic read (display truncated at ~60 lines; tails are lookup tables/types) | none |  | Vitest unit tests |  |
| `src/lib/types.ts` | lib | 84 | targeted | logic read (display truncated at ~60 lines; tails are lookup tables/types) | none |  | Vitest unit tests |  |
| `src/lib/useLatestRequest.ts` | lib | 22 | full | every line read (audit batch 4) | none (effects cancel their requests; object URLs revoked; meta tag removed on unmount) |  | Vitest unit tests |  |
| `src/lib/useLivePoll.ts` | lib | 131 | earlier-full | line by line 2026-12-19 (F-2 fixed there) | F-2 double polling (fixed bb73eff) | F-2 | useLivePoll.test.ts | plan steps 2-4 |
| `src/lib/validation.ts` | lib | 870 | targeted | schemas compared with the server (name, e-mail, phone, password incl. 72-byte rule, tracks, rooms, sessions, fees, payments, certificate templates) | Info: some client limits are stricter than the server (e.g. track name 150 vs 200); server is authoritative |  | Vitest validation.test.ts, schema parity tests | plan step 4 |
| `src/pages/AcceptInvitationPage.tsx` | pages | 249 | targeted | token handling read (token from URL sent in body/encoded path; no storage; navigation targets fixed) | Info: the conference invitation token is in a URL path (GET /api/invitations/:token; Node parity) |  | e2e auth/invitation specs |  |
| `src/pages/AdminViewAsPage.tsx` | pages | 69 | not-reviewed |  |  |  |  |  |
| `src/pages/ChangePasswordPage.tsx` | pages | 173 | targeted | token handling read (token from URL sent in body/encoded path; no storage; navigation targets fixed) | Info: the conference invitation token is in a URL path (GET /api/invitations/:token; Node parity) |  | e2e auth/invitation specs |  |
| `src/pages/ConferencePage.tsx` | pages | 868 | targeted | risk sinks read in context: e-mail previews are sandbox='' srcDoc iframes; PDF preview is a re-typed blob; map iframe is a staff-set https URL (cross-origin, no sandbox: Info) | Info: the venue map iframe has no sandbox attribute (location_map_url is https-only and set by the convenor) |  | e2e |  |
| `src/pages/ConvenorPage.tsx` | pages | 274 | not-reviewed |  |  |  |  |  |
| `src/pages/ForgotPasswordPage.tsx` | pages | 89 | targeted | token handling read (token from URL sent in body/encoded path; no storage; navigation targets fixed) | Info: the conference invitation token is in a URL path (GET /api/invitations/:token; Node parity) |  | e2e auth/invitation specs |  |
| `src/pages/HomePage.tsx` | pages | 472 | targeted | risk sinks read in context (React elements only; JSON-LD serialised by lib/jsonLd; window.open sets opener=null; storage holds UI preferences/timer state only; page_url shown as text) | none |  | e2e |  |
| `src/pages/LiveDisplayPage.tsx` | pages | 111 | not-reviewed |  |  |  |  |  |
| `src/pages/LoginPage.tsx` | pages | 32 | not-reviewed |  |  |  |  |  |
| `src/pages/NotFoundPage.tsx` | pages | 29 | not-reviewed |  |  |  |  |  |
| `src/pages/PortalPage.tsx` | pages | 248 | not-reviewed |  |  |  |  |  |
| `src/pages/PrivacyPage.tsx` | pages | 120 | not-reviewed |  |  |  |  |  |
| `src/pages/ProfilePage.tsx` | pages | 276 | targeted | token handling read (token from URL sent in body/encoded path; no storage; navigation targets fixed) | Info: the conference invitation token is in a URL path (GET /api/invitations/:token; Node parity) |  | e2e auth/invitation specs |  |
| `src/pages/QaModeratePage.tsx` | pages | 287 | earlier-partial | 2026-12-19 moderation/poll forms (depth not recorded) |  |  | e2e conferenceFeatures | line-by-line read |
| `src/pages/ResetPasswordPage.tsx` | pages | 144 | targeted | token handling read (token from URL sent in body/encoded path; no storage; navigation targets fixed) | Info: the conference invitation token is in a URL path (GET /api/invitations/:token; Node parity) |  | e2e auth/invitation specs |  |
| `src/pages/SessionTimerPage.tsx` | pages | 420 | targeted | route params, API calls and pending-mark queue read | CR-23 Low (client-side path traversal): the decoded route params went unencoded into API paths, so a crafted timer link could point the chair's PATCH at another path | CR-23: params accepted only as UUIDs | e2e session timer | plan steps 2-4, 14 |
| `src/pages/SetPasswordPage.tsx` | pages | 130 | targeted | token handling read (token from URL sent in body/encoded path; no storage; navigation targets fixed) | Info: the conference invitation token is in a URL path (GET /api/invitations/:token; Node parity) |  | e2e auth/invitation specs |  |
| `src/pages/SignupPage.tsx` | pages | 32 | not-reviewed |  |  |  |  |  |
| `src/pages/SuperAdminLoginPage.tsx` | pages | 345 | targeted | token handling read (token from URL sent in body/encoded path; no storage; navigation targets fixed) | Info: the conference invitation token is in a URL path (GET /api/invitations/:token; Node parity) |  | e2e auth/invitation specs |  |
| `src/pages/SuperAdminPage.tsx` | pages | 247 | not-reviewed |  |  |  |  |  |
| `src/pages/TeamPage.tsx` | pages | 247 | not-reviewed |  |  |  |  |  |
| `src/pages/TermsPage.tsx` | pages | 106 | not-reviewed |  |  |  |  |  |
| `src/pages/TicketPage.tsx` | pages | 348 | targeted | risk sinks read in context (React elements only; JSON-LD serialised by lib/jsonLd; window.open sets opener=null; storage holds UI preferences/timer state only; page_url shown as text) | none |  | e2e |  |
| `src/pages/VerifyCertificatePage.tsx` | pages | 200 | targeted | token handling read (token from URL sent in body/encoded path; no storage; navigation targets fixed) | Info: the conference invitation token is in a URL path (GET /api/invitations/:token; Node parity) |  | e2e auth/invitation specs |  |
| `src/pages/VerifyEmailPage.tsx` | pages | 115 | targeted | token handling read (token from URL sent in body/encoded path; no storage; navigation targets fixed) | Info: the conference invitation token is in a URL path (GET /api/invitations/:token; Node parity) |  | e2e auth/invitation specs |  |
| `src/pages/author/SubmissionDetail.tsx` | pages/author | 958 | not-reviewed |  |  |  |  |  |
| `src/pages/author/SubmissionsList.tsx` | pages/author | 98 | not-reviewed |  |  |  |  |  |
| `src/pages/conference/ArchiveSection.tsx` | pages/conference | 194 | not-reviewed |  |  |  |  |  |
| `src/pages/conference/ConferenceNav.tsx` | pages/conference | 574 | not-reviewed |  |  |  |  |  |
| `src/pages/conference/PublicationSection.tsx` | pages/conference | 77 | not-reviewed |  |  |  |  |  |
| `src/pages/conference/ReceiptUpload.tsx` | pages/conference | 159 | targeted | token handling read (token from URL sent in body/encoded path; no storage; navigation targets fixed) | Info: the conference invitation token is in a URL path (GET /api/invitations/:token; Node parity) |  | e2e auth/invitation specs |  |
| `src/pages/conference/RegistrationPanel.tsx` | pages/conference | 410 | not-reviewed |  |  |  |  |  |
| `src/pages/conference/types.ts` | pages/conference | 113 | not-reviewed |  |  |  |  |  |
| `src/pages/conferenceAuth/ConferenceForgotPasswordPage.tsx` | pages/conferenceAuth | 9 | not-reviewed |  |  |  |  |  |
| `src/pages/conferenceAuth/ConferenceLoginPage.tsx` | pages/conferenceAuth | 102 | not-reviewed |  |  |  |  |  |
| `src/pages/conferenceAuth/ConferenceSignupPage.tsx` | pages/conferenceAuth | 235 | not-reviewed |  |  |  |  |  |
| `src/pages/convenor/AbstractBookTab.tsx` | pages/convenor | 217 | not-reviewed |  |  |  |  |  |
| `src/pages/convenor/ActivityLogTab.tsx` | pages/convenor | 168 | not-reviewed |  |  |  |  |  |
| `src/pages/convenor/AnalyticsTab.tsx` | pages/convenor | 203 | not-reviewed |  |  |  |  |  |
| `src/pages/convenor/AnnouncementsTab.tsx` | pages/convenor | 281 | not-reviewed |  |  |  |  |  |
| `src/pages/convenor/AttendanceTab.tsx` | pages/convenor | 231 | not-reviewed |  |  |  |  |  |
| `src/pages/convenor/AudienceFeedbackPanel.tsx` | pages/convenor | 290 | not-reviewed |  |  |  |  |  |
| `src/pages/convenor/AudienceReportCard.tsx` | pages/convenor | 77 | not-reviewed |  |  |  |  |  |
| `src/pages/convenor/AudienceTab.tsx` | pages/convenor | 298 | not-reviewed |  |  |  |  |  |
| `src/pages/convenor/AutoAssignTab.tsx` | pages/convenor | 233 | not-reviewed |  |  |  |  |  |
| `src/pages/convenor/BulkEmailTab.tsx` | pages/convenor | 501 | targeted | risk sinks read in context: e-mail previews are sandbox='' srcDoc iframes; PDF preview is a re-typed blob; map iframe is a staff-set https URL (cross-origin, no sandbox: Info) | Info: the venue map iframe has no sandbox attribute (location_map_url is https-only and set by the convenor) |  | e2e |  |
| `src/pages/convenor/CertificatesTab.tsx` | pages/convenor | 19 | not-reviewed |  |  |  |  |  |
| `src/pages/convenor/CommitteesTab.tsx` | pages/convenor | 353 | not-reviewed |  |  |  |  |  |
| `src/pages/convenor/ConferenceDetailsTab.tsx` | pages/convenor | 410 | not-reviewed |  |  |  |  |  |
| `src/pages/convenor/ConferenceReportTab.tsx` | pages/convenor | 199 | not-reviewed |  |  |  |  |  |
| `src/pages/convenor/ConvenorSidebar.tsx` | pages/convenor | 88 | not-reviewed |  |  |  |  |  |
| `src/pages/convenor/DashboardTab.tsx` | pages/convenor | 686 | not-reviewed |  |  |  |  |  |
| `src/pages/convenor/DirtyGuard.tsx` | pages/convenor | 151 | not-reviewed |  |  |  |  |  |
| `src/pages/convenor/EmailTemplatesTab.tsx` | pages/convenor | 167 | targeted | risk sinks read in context: e-mail previews are sandbox='' srcDoc iframes; PDF preview is a re-typed blob; map iframe is a staff-set https URL (cross-origin, no sandbox: Info) | Info: the venue map iframe has no sandbox attribute (location_map_url is https-only and set by the convenor) |  | e2e |  |
| `src/pages/convenor/FeedbackSurveyTab.tsx` | pages/convenor | 504 | not-reviewed |  |  |  |  |  |
| `src/pages/convenor/FeedbackTab.tsx` | pages/convenor | 36 | not-reviewed |  |  |  |  |  |
| `src/pages/convenor/KeyDatesTab.tsx` | pages/convenor | 237 | not-reviewed |  |  |  |  |  |
| `src/pages/convenor/LocationTab.tsx` | pages/convenor | 183 | targeted | risk sinks read in context: e-mail previews are sandbox='' srcDoc iframes; PDF preview is a re-typed blob; map iframe is a staff-set https URL (cross-origin, no sandbox: Info) | Info: the venue map iframe has no sandbox attribute (location_map_url is https-only and set by the convenor) |  | e2e |  |
| `src/pages/convenor/LogoTab.tsx` | pages/convenor | 276 | not-reviewed |  |  |  |  |  |
| `src/pages/convenor/MembersTab.tsx` | pages/convenor | 565 | not-reviewed |  |  |  |  |  |
| `src/pages/convenor/PaperPublication.tsx` | pages/convenor | 143 | not-reviewed |  |  |  |  |  |
| `src/pages/convenor/PostConferenceEmailTab.tsx` | pages/convenor | 248 | targeted | risk sinks read in context: e-mail previews are sandbox='' srcDoc iframes; PDF preview is a re-typed blob; map iframe is a staff-set https URL (cross-origin, no sandbox: Info) | Info: the venue map iframe has no sandbox attribute (location_map_url is https-only and set by the convenor) |  | e2e |  |
| `src/pages/convenor/ProgrammeTab.tsx` | pages/convenor | 18 | not-reviewed |  |  |  |  |  |
| `src/pages/convenor/PublicationInfoTab.tsx` | pages/convenor | 133 | not-reviewed |  |  |  |  |  |
| `src/pages/convenor/ReportsTab.tsx` | pages/convenor | 48 | not-reviewed |  |  |  |  |  |
| `src/pages/convenor/ReviewSettingsTab.tsx` | pages/convenor | 336 | not-reviewed |  |  |  |  |  |
| `src/pages/convenor/ReviewersTab.tsx` | pages/convenor | 149 | not-reviewed |  |  |  |  |  |
| `src/pages/convenor/RoleRequestsTab.tsx` | pages/convenor | 190 | not-reviewed |  |  |  |  |  |
| `src/pages/convenor/SessionTimerSettings.tsx` | pages/convenor | 153 | not-reviewed |  |  |  |  |  |
| `src/pages/convenor/SpeakersTab.tsx` | pages/convenor | 325 | not-reviewed |  |  |  |  |  |
| `src/pages/convenor/SubmissionDetailPanel.tsx` | pages/convenor | 419 | not-reviewed |  |  |  |  |  |
| `src/pages/convenor/SubmissionsTab.tsx` | pages/convenor | 171 | not-reviewed |  |  |  |  |  |
| `src/pages/convenor/SupportersTab.tsx` | pages/convenor | 365 | not-reviewed |  |  |  |  |  |
| `src/pages/convenor/TracksTab.tsx` | pages/convenor | 234 | not-reviewed |  |  |  |  |  |
| `src/pages/convenor/certificates/IssueSection.tsx` | pages/convenor | 154 | not-reviewed |  |  |  |  |  |
| `src/pages/convenor/certificates/IssuedListSection.tsx` | pages/convenor | 286 | not-reviewed |  |  |  |  |  |
| `src/pages/convenor/certificates/ManualIssueSection.tsx` | pages/convenor | 132 | not-reviewed |  |  |  |  |  |
| `src/pages/convenor/certificates/TemplatesSection.tsx` | pages/convenor | 312 | not-reviewed |  |  |  |  |  |
| `src/pages/convenor/certificates/editorParts.tsx` | pages/convenor | 90 | targeted | risk sinks read in context: e-mail previews are sandbox='' srcDoc iframes; PDF preview is a re-typed blob; map iframe is a staff-set https URL (cross-origin, no sandbox: Info) | Info: the venue map iframe has no sandbox attribute (location_map_url is https-only and set by the convenor) |  | e2e |  |
| `src/pages/convenor/certificates/shared.ts` | pages/convenor | 131 | not-reviewed |  |  |  |  |  |
| `src/pages/convenor/dashboard/DashboardCharts.tsx` | pages/convenor | 40 | not-reviewed |  |  |  |  |  |
| `src/pages/convenor/dashboard/PostConferenceReminder.tsx` | pages/convenor | 46 | not-reviewed |  |  |  |  |  |
| `src/pages/convenor/dashboard/types.ts` | pages/convenor | 72 | not-reviewed |  |  |  |  |  |
| `src/pages/convenor/keyDatesPayload.ts` | pages/convenor | 47 | not-reviewed |  |  |  |  |  |
| `src/pages/convenor/programme/RoomsSection.tsx` | pages/convenor | 211 | not-reviewed |  |  |  |  |  |
| `src/pages/convenor/programme/SessionManagePanel.tsx` | pages/convenor | 325 | not-reviewed |  |  |  |  |  |
| `src/pages/convenor/programme/SessionsSection.tsx` | pages/convenor | 546 | not-reviewed |  |  |  |  |  |
| `src/pages/convenor/programme/TimeSlotsSection.tsx` | pages/convenor | 239 | not-reviewed |  |  |  |  |  |
| `src/pages/convenor/programme/WarningsPanel.tsx` | pages/convenor | 47 | not-reviewed |  |  |  |  |  |
| `src/pages/convenor/programme/shared.ts` | pages/convenor | 116 | not-reviewed |  |  |  |  |  |
| `src/pages/convenor/sections/CommunicationSection.tsx` | pages/convenor | 66 | not-reviewed |  |  |  |  |  |
| `src/pages/convenor/sections/EventSection.tsx` | pages/convenor | 32 | not-reviewed |  |  |  |  |  |
| `src/pages/convenor/sections/PapersSection.tsx` | pages/convenor | 31 | not-reviewed |  |  |  |  |  |
| `src/pages/convenor/sections/PeopleSection.tsx` | pages/convenor | 36 | not-reviewed |  |  |  |  |  |
| `src/pages/convenor/sections/ScheduleBasicsSection.tsx` | pages/convenor | 17 | not-reviewed |  |  |  |  |  |
| `src/pages/convenor/sections/SetupSection.tsx` | pages/convenor | 31 | not-reviewed |  |  |  |  |  |
| `src/pages/convenor/sections/TabbedSection.tsx` | pages/convenor | 61 | not-reviewed |  |  |  |  |  |
| `src/pages/convenor/sidebarConfig.ts` | pages/convenor | 111 | not-reviewed |  |  |  |  |  |
| `src/pages/portal/DashboardTab.tsx` | pages/portal | 291 | not-reviewed |  |  |  |  |  |
| `src/pages/portal/GiveFeedbackTab.tsx` | pages/portal | 244 | not-reviewed |  |  |  |  |  |
| `src/pages/portal/MyAgendaTab.tsx` | pages/portal | 377 | not-reviewed |  |  |  |  |  |
| `src/pages/portal/MyCertificatesTab.tsx` | pages/portal | 135 | not-reviewed |  |  |  |  |  |
| `src/pages/portal/MyTicketTab.tsx` | pages/portal | 24 | not-reviewed |  |  |  |  |  |
| `src/pages/portal/NotificationsTab.tsx` | pages/portal | 99 | not-reviewed |  |  |  |  |  |
| `src/pages/portal/PortalSidebar.tsx` | pages/portal | 108 | not-reviewed |  |  |  |  |  |
| `src/pages/portal/audience/AudienceFeedbackTab.tsx` | pages/portal | 253 | not-reviewed |  |  |  |  |  |
| `src/pages/portal/audience/MaterialsTab.tsx` | pages/portal | 114 | not-reviewed |  |  |  |  |  |
| `src/pages/portal/audience/PollCard.tsx` | pages/portal | 172 | earlier-partial | 2026-12-19 moderation/poll forms (depth not recorded) |  |  | e2e conferenceFeatures | line-by-line read |
| `src/pages/portal/audience/ProgrammeTab.tsx` | pages/portal | 291 | targeted | risk sinks read in context (React elements only; JSON-LD serialised by lib/jsonLd; window.open sets opener=null; storage holds UI preferences/timer state only; page_url shown as text) | none |  | e2e |  |
| `src/pages/portal/audience/QaTab.tsx` | pages/portal | 299 | earlier-partial | 2026-12-19 moderation/poll forms (depth not recorded) |  |  | e2e conferenceFeatures | line-by-line read |
| `src/pages/portal/audience/SpeakersTab.tsx` | pages/portal | 130 | not-reviewed |  |  |  |  |  |
| `src/pages/portal/sections/AuthorSection.tsx` | pages/portal | 104 | not-reviewed |  |  |  |  |  |
| `src/pages/portal/sections/ReviewerSection.tsx` | pages/portal | 63 | not-reviewed |  |  |  |  |  |
| `src/pages/portal/sections/SessionChairSection.tsx` | pages/portal | 229 | not-reviewed |  |  |  |  |  |
| `src/pages/portal/sections/StaffSection.tsx` | pages/portal | 102 | not-reviewed |  |  |  |  |  |
| `src/pages/portal/sidebarConfig.ts` | pages/portal | 106 | not-reviewed |  |  |  |  |  |
| `src/pages/reviewer/AssignmentsList.tsx` | pages/reviewer | 163 | not-reviewed |  |  |  |  |  |
| `src/pages/reviewer/BidOnPapersTab.tsx` | pages/reviewer | 184 | not-reviewed |  |  |  |  |  |
| `src/pages/reviewer/ReviewForm.tsx` | pages/reviewer | 270 | not-reviewed |  |  |  |  |  |
| `src/pages/superAdmin/AdminsTab.tsx` | pages/superAdmin | 186 | not-reviewed |  |  |  |  |  |
| `src/pages/superAdmin/ConferencesTab.tsx` | pages/superAdmin | 674 | not-reviewed |  |  |  |  |  |
| `src/pages/superAdmin/ConvenorTabs.tsx` | pages/superAdmin | 357 | not-reviewed |  |  |  |  |  |
| `src/pages/superAdmin/DashboardTab.tsx` | pages/superAdmin | 177 | not-reviewed |  |  |  |  |  |
| `src/pages/superAdmin/PlatformSettingsTab.tsx` | pages/superAdmin | 201 | not-reviewed |  |  |  |  |  |
| `src/pages/superAdmin/UsersTab.tsx` | pages/superAdmin | 288 | not-reviewed |  |  |  |  |  |
| `src/pages/superAdmin/shared.ts` | pages/superAdmin | 120 | not-reviewed |  |  |  |  |  |

### database (19 files)

| File | Module | Lines | Status | Method | Issues discovered | Fixes applied | Related tests | Pending verification |
|---|---|---:|---|---|---|---|---|---|
| `database-schema/app-privileges.txt` | schema and changes | 8 | not-reviewed |  |  |  |  |  |
| `database-schema/changes/2026-12-07_query_indexes.rollback.sql` | schema and changes | 6 | not-reviewed |  |  |  |  |  |
| `database-schema/changes/2026-12-07_query_indexes.sql` | schema and changes | 25 | not-reviewed |  |  |  |  |  |
| `database-schema/changes/2026-12-08_log_indexes.rollback.sql` | schema and changes | 4 | not-reviewed |  |  |  |  |  |
| `database-schema/changes/2026-12-08_log_indexes.sql` | schema and changes | 26 | not-reviewed |  |  |  |  |  |
| `database-schema/changes/2026-12-15_archive.sql` | schema and changes | 53 | not-reviewed |  |  |  |  |  |
| `database-schema/changes/2026-12-15_attendance.rollback.sql` | schema and changes | 46 | not-reviewed |  |  |  |  |  |
| `database-schema/changes/2026-12-15_attendance.sql` | schema and changes | 93 | not-reviewed |  |  |  |  |  |
| `database-schema/changes/2026-12-15_certificates.rollback.sql` | schema and changes | 47 | not-reviewed |  |  |  |  |  |
| `database-schema/changes/2026-12-15_certificates.sql` | schema and changes | 61 | not-reviewed |  |  |  |  |  |
| `database-schema/changes/2026-12-15_feature_indexes.rollback.sql` | schema and changes | 22 | not-reviewed |  |  |  |  |  |
| `database-schema/changes/2026-12-15_feature_indexes.sql` | schema and changes | 32 | not-reviewed |  |  |  |  |  |
| `database-schema/changes/2026-12-15_live_qa_polls.rollback.sql` | schema and changes | 53 | not-reviewed |  |  |  |  |  |
| `database-schema/changes/2026-12-15_live_qa_polls.sql` | schema and changes | 150 | not-reviewed |  |  |  |  |  |
| `database-schema/changes/2026-12-16_schema_changes.rollback.sql` | schema and changes | 4 | not-reviewed |  |  |  |  |  |
| `database-schema/changes/2026-12-16_schema_changes.sql` | schema and changes | 19 | not-reviewed |  |  |  |  |  |
| `database-schema/changes/MANIFEST` | schema and changes | 10 | not-reviewed |  |  |  |  |  |
| `database-schema/changes/STATES` | schema and changes | 198 | not-reviewed |  |  |  |  |  |
| `database-schema/current_schema.sql` | schema and changes | 2925 | not-reviewed |  |  |  |  |  |

### configuration (8 files)

| File | Module | Lines | Status | Method | Issues discovered | Fixes applied | Related tests | Pending verification |
|---|---|---:|---|---|---|---|---|---|
| `.env.example` | frontend build / repo | 6 | not-reviewed |  |  |  |  |  |
| `.gitattributes` | frontend build / repo | 9 | not-reviewed |  |  |  |  |  |
| `eslint.config.js` | frontend build / repo | 18 | not-reviewed |  |  |  |  |  |
| `package.json` | frontend build / repo | 45 | not-reviewed |  |  |  |  |  |
| `tsconfig.app.json` | frontend build / repo | 23 | not-reviewed |  |  |  |  |  |
| `tsconfig.json` | frontend build / repo | 7 | not-reviewed |  |  |  |  |  |
| `tsconfig.node.json` | frontend build / repo | 19 | not-reviewed |  |  |  |  |  |
| `vite.config.ts` | frontend build / repo | 39 | not-reviewed |  |  |  |  |  |

### infrastructure (27 files)

| File | Module | Lines | Status | Method | Issues discovered | Fixes applied | Related tests | Pending verification |
|---|---|---:|---|---|---|---|---|---|
| `backend-php/docker/entrypoint.sh` | PHP image (nginx, FPM, supervisor) | 20 | not-reviewed |  |  |  |  |  |
| `backend-php/docker/fpm-pool.conf` | PHP image (nginx, FPM, supervisor) | 13 | not-reviewed |  |  |  |  |  |
| `backend-php/docker/gateway.conf.template` | PHP image (nginx, FPM, supervisor) | 46 | not-reviewed |  |  |  |  |  |
| `backend-php/docker/nginx.conf` | PHP image (nginx, FPM, supervisor) | 9 | not-reviewed |  |  |  |  |  |
| `backend-php/docker/php.ini` | PHP image (nginx, FPM, supervisor) | 18 | not-reviewed |  |  |  |  |  |
| `backend-php/docker/site.conf` | PHP image (nginx, FPM, supervisor) | 58 | not-reviewed |  |  |  |  |  |
| `backend-php/docker/supervisord.conf` | PHP image (nginx, FPM, supervisor) | 67 | not-reviewed |  |  |  |  |  |
| `deploy/backup.sh` | backup.sh | 86 | not-reviewed |  |  |  |  |  |
| `.dockerignore` | build / CI | 25 | not-reviewed |  |  |  |  |  |
| `.github/workflows/ci.yml` | build / CI | 100 | not-reviewed |  |  |  |  |  |
| `.github/workflows/tick.yml` | build / CI | 41 | not-reviewed |  |  |  |  |  |
| `Dockerfile` | build / CI | 83 | not-reviewed |  |  |  |  |  |
| `deploy/github-tick-workflow.yml` | github-tick-workflow.yml | 41 | not-reviewed |  |  |  |  |  |
| `deploy/production/cms.sh` | production | 291 | not-reviewed |  |  |  |  |  |
| `deploy/production/compose.production.yaml` | production | 78 | not-reviewed |  |  |  |  |  |
| `deploy/production/production.env.example` | production | 56 | not-reviewed |  |  |  |  |  |
| `deploy/scalable/compare-data.sh` | scalable | 27 | not-reviewed |  |  |  |  |  |
| `deploy/scalable/compose.yaml` | scalable | 284 | not-reviewed |  |  |  |  |  |
| `deploy/scalable/live.yaml` | scalable | 25 | not-reviewed |  |  |  |  |  |
| `deploy/scalable/monitoring/alert-rules-database.proposed.yml` | scalable | 60 | not-reviewed |  |  |  |  |  |
| `deploy/scalable/monitoring/alert-rules.yml` | scalable | 86 | not-reviewed |  |  |  |  |  |
| `deploy/scalable/monitoring/dashboard.json` | scalable | 1043 | not-reviewed |  |  |  |  |  |
| `deploy/scalable/monitoring/dashboards.yml` | scalable | 2 | not-reviewed |  |  |  |  |  |
| `deploy/scalable/monitoring/datasources.yml` | scalable | 4 | not-reviewed |  |  |  |  |  |
| `deploy/scalable/monitoring/docker-stats.php` | scalable | 35 | not-reviewed |  |  |  |  |  |
| `deploy/scalable/monitoring/log-exporter.yml` | scalable | 8 | not-reviewed |  |  |  |  |  |
| `deploy/scalable/monitoring/prometheus.yml` | scalable | 20 | not-reviewed |  |  |  |  |  |

### automation (26 files)

| File | Module | Lines | Status | Method | Issues discovered | Fixes applied | Related tests | Pending verification |
|---|---|---:|---|---|---|---|---|---|
| `backup-live.bat` | operations scripts | 4 | not-reviewed |  |  |  |  |  |
| `email-live.bat` | operations scripts | 4 | not-reviewed |  |  |  |  |  |
| `logs-live.bat` | operations scripts | 4 | not-reviewed |  |  |  |  |  |
| `restart-live.bat` | operations scripts | 4 | not-reviewed |  |  |  |  |  |
| `restart-scalable.bat` | operations scripts | 4 | not-reviewed |  |  |  |  |  |
| `scripts/backup-scalable.ps1` | operations scripts | 2 | not-reviewed |  |  |  |  |  |
| `scripts/cms-common.ps1` | operations scripts | 635 | not-reviewed |  |  |  |  |  |
| `scripts/cms-monitor.ps1` | operations scripts | 197 | not-reviewed |  |  |  |  |  |
| `scripts/db-changes.sh` | operations scripts | 189 | not-reviewed |  |  |  |  |  |
| `scripts/db-hardening.ps1` | operations scripts | 321 | not-reviewed |  |  |  |  |  |
| `scripts/install-desktop-shortcuts.ps1` | operations scripts | 36 | not-reviewed |  |  |  |  |  |
| `scripts/install-live-autostart.ps1` | operations scripts | 26 | not-reviewed |  |  |  |  |  |
| `scripts/install-live-backup-task.ps1` | operations scripts | 36 | not-reviewed |  |  |  |  |  |
| `scripts/launch-hidden.vbs` | operations scripts | 21 | not-reviewed |  |  |  |  |  |
| `scripts/live-autostart.ps1` | operations scripts | 33 | not-reviewed |  |  |  |  |  |
| `scripts/live-backup-task.ps1` | operations scripts | 46 | not-reviewed |  |  |  |  |  |
| `scripts/open-grafana.ps1` | operations scripts | 27 | not-reviewed |  |  |  |  |  |
| `scripts/restore-scalable.ps1` | operations scripts | 2 | not-reviewed |  |  |  |  |  |
| `scripts/scalable.ps1` | operations scripts | 600 | not-reviewed |  |  |  |  |  |
| `scripts/scale-app.ps1` | operations scripts | 3 | not-reviewed |  |  |  |  |  |
| `start-live.bat` | operations scripts | 4 | not-reviewed |  |  |  |  |  |
| `start-scalable.bat` | operations scripts | 4 | not-reviewed |  |  |  |  |  |
| `status-live.bat` | operations scripts | 4 | not-reviewed |  |  |  |  |  |
| `status-scalable.bat` | operations scripts | 4 | not-reviewed |  |  |  |  |  |
| `stop-live.bat` | operations scripts | 4 | not-reviewed |  |  |  |  |  |
| `stop-scalable.bat` | operations scripts | 4 | not-reviewed |  |  |  |  |  |

### test (327 files)

| File | Module | Lines | Status | Method | Issues discovered | Fixes applied | Related tests | Pending verification |
|---|---|---:|---|---|---|---|---|---|
| `backend-php/phpunit.xml` | backend tests | 57 | not-reviewed |  |  |  |  |  |
| `backend-php/tests/Feature/BrevoDeliveryTest.php` | backend tests | 164 | not-reviewed |  |  |  |  |  |
| `backend-php/tests/Feature/CompatibilityKernelTest.php` | backend tests | 80 | not-reviewed |  |  |  |  |  |
| `backend-php/tests/Feature/EmailSafetyTest.php` | backend tests | 205 | not-reviewed |  |  |  |  |  |
| `backend-php/tests/Feature/EmailWebhookAuthTest.php` | backend tests | 58 | not-reviewed |  |  |  |  |  |
| `backend-php/tests/Feature/InternalTickTest.php` | backend tests | 56 | not-reviewed |  |  |  |  |  |
| `backend-php/tests/Feature/OriginAndProxySecurityTest.php` | backend tests | 191 | not-reviewed |  |  |  |  |  |
| `backend-php/tests/Feature/PhaseThreeAuthorizationTest.php` | backend tests | 36 | not-reviewed |  |  |  |  |  |
| `backend-php/tests/Feature/SmtpDeliveryTest.php` | backend tests | 160 | not-reviewed |  |  |  |  |  |
| `backend-php/tests/TestCase.php` | backend tests | 10 | not-reviewed |  |  |  |  |  |
| `backend-php/tests/Unit/DatabaseFoundationTest.php` | backend tests | 60 | not-reviewed |  |  |  |  |  |
| `backend-php/tests/Unit/EmailRendererTest.php` | backend tests | 33 | not-reviewed |  |  |  |  |  |
| `backend-php/tests/Unit/EmailVerificationPolicyTest.php` | backend tests | 81 | not-reviewed |  |  |  |  |  |
| `backend-php/tests/Unit/FailedLoginCounterTest.php` | backend tests | 99 | not-reviewed |  |  |  |  |  |
| `backend-php/tests/Unit/HttpFoundationTest.php` | backend tests | 71 | not-reviewed |  |  |  |  |  |
| `backend-php/tests/Unit/LiveCacheTest.php` | backend tests | 103 | not-reviewed |  |  |  |  |  |
| `backend-php/tests/Unit/LoginTimingTest.php` | backend tests | 21 | not-reviewed |  |  |  |  |  |
| `backend-php/tests/Unit/OwnAvatarGuardTest.php` | backend tests | 30 | not-reviewed |  |  |  |  |  |
| `backend-php/tests/Unit/PaginationBoundsTest.php` | backend tests | 77 | not-reviewed |  |  |  |  |  |
| `backend-php/tests/Unit/PasswordLengthPolicyTest.php` | backend tests | 50 | not-reviewed |  |  |  |  |  |
| `backend-php/tests/Unit/PdfFontsTest.php` | backend tests | 21 | not-reviewed |  |  |  |  |  |
| `backend-php/tests/Unit/RasterImagePixelLimitTest.php` | backend tests | 41 | not-reviewed |  |  |  |  |  |
| `backend-php/tests/Unit/SuperAdminPasswordPolicyTest.php` | backend tests | 40 | not-reviewed |  |  |  |  |  |
| `backend-php/tests/browser/analytics-json.spec.ts` | backend tests | 25 | not-reviewed |  |  |  |  |  |
| `backend-php/tests/browser/audience-feedback-read.spec.ts` | backend tests | 115 | not-reviewed |  |  |  |  |  |
| `backend-php/tests/browser/audience-feedback.config.ts` | backend tests | 9 | not-reviewed |  |  |  |  |  |
| `backend-php/tests/browser/audience-questions.spec.ts` | backend tests | 30 | not-reviewed |  |  |  |  |  |
| `backend-php/tests/browser/audience-registration.spec.ts` | backend tests | 32 | not-reviewed |  |  |  |  |  |
| `backend-php/tests/browser/audience-ticket.spec.ts` | backend tests | 17 | not-reviewed |  |  |  |  |  |
| `backend-php/tests/browser/conference-settings.spec.ts` | backend tests | 20 | not-reviewed |  |  |  |  |  |
| `backend-php/tests/browser/conferences.spec.ts` | backend tests | 29 | not-reviewed |  |  |  |  |  |
| `backend-php/tests/browser/continuation.config.ts` | backend tests | 11 | not-reviewed |  |  |  |  |  |
| `backend-php/tests/browser/feedback-survey.spec.ts` | backend tests | 82 | not-reviewed |  |  |  |  |  |
| `backend-php/tests/browser/me.spec.ts` | backend tests | 76 | not-reviewed |  |  |  |  |  |
| `backend-php/tests/browser/members.spec.ts` | backend tests | 62 | not-reviewed |  |  |  |  |  |
| `backend-php/tests/browser/playwright.config.ts` | backend tests | 8 | not-reviewed |  |  |  |  |  |
| `backend-php/tests/browser/registration-attendance.config.ts` | backend tests | 9 | not-reviewed |  |  |  |  |  |
| `backend-php/tests/browser/registration-attendance.spec.ts` | backend tests | 34 | not-reviewed |  |  |  |  |  |
| `backend-php/tests/browser/registration-directory.spec.ts` | backend tests | 50 | not-reviewed |  |  |  |  |  |
| `backend-php/tests/browser/role-rejection.spec.ts` | backend tests | 38 | not-reviewed |  |  |  |  |  |
| `backend-php/tests/browser/session-attendance.spec.ts` | backend tests | 61 | not-reviewed |  |  |  |  |  |
| `backend-php/tests/browser/speakers.spec.ts` | backend tests | 25 | not-reviewed |  |  |  |  |  |
| `backend-php/tests/browser/submissions.spec.ts` | backend tests | 74 | not-reviewed |  |  |  |  |  |
| `backend-php/tests/browser/supporters.spec.ts` | backend tests | 27 | not-reviewed |  |  |  |  |  |
| `backend-php/tests/browser/tracks.spec.ts` | backend tests | 19 | not-reviewed |  |  |  |  |  |
| `backend-php/tests/cache/redis-integration.php` | backend tests | 53 | not-reviewed |  |  |  |  |  |
| `backend-php/tests/contract/concurrent-invitation.mjs` | backend tests | 41 | not-reviewed |  |  |  |  |  |
| `backend-php/tests/contract/dbcompare.mjs` | backend tests | 434 | not-reviewed |  |  |  |  |  |
| `backend-php/tests/contract/run.mjs` | backend tests | 367 | not-reviewed |  |  |  |  |  |
| `backend-php/tests/contract/scenarios/00-foundation.mjs` | backend tests | 48 | not-reviewed |  |  |  |  |  |
| `backend-php/tests/contract/scenarios/10-auth.mjs` | backend tests | 93 | not-reviewed |  |  |  |  |  |
| `backend-php/tests/contract/scenarios/100-announcements.mjs` | backend tests | 37 | not-reviewed |  |  |  |  |  |
| `backend-php/tests/contract/scenarios/102-activity-log.mjs` | backend tests | 26 | not-reviewed |  |  |  |  |  |
| `backend-php/tests/contract/scenarios/103-session-timer-authorization.mjs` | backend tests | 28 | not-reviewed |  |  |  |  |  |
| `backend-php/tests/contract/scenarios/104-feedback-survey.mjs` | backend tests | 45 | not-reviewed |  |  |  |  |  |
| `backend-php/tests/contract/scenarios/105-registration-badge-flow.mjs` | backend tests | 21 | not-reviewed |  |  |  |  |  |
| `backend-php/tests/contract/scenarios/106-platform-analytics.mjs` | backend tests | 40 | not-reviewed |  |  |  |  |  |
| `backend-php/tests/contract/scenarios/107-audience-feedback-read.mjs` | backend tests | 26 | not-reviewed |  |  |  |  |  |
| `backend-php/tests/contract/scenarios/108-audience-speakers.mjs` | backend tests | 18 | not-reviewed |  |  |  |  |  |
| `backend-php/tests/contract/scenarios/109-audience-programme.mjs` | backend tests | 16 | not-reviewed |  |  |  |  |  |
| `backend-php/tests/contract/scenarios/110-audience-abstracts.mjs` | backend tests | 20 | not-reviewed |  |  |  |  |  |
| `backend-php/tests/contract/scenarios/111-audience-certificate-progress.mjs` | backend tests | 16 | not-reviewed |  |  |  |  |  |
| `backend-php/tests/contract/scenarios/112-audience-certificate-progress-eligible.mjs` | backend tests | 11 | not-reviewed |  |  |  |  |  |
| `backend-php/tests/contract/scenarios/113-audience-ticket-email.mjs` | backend tests | 16 | not-reviewed |  |  |  |  |  |
| `backend-php/tests/contract/scenarios/114-audience-ticket-read-authorization.mjs` | backend tests | 12 | not-reviewed |  |  |  |  |  |
| `backend-php/tests/contract/scenarios/115-audience-questions-read.mjs` | backend tests | 27 | not-reviewed |  |  |  |  |  |
| `backend-php/tests/contract/scenarios/116-audience-questions-mutations.mjs` | backend tests | 37 | not-reviewed |  |  |  |  |  |
| `backend-php/tests/contract/scenarios/117-archive-report-delete.mjs` | backend tests | 21 | not-reviewed |  |  |  |  |  |
| `backend-php/tests/contract/scenarios/118-registration-fees.mjs` | backend tests | 32 | not-reviewed |  |  |  |  |  |
| `backend-php/tests/contract/scenarios/119-registration-category-checkin.mjs` | backend tests | 27 | not-reviewed |  |  |  |  |  |
| `backend-php/tests/contract/scenarios/120-registration-payments.mjs` | backend tests | 32 | not-reviewed |  |  |  |  |  |
| `backend-php/tests/contract/scenarios/121-registration-attendance.mjs` | backend tests | 38 | not-reviewed |  |  |  |  |  |
| `backend-php/tests/contract/scenarios/122-registration-lifecycle.mjs` | backend tests | 27 | not-reviewed |  |  |  |  |  |
| `backend-php/tests/contract/scenarios/123-registration-payment-settings.mjs` | backend tests | 23 | not-reviewed |  |  |  |  |  |
| `backend-php/tests/contract/scenarios/124-registration-receipts.mjs` | backend tests | 16 | not-reviewed |  |  |  |  |  |
| `backend-php/tests/contract/scenarios/125-registration-bulk-confirm.mjs` | backend tests | 13 | not-reviewed |  |  |  |  |  |
| `backend-php/tests/contract/scenarios/126-registration-receipt-rejection.mjs` | backend tests | 21 | not-reviewed |  |  |  |  |  |
| `backend-php/tests/contract/scenarios/127-post-conference-send.mjs` | backend tests | 12 | not-reviewed |  |  |  |  |  |
| `backend-php/tests/contract/scenarios/128-post-conference-send-success.mjs` | backend tests | 12 | not-reviewed |  |  |  |  |  |
| `backend-php/tests/contract/scenarios/129-certificate-templates.mjs` | backend tests | 18 | not-reviewed |  |  |  |  |  |
| `backend-php/tests/contract/scenarios/130-certificate-eligibility-preview.mjs` | backend tests | 11 | not-reviewed |  |  |  |  |  |
| `backend-php/tests/contract/scenarios/131-certificate-template-assets.mjs` | backend tests | 26 | not-reviewed |  |  |  |  |  |
| `backend-php/tests/contract/scenarios/132-certificate-lists-revocation.mjs` | backend tests | 23 | not-reviewed |  |  |  |  |  |
| `backend-php/tests/contract/scenarios/133-certificate-release.mjs` | backend tests | 14 | not-reviewed |  |  |  |  |  |
| `backend-php/tests/contract/scenarios/134-admin-read-slice.mjs` | backend tests | 19 | not-reviewed |  |  |  |  |  |
| `backend-php/tests/contract/scenarios/135-admin-user-reads.mjs` | backend tests | 12 | not-reviewed |  |  |  |  |  |
| `backend-php/tests/contract/scenarios/136-admin-user-lifecycle.mjs` | backend tests | 20 | not-reviewed |  |  |  |  |  |
| `backend-php/tests/contract/scenarios/137-admin-session-revocation.mjs` | backend tests | 12 | not-reviewed |  |  |  |  |  |
| `backend-php/tests/contract/scenarios/138-certificate-issuance.mjs` | backend tests | 17 | not-reviewed |  |  |  |  |  |
| `backend-php/tests/contract/scenarios/139-certificate-pdf-previews.mjs` | backend tests | 12 | not-reviewed |  |  |  |  |  |
| `backend-php/tests/contract/scenarios/140-certificate-public-pdf.mjs` | backend tests | 4 | not-reviewed |  |  |  |  |  |
| `backend-php/tests/contract/scenarios/141-certificate-awards.mjs` | backend tests | 16 | not-reviewed |  |  |  |  |  |
| `backend-php/tests/contract/scenarios/142-certificate-release-notifications.mjs` | backend tests | 14 | not-reviewed |  |  |  |  |  |
| `backend-php/tests/contract/scenarios/143-certificate-recipient-downloads.mjs` | backend tests | 12 | not-reviewed |  |  |  |  |  |
| `backend-php/tests/contract/scenarios/144-registration-directory.mjs` | backend tests | 30 | not-reviewed |  |  |  |  |  |
| `backend-php/tests/contract/scenarios/145-admin-audit-archive.mjs` | backend tests | 29 | not-reviewed |  |  |  |  |  |
| `backend-php/tests/contract/scenarios/146-audience-administration.mjs` | backend tests | 40 | not-reviewed |  |  |  |  |  |
| `backend-php/tests/contract/scenarios/147-abstract-book-analytics-pdf.mjs` | backend tests | 40 | not-reviewed |  |  |  |  |  |
| `backend-php/tests/contract/scenarios/148-admin-conference-workflow.mjs` | backend tests | 29 | not-reviewed |  |  |  |  |  |
| `backend-php/tests/contract/scenarios/149-session-attendance.mjs` | backend tests | 41 | not-reviewed |  |  |  |  |  |
| `backend-php/tests/contract/scenarios/150-admin-account-protections.mjs` | backend tests | 32 | not-reviewed |  |  |  |  |  |
| `backend-php/tests/contract/scenarios/151-audience-materials-moderation.mjs` | backend tests | 47 | not-reviewed |  |  |  |  |  |
| `backend-php/tests/contract/scenarios/152-audience-consented-files.mjs` | backend tests | 29 | not-reviewed |  |  |  |  |  |
| `backend-php/tests/contract/scenarios/153-email-log-retry.mjs` | backend tests | 36 | not-reviewed |  |  |  |  |  |
| `backend-php/tests/contract/scenarios/20-invitations.mjs` | backend tests | 22 | not-reviewed |  |  |  |  |  |
| `backend-php/tests/contract/scenarios/30-me-profile.mjs` | backend tests | 17 | not-reviewed |  |  |  |  |  |
| `backend-php/tests/contract/scenarios/31-me-photo.mjs` | backend tests | 19 | not-reviewed |  |  |  |  |  |
| `backend-php/tests/contract/scenarios/32-platform-settings.mjs` | backend tests | 19 | not-reviewed |  |  |  |  |  |
| `backend-php/tests/contract/scenarios/33-me-notifications.mjs` | backend tests | 17 | not-reviewed |  |  |  |  |  |
| `backend-php/tests/contract/scenarios/34-notification-dependencies.mjs` | backend tests | 45 | not-reviewed |  |  |  |  |  |
| `backend-php/tests/contract/scenarios/35-me-read-scope.mjs` | backend tests | 11 | not-reviewed |  |  |  |  |  |
| `backend-php/tests/contract/scenarios/40-conference-public-extras.mjs` | backend tests | 12 | not-reviewed |  |  |  |  |  |
| `backend-php/tests/contract/scenarios/41-conference-manage.mjs` | backend tests | 48 | not-reviewed |  |  |  |  |  |
| `backend-php/tests/contract/scenarios/50-role-request-reject.mjs` | backend tests | 25 | not-reviewed |  |  |  |  |  |
| `backend-php/tests/contract/scenarios/51-tracks.mjs` | backend tests | 28 | not-reviewed |  |  |  |  |  |
| `backend-php/tests/contract/scenarios/52-deadlines.mjs` | backend tests | 29 | not-reviewed |  |  |  |  |  |
| `backend-php/tests/contract/scenarios/53-conference-settings.mjs` | backend tests | 49 | not-reviewed |  |  |  |  |  |
| `backend-php/tests/contract/scenarios/54-members.mjs` | backend tests | 36 | not-reviewed |  |  |  |  |  |
| `backend-php/tests/contract/scenarios/55-member-invitations.mjs` | backend tests | 33 | not-reviewed |  |  |  |  |  |
| `backend-php/tests/contract/scenarios/60-committees.mjs` | backend tests | 42 | not-reviewed |  |  |  |  |  |
| `backend-php/tests/contract/scenarios/61-speakers.mjs` | backend tests | 36 | not-reviewed |  |  |  |  |  |
| `backend-php/tests/contract/scenarios/62-supporters.mjs` | backend tests | 38 | not-reviewed |  |  |  |  |  |
| `backend-php/tests/contract/scenarios/70-submission-metadata.mjs` | backend tests | 54 | not-reviewed |  |  |  |  |  |
| `backend-php/tests/contract/scenarios/71-submission-files.mjs` | backend tests | 58 | not-reviewed |  |  |  |  |  |
| `backend-php/tests/contract/scenarios/80-review-assignments.mjs` | backend tests | 48 | not-reviewed |  |  |  |  |  |
| `backend-php/tests/contract/scenarios/81-review-portal.mjs` | backend tests | 65 | not-reviewed |  |  |  |  |  |
| `backend-php/tests/contract/scenarios/90-schedule-resources.mjs` | backend tests | 94 | not-reviewed |  |  |  |  |  |
| `backend-php/tests/contract/scenarios/91-dashboard-dependencies.mjs` | backend tests | 19 | not-reviewed |  |  |  |  |  |
| `backend-php/tests/contract/scenarios/92-programme-pdf.mjs` | backend tests | 4 | not-reviewed |  |  |  |  |  |
| `backend-php/tests/contract/scenarios/93-email-templates.mjs` | backend tests | 21 | not-reviewed |  |  |  |  |  |
| `backend-php/tests/contract/scenarios/94-badges.mjs` | backend tests | 26 | not-reviewed |  |  |  |  |  |
| `backend-php/tests/contract/scenarios/95-reports.mjs` | backend tests | 18 | not-reviewed |  |  |  |  |  |
| `backend-php/tests/contract/scenarios/96-suggestions.mjs` | backend tests | 27 | not-reviewed |  |  |  |  |  |
| `backend-php/tests/contract/scenarios/97-email-webhooks.mjs` | backend tests | 14 | not-reviewed |  |  |  |  |  |
| `backend-php/tests/contract/scenarios/98-publication.mjs` | backend tests | 35 | not-reviewed |  |  |  |  |  |
| `backend-php/tests/contract/scenarios/99-archive.mjs` | backend tests | 38 | not-reviewed |  |  |  |  |  |
| `backend-php/tests/contract/scenarios/99-bulk-email.mjs` | backend tests | 51 | not-reviewed |  |  |  |  |  |
| `backend-php/tests/contract/start-php.sh` | backend tests | 6 | not-reviewed |  |  |  |  |  |
| `backend-php/tests/contract/zod/compare.mjs` | backend tests | 13 | not-reviewed |  |  |  |  |  |
| `backend-php/tests/contract/zod/generate.mjs` | backend tests | 27 | not-reviewed |  |  |  |  |  |
| `backend-php/tests/contract/zod/probe.ts` | backend tests | 5 | not-reviewed |  |  |  |  |  |
| `backend-php/tests/contract/zod/run-node.ts` | backend tests | 17 | not-reviewed |  |  |  |  |  |
| `backend-php/tests/contract/zod/run-php.php` | backend tests | 22 | not-reviewed |  |  |  |  |  |
| `backend-php/tests/contract/zod/samples.auth.json` | backend tests | 118 | not-reviewed |  |  |  |  |  |
| `e2e/abstractBook.spec.ts` | browser / unit test config and specs | 66 | not-reviewed |  |  |  |  |  |
| `e2e/adminPortal.spec.ts` | browser / unit test config and specs | 117 | not-reviewed |  |  |  |  |  |
| `e2e/agenda.spec.ts` | browser / unit test config and specs | 56 | not-reviewed |  |  |  |  |  |
| `e2e/analytics.spec.ts` | browser / unit test config and specs | 60 | not-reviewed |  |  |  |  |  |
| `e2e/audience.spec.ts` | browser / unit test config and specs | 185 | not-reviewed |  |  |  |  |  |
| `e2e/badges.spec.ts` | browser / unit test config and specs | 71 | not-reviewed |  |  |  |  |  |
| `e2e/bulkEmail.spec.ts` | browser / unit test config and specs | 46 | not-reviewed |  |  |  |  |  |
| `e2e/checkinMethods.spec.ts` | browser / unit test config and specs | 139 | not-reviewed |  |  |  |  |  |
| `e2e/conferenceFeatures.spec.ts` | browser / unit test config and specs | 80 | not-reviewed |  |  |  |  |  |
| `e2e/convenorPortal.spec.ts` | browser / unit test config and specs | 173 | not-reviewed |  |  |  |  |  |
| `e2e/feedback.spec.ts` | browser / unit test config and specs | 119 | not-reviewed |  |  |  |  |  |
| `e2e/main.spec.ts` | browser / unit test config and specs | 310 | not-reviewed |  |  |  |  |  |
| `e2e/nepalTime.ts` | browser / unit test config and specs | 25 | not-reviewed |  |  |  |  |  |
| `e2e/notifications.spec.ts` | browser / unit test config and specs | 79 | not-reviewed |  |  |  |  |  |
| `e2e/portal.spec.ts` | browser / unit test config and specs | 221 | not-reviewed |  |  |  |  |  |
| `e2e/programme.spec.ts` | browser / unit test config and specs | 91 | not-reviewed |  |  |  |  |  |
| `e2e/registration.spec.ts` | browser / unit test config and specs | 85 | not-reviewed |  |  |  |  |  |
| `e2e/registrationHelpers.ts` | browser / unit test config and specs | 17 | not-reviewed |  |  |  |  |  |
| `e2e/requireIsolatedSite.ts` | browser / unit test config and specs | 18 | not-reviewed |  |  |  |  |  |
| `e2e/responsive.spec.ts` | browser / unit test config and specs | 211 | not-reviewed |  |  |  |  |  |
| `e2e/reviewBidding.spec.ts` | browser / unit test config and specs | 145 | not-reviewed |  |  |  |  |  |
| `e2e/sessionTimer.spec.ts` | browser / unit test config and specs | 105 | not-reviewed |  |  |  |  |  |
| `e2e/submissions.spec.ts` | browser / unit test config and specs | 163 | not-reviewed |  |  |  |  |  |
| `e2e/suggestions.spec.ts` | browser / unit test config and specs | 77 | not-reviewed |  |  |  |  |  |
| `e2e/unsavedChanges.spec.ts` | browser / unit test config and specs | 149 | not-reviewed |  |  |  |  |  |
| `e2e/usabilityAudit.spec.ts` | browser / unit test config and specs | 190 | not-reviewed |  |  |  |  |  |
| `e2e/uxResilience.spec.ts` | browser / unit test config and specs | 100 | not-reviewed |  |  |  |  |  |
| `playwright.config.ts` | browser / unit test config and specs | 64 | not-reviewed |  |  |  |  |  |
| `playwright.crossbrowser.config.ts` | browser / unit test config and specs | 16 | not-reviewed |  |  |  |  |  |
| `vitest.config.ts` | browser / unit test config and specs | 11 | not-reviewed |  |  |  |  |  |
| `src/components/CommandPalette.test.ts` | frontend unit tests | 37 | not-reviewed |  |  |  |  |  |
| `src/components/superAdminGuard.test.ts` | frontend unit tests | 34 | not-reviewed |  |  |  |  |  |
| `src/components/ui/FormField.test.ts` | frontend unit tests | 41 | not-reviewed |  |  |  |  |  |
| `src/lib/api.test.ts` | frontend unit tests | 157 | not-reviewed |  |  |  |  |  |
| `src/lib/audienceFiles.test.ts` | frontend unit tests | 27 | not-reviewed |  |  |  |  |  |
| `src/lib/audienceProgramme.test.ts` | frontend unit tests | 76 | not-reviewed |  |  |  |  |  |
| `src/lib/certificateProgress.test.ts` | frontend unit tests | 29 | not-reviewed |  |  |  |  |  |
| `src/lib/color.test.ts` | frontend unit tests | 49 | not-reviewed |  |  |  |  |  |
| `src/lib/conferenceEnded.test.ts` | frontend unit tests | 19 | not-reviewed |  |  |  |  |  |
| `src/lib/dataTable.test.ts` | frontend unit tests | 98 | not-reviewed |  |  |  |  |  |
| `src/lib/datetime.test.ts` | frontend unit tests | 166 | not-reviewed |  |  |  |  |  |
| `src/lib/dirtyTracker.test.ts` | frontend unit tests | 153 | not-reviewed |  |  |  |  |  |
| `src/lib/docxLinks.test.ts` | frontend unit tests | 29 | not-reviewed |  |  |  |  |  |
| `src/lib/download.test.ts` | frontend unit tests | 50 | not-reviewed |  |  |  |  |  |
| `src/lib/forgetSavedTickets.test.ts` | frontend unit tests | 15 | not-reviewed |  |  |  |  |  |
| `src/lib/jsonLd.test.ts` | frontend unit tests | 15 | not-reviewed |  |  |  |  |  |
| `src/lib/markdown.test.ts` | frontend unit tests | 79 | not-reviewed |  |  |  |  |  |
| `src/lib/money.test.ts` | frontend unit tests | 15 | not-reviewed |  |  |  |  |  |
| `src/lib/qrDecode.test.ts` | frontend unit tests | 49 | not-reviewed |  |  |  |  |  |
| `src/lib/relativeTime.test.ts` | frontend unit tests | 29 | not-reviewed |  |  |  |  |  |
| `src/lib/sessionTimer.test.ts` | frontend unit tests | 123 | not-reviewed |  |  |  |  |  |
| `src/lib/useLivePoll.test.ts` | frontend unit tests | 27 | not-reviewed |  |  |  |  |  |
| `src/lib/validation.test.ts` | frontend unit tests | 28 | not-reviewed |  |  |  |  |  |
| `src/pages/convenor/keyDatesPayload.test.ts` | frontend unit tests | 48 | not-reviewed |  |  |  |  |  |
| `src/pages/portal/sidebarConfig.test.ts` | frontend unit tests | 28 | not-reviewed |  |  |  |  |  |
| `src/pages/verifyCertificate.test.ts` | frontend unit tests | 19 | not-reviewed |  |  |  |  |  |
| `backend-php/scripts/check-route-inventory.php` | migration/contract fixture and verification scripts | 41 | not-reviewed |  |  |  |  |  |
| `backend-php/scripts/dev/smtp-sink.php` | migration/contract fixture and verification scripts | 103 | not-reviewed |  |  |  |  |  |
| `backend-php/scripts/extract-scenario-steps.mjs` | migration/contract fixture and verification scripts | 30 | not-reviewed |  |  |  |  |  |
| `backend-php/scripts/import-reference-data.php` | migration/contract fixture and verification scripts | 394 | not-reviewed |  |  |  |  |  |
| `backend-php/scripts/inspect-bulk-email-contract.mjs` | migration/contract fixture and verification scripts | 11 | not-reviewed |  |  |  |  |  |
| `backend-php/scripts/inspect-bulk-email-quota.mjs` | migration/contract fixture and verification scripts | 18 | not-reviewed |  |  |  |  |  |
| `backend-php/scripts/inspect-phase3-test-state.php` | migration/contract fixture and verification scripts | 27 | not-reviewed |  |  |  |  |  |
| `backend-php/scripts/inspect-suggestion-digest.mjs` | migration/contract fixture and verification scripts | 17 | not-reviewed |  |  |  |  |  |
| `backend-php/scripts/local-db/backup.ps1` | migration/contract fixture and verification scripts | 106 | not-reviewed |  |  |  |  |  |
| `backend-php/scripts/local-db/configure-email.ps1` | migration/contract fixture and verification scripts | 113 | not-reviewed |  |  |  |  |  |
| `backend-php/scripts/local-db/create-super-admin.ps1` | migration/contract fixture and verification scripts | 45 | not-reviewed |  |  |  |  |  |
| `backend-php/scripts/local-db/provision.ps1` | migration/contract fixture and verification scripts | 141 | not-reviewed |  |  |  |  |  |
| `backend-php/scripts/local-db/restore-test.ps1` | migration/contract fixture and verification scripts | 79 | not-reviewed |  |  |  |  |  |
| `backend-php/scripts/local-db/switch-database.ps1` | migration/contract fixture and verification scripts | 114 | not-reviewed |  |  |  |  |  |
| `backend-php/scripts/local-db/verify-local.php` | migration/contract fixture and verification scripts | 183 | not-reviewed |  |  |  |  |  |
| `backend-php/scripts/mark-post-conference-contract-fixtures-ended.php` | migration/contract fixture and verification scripts | 35 | not-reviewed |  |  |  |  |  |
| `backend-php/scripts/publish-audience-questions-fixture.php` | migration/contract fixture and verification scripts | 32 | not-reviewed |  |  |  |  |  |
| `backend-php/scripts/reconcile-routes.mjs` | migration/contract fixture and verification scripts | 43 | not-reviewed |  |  |  |  |  |
| `backend-php/scripts/restore-e2e-conf-base-fixture.php` | migration/contract fixture and verification scripts | 73 | not-reviewed |  |  |  |  |  |
| `backend-php/scripts/seed-agenda-browser-contract.php` | migration/contract fixture and verification scripts | 49 | not-reviewed |  |  |  |  |  |
| `backend-php/scripts/seed-announcement-job-contract.php` | migration/contract fixture and verification scripts | 36 | not-reviewed |  |  |  |  |  |
| `backend-php/scripts/seed-archive-contract.mjs` | migration/contract fixture and verification scripts | 37 | not-reviewed |  |  |  |  |  |
| `backend-php/scripts/seed-audience-abstracts-contract.php` | migration/contract fixture and verification scripts | 63 | not-reviewed |  |  |  |  |  |
| `backend-php/scripts/seed-audience-certificate-progress.php` | migration/contract fixture and verification scripts | 63 | not-reviewed |  |  |  |  |  |
| `backend-php/scripts/seed-audience-questions-contract.php` | migration/contract fixture and verification scripts | 95 | not-reviewed |  |  |  |  |  |
| `backend-php/scripts/seed-audience-questions-read.php` | migration/contract fixture and verification scripts | 65 | not-reviewed |  |  |  |  |  |
| `backend-php/scripts/seed-auth-contract.php` | migration/contract fixture and verification scripts | 83 | not-reviewed |  |  |  |  |  |
| `backend-php/scripts/seed-auth-invitation-contract.php` | migration/contract fixture and verification scripts | 95 | not-reviewed |  |  |  |  |  |
| `backend-php/scripts/seed-bulk-email-contract.mjs` | migration/contract fixture and verification scripts | 40 | not-reviewed |  |  |  |  |  |
| `backend-php/scripts/seed-certificate-preview-contract.php` | migration/contract fixture and verification scripts | 46 | not-reviewed |  |  |  |  |  |
| `backend-php/scripts/seed-certificate-read-contract.php` | migration/contract fixture and verification scripts | 50 | not-reviewed |  |  |  |  |  |
| `backend-php/scripts/seed-email-log-retry-contract.php` | migration/contract fixture and verification scripts | 68 | not-reviewed |  |  |  |  |  |
| `backend-php/scripts/seed-email-webhook-fixtures.mjs` | migration/contract fixture and verification scripts | 21 | not-reviewed |  |  |  |  |  |
| `backend-php/scripts/seed-feedback-contract.php` | migration/contract fixture and verification scripts | 43 | not-reviewed |  |  |  |  |  |
| `backend-php/scripts/seed-me-notifications-contract.php` | migration/contract fixture and verification scripts | 78 | not-reviewed |  |  |  |  |  |
| `backend-php/scripts/seed-notification-dependencies-contract.php` | migration/contract fixture and verification scripts | 146 | not-reviewed |  |  |  |  |  |
| `backend-php/scripts/seed-programme-pdf-contract.php` | migration/contract fixture and verification scripts | 60 | not-reviewed |  |  |  |  |  |
| `backend-php/scripts/seed-public-invitations-contract.php` | migration/contract fixture and verification scripts | 97 | not-reviewed |  |  |  |  |  |
| `backend-php/scripts/seed-publication-fixtures.mjs` | migration/contract fixture and verification scripts | 33 | not-reviewed |  |  |  |  |  |
| `backend-php/scripts/seed-registration-badges-contract.php` | migration/contract fixture and verification scripts | 31 | not-reviewed |  |  |  |  |  |
| `backend-php/scripts/seed-report-formula-fixture.php` | migration/contract fixture and verification scripts | 39 | not-reviewed |  |  |  |  |  |
| `backend-php/scripts/start-node-contract.ts` | migration/contract fixture and verification scripts | 62 | not-reviewed |  |  |  |  |  |
| `backend-php/scripts/verify-admin-lifecycle-effects.mjs` | migration/contract fixture and verification scripts | 13 | not-reviewed |  |  |  |  |  |
| `backend-php/scripts/verify-admin-view-as.php` | migration/contract fixture and verification scripts | 27 | not-reviewed |  |  |  |  |  |
| `backend-php/scripts/verify-announcement-publisher.php` | migration/contract fixture and verification scripts | 41 | not-reviewed |  |  |  |  |  |
| `backend-php/scripts/verify-announcement-scheduler.php` | migration/contract fixture and verification scripts | 40 | not-reviewed |  |  |  |  |  |
| `backend-php/scripts/verify-archive-effects.mjs` | migration/contract fixture and verification scripts | 31 | not-reviewed |  |  |  |  |  |
| `backend-php/scripts/verify-audience-questions-effects.php` | migration/contract fixture and verification scripts | 63 | not-reviewed |  |  |  |  |  |
| `backend-php/scripts/verify-audience-ticket-email.mjs` | migration/contract fixture and verification scripts | 10 | not-reviewed |  |  |  |  |  |
| `backend-php/scripts/verify-audience-ticket-read.mjs` | migration/contract fixture and verification scripts | 13 | not-reviewed |  |  |  |  |  |
| `backend-php/scripts/verify-bulk-email-effects.mjs` | migration/contract fixture and verification scripts | 26 | not-reviewed |  |  |  |  |  |
| `backend-php/scripts/verify-bulk-quota-failure.mjs` | migration/contract fixture and verification scripts | 20 | not-reviewed |  |  |  |  |  |
| `backend-php/scripts/verify-certificate-issuance.mjs` | migration/contract fixture and verification scripts | 57 | not-reviewed |  |  |  |  |  |
| `backend-php/scripts/verify-certificate-list-revocation.php` | migration/contract fixture and verification scripts | 39 | not-reviewed |  |  |  |  |  |
| `backend-php/scripts/verify-certificate-release.php` | migration/contract fixture and verification scripts | 34 | not-reviewed |  |  |  |  |  |
| `backend-php/scripts/verify-certificate-template-assets.php` | migration/contract fixture and verification scripts | 40 | not-reviewed |  |  |  |  |  |
| `backend-php/scripts/verify-certificate-template-contract-effects.php` | migration/contract fixture and verification scripts | 46 | not-reviewed |  |  |  |  |  |
| `backend-php/scripts/verify-continuation-effects.php` | migration/contract fixture and verification scripts | 163 | not-reviewed |  |  |  |  |  |
| `backend-php/scripts/verify-db/prepare-schema.php` | migration/contract fixture and verification scripts | 94 | not-reviewed |  |  |  |  |  |
| `backend-php/scripts/verify-db/provision.ps1` | migration/contract fixture and verification scripts | 83 | not-reviewed |  |  |  |  |  |
| `backend-php/scripts/verify-db/run-integration.php` | migration/contract fixture and verification scripts | 434 | not-reviewed |  |  |  |  |  |
| `backend-php/scripts/verify-email-log-retry-admin-scope.mjs` | migration/contract fixture and verification scripts | 83 | not-reviewed |  |  |  |  |  |
| `backend-php/scripts/verify-email-retries.mjs` | migration/contract fixture and verification scripts | 172 | not-reviewed |  |  |  |  |  |
| `backend-php/scripts/verify-email-template-effects.mjs` | migration/contract fixture and verification scripts | 88 | not-reviewed |  |  |  |  |  |
| `backend-php/scripts/verify-email-webhook-effects.mjs` | migration/contract fixture and verification scripts | 21 | not-reviewed |  |  |  |  |  |
| `backend-php/scripts/verify-phase1-database.php` | migration/contract fixture and verification scripts | 173 | not-reviewed |  |  |  |  |  |
| `backend-php/scripts/verify-post-conference-contract-effects.php` | migration/contract fixture and verification scripts | 50 | not-reviewed |  |  |  |  |  |
| `backend-php/scripts/verify-programme-pdf-contract.php` | migration/contract fixture and verification scripts | 40 | not-reviewed |  |  |  |  |  |
| `backend-php/scripts/verify-publication-concurrency-effects.mjs` | migration/contract fixture and verification scripts | 23 | not-reviewed |  |  |  |  |  |
| `backend-php/scripts/verify-publication-concurrency.mjs` | migration/contract fixture and verification scripts | 26 | not-reviewed |  |  |  |  |  |
| `backend-php/scripts/verify-publication-effects.mjs` | migration/contract fixture and verification scripts | 29 | not-reviewed |  |  |  |  |  |
| `backend-php/scripts/verify-registration-attendance.php` | migration/contract fixture and verification scripts | 40 | not-reviewed |  |  |  |  |  |
| `backend-php/scripts/verify-registration-bulk-confirm.php` | migration/contract fixture and verification scripts | 32 | not-reviewed |  |  |  |  |  |
| `backend-php/scripts/verify-registration-category-checkin.php` | migration/contract fixture and verification scripts | 35 | not-reviewed |  |  |  |  |  |
| `backend-php/scripts/verify-registration-fee-effects.php` | migration/contract fixture and verification scripts | 33 | not-reviewed |  |  |  |  |  |
| `backend-php/scripts/verify-registration-lifecycle.php` | migration/contract fixture and verification scripts | 49 | not-reviewed |  |  |  |  |  |
| `backend-php/scripts/verify-registration-payment-settings.php` | migration/contract fixture and verification scripts | 35 | not-reviewed |  |  |  |  |  |
| `backend-php/scripts/verify-registration-payments.php` | migration/contract fixture and verification scripts | 40 | not-reviewed |  |  |  |  |  |
| `backend-php/scripts/verify-registration-receipts.php` | migration/contract fixture and verification scripts | 30 | not-reviewed |  |  |  |  |  |
| `backend-php/scripts/verify-registration-rejection.php` | migration/contract fixture and verification scripts | 34 | not-reviewed |  |  |  |  |  |
| `backend-php/scripts/verify-schedule-change-email-job.php` | migration/contract fixture and verification scripts | 134 | not-reviewed |  |  |  |  |  |
| `backend-php/scripts/verify-suggestions-effects.mjs` | migration/contract fixture and verification scripts | 34 | not-reviewed |  |  |  |  |  |
| `backend-php/scripts/verify-worker-fixture.php` | migration/contract fixture and verification scripts | 166 | not-reviewed |  |  |  |  |  |
| `backend-php/scripts/webhook-contract-router.php` | migration/contract fixture and verification scripts | 20 | not-reviewed |  |  |  |  |  |
| `load/scenario.js` | test lab / load / UI audit tooling | 154 | not-reviewed |  |  |  |  |  |
| `scripts/test-lab/app-privileges-check.sh` | test lab / load / UI audit tooling | 20 | not-reviewed |  |  |  |  |  |
| `scripts/test-lab/check-mail.mjs` | test lab / load / UI audit tooling | 31 | not-reviewed |  |  |  |  |  |
| `scripts/test-lab/concurrency-race.php` | test lab / load / UI audit tooling | 30 | not-reviewed |  |  |  |  |  |
| `scripts/test-lab/concurrency-race.sh` | test lab / load / UI audit tooling | 39 | not-reviewed |  |  |  |  |  |
| `scripts/test-lab/contract.mjs` | test lab / load / UI audit tooling | 132 | not-reviewed |  |  |  |  |  |
| `scripts/test-lab/db-changes-test.sh` | test lab / load / UI audit tooling | 55 | not-reviewed |  |  |  |  |  |
| `scripts/test-lab/feature-api.mjs` | test lab / load / UI audit tooling | 695 | not-reviewed |  |  |  |  |  |
| `scripts/test-lab/feature-backup.sh` | test lab / load / UI audit tooling | 40 | not-reviewed |  |  |  |  |  |
| `scripts/test-lab/feature-drop-new.sql` | test lab / load / UI audit tooling | 6 | not-reviewed |  |  |  |  |  |
| `scripts/test-lab/feature-env.sh` | test lab / load / UI audit tooling | 71 | not-reviewed |  |  |  |  |  |
| `scripts/test-lab/feature-fixture.sql` | test lab / load / UI audit tooling | 77 | not-reviewed |  |  |  |  |  |
| `scripts/test-lab/feature-load.mjs` | test lab / load / UI audit tooling | 149 | not-reviewed |  |  |  |  |  |
| `scripts/test-lab/feature-migrations.sh` | test lab / load / UI audit tooling | 46 | not-reviewed |  |  |  |  |  |
| `scripts/test-lab/feature-pitr.sh` | test lab / load / UI audit tooling | 80 | not-reviewed |  |  |  |  |  |
| `scripts/test-lab/feature-rehearsal.sh` | test lab / load / UI audit tooling | 82 | not-reviewed |  |  |  |  |  |
| `scripts/test-lab/feature-rollback-test.sh` | test lab / load / UI audit tooling | 46 | not-reviewed |  |  |  |  |  |
| `scripts/test-lab/feature-scale-data.sql` | test lab / load / UI audit tooling | 92 | not-reviewed |  |  |  |  |  |
| `scripts/test-lab/feature-scale.mjs` | test lab / load / UI audit tooling | 139 | not-reviewed |  |  |  |  |  |
| `scripts/test-lab/index-rehearsal.sh` | test lab / load / UI audit tooling | 68 | not-reviewed |  |  |  |  |  |
| `scripts/test-lab/lab.sh` | test lab / load / UI audit tooling | 234 | not-reviewed |  |  |  |  |  |
| `scripts/test-lab/load-seed.sql` | test lab / load / UI audit tooling | 25 | not-reviewed |  |  |  |  |  |
| `scripts/test-lab/load.mjs` | test lab / load / UI audit tooling | 40 | not-reviewed |  |  |  |  |  |
| `scripts/test-lab/pdf-qr.mjs` | test lab / load / UI audit tooling | 78 | not-reviewed |  |  |  |  |  |
| `scripts/test-lab/pitr-drill.sh` | test lab / load / UI audit tooling | 105 | not-reviewed |  |  |  |  |  |
| `scripts/test-lab/pitr-test.sh` | test lab / load / UI audit tooling | 61 | not-reviewed |  |  |  |  |  |
| `scripts/test-lab/scale-bench.sh` | test lab / load / UI audit tooling | 49 | not-reviewed |  |  |  |  |  |
| `scripts/test-lab/scale-seed-c.sql` | test lab / load / UI audit tooling | 69 | not-reviewed |  |  |  |  |  |
| `scripts/test-lab/scale-seed-d.sql` | test lab / load / UI audit tooling | 50 | not-reviewed |  |  |  |  |  |
| `scripts/test-lab/schema-manifest.sh` | test lab / load / UI audit tooling | 45 | not-reviewed |  |  |  |  |  |
| `scripts/ui-ux/a11y-audit.mjs` | test lab / load / UI audit tooling | 41 | not-reviewed |  |  |  |  |  |
| `scripts/ui-ux/failure-sweep.mjs` | test lab / load / UI audit tooling | 51 | not-reviewed |  |  |  |  |  |
| `scripts/ui-ux/probe.mjs` | test lab / load / UI audit tooling | 116 | not-reviewed |  |  |  |  |  |
| `scripts/ui-ux/visual-compare.mjs` | test lab / load / UI audit tooling | 49 | not-reviewed |  |  |  |  |  |
| `deploy/scalable/load.js` | verification scripts | 52 | not-reviewed |  |  |  |  |  |
| `scripts/email-verify.mjs` | verification scripts | 412 | not-reviewed |  |  |  |  |  |
| `scripts/lifecycle-check.mjs` | verification scripts | 216 | not-reviewed |  |  |  |  |  |
| `scripts/run-load-tests.ps1` | verification scripts | 49 | not-reviewed |  |  |  |  |  |
| `scripts/scalable-invite-check.mjs` | verification scripts | 85 | not-reviewed |  |  |  |  |  |
| `scripts/scalable-test.mjs` | verification scripts | 117 | not-reviewed |  |  |  |  |  |
| `scripts/security-probe.mjs` | verification scripts | 139 | not-reviewed |  |  |  |  |  |
| `scripts/uat-setup.mjs` | verification scripts | 188 | not-reviewed |  |  |  |  |  |
| `scripts/uat-tracker.py` | verification scripts | 252 | not-reviewed |  |  |  |  |  |
