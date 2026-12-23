# Physical device test plan

Prepared 2026-12-23 for the final release candidate. **No physical device has been tested yet.** Write a result only
after using the real device. Record results in UAT_TRACKER.xlsx (scenarios DV-1 … DV-9, one row per device and
browser: copy the rows) or in §5. Camera checks: UAT_QR_CAMERA_CHECKLIST.md. Certificates: UAT_CERTIFICATE_CHECKLIST.md.

## 0. Physical testing is not the same as the earlier automated browser tests

| | Done before (automated, emulated) | Needed now (physical) |
|---|---|---|
| What ran | Playwright with Chromium, Firefox and **WebKit for Windows** on this computer, resizing the window to 18 widths (320–2560 px), landscape, 200 % zoom and touch emulation; a stubbed camera | Real phones, tablets and computers in the testers' hands |
| Results | `responsive` 54/54 and `usabilityAudit` 11/11 in all three engines on the final images; 36 device-viewport cases (12-21) | none yet |
| What emulation cannot show | Real Safari on iOS/iPadOS (Apple's WebKit differs from WebKit for Windows), Samsung Internet, on-screen keyboards covering fields, the iOS bottom bar and notch, real touch accuracy, OS file pickers (Files, iCloud, Google Drive), PDF download handling, real cameras, device memory and speed, system text size | what this plan checks |

## 1. Devices and browsers

Test every device class the team has; at least the starred rows.

| Device class | Browsers to use (where available) | Access (§2) |
|---|---|---|
| ★ Android phone (small, about 360 px wide) | Chrome; Firefox | U |
| ★ Samsung Galaxy phone | **Samsung Internet**; Chrome | U |
| ★ iPhone (SE / small, and a standard or large one) | Safari; Chrome on iOS (uses Apple's engine too) | N (or W, S) |
| ★ iPad (Mini, Air or Pro) | Safari, portrait and landscape; with and without a keyboard | N (or W, S) |
| Android tablet | Chrome; Samsung Internet on Samsung tablets | U or N |
| ★ Windows laptop | Edge; Chrome; Firefox | L |
| MacBook | Safari; Chrome; Firefox | N (or W, S) |
| ★ Desktop with a large or ultrawide monitor (≥ 1920 px) | any two | L |
| Projector or TV at 1920×1080 | the poll projector page | L |

## 2. How each device reaches the practice copy

The practice copy (UAT_GUIDE.md §2) listens **only on the owner's computer** (127.0.0.1:8090). That is deliberate:
nothing is exposed to the network. The one exception is the owner-approved demonstration tunnel (option N); never use
any other tunnel or port forwarding on the router.

- **L — on the owner's computer (available now).** Any browser on that computer at http://localhost:8090.
- **U — Android over USB (available now; nothing exposed).**
  1. On the owner's computer install Android's "SDK Platform-Tools" from developer.android.com (software installation:
     the owner's decision).
  2. On the phone: Settings → About → tap "Build number" 7 times → Developer options → **USB debugging** on.
  3. Connect by USB, accept the prompt on the phone, then in a terminal: `adb devices` (the phone is listed), then
     `adb reverse tcp:8090 tcp:8090` and `adb reverse tcp:8026 tcp:8026`.
  4. On the phone open `http://localhost:8090` in Chrome, Samsung Internet or Firefox. For the phone this is
     "localhost", so the camera is allowed. When finished: `adb reverse --remove-all` and switch USB debugging off.
  Not yet tried on a real phone (no phone was connected during preparation).
- **W — same Wi-Fi with HTTPS (iPhone, iPad, MacBook, other computers) — needs the owner's approval; not prepared.**
  It means opening the practice copy to the local network: an HTTPS front end with a local certificate authority
  bound to this computer's network address, the practice copy's `APP_URL`/`CLIENT_ORIGIN` set to that address (or
  sign-in and every change are refused by the origin guard), a Windows firewall rule limited to the private network,
  and the local root certificate installed on each test device and removed afterwards. It must be prepared and
  checked before use, on a trusted home or office network only, never on public Wi-Fi.
- **N — the demonstration address (owner-approved ngrok HTTPS tunnel; UAT_DEMO_ACCESS.md).** When the owner has
  opened it: `https://<name>.ngrok-free.app` with the testers' password. Works on **every** device (iPhone, iPad, Mac,
  Android, Windows), cameras included, without any set-up on the device. This replaces W for most tests. Mind the free
  plan's request quota (UAT_DEMO_ACCESS.md §5).
- **S — staging on the public server (recommended for iPhone, iPad and Mac; after hosting is approved).** A separate
  staging copy with synthetic data on its own HTTPS subdomain (for example `uat.<domain>`), its own database and
  `EMAIL_MODE` that cannot deliver real mail, `SEO_INDEXING=false`. Every device can use it, including cameras.

## 3. Checks on each device and browser

| ID | Area | Steps | Expected |
|---|---|---|---|
| DV-1 | Responsive layout | Home, conference page, sign-in, a dashboard; portrait and landscape | No overlap or cut-off text; no sideways scrolling of the page; readable without zoom; tap targets at least finger-sized |
| DV-2 | Navigation | Portal sidebar / menu drawer; back button; links in the caught e-mails | Every item reachable by touch; the drawer closes after a choice; back returns to the previous page |
| DV-3 | Forms | Sign-up (synthetic), profile, a submission form, with the on-screen keyboard | The focused field stays visible; the right keyboard (e-mail, number, date); errors next to the field; leaving with unsaved changes asks first |
| DV-4 | Tables | Convenor: Submissions, Attendance, Registrations; Reports | Tables scroll inside their box; columns readable; row actions reachable |
| DV-5 | File upload | Upload a PDF from the device's files (and Google Drive / iCloud Drive if used) | Uploaded with its name and size; a wrong file type is refused with a clear message |
| DV-6 | PDF download | Certificate, receipt, ticket; abstract book if available | The file opens or is saved; correct name and content; can be shared or printed from the device |
| DV-7 | Ticket | Attendee: My ticket; "Email me my ticket" | QR large and sharp; the e-mail arrives at 8026 (U: open http://localhost:8026 on the phone) |
| DV-8 | Touch controls | Live Q&A (ask, upvote), poll voting, check-in buttons, date pickers, dropdowns, dialogs | Each responds to one tap; no accidental double actions; dialogs can be closed |
| DV-9 | Accessibility | Largest system text size, or browser zoom 200 %; dark mode if the device uses it | Still usable; nothing hidden; contrast readable |

## 4. Reporting

One defect report per problem (UAT_DEFECT_REPORT_TEMPLATE.md) with: device model, OS version, browser and version,
orientation, the page address, a screenshot of synthetic data, and the steps. Do not photograph real people.

## 5. Results matrix (fill in only after testing)

| Device (model) | OS version | Browser + version | Access (L/U/N/W/S) | DV-1 | DV-2 | DV-3 | DV-4 | DV-5 | DV-6 | DV-7 | DV-8 | DV-9 | Tester | Date |
|---|---|---|---|---|---|---|---|---|---|---|---|---|---|---|
| | | | | | | | | | | | | | | |
| | | | | | | | | | | | | | | |
| | | | | | | | | | | | | | | |

## 6. Acceptance criteria

- Every starred device class in §1 tested in its main browser (Safari on Apple devices, Chrome and Samsung Internet on
  Android, Edge and Chrome on Windows), DV-1 … DV-9 each Pass or an accepted exception.
- No Critical or High defect open (UAT_GUIDE.md §8 severities).
- Device classes the team does not have are listed as "not tested" in the sign-off (UAT_SIGNOFF_FORM.md); they are
  not counted as passed.
