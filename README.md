# Conference Management System

A web application for running academic conferences end to end: public conference pages, sign-up and invitations, paper
submission and double-blind review, decisions, programme and rooms, registration and payment receipts, QR tickets and
check-in, certificates with public verification, announcements and email, reports and an audit log.

Built as a university project in Nepal. It currently runs on one computer as a Docker deployment, used by the project owner.
**It is not publicly deployed**, and it has not been tested at large scale beyond what is reported below.

![Home page (synthetic data)](docs/images/ui-ux/visual/home-after.png)

## Contents

[Features](#features) · [Technology](#technology) · [Architecture](#architecture) · [Screenshots](#screenshots) ·
[Getting started](#getting-started) · [Development](#development-workflow) · [Testing](#testing) ·
[Performance](#performance) · [Security](#security) · [Limitations](#limitations) · [Team](#team-and-contributing)

## Features

| Area | What it does |
|---|---|
| Public site | conference discovery, conference pages, programme, calls for papers, certificate verification |
| Accounts | sign-up with email confirmation, invitations with one-time links, password reset, role requests |
| Roles | Super Admin, convenor, manager, reviewer, session chair, staff, author, attendee; permissions checked on the server ([role matrix](docs/role-matrix.md)) |
| Papers | abstract and full-paper submission with private files and versions, tracks, reviewer bidding and assignment, reviews, decisions, revisions |
| Event | rooms, sessions and schedule (with change emails and calendar feed), registration categories, payment receipts, QR tickets, check-in, badges |
| After the event | certificates, feedback, abstract book, archive and publication, reports and exports (Excel, CSV, PDF) |
| Communication | announcements, bulk email, email templates, an email log showing queued / accepted / delivered / failed |
| Operations | audit log, platform settings, health check, automatic verified backups, optional Prometheus/Grafana monitoring |

## Technology

| Layer | Technology |
|---|---|
| Frontend | React 19, TypeScript, Vite, React Router, Tailwind CSS, Zod, Recharts, ZXing (QR) |
| Backend | PHP 8.3, Laravel 12 (console, scheduler), a small custom HTTP kernel, 38 feature modules |
| Database | MySQL 8 (71 tables, 14 triggers; foreign keys, unique keys, checks) |
| Infrastructure | Docker Compose: nginx load balancer, 2× PHP-FPM, email worker, scheduler, Redis, S3-compatible storage |
| Email | Brevo HTTP API with a database-backed queue; Mailpit for local testing |
| Testing | PHPUnit, Vitest, Playwright, k6, Node contract tests |
| Monitoring | Prometheus, Grafana, nginx/MySQL/Redis exporters (optional) |

The project started with a Node/Express backend (still in `server/` as a frozen reference) and was migrated
endpoint by endpoint to PHP, checked by a contract suite that compares both APIs' answers and database effects.

## Architecture

A **modular monolith**: one application and one database. It scales by running identical copies behind a load balancer,
which share sessions (MySQL), files (S3 storage) and rate limits (Redis). Background work (email, reminders, scheduled
announcements) runs in one worker and one scheduler, with row locks so that nothing is done twice.

![Scalable environment](docs/images/diagrams/03-scalable-environment-docker.png)

More: [architecture](docs/ARCHITECTURE.md) · [diagrams](docs/ARCHITECTURE_DIAGRAMS.md) ·
[one request step by step](docs/images/diagrams/04-one-request-step-by-step.png) ·
[email queue](docs/images/diagrams/09-email-queue-and-workers.png) · [email system](EMAIL_SYSTEM_GUIDE.md)

## Screenshots

All screenshots use synthetic test data.

| Convenor dashboard | Email log |
|---|---|
| ![Convenor dashboard](docs/images/ui-ux/visual/convenor-dashboard-after.png) | ![Email log](docs/images/email-page.png) |
| **Conference page** | **Monitoring (Grafana)** |
| ![Conference page](docs/images/ui-ux/visual/conference-after.png) | ![Grafana](docs/images/grafana-dashboard.png) |

## Getting started

Everything runs locally with synthetic data; no keys or accounts are needed. Full instructions:
**[TEAM_SETUP.md](TEAM_SETUP.md)**.

```bash
git clone https://github.com/yukiii20/conference-project.git
cd conference-project
git switch php-backend
npm ci
cd backend-php && composer install && cd ..
cd server && npm ci && cd ..
```

Then either the **test lab** (`bash scripts/test-lab/lab.sh up`, a throwaway MySQL with synthetic accounts) or the
**Docker test copy** (`start-scalable.bat` → http://localhost:8090, caught email at http://localhost:8026, sign in as
`e2e-admin@example.com` / `Str0ng!Pass1`). Requirements: Windows 10/11 for the helper scripts, Node 22+, PHP 8.2+,
Composer, MySQL 8 programs, Docker Desktop (for the Docker copy).

## Development workflow

Feature branches from `php-backend`, pull requests with review, tests before merging, additive SQL changes in
`database-schema/changes/`. See **[CONTRIBUTING.md](CONTRIBUTING.md)** and the coding and data rules in
[AGENTS.md](AGENTS.md). The database structure and non-sensitive reference data are in [`database-schema/`](database-schema).

## Testing

Results of the last full runs (December 2026), all on synthetic data:

| Suite | Result |
|---|---|
| PHP unit/feature tests (PHPUnit) | 93 / 93 |
| Frontend unit tests (Vitest) | 152 / 152; lint and production build clean |
| Browser tests (Playwright, 22 files, one worker) | all pass |
| Contract tests, PHP vs the original Node API (88 scenarios) | 87; the remaining one is a race in the old Node reference (PHP correct) |
| Email system (invitations, password reset, provider outages, isolation, every template) | 111 / 111 |
| Docker resilience (replicas, shared storage, one delivery per email, daily limit, restarts) | 22 / 22 |
| Security probe (access control, cross-conference isolation, CSRF, injection, sessions, headers, rate limits) | 38 / 38 |

GitHub Actions runs lint, unit tests, the build and the route inventory on every push and pull request
([.github/workflows/ci.yml](.github/workflows/ci.yml)). Details: [EMAIL_TEST_REPORT.md](EMAIL_TEST_REPORT.md),
[FINAL_PROJECT_REPORT.md](FINAL_PROJECT_REPORT.md).

## Performance

Measured with k6 on **one Windows computer** (20 logical processors, 16 GB memory, about 2 GB free), against 10,000 people,
8,000 registrations and 300 conferences. Simulated people browse with 0.5–1.5 s pauses (45 % visitors, 30 % authors,
15 % organisers, 6 % administrators, 4 % writes); load generator and server on the same machine.

| Simulated people | XAMPP-style single server | 1 Docker copy | 2 Docker copies |
|---|---|---|---|
| 100 | 21 req/s, p95 3,877 ms | 196 req/s, p95 43 ms | 196 req/s, p95 43 ms |
| 500 | — | 246 req/s, p95 1,990 ms | **398 req/s, p95 887 ms** |

0 % errors in every run. Beyond two copies the database CPU was the limit on this machine. This shows horizontal
scaling on one host, **not** high availability or capacity for thousands of simultaneous users.
Full report: [LOAD_TEST_REPORT.md](LOAD_TEST_REPORT.md).

## Security

Server-side sessions in `HttpOnly`, `SameSite=Lax` cookies (only a hash is stored); exact-origin CSRF checks plus Fetch
Metadata; parameterised SQL everywhere; strict CSP on API answers; permissions and conference isolation checked on the
server; private files only through permission-checked routes; one-time tokens hashed, expiring and single-use; rate limits
shared through Redis; containers run without root or capabilities; the application's database account cannot change
tables, and the audit log is append-only. Email is guarded so that test databases can never send real mail.

Known findings and their status are in [SECURITY_AUDIT.md](SECURITY_AUDIT.md) and [GIT_HISTORY_AUDIT.md](GIT_HISTORY_AUDIT.md)
(including credentials that were once committed and have since been rotated). No external penetration test has been done.

## Limitations

- Runs on one computer; not deployed on a public server. A deployment plan exists ([DEPLOYMENT_GUIDE.md](DEPLOYMENT_GUIDE.md)).
- Email links point to the local address; email "delivered/bounced" status needs a public address for the provider's webhook.
- The sender is a free-mail address; a verified domain is needed for reliable delivery.
- No off-site backups or external monitoring yet.
- PDF certificates and badges lack Devanagari (Nepali) fonts; the members list loads all members at once.
- Helper scripts are Windows-only.

## Team and contributing

Developed by the project team listed on the site's team page. New contributors: [TEAM_SETUP.md](TEAM_SETUP.md), then
[CONTRIBUTING.md](CONTRIBUTING.md). University demonstration: [DEMO_CHECKLIST.md](DEMO_CHECKLIST.md). Operating the
running system: [HANDOVER.md](HANDOVER.md).

No licence has been chosen yet: all rights are reserved by the authors until one is added.
