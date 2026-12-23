# UAT demonstration address (ngrok HTTPS tunnel)

Prepared 2026-12-23 at the owner's request. It lets approved testers reach the **UAT practice copy** (the Docker test
copy on the verified candidate images, synthetic data only) from their own phones, tablets and computers over HTTPS.
**Opened on 2026-12-23 with the owner's approval.** The address is the account's one free `*.ngrok-free.dev` domain;
it is the same at every start. It is deliberately not written in this public repository: `start-demo.bat` prints it,
and `%LOCALAPPDATA%\ConferenceCMS\scalable\demo-url.txt` keeps it. The owner opens and closes it with `start-demo.bat` / `stop-demo.bat`.

## 1. What is exposed and what is not

| | Through the tunnel | Stays on this computer only |
|---|---|---|
| Practice copy website and its API (gateway 127.0.0.1:8090) | **yes**, behind the testers' password | |
| Live CMS (8080), its database and files | | **never** (different project, port and network) |
| MySQL, Redis, storage | | yes (private Docker network, no published port) |
| Caught e-mail (Mailpit, 8026), Grafana (3001), Prometheus, ngrok's inspector (4040) | | yes |

Settings applied while the tunnel is open (`deploy/scalable/demo.yaml`, test copy only):
- **HTTPS:** ngrok's certificate on `https://<your-name>.ngrok-free.app` (or `.ngrok-free.dev`). ngrok itself talks to
  the practice copy on this computer.
- **APP_URL / CLIENT_ORIGIN:** the tunnel address. Every link in e-mails, ticket images and certificate QR codes points
  there.
- **Allowed origins:** the tunnel address, plus `http://localhost:8090` for the owner. Every other site's request to
  change data is refused (403) by the existing origin guard (CSRF protection), on top of `SameSite=Lax` cookies.
- **Trusted proxies:** `TRUST_PROXY=1` (ngrok is the one proxy), so sign-in limits count per tester.
- **Session cookies:** `HttpOnly; SameSite=Lax; Secure`. The practice copy runs in development mode, which never sets
  `Secure` itself (production mode would refuse its local mail catcher and its unverified synthetic accounts). So
  ngrok's response rule re-adds the session cookie with `; Secure` on the way out. The CMS sets only that one cookie
  (sign-in and sign-out).
- **Restricted access:** ngrok asks every visitor for the testers' user name and password (basic authentication) before
  anything reaches the practice copy. The password is random (24 characters), made by `scripts\demo.ps1`, and kept in
  `%LOCALAPPDATA%\ConferenceCMS\scalable\demo-access.txt` (readable only by your Windows account).
  This matters because the synthetic account passwords are written in the public repository: the testers' password is
  the real barrier.
- **Search indexing:** off. Development mode is never indexable; `robots.txt` disallows everything; every page and
  ngrok response says `noindex`.
- **E-mail:** still only to the local catcher, and only to `@example.com`-type addresses. No real e-mail is possible.
- **QR camera:** works on every phone (the address is HTTPS). The 34 prepared tickets still scan: the scanner reads the
  ticket code from any `/checkin/` address.
- **Certificate verification:** certificates issued while the tunnel is open carry the tunnel address in their QR code
  and link. Those links work only while the tunnel is open.

Tested on 2026-12-23 **without opening any tunnel** (placeholder address `https://uat-demo-check.invalid`):
- configuration valid; the 5 practice-copy services took the settings;
- sign-in from the demo origin 200, from localhost 200, from a foreign origin 403;
- cookie `HttpOnly; SameSite=Lax`;
- sign-in limit per tester: tester A blocked (429) after 21 wrong attempts, tester B unaffected (19 of 20 left);
- e-mailed links use the demo address;
- robots `Disallow: /`, `X-Robots-Tag: noindex`, canonical = demo address;
- `stop-demo.bat` restored the localhost settings.

**Checked through the real tunnel on 2026-12-23** (free plan, ngrok 3.39.11):
- **Password:** none → 401, wrong → 401, right → 200.
- **Notice page:** a browser without the password gets only ngrok's own notice page (served from cdn.ngrok.com; no CMS
  content). After it, every page and API path answers 401.
- **Isolation:** the tunnel serves the practice copy's `uat-2027`; the upstream database is `conference_cms_scale`.
  Port 8090 is published only by `cms-scalable-gateway-1`; the live gateway is on 8080 and is not tunnelled. Mailpit
  and Grafana paths answer 404 through the tunnel.
- **Cookies:** a synthetic sign-in through the tunnel returned `cms_session=…; HttpOnly; SameSite=Lax; Secure`;
  sign-out cleared it with `Secure`.
- **Indexing:** `robots.txt` says `Disallow: /`; pages carry `X-Robots-Tag: noindex, nofollow` and HSTS.
- **E-mail:** the worker uses `EMAIL_MODE=smtp` to `mail-catcher` with the allow-list (`@example.com`, `@example.test`,
  `@test.local`): no real e-mail.
- **Still to test:** real phones (testers).

`start-demo.bat` and `status-demo.bat` repeat the password, isolation and cookie checks every time. If any check fails,
`start-demo.bat` closes the tunnel at once and puts the practice copy back to local-only.

**Defect found while opening (fixed):** the first opening was meant as a dry run that stops at the OPEN prompt.
Without a console, PowerShell skipped the prompt and carried on, so the tunnel opened (the owner had approved
opening; all checks above passed). The prompt now fails closed: no console, an error or any answer other than `OPEN`
means "do not open" (tested both ways).

## 2. Your one-time set-up (about 10 minutes)

1. **Create a free account:** open https://dashboard.ngrok.com/signup and sign up with your e-mail address (or Google
   or GitHub). The free plan needs no card. Do not buy anything.
