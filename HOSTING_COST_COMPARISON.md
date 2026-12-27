# Hosting configurations and cost comparison

## Update 2026-12-27 — prices re-checked on official sources

| Item | Official figure (2026-12-27, excl. VAT) | Source |
|---|---|---|
| Vultr `vc2-2c-4gb` (2 vCPU, 4 GB, 80 GB, 3 TB) | **$20/month**, available in Mumbai `bom`, Bangalore `blr`, Delhi `del` at that price | Vultr public plans API `api.vultr.com/v2/plans` (vultr.com/pricing refuses automated reading) |
| Vultr `vc2-4c-8gb` (4 vCPU, 8 GB, 160 GB, 4 TB) | $40/month (same regions) | same |
| DigitalOcean Basic 2 vCPU/4 GB/80 GB/4 TB; 4/8/160/5 TB | $24 / $48 per month; per-second billing; backups +20 % weekly / +30 % daily | digitalocean.com/pricing/droplets |
| Hetzner CX23 / CX33 / CX43 (incl. IPv4) | €5.99 / €8.99 / €16.49 — **every cloud plan (CX and CPX) "currently unavailable"** | hetzner.com/cloud |
| Cloudflare R2 Standard | 10 GB-month free; **$0.0185/GB-month** above it for new subscriptions from 2027-01-01 (was $0.015); no egress fees | developers.cloudflare.com/r2/pricing |
| Domain at Cloudflare (at cost) | .com $11.17 registration and renewal; .org $8.50 / $11.20 | cfdomainpricing.com (third-party list; Cloudflare's page only says "at cost") |
| UptimeRobot free | 50 monitors, 5-minute checks, commercial use allowed | uptimerobot.com/pricing |
| Healthchecks.io Hobbyist | free, 20 checks | healthchecks.io/pricing |
| Brevo | **not verified**: brevo.com and help.brevo.com refuse automated reading — confirm the free daily limit and Starter price in a browser | — |

**Recommendation unchanged:** Vultr `vc2-2c-4gb`, Ubuntu 24.04 LTS, Mumbai or Bangalore; ≈ **$21/month** with the
domain (resize to `vc2-4c-8gb`, $40, for peak days). Purchase list and configuration values:
FINAL_RELEASE_CHECKLIST.md §3. The 2026-12-26 analysis below is unchanged.

---

# Hosting configurations and cost comparison (2026-12-26)

Nothing has been bought. Prices are third-party figures checked on 2026-12-26 (sources at the end), excluding VAT/GST;
**confirm them on the provider's own order page before buying.** This file replaces the price tables in
PUBLIC_DEPLOYMENT_PLAN.md §3, §17 and §18 (those stay as the history of the 2026-12-11 estimate).

## 1. What the sizes are based on

**Measured** (on this computer, Intel i9-12900H, Docker test copy with the production stack: nginx, 2 × PHP-FPM,
MySQL 8, Redis, storage; k6 mixed workload of public pages, sign-in, dashboards, uploads, check-in):

| Measurement | Value | Source |
|---|---|---|
| Live copy idle, 8 containers | ≈ 410 MiB RAM in total | PUBLIC_DEPLOYMENT_PLAN.md §2 |
| Memory limits of the whole stack (worst case) | ≈ 3.0 GiB | compose.yaml limits |
| 100 simultaneous simulated users | 206 req/s, p95 34 ms, 0 % errors; ≈ 1.6 cores PHP + 1 core MySQL | LOAD_TEST_REPORT.md |
| 250 simultaneous simulated users | 507–511 req/s, p95 37–59 ms, 0 % errors; ≈ 4–5 cores PHP + 2.5–3 cores MySQL | FINAL_RELEASE_READINESS_REPORT.md step 25 |
| Database at 100,000 users / 300,000 registrations | every benchmarked query ≤ 13 ms | DATABASE_BENCHMARK_REPORT.md |
| Database today | 212 MB (live); images 1.0 GB app + 0.13 GB gateway | |

**Estimated** (not measured): a shared cloud vCPU is slower than one core of this computer, often by half, so a
2-vCPU server is expected to carry roughly a third of the 250-user result. "Simultaneous users" means people clicking
at the same moment, not accounts. A database benchmarked with 100,000 records says nothing about 100,000 people online
at once; that is **not** claimed.

A university conference typically has 50–150 people active at the same moment at its peaks (submission deadline
evening, check-in morning, live Q&A in a full hall).

## 2. Three configurations

| | 1. Minimum practical production | 2. **Recommended** for regular conference operations | 3. Larger, higher concurrency |
|---|---|---|---|
| CPU | 2 vCPU | 4 vCPU | 8 vCPU (dedicated or "CPU-optimised" preferred) |
| RAM | 4 GB | 8 GB | 16 GB |
| Disk | 80 GB SSD | 80–160 GB SSD | 160–320 GB SSD (+ block volume for files) |
| Stack settings | `APP_REPLICAS=2`, `FPM_MAX_CHILDREN=6`, `MYSQL_BUFFER=512M` (`MYSQL_MEM_LIMIT=900m`), monitoring "alerts" only | `APP_REPLICAS=2`, `FPM_MAX_CHILDREN=8`, `MYSQL_BUFFER=1G` (`MYSQL_MEM_LIMIT=1600m`), monitoring "alerts" (Grafana on demand) | `APP_REPLICAS=4`, `FPM_MAX_CHILDREN=8` (each copy is capped at 640 MiB), `MYSQL_BUFFER=4G` (`MYSQL_MEM_LIMIT=5g`), monitoring "full" |
| Expected workload (estimate) | one conference, ≈ 50–80 simultaneous users | ≈ 100–150 simultaneous users at peaks, several conferences per year | several conferences at once, ≈ 250+ simultaneous users |
| Backup storage | local 14 days (≈ 1–2 GB) + off-site restic (Cloudflare R2 free 10 GB) | same | same + provider snapshots |
| Network | static IPv4 (Brevo authorises it), IPv6 optional, ≥ 1 TB/month transfer (a conference uses a few GB) | same | same |
| Limits | little memory headroom for an update next to the running copy; one server = single point of failure | one server = single point of failure (two PHP copies protect against a crashed process, not a failed server) | still one server; real high availability needs a second server and a managed database (out of scope) |
| Scaling | resize in the provider panel to configuration 2 (minutes, one reboot) | resize to 3; or more PHP copies if CPU is free (`PhpQueueing` alert with idle CPU) | second server behind a load balancer + managed MySQL (DEPLOYMENT_GUIDE.md option C) |

Bottleneck order from the measurements: PHP CPU first, then MySQL CPU; memory is not the limit (≤ 640 MiB per PHP
copy at 250 users). More copies help only when CPU is idle; more CPU helps when copies are busy.

## 3. Providers (Docker-capable Linux VPS with static IPv4 and a free firewall)

| Provider, region (latency from Kathmandu, estimate) | 2 vCPU / 4 GB | 4 vCPU / 8 GB | 8 vCPU / 16 GB | Notes |
|---|---|---|---|---|
| **Vultr** Regular Cloud Compute, Mumbai / Bangalore / Delhi (≈ 40–70 ms) | **≈ $20** (80 GB, 3 TB) | ≈ $40 (160 GB, 4 TB) | ≈ $80 | India regions; some locations priced differently — check the panel |
| DigitalOcean Basic, Bangalore (≈ 40–60 ms) | ≈ $24 (80 GB, 4 TB) | ≈ $48 (160 GB, 5 TB) | ≈ $96 | one price list worldwide; per-second billing since 2026-01-01; backups +20 %/+30 % |
| Hetzner Cloud CX (cost-optimised), Germany / Finland (≈ 150–200 ms) | CX23 ≈ €5.49 + €0.50 IPv4 | **CX33 ≈ €8.49 + €0.50 IPv4** | CX53 | cheapest by far, 20 TB transfer — but these plans have shown "currently not available" for new orders since mid-2026 |
| Hetzner Cloud CPX (regular), Germany | — | CPX32 (4 vCPU, 8 GB, 160 GB): price reported between €13.49 and €35.99 — check | — | the usual alternative when CX is not orderable |

## 4. Other monthly costs

| Item | Choice | ≈ cost |
|---|---|---|
| Domain | `.com`/`.org` at an at-cost registrar (Cloudflare Registrar ≈ $10.44/year, Porkbun ≈ $11–12/year); a university subdomain (`cms.<university>.edu.np`) is free if the IT office agrees | ≈ $1/month |
| E-mail | Brevo free plan: 300 e-mails/day (unused sends do not carry over); Starter from ≈ $9/month (5,000/month, no daily cap) if a conference needs more on one day | $0 (≈ $9) |
| Off-site backups | Cloudflare R2: 10 GB storage free, no egress fees ($0.015/GB-month above); daily backups are a few MB compressed and de-duplicated | $0 |
| Uptime monitoring | UptimeRobot / Better Stack free plan + Healthchecks.io free (backup heartbeat) | $0 |
| Provider snapshots | optional, +20 % of the server price | $0–5 |

## 5. Estimated monthly totals

| | Minimum | Recommended | Larger |
|---|---|---|---|
| Vultr (India) | **≈ $21** | ≈ $41 | ≈ $90 (+ Brevo Starter) |
| DigitalOcean (Bangalore) | ≈ $25 | ≈ $49 | ≈ $106 |
| Hetzner CX (EU), if orderable | ≈ €7 | **≈ €10** | ≈ €25–30 |

## 6. Recommendation for the initial release

**Vultr Regular Cloud Compute, 2 vCPU / 4 GB / 80 GB, in Mumbai or Bangalore (≈ $20/month), Ubuntu 24.04 LTS** —
configuration 1, with the documented resize to 4 vCPU / 8 GB (≈ $40) one or two days before a large conference's
submission deadline or check-in morning, and back afterwards if the provider allows shrinking (otherwise keep 4/8).

Why: it can be ordered today (the cheaper Hetzner CX33 has been unavailable to new customers for months), it is the
lowest-priced orderable option with a static IPv4 in a region close to Nepal (mobile participants feel 40–70 ms far
less than 150–200 ms), and the measured stack fits in 4 GB with headroom. **If Hetzner CX33 can be ordered** when you
buy, it gives configuration 2 (8 GB) for about €9: choose it if the 150–200 ms latency to Europe is acceptable.

Total for the initial release: **≈ $21–22 per month** (server + domain), with e-mail, off-site backups and monitoring
on free plans.

## 7. Exact purchases (each needs your approval; none made)

1. The server (above), Ubuntu 24.04 LTS, with an SSH key added at creation.
2. A domain (or a university subdomain).
3. Free accounts: Cloudflare (R2 bucket for backups; optionally DNS and the registrar), Brevo (already used; add the
   sender domain and a server-only key), UptimeRobot or Better Stack, Healthchecks.io.
4. Optional: Brevo Starter (≈ $9/month) only if more than 300 e-mails must go out on one day; provider snapshots.

Sources (checked 2026-12-26):
[Hetzner pricing 2026 (eucloudcost.com)](https://www.eucloudcost.com/providers/hetzner/),
[Hetzner Cloud pricing (trackvps.com)](https://trackvps.com/hetzner-cloud-pricing),
[Hetzner cost-optimised plans and availability (bitdoze.com)](https://www.bitdoze.com/hetzner-cloud-cost-optimized-plans/),
[Hetzner cheap cloud unavailable (vincentschmalbach.com)](https://www.vincentschmalbach.com/hetzner-cheap-cloud-unavailable-price-increases/),
[Hetzner price adjustment (docs.hetzner.com)](https://docs.hetzner.com/general/infrastructure-and-availability/price-adjustment/),
[Hetzner CPX32 (sparecores.com)](https://sparecores.com/server/hcloud/cpx32),
[DigitalOcean India pricing (digitalpritam.in)](https://www.digitalpritam.in/digitalocean-vps-india/),
[DigitalOcean droplet pricing 2026 (fluence.ai)](https://fluence.ai/blog/digitalocean-droplets-vs-fluence/),
[Vultr review 2026 India (digitalpritam.in)](https://www.digitalpritam.in/vultr-review/),
[Vultr pricing 2026 (stackfreeks.com)](https://stackfreeks.com/blog/vultr-pricing-2026/),
[Vultr VPS review 2026 (technoa5bar.com)](https://blog.technoa5bar.com/2026/10/vultr-vps-review.html),
[Brevo pricing plans (help.brevo.com)](https://help.brevo.com/hc/en-us/articles/208589409),
[Brevo pricing 2026 (moosend.com)](https://moosend.com/blog/brevo-pricing/),
[Cloudflare R2 pricing](https://developers.cloudflare.com/r2/pricing/),
[.com cost calculator (porkbun.com)](https://porkbun.com/about/domain-cost-calculator/com),
[Registrar comparison 2026 (beancount.io)](https://beancount.io/blog/2026/11/27/porkbun-vs-cloudflare-registrar-vs-namecheap-domain-registrar-small-business-guide.md).
