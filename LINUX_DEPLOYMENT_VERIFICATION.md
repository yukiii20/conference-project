# Linux deployment verification: `cms.sh update` and `rollback`

Prepared 2026-12-23. The 2026-12-23 Linux rehearsal of checkpoint 24 ran every `deploy/production/cms.sh` command
except `update` and `rollback`. Those two re-tag `conference-cms:local` and `:previous`, and on the shared Docker engine
that would have re-tagged the **live copy's** images. This file reviews both commands, describes the isolated
verification, and lists every Linux limitation that remains.

## 1. What the two commands do (review of `deploy/production/cms.sh`)

**`update`:**
1. refuses a non-public `SITE`;
2. runs a full `cms.sh backup` (with the off-site copy when `restic.env` exists);
3. tags the running `conference-cms:local` and `conference-cms-gateway:local` as `:previous`;
4. builds both images from the checked-out code (`docker compose build`);
5. runs `up -d --wait`, which recreates every service whose image changed (both application copies, the worker, the
   scheduler, the gateway);
6. prints `status`.

**`rollback`:**
1. refuses unless both `:previous` tags exist;
2. tags `:previous` back to `:local`;
3. runs `up -d --no-build --force-recreate --wait`, then `status`.

Neither changes the database or the files.

Findings from the review:

