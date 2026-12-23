# Docker release procedure (operational copy on this computer)

Prepared 2026-12-23 for release candidate 533e289. **The live application has not been updated.** Every step marked
**APPROVAL** needs the owner's written approval. Live copy: project `cms-live`, http://localhost:8080, 8 containers
(gateway, 2 application copies, worker, scheduler, MySQL, Redis, storage).

## Verified images (the only ones to release)

| Image | ID (`docker image inspect … --format '{{.Id}}'`) | Built from | Scan |
|---|---|---|---|
| `conference-cms:candidate` | `sha256:2af64ffe6e190b08c802d0a72b573e7965430755c59141bc79ba7f263bcbdd09` | bb25670 (no later commit changes a file in the image) | Trivy 0.77.0: 0 HIGH/CRITICAL fixable |
| `conference-cms-gateway:candidate` | `sha256:fbed2144ed0a24b766df2f605a135889f65cb458df6b8c9a43b66760e7d834b3` | b46b36a (no later gateway or frontend change) | 0 |

Today's live images, kept for rollback: `conference-cms:local` `4f067f48b594`, `conference-cms-gateway:local`
`4ac83d8fd011`. Older rollback tags (`:previous` = `:pre-release-20261211`, `:pre-final-20261209`) also stay.

**Why not `scripts\scalable.ps1 -Live update`:** `update` rebuilds the images from the code. A rebuild of 533e289 on
2026-12-23 gave identical layers and configuration but a **different image ID**. It would therefore put an image into
service that was never scanned or tested as such. The procedure below releases the verified images themselves, through
the script's own rolling switch. `rollback` makes `:previous` the running version: new copies start and answer before
the old ones stop, then the worker, the scheduler and the gateway are recreated.

**Rehearsed on 2026-12-23** on the test copy, with renamed image tags so that the live tags were never touched:
- the old live images ran on the migrated database;
- the release switch put the verified IDs on all 5 services: 213/213 requests answered during the switch;
- rollback returned the old images, working on the new schema: 218 of 219 requests answered;
- the second release switch: 212/212;
- sign-in and health were OK after each switch.

