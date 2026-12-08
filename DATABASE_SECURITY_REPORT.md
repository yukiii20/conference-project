# Database security report

Security review of the database layer (December 2026): how it is reached, what each account may do, how queries are
built, how personal data and secrets are stored, and what remains open. Companion: [audit](DATABASE_AUDIT.md) sections
5 and 7.

## 1. Network exposure

- MySQL and Redis publish **no port**. They sit on the internal Docker network `private`; only the application, worker,
  scheduler, exporter and backup containers can reach them. The load balancer listens on 127.0.0.1 / ::1 only
  (verified by `scripts/scalable-test.mjs`: "only loopback ports are published").
- On the operational copy the application, worker and scheduler also join an `internet` network, because e-mail
  goes to Brevo (`deploy/scalable/live.yaml`); MySQL and Redis are only on `private`, which has no internet access. On
  the test copy nothing reaches outside (verified: "application containers cannot reach the internet or Brevo").
- Throwaway databases used for benchmarks and rehearsals run with `--network none`.

## 2. Accounts and least privilege

| Account | Rights | Notes |
|---|---|---|
| Application (`cms_local_app`) | SELECT, INSERT; UPDATE, DELETE on 70 of 71 tables; no DDL | cannot alter or erase the audit log |
| Owner (`cms_local_owner`) | data + TRIGGER | **locked**; unlocked only for schema work |
| `root` | all | used from inside the container for backups and approved schema changes |
| Monitor (`cms_scale_monitor`, test copy) | PROCESS, REPLICATION CLIENT, max 3 connections | feeds every Grafana database panel; SELECT/UPDATE on application tables refused (tested) |

The audit log is protected twice: triggers refuse UPDATE and DELETE, and the application account lacks the privilege.

## 3. SQL injection

All 1,228 SQL calls in `backend-php/app` were reviewed. About 100 build SQL text dynamically (optional filters, column
lists, ORDER BY); in every one the identifiers come from a fixed allow-list in the code and every value is a bound
parameter. The PDO connection sets the character set in the DSN, so emulated prepares are safe. The runtime probe
(`scripts/security-probe.mjs`, 38/38 on 2026-12-08) also sends injection payloads to search parameters and a path id:
no errors and no leaks, and error answers never contain SQL or stack traces.

## 4. Conference isolation

Composite foreign keys `(parent_id, conference_id)` make cross-conference references impossible in the database. The
runtime probe (38/38) sets up a second conference and checks role and conference boundaries over the API (for example
an author cannot list members or send bulk e-mail, a reviewer cannot read the e-mail log), plus CSRF, session cookie
and mass-assignment protections.

## 5. Secrets and personal data at rest

| Data | Stored as |
|---|---|
| Passwords | bcrypt (`$2y$`) |
| Session, sign-in/reset and invitation tokens | SHA-256 hash only (`token_hash`); the token itself exists only in the cookie or the e-mail |
| IP addresses of anonymous feedback | hash (`conference_feedback.ip_hash`) |
| One-time links in the e-mail log | replaced by `[redacted]` when the message is sent or finally fails (keys ending `_url`, `_link`, `token`); verified on the operational rows: every sent or failed message with a link is redacted; only the deliberately held invitation #51 still holds its link |
| Calendar-feed token, certificate verification code, ticket QR code | plain, because the product shows them again or prints them; each is a random bearer value that grants read access to one item only |
| Uploaded files | object storage, private bucket; the database holds only the storage key |

## 6. Backups

Backups contain all personal data and, in `config/live.env`, the database passwords and the e-mail provider key. The
backup folders are readable only by the owner's Windows account, SYSTEM and Administrators (checked with `icacls`);
`scalable.ps1 -CopyTo` leaves `live.env` out of the external copy. Restore tests run in a separate, network-less MySQL.

## 7. Open findings

| # | Finding | Risk here | Proposal |
|---|---|---|---|
| F5 | No binary log | recovery only to the last daily backup | enable `log_bin` with a retention period (restart; owner's approval) |
| F6 | The operational exporter would use the application account when monitoring is started (`live.env` has no `DB_MONITOR_USER`) | low: monitoring is local and optional | set `DB_MONITOR_USER`/`DB_MONITOR_PASSWORD` in `live.env` and create the read-only account (done and tested on the test copy) |
| F7 | No encryption at rest; TLS available but not required inside the Docker network | low on one computer with no published port | on a server: disk encryption, and `require_secure_transport=ON` if the database moves to another host |
| F8 | `root@'%'` exists | low: no published port | restrict to `localhost` at the next approved privilege change |
| P1 | The audit log keeps old/new values and cannot be edited by the application | personal data cannot be erased on request | write an approved, logged DBA procedure for erasure and a retention period |