| # | Finding | Effect | Handling (no code change needed) |
|---|---|---|---|
| L-1 | `update` builds from source: the image it starts is new, not the scanned candidate (a rebuild of 533e289 gives the same layers but a different ID, checked 2026-12-23) | The running image was never Trivy-scanned as such | After `update`, scan the new `:local` with Trivy (command in §4), or release the verified images by `docker save`/`docker load` (§4 "verified images") |
| L-2 | `update` tags `:local` → `:previous` **before** building. Running `update` twice keeps only one level of history, and running it after a bad update would overwrite the good `:previous` with the bad version | Rollback target lost | Before every update: `docker tag conference-cms:local conference-cms:pre-<date>` (and the gateway). After a bad update, always `rollback` first |
| L-3 | `up -d --wait` recreates the application copies together (Compose has no rolling update). The Windows script switches them one at a time | An outage of about 8 s during `update` (§3) | Run updates in a quiet window; the gateway answers with the 503 holding page meanwhile |
| L-4 | `rollback` uses `--force-recreate` on **every** service, including MySQL, Redis, storage and Caddy | An outage of about 39 s (§3), and MySQL restarts (data safe in its volume; Caddy's certificates are kept in the `caddy-data` volume) | Accept, or roll back the application services only: `docker compose … up -d --no-build --force-recreate app worker scheduler gateway` (§4) |
| L-5 | If the build fails, `:previous` was already re-tagged to the running version; `:local` is unchanged, nothing restarts | Harmless | — |
| L-6 | If the new version is unhealthy, `up --wait` exits non-zero and leaves the new containers | The site may answer errors | `cms.sh rollback` at once |
| L-7 | Ubuntu's own packages (`docker.io` 27.5.1, `docker-compose-v2` 2.33.0 on 24.04.5) fail every `up --wait` with "container …-worker-1 has no healthcheck configured" (found in the first Linux rehearsal, 2026-12-23) | `cms.sh up`/`update`/`rollback` stop | **FV-20:** PUBLIC_DEPLOYMENT_PLAN.md §12 step 2 now installs Docker from Docker's own repository (rehearsals passed with Docker 29.10 and Compose v5.8.1) |

## 2. Safe isolated verification approach

- **A separate Docker engine:** a `docker:dind` container (Docker 29.10.2) with its **own image store** in a volume.
  Inside it, `conference-cms:local` and `:previous` are separate tags. Re-tagging them cannot reach the host's tags or
  the live copy. The engine's API is reachable only inside its own container network; no port is published on the
  computer.
- **The "server":** an Ubuntu 24.04 userland (bash, git, curl, cron) in a tool container that shares that engine's
  network. It uses a fresh `git clone` of the branch and a rehearsal `production.env`:
  - `SITE=localhost`, `CMS_REHEARSAL=1`;
  - Caddy on 127.0.0.1:8180/8443 inside the engine, with its local certificate;
  - worker off, a dummy Brevo key.
- **Old version:** this computer's current live images (`4f067f48b594`, gateway `4ac83d8fd011`), copied in with
  `docker save | docker load` (read only for the host). They run as `:local`, which is the real release path: old code
  first, then the schema changes, then the update.
- **Data:** the synthetic UAT test-copy backup `20261223-190159` (made before the schema changes), loaded with `cms.sh
  migrate`; then `schema apply next` ×5, `adopt`, `verify` and `grants --apply`.
- **Steps:** `update` (backup, re-tag, build of 533e289 **without cache**, restart), `rollback`, `update`
  again (cache warm), and `rollback` with no `:previous` (it must refuse). After each step:
  - `health`;
  - the image of every service;
  - page answers (`/`, `/api/health`, a conference page, a real 404) and a sign-in;
  - a fingerprint of the data (row count of `users`, CHECKSUM TABLE of conferences, members, registrations,
    submissions, certificates, payments and tracks, and the table count).

## 3. Results (2026-12-23, 14:23–14:48 UTC; clone 965ac9b = 533e289 plus UAT scripts outside the build context)

A first run was stopped by the rehearsal itself before `update`. `cms.sh schema` needs a backup in `$BACKUP_DIR`,
the script had made none, so the five changes were refused, and `update` would have tested the new code on the old
structure. The script was corrected (backup first; any schema failure stops the run) and run again from the start.
Requests were probed every 0.5 s through Caddy during the whole run. 429 answers were the probe exceeding
`/api/health`'s own rate limit, not an outage.

| Step | Result |
|---|---|
| A. Old version | `secrets` (9), `init`, `CMS_NO_BUILD=1 up`, `migrate` (91 grant changes → UPDATE 70 / DELETE 21), `backup`, `schema precheck` OK, 5 × `apply next` each "structure verified", `adopt`, `verify` (expected state after 7, CHECK TABLE 18/18), status 7 of 7, `grants --apply` → 73 / 24; `health` OK; every service on 4f067f48b594 / gateway 4ac83d8fd011; `/` 200, health 200, conference 200, sign-in 200 |
| B. `cms.sh update` | exit 0 in **1,129 s** (the no-cache build of both images took about 19 minutes; the old version kept answering 200 throughout). It made the backup (`OK …; NO off-site copy`, as no restic.env exists in the rehearsal), set `:previous` = 4f067f48b594 / 4ac83d8fd011, and built `:local` = 7eab4ae925be / fdb1f32bf6b6. **Outage during the restart: about 8 s** (2 × 502 from the gateway, then about 6 s without an answer while Caddy and the gateway were recreated). After it: every service on the new images; `health` OK; `/c/nope` now a real **404**; robots.txt from the new code; sign-in 200; data fingerprint **unchanged** |
| C. `cms.sh rollback` | exit 0 in 39 s. **Outage about 39 s**: `--force-recreate` restarted every service, MySQL and Caddy included (L-4). After it: every service on 4f067f48b594 / 4ac83d8fd011 (the old code works on the new structure); `health` OK; sign-in 200; data fingerprint **unchanged** |
| D. `cms.sh update` again | exit 0 in 31 s (build cache warm). Outage about 8 s. New images ace4334c82b8 / 91b68ff09e1b: **a different ID from step B for the same code**, which confirms L-1. Health, pages and sign-in OK; data unchanged |
| E. `rollback` without `:previous` | refused: "PROBLEM: no :previous image", exit 1, nothing changed |

The isolated engine, its volumes, the tool image and all rehearsal files were removed afterwards. The host's tags
were checked: `conference-cms:local` 4f067f48b594 and `:previous` 7602f81ef3a0 are unchanged. The live copy ran
throughout (8 containers).

**Conclusion:** `update` and `rollback` work as designed on Linux, with these limits:
- the data is never touched;
- `update` runs a new, unscanned build (L-1);
- `update` and the second update cause an outage of about 8 s;
- `rollback` causes an outage of about 40 s, because every service is recreated (L-4; the application-only rollback in
  §4 avoids restarting MySQL and Caddy);
- only one level of history is kept (L-2).

## 4. Commands for the server (after approval)

**Before every update:**
```bash
cd /srv/conference-cms/app && git fetch && git status          # clean
docker tag conference-cms:local conference-cms:pre-$(date +%Y%m%d); docker tag conference-cms-gateway:local conference-cms-gateway:pre-$(date +%Y%m%d)
git checkout <approved commit>
sudo deploy/production/cms.sh update
docker run --rm -v /var/run/docker.sock:/var/run/docker.sock aquasec/trivy:0.77.0@sha256:6c905f47039ccead7e05e9c452b9a880e02d5a410d7eb6b70fa71fd9f7f54a36 image --severity HIGH,CRITICAL --ignore-unfixed conference-cms:local   # L-1
sudo deploy/production/cms.sh health
```

**Verified images instead of a build (L-1):** on this computer, run
`docker save conference-cms:candidate conference-cms-gateway:candidate | gzip > cms-candidate.tar.gz`. Copy the file
to the server (scp). On the server:
```bash
docker tag conference-cms:local conference-cms:previous; docker tag conference-cms-gateway:local conference-cms-gateway:previous   # only if a version runs already
gunzip -c cms-candidate.tar.gz | docker load
docker tag conference-cms:candidate conference-cms:local; docker tag conference-cms-gateway:candidate conference-cms-gateway:local
sudo CMS_NO_BUILD=1 deploy/production/cms.sh up        # starts exactly those images; then cms.sh health
docker image inspect conference-cms:local --format '{{.Id}}'    # sha256:2af64ffe6e19…
```

**Rollback:**
- `sudo deploy/production/cms.sh rollback`;
- or the application services only (L-4): `docker tag conference-cms:previous conference-cms:local` and the same for
  the gateway, then `docker compose -p cms --env-file /etc/conference-cms/production.env -f deploy/scalable/compose.yaml
  -f deploy/scalable/live.yaml -f deploy/production/compose.production.yaml up -d --no-build --force-recreate --wait
  app worker scheduler gateway`.

## 5. Remaining Linux limitations

- Not run on a real server, a real public domain or a real Let's Encrypt certificate: the rehearsals used a container
  userland, Caddy's local certificate and `CMS_REHEARSAL=1`.
- Off-site backup with restic, the restore from the off-site copy, cron jobs actually firing over days, logrotate
  over time, a reboot of a real host, and the firewall rules (ufw + provider) are prepared but not executed.
- Performance on the server's own CPU and disk is not measured (the load tests ran on this computer).
- L-1 … L-7 above; L-7 is fixed in the procedure (FV-20).
- The Caddy image is not pinned to a digest.

## 5. Final candidate rehearsal (2026-12-26, 14:53–15:12 UTC)

Same isolation as §2 (own `docker:dind` engine 29.10.2 with its own image store and no published port, Ubuntu 24.04
tool container with Docker's CLI 29.10.2 / Compose v5.8.1 from Docker's repository, fresh clone of `final-hosting`,
`CMS_REHEARSAL=1`, Caddy on 127.0.0.1:8180/8443 inside the engine, worker off, dummy Brevo key), synthetic UAT
test-copy backup 20261223-190159. Old version = today's live images 4f067f48b594 / 4ac83d8fd011 (`docker save`, read
only for the host); new version = the scanned final images `final-8f295f2` (app 1ee31527f0d0, gateway 36c8d750bce3),
delivered as `app.tar`, `gateway.tar`, `SHA256SUMS.txt` exactly as `release.yml` / DEPLOYMENT_GUIDE.md step 6 produce.
Requests were probed every 0.5 s during each release and rollback.

