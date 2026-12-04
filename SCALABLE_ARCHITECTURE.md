# Scalable architecture

Status 2026-12-04: **built and tested on this computer** at http://localhost:8080, separate from the daily application at
http://localhost. Diagrams: [docs/ARCHITECTURE_DIAGRAMS.md](docs/ARCHITECTURE_DIAGRAMS.md). Measurements:
[LOAD_TEST_REPORT.md](LOAD_TEST_REPORT.md). How to run it: [INFRASTRUCTURE_SETUP.md](INFRASTRUCTURE_SETUP.md).

It stays one Laravel application (a modular monolith). Several identical copies run behind a load balancer and share the
database, files and limits. All copies run on one computer, so this shows horizontal scaling, **not high availability**.

## What was in the way

| Found in the application | Result |
|---|---|
| Sessions in MySQL | Already shared; unchanged |
| Background jobs use row locks and unique keys | Safe with several schedulers and workers; unchanged |
| S3 file storage driver | Already existed; now used |
| Rate limits counted on each server | Now in Redis; each copy counts alone if Redis is down |
| Email worker kept dead database connections after a database restart | Fixed (also affected XAMPP) |
| Several workers could pass the daily email limit | Fixed: workers claim in turn |
| Email worker was cut off mid-message when stopped | Now finishes the message first |
| PDF fonts existed only on this computer | Now part of the application |
| Production image: workers could not start, OPcache off, build would fail | Fixed |

## Services

| Service | Purpose | Memory used / limit |
|---|---|---|
| gateway (nginx) | React files, load balancing | 17 / 96 MB |
| app x 2 (PHP-FPM, up to 8 requests each) | API | 60-95 / 640 MB each |
| worker, scheduler | Email, timed jobs | 60, 35 / 192, 256 MB |
| mysql | Synthetic database, 71 tables, 14 triggers | about 175-500 / 900 MB |
| redis | Rate limits only | 7 / 96 MB |
| storage (S3-compatible) | Private uploaded files | 11 / 192 MB |
| mail-catcher | Catches every email | 7 / 96 MB |
| Monitoring (optional) | Prometheus, Grafana, exporters | about 340 MB |

## Decisions

- **No page cache in Redis.** The most visited query takes 0.9 ms of an 8 ms answer. A cache would save almost nothing and
  could show old data or another conference's data.
- **MySQL keeps the email queue.** It is written in the same transaction as the change that causes the email.
- **No Kubernetes, sharding, replication or extra message broker.** Nothing measured needs them.
- The application network has **no internet access**, so a test can never send real email.

## Remaining single points of failure

The computer, MySQL, the file storage and the load balancer. Redis is not one: the site works without it.
