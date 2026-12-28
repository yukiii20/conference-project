# UAT defect D-2: sign-in rate limit (HTTP 429) shown as the wrong message

```
Defect no.:           D-2 (acceptance defect; D-1 was the stat-card icon)
Scenario ID:          sign-in (all roles), Super Admin sign-in first
Severity:             Medium (a wrong result with a workaround: wait and try again; it led testers to think the
                      password was wrong)
Reported:             2026-12-28, UAT on the practice copy (http://localhost:8090, images final-4a28b30)
Account / role:       uat-superadmin@example.com, Super Admin; same check made for every conference role
Status:               Fixed and verified on the practice copy; committed locally; NOT released (awaits owner approval)
```

## Reported behaviour

After repeated failed sign-ins, the Super Admin sign-in API answers **HTTP 429**, but the page told the tester
**"Email or password is incorrect."**

## What the investigation found (2026-12-28)

Server side, on the practice copy (two PHP application replicas, `RATE_LIMIT_STORE=redis`):

- `POST /api/auth/admin-login` and `POST /api/auth/login` share one sign-in allowance per client address:
  **20 attempts per 15 minutes** (`RateLimit::auth()`). The 21st gets `429` with
  `{"error":{"message":"Too many attempts. Please wait a few minutes and try again."}}` and `Retry-After: <seconds>`.
- **Both replicas count in the same Redis counter.** 23 requests alternated between `172.19.0.9` and `172.19.0.4`
  (`X-Served-By`); `RateLimit-Remaining` fell 19 → 0 across both, and both then answered 429 (`Retry-After: 896`, 895).
- Separately, **5 wrong passwords lock the account for 15 minutes** (`AuthService::MAX_FAILED_LOGINS`, `LOCK_MINUTES`).
  A locked account is answered with **401 "Email or password is incorrect."** on purpose, even with the right
  password, so that the response never reveals which addresses have accounts. This is unchanged.

Client side, before the fix:

| Page | 401 | 429 |
|---|---|---|
| Super Admin sign-in (`SuperAdminLoginPage`) | "Email or password is incorrect." | "Too many attempts. Wait a minute and try again." (the real wait was up to 15 minutes; Retry-After ignored). Any other refusal (400, 5xx) also showed "Email or password is incorrect." |
| Conference sign-in, every role (`SignInForm`) | the server's text | the server's text ("…wait a few minutes…"); Retry-After ignored; the button stayed active |

In this reproduction the 429 itself did not show "Email or password is incorrect." on the build under test. The most
likely way a tester sees "incorrect" after repeated failures is the account lockout above: from the 5th wrong
password on, even the right password gets the deliberate 401 for 15 minutes. That message is kept (security), and the
tester guidance below explains it.

## Fix

- `src/lib/api.ts`: `ApiError.retryAfterSeconds`, read from `Retry-After` on 429 answers (seconds or an HTTP date;
  `parseRetryAfter`).
- `src/lib/signInError.ts` (new): one rule for every sign-in page.
  - 401 → **"Email or password is incorrect."**
  - 429 → **"Too many sign-in attempts. Please try again later."**, plus "You can try again in about N minutes." /
    "…in less than a minute." when Retry-After was sent (whole minutes, so screen readers are not told every second).
  - no answer → the connection message; any other refusal → the server's message (conference page) or the generic
    message (Super Admin page, which must not reveal that an account exists or is not an administrator).
- `src/lib/useRetryCountdown.ts` (new): the remaining wait, updated each second.
- `SuperAdminLoginPage.tsx`, `components/auth/SignInForm.tsx` (used by `/c/:slug/login` for all seven conference
  roles): use the rule above; while the server's wait lasts, the Sign in button is disabled; when it ends the notice
  goes away and the form works again.

Not changed: the server limits (20 per 15 minutes, 5-failure account lock, the Super Admin page's own 5-strike
30-second pause), the Redis counters, any password, any database. The invitation page (`AcceptInvitationPage`) already
shows the server's own 429 texts ("Too many attempts…", "Too many wrong passwords…") and never "incorrect" for a 429,
so it is unchanged. Sign-up, password reset and verification pages show the server's 429 text as before.

## Verification (2026-12-28)

| Check | Where | Result |
|---|---|---|
| Unit regression tests: 401, 429 with/without Retry-After, success after the window, Retry-After parsing | `src/lib/signInError.test.ts` (Vitest) | passed; whole frontend suite 31 files / 345 tests passed |
| Browser regression spec: Super Admin + all 7 conference roles, 401 / 429 text, wait shown, button disabled, sign-in works after the window (real sign-ins of e2e-admin and e2e-convenor) | `e2e/signInErrors.spec.ts`, against the fixed build + practice-copy API | 10 / 10 passed |
| Real 429 from the practice copy, fixed build | :8090 via :5273 | Super Admin (replica .9): "Too many sign-in attempts. Please try again later. You can try again in about 10 minutes.", button disabled. Conference sign-in, convenor (replica .4): same text, "about 9 minutes", button disabled |
| Real 401 after the window | :8090 via :5273 | "Email or password is incorrect." |
| Real sign-in after the window expired (no Redis flush, no reset) | :8090 via :5273 | uat-superadmin → /super-admin; uat-convenor, -manager, -staff, -chair, -reviewer1, -author1, -attendee1 → their portals; served by both replicas |
| Rate limit shared by both PHP replicas | :8090 | passed (above) |
| Type check (`tsc -p tsconfig.app.json`), ESLint (src + new spec) | working tree | passed |

How the fixed build was tested without releasing it: `vite build` into a scratch folder, served by `vite preview` on
127.0.0.1:5273 with `/api` and `/files` forwarded to the practice copy (Origin set to the practice copy's own address,
as its gateway receives it from a browser; the origin guard itself is unchanged). The practice copy's images, Redis
and database were not changed; the only state touched is the sign-in counter of this computer's address, which
expired by itself, and the synthetic accounts' last-sign-in times.

## Guidance for testers

- "Too many sign-in attempts…" means the shared sign-in allowance of this computer/network is used up (20 tries per
  15 minutes, shared by all accounts signing in from the same address). Wait the time shown; nothing is wrong with
  the account.
- "Email or password is incorrect." after five wrong passwords can also mean the account is paused for 15 minutes
  (deliberately not said, so attackers cannot learn which accounts exist). Wait 15 minutes, or use "Forgotten your
  password?".

## Release

Committed locally only. Not built into the candidate images, not pushed, not deployed to the live copy (:8080):
that needs the owner's approval (DOCKER_RELEASE_PROCEDURE.md).