| Step | Result |
|---|---|
| `secrets`, `init`, `CMS_NO_BUILD=1 up` (pinned MySQL 8.0.46, Redis 7.4.12, Caddy 2.11.9 pulled by digest) | OK in 119 s; `/api/health` over HTTPS |
| `migrate`, `backup`, `schema precheck`, 5 × `apply next`, `adopt` (token `adopt`), `verify`, `grants --apply` | 7 of 7, CHECK TABLE 18/18, UPDATE 73 / DELETE 24; health OK on the old images |
| **`release`** (first try) | **refused: defect** — the checksum file written by Git Bash (`hash *app.tar`) did not match the expected `hash  app.tar`; nothing changed. Fixed (686bb2e), both forms accepted |
| `release` | exit 0 in 38 s (backup + load + restart); 6.1 s of 502 while the gateway was replaced; every service on 1ee31527f0d0 / 36c8d750bce3; `:previous` and `:pre-20261226-150222` = old; data fingerprint unchanged; `/c/nope` 404 |
| Production checks through Caddy | `www.localhost` → 301 `https://localhost:8443/…` (query kept); http → 308 https; HSTS, CSP, SAMEORIGIN, nosniff, Referrer-Policy; session cookie `HttpOnly; Secure; SameSite=Lax`; cross-origin write 403; scheduler heartbeat present |
| `rollback` (application only, L-4) | exit 0 in 27 s; **6.6 s** of 502/503 (was ≈ 39 s); MySQL, Redis, storage and Caddy not restarted; old images; data unchanged |
| `release` again, `rollback pre-20261226-150222` | 31 s / 28 s; 6.1 s / 7.6 s non-200; data unchanged; `rollback pre-19990101-000000` refused, nothing changed |
| `erasure-report`, `erase-person` (synthetic `uat-reviewer1@example.com`) dry run and `--apply` | account anonymised, 0 rows hold the address, 24 of 24 triggers restored, `user.erase` entry without values; erased sign-in refused; an administrator and a malformed address refused |
| **Audit log protection after erasure** | **finding:** an UPDATE failed with 1449 "definer `cms_scale_owner` does not exist" instead of the audit message — the **test-copy** backup's triggers belong to `cms_scale_owner`, which a server does not have (live's backup uses `cms_local_owner`, which `init` creates: no problem for the real move). Every write to a table with such a trigger would fail. Fixed: `migrate` now refuses such a backup with an explanation (34d7a53); query checked on the rehearsal database |
| `health` restart alert (PID 1 of app-1 killed) | `NOT OK: cmsreh-app-1 restarted 1 time(s)`, exit 1; next run OK |
| Server restart (engine restarted) | `/api/health` 200 after 22 s without any command; all 9 containers healthy on the final images; data unchanged |
| `backup`, `verify` | OK; 79 tables / 24 triggers / 164 foreign keys, all rows equal; **finding:** `verify` used the floating `mysql:8.0` — now the server's pinned image (34d7a53), re-run OK in 24 s |
| `schedule` | cron (backup 02:30, verify Sunday 04:00, health every 5 min, disk hourly) and logrotate written |
| Teardown | containers, volumes, network, tool image removed; live and the host's `:local`/`:candidate` tags untouched |

Not rehearsable here: Let's Encrypt, real Brevo delivery and webhook, restic to a real bucket, a reboot of a real VM.