The single failed request fell in the planned ~2-second replacement of the gateway (the script's documented behaviour).

## 1. Pre-release checks (read only)

```powershell
scripts\scalable.ps1 -Live status               # 8 containers Up/healthy; /api/health {"ok":true,...}; "Last backup: … OK"
docker image inspect conference-cms:candidate conference-cms-gateway:candidate --format '{{.Id}}'   # the two IDs above
docker image inspect conference-cms:local conference-cms-gateway:local --format '{{.Id}}'           # 4f067f48b594…, 4ac83d8fd011…
scripts\scalable.ps1 -Live queue                # worker running (recent heartbeat), 0 stuck, 0 failed
```
Free memory at least 1.5 GB (the switch briefly runs four application copies) and 10 GB of free disk
(`scripts\scalable.ps1` refuses otherwise). Choose a quiet time. Tell users about a short pause (normally none is
seen). Everything below uses only `conference-cms*` tags and the `cms-live` project.

## 2. Backup and database changes — APPROVALS

OPERATIONAL_DATABASE_RELEASE.md steps 1–7, in order:
1. fresh verified backup;
2. rehearsal on that backup;
3. row counts;
4. precheck;
5. the five changes;
6. the feature grants;
7. integrity check.

Continue only when step 7 has passed.

## 3. Application update with the verified images — APPROVAL ("live update")

PowerShell, project folder:
```powershell
$d = Get-Date -Format yyyyMMdd
# keep today's version under a name nothing else uses
docker tag conference-cms:local         "conference-cms:pre-features-$d"
docker tag conference-cms-gateway:local "conference-cms-gateway:pre-features-$d"
# make the verified candidate the version that 'rollback' switches to
docker tag conference-cms:candidate         conference-cms:previous
docker tag conference-cms-gateway:candidate conference-cms-gateway:previous
scripts\scalable.ps1 -Live rollback      # rolling switch to :previous (= the candidate). It prints "The earlier version is running again": expected here
# from now on 'rollback' must return to today's version
docker tag "conference-cms:pre-features-$d"         conference-cms:previous
docker tag "conference-cms-gateway:pre-features-$d" conference-cms-gateway:previous
```
The switch also re-tags `:local` to the candidate, so later starts (the auto-start task, `restart-live.bat`) keep the
new version. If the script stops with "The new version is not healthy and was removed; the old one is still
running", nothing has changed for users: go to §5 to put the tags back, then investigate.

## 4. Post-release checks (read only)

```powershell
foreach ($c in docker ps --filter name=cms-live- --format '{{.Names}}') { "{0,-24} {1}" -f $c, (docker inspect -f '{{.Image}}' $c).Substring(7,12) }
```
Expected:
- app ×2, worker and scheduler: `2af64ffe6e19`;
- gateway: `fbed2144ed0a`;
- mysql, redis and storage: unchanged.

```powershell
scripts\scalable.ps1 -Live status               # 8 containers, all healthy where they have a check; /api/health ok
```

The rest is in Git Bash:

**Load balancer.** The gateway resolves both application copies, and every request is answered:
```bash
docker exec cms-live-gateway-1 nslookup app 127.0.0.11 | grep '^Address: 172'     # two addresses
for c in $(docker ps -q --filter label=com.docker.compose.project=cms-live --filter label=com.docker.compose.service=app); do docker inspect -f '{{range .NetworkSettings.Networks}}{{.IPAddress}}{{end}}' $c; done   # the same two
for i in $(seq 50); do curl -s -o /dev/null -w "%{http_code}\n" http://localhost:8080/; done | sort | uniq -c     # 50 × 200
```

**Redis** (shared rate limits and short caches):
```bash
docker exec cms-live-redis-1 sh -c 'REDISCLI_AUTH=$REDIS_PASSWORD redis-cli ping'    # PONG
```

**Worker, scheduler and e-mail configuration.** This sends nothing:
```bash
docker exec cms-live-worker-1 php artisan emails:check     # mode brevo, sender, worker running (heartbeat), queue 0 stuck
docker logs --since 10m cms-live-scheduler-1 | tail -5     # scheduled jobs running, no errors
```
The live copy's settings (`live.env`) are not changed by the release: same `EMAIL_MODE`, sender, daily limit and
worker switch.

**Storage** (the private upload bucket):
```bash
docker exec cms-live-app-17 php -r 'require "vendor/autoload.php"; $c = new Aws\S3\S3Client(["version"=>"latest","region"=>getenv("S3_REGION"),"endpoint"=>getenv("S3_ENDPOINT"),"use_path_style_endpoint"=>true,"credentials"=>["key"=>getenv("S3_ACCESS_KEY_ID"),"secret"=>getenv("S3_SECRET_ACCESS_KEY")]]); echo $c->doesBucketExistV2(getenv("S3_BUCKET")) ? "storage bucket ok\n" : "storage bucket MISSING\n";'
```
Use the name of one running application copy: `cms-live-app-17` may have a new number after the switch, so take it from
`docker ps`. (Every command in this section was run against the test copy on 2026-12-23 with its own names and gave
the expected answers.)

**Application and guards:**
```bash
curl -s http://localhost:8080/api/health                               # {"ok":true,"database":{"ok":true,...},"storage":"s3"}
curl -s http://localhost:8080/robots.txt                              # "User-agent: *" and "Disallow: /" (indexing stays off)
curl -s -o /dev/null -w "%{http_code}\n" http://localhost:8080/c/no-such-conference    # 404
curl -s -o /dev/null -w "%{http_code}\n" http://localhost:8080/api/auth/me              # 401
curl -s -o /dev/null -w "%{http_code}\n" -X POST -H 'Origin: https://evil.example' -H 'Content-Type: application/json' -d '{}' http://localhost:8080/api/auth/logout   # 403
bash scripts/db-changes.sh --container cms-live-mysql-1 conference_cms_local status | head -1    # 7 of 7
```

**In the browser:**
- sign in as the owner;
- open a conference: dashboard, Attendance, Certificates;
- the new pages (check-in desk, live Q&A moderation) open.

Do not create test data on live. Then run `backup-live.bat`: the first backup of the new version must say verified.

## 5. Rollback commands

**Application only** (the database stays on the new additive structure: rehearsed). APPROVAL "rollback":
```powershell
scripts\scalable.ps1 -Live rollback      # switches to :previous = conference-cms:pre-features-<date>
```
Check:
- app, worker and scheduler run `4f067f48b594`;
- the gateway runs `4ac83d8fd011`;
- `scripts\scalable.ps1 -Live status` is healthy.

Release again later with §3. If §3 stopped half-way (before the switch), the tags only need to be put back:
`docker tag "conference-cms:pre-features-$d" conference-cms:previous` (and the gateway). `:local` was not changed in
that case.

**Database:** OPERATIONAL_DATABASE_RELEASE.md §8. Grants first, then the changes in reverse, or the archive script when
feature data exists. The last resort is restoring the pre-release backup.

## 6. Recovery procedures

| Situation | What to do |
|---|---|
| A copy is unhealthy after the switch | `scripts\scalable.ps1 -Live logs -Service app`; if not fixed within minutes, §5 application rollback |
| The site does not answer at all | `scripts\scalable.ps1 -Live status`; `restart-live.bat`; still down → §5; then DISASTER_RECOVERY.md §0 |
| E-mail is not being sent | `scripts\scalable.ps1 -Live queue`; EMAIL_TROUBLESHOOTING.md; the worker never resends a message with an uncertain outcome automatically |
| Redis is down | Requests continue: limits and caches fall back, tested; `docker compose … restart redis` via `restart-live.bat` |
| Storage is down | Uploads and downloads fail cleanly, with no partial records (tested); restart the stack; files are in the `cms-live_storage-data` volume and in every backup |
| Database damaged or wrong data | Stop writing (`stop-live.bat`); DISASTER_RECOVERY.md §0: restore the pre-release backup, and roll forward with the binary log (PITR) if needed |
| Computer restarted during the release | The auto-start task starts `:local`. Check which version that is with the §4 image check, and complete §3 or §5 |

Monitoring (optional): Grafana via the "Open Grafana" shortcut shows the e-mail queue, the database, Redis and the
gateway (MONITORING_AND_ALERTING.md).