2. **Install ngrok.** Either:
   - in PowerShell: `winget install ngrok.ngrok`; or
   - download the Windows zip from https://ngrok.com/download and put `ngrok.exe` in `%LOCALAPPDATA%\ngrok\`.
   Then open a new PowerShell window and run `ngrok version`. (On this computer it is the Microsoft Store edition: it
   keeps `ngrok.yml` inside `%LOCALAPPDATA%\Packages\ngrok.ngrok_…\LocalCache\Local\ngrok\`. `scripts\demo.ps1` finds it there.)
3. **Find your token:** dashboard.ngrok.com → *Getting Started* → *Your Authtoken* → **Copy**.
4. **Store the token securely.** In your **own** PowerShell window (not in the Claude chat, not in any file in the
   project):
   ```powershell
   ngrok config add-authtoken <paste the token here>
   ngrok config check          # "Valid configuration file at C:\Users\ADMIN\AppData\Local\ngrok\ngrok.yml"
   ```
   The token is kept only in that file in your Windows profile. Never paste it into chat, e-mail, Git or a document.
   If it ever leaks: dashboard → *Your Authtoken* → **Reset**, then run step 4 again.
5. **Note your free address:** dashboard → *Domains* (or *Universal Gateway → Domains*) shows your one free domain,
   for example `something.ngrok-free.app`. It stays the same every time.

## 3. Opening and closing the demonstration address (approval needed each time)

- **Open:** `start-demo.bat`.
  1. It checks ngrok and your token.
  2. It makes the testers' password the first time.
  3. It asks you to type **OPEN**.
  4. It opens the tunnel and switches the practice copy to the tunnel address.
  5. It checks that the address answers 401 without the testers' password and 200 with it.
  6. It prints the address. The practice copy is started if needed.
- **Check:** `status-demo.bat` shows whether the tunnel is open, its address, the practice copy, and the access check.
- **Close:** `stop-demo.bat`. The tunnel closes and the practice copy returns to localhost-only settings (testing at
  this computer continues). `stop-scalable.bat` stops the practice copy completely.
- Close the tunnel whenever nobody is testing (evenings, weekends).
- **New testers' password:** run `stop-demo.bat`, delete `demo-access.txt`, then `start-demo.bat`.

## 4. What to send each approved tester (privately: chat message or in person, not in a group or public channel)

1. The address: the one `start-demo.bat` printed (also in `%LOCALAPPDATA%\ConferenceCMS\scalable\demo-url.txt`) followed
   by `/c/uat-2027`.
2. The testers' user name `uat-tester` and the password. To read the password privately, on this computer, run
   `notepad %LOCALAPPDATA%\ConferenceCMS\scalable\demo-access.txt` (only your Windows account can open it). Send it to
   each tester one to one, never in a group chat, e-mail list, document or the repository.
3. Their synthetic account for their role (UAT_GUIDE.md §3) and `UAT_TEAM_HANDOVER.md`.

What the tester sees:
1. **ngrok's notice page** ("You are about to visit …"): click **Visit Site** (once per browser, for 7 days).
2. The browser's sign-in box: the testers' user name and password.
3. The practice copy: sign in with the synthetic account.
4. Test as in UAT_GUIDE.md §5, UAT_ROLE_INSTRUCTIONS.md, PHYSICAL_DEVICE_TEST_PLAN.md (access option **N**),
   UAT_QR_CAMERA_CHECKLIST.md and UAT_CERTIFICATE_CHECKLIST.md.
5. Record results in UAT_TRACKER.xlsx and report problems with UAT_DEFECT_REPORT_TEMPLATE.md.

## 5. Limits of the free plan and of this set-up

- **20,000 requests and 1 GB a month.** A page view makes several requests. The live Q&A, poll and projector pages ask
  for news every few seconds: about 700 requests an hour per open screen. Keep live pages closed when not testing
  them, and watch dashboard.ngrok.com → *Usage*. When the quota is used up, ngrok answers 403 (ERR_NGROK_725/727) until
  next month. Testing at this computer still works.
- At most 4,000 requests a minute; one free address; the agent stays open as long as this computer is on and awake.
- **Caught e-mails stay on this computer** (Mailpit is not tunnelled: it would show every message to anyone). For steps
  that need an e-mail link (invitations E-2/E-5, password reset R-5), the owner opens http://localhost:8026 and sends
  the tester the link privately.
- This computer must stay on, awake and online. If it sleeps, the address stops answering until it wakes.
- Certificates and ticket e-mails made during the demo carry the tunnel address. They stop working when the tunnel
  closes; this is synthetic data only.
- ngrok's inspector on http://127.0.0.1:4040 shows the requests passing through. It is reachable only on this
  computer.
- This is a temporary test arrangement, not public hosting. Real users and real data need the server in
  PUBLIC_HOSTING_CHECKLIST.md.

## 6. If something goes wrong

| Symptom | Do |
|---|---|
| `start-demo.bat`: "ngrok is not installed" / "No ngrok account token" | §2 steps 2 and 4 |
| "The tunnel did not open" (the ngrok log is printed) | Check the token (`ngrok config check`); a second ngrok agent may already run elsewhere with the same account (free plan: 3) |
| Access check not "401 / 200" | Run `stop-demo.bat` at once. Basic authentication did not apply (for example, the free plan refused it): do not share the address; tell Claude |
| Testers see ERR_NGROK_725/727 | Monthly quota used up (§5) |
| Sign-in says "Too many attempts" for one tester | Their own limit (20 tries in 15 minutes); wait, or restart the practice copy |
| Anything looks wrong | `stop-demo.bat`; the practice copy keeps running locally |
