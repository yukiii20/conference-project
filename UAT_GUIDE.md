# User acceptance testing (UAT) guide

For project members testing the Conference CMS before real users. Prepared 2026-12-11, **updated 2026-12-23** for the
final release candidate (commit 533e289; images `conference-cms:candidate` sha256:2af64ffe6e19…,
`conference-cms-gateway:candidate` sha256:fbed2144ed0a…). **UAT has not been carried out yet.** It counts as passed only when the testers below have completed it and the
owner has reviewed their reports (section 8).

## 1. What you are testing, and where

- The **Docker test copy** running the **final verified release-candidate images**, with the five conference-feature
  schema changes applied (7 of 7) and the restricted feature permissions: the same software and set-up the real CMS
  will get, but with **synthetic data only** and **no real email**. Every message the system sends is caught by a
  local mailbox viewer instead of being delivered (the test copy's mail server is that viewer, and it accepts only
  `@example.com`, `@example.test` and `@test.local` addresses). It has its own database, files, passwords and network;
  it cannot reach the operational database, and it listens only on this computer (127.0.0.1).
- Never use the real CMS (http://localhost:8080) for testing, and never type a real person's details. Use only the
  accounts in section 3, or new addresses ending in `@example.com`.

| What | Address |
|---|---|
| UAT conference (public page) | http://localhost:8090/c/uat-2027 |
| Conference sign-in (all conference roles) | http://localhost:8090/c/uat-2027/login |
| Super Admin sign-in | http://localhost:8090/super-admin/login |
| Caught email (every notification, invitation, receipt) | http://localhost:8026 |
| Printable sheet of 34 synthetic QR tickets (owner's computer) | `%LOCALAPPDATA%\ConferenceCMS\scalable\uat-qr\index.html` |

## 2. Getting access (choose one)

**A. At the owner's computer (available now).** The owner starts the practice copy with **`start-uat.bat`** (about
1.5 GB of free memory; it uses the verified candidate images and never builds anything) and stops it with
`stop-scalable.bat`. Each tester uses their own browser profile or a private window per account. Do **not** use
`start-scalable.bat` or `scripts\scalable.ps1 start/restart/restore` for UAT: those start the older `:local` images
(after a restore, run `start-uat.bat` again).

**B. Your own copy (after the owner approves publishing the `conference-features` branch).** On a Windows computer with
Docker Desktop (8 GB RAM; TEAM_SETUP.md sections 2–3):
1. Get the code (branch `conference-features`, once pushed) and run `npm ci` in the project folder and in `server/`.
2. Double-click `start-scalable.bat` (the first start builds the images from that code: about 10 minutes).
3. In the project folder: `node scripts/uat-setup.mjs`, then `node scripts/uat-qr-tickets.mjs`. They create the UAT
   conference, the accounts and the QR test tickets, then check that each account can sign in. Run them again at any
   time: they only check, they never duplicate.
   Your images are built on your computer from the same commit, so they are not byte-for-byte the verified images;
   report the commit (`git rev-parse --short HEAD`) with your results.

**C. Phones and tablets** reach the practice copy only as described in PHYSICAL_DEVICE_TEST_PLAN.md §2 (Android over
USB now; iPhone, iPad and other computers through the demonstration address below). No other tunnel or exposure.

**D. The demonstration address (when the owner has opened it).** `https://<name>.ngrok-free.app/c/uat-2027`, an
HTTPS tunnel to the same practice copy, behind a testers' password that the owner sends you privately
(UAT_DEMO_ACCESS.md §4). Works from any phone, tablet or computer, cameras included. Caught e-mails stay on the owner's
computer: ask the owner for an e-mail link when a step needs one.

Your copy is yours: nothing you do there reaches the other testers or the real CMS.

## 3. Test accounts (synthetic)

Password for every account: **`UatTest!2027`** (valid only on the test copy).

| Role | Email | Sign in at | Role to choose |
|---|---|---|---|
| Super Admin | uat-superadmin@example.com | /super-admin/login | (none) |
| Platform administrator (not super) | uat-admin@example.com | /super-admin/login | (none) |
| Convenor (runs the conference) | uat-convenor@example.com | /c/uat-2027/login | Convenor |
| Manager (organiser without member management) | uat-manager@example.com | /c/uat-2027/login | Manager |
| Check-in staff | uat-staff@example.com | /c/uat-2027/login | Staff |
| Session chair | uat-chair@example.com | /c/uat-2027/login | Session chair |
| Reviewer 1 | uat-reviewer1@example.com | /c/uat-2027/login | Reviewer |
| Reviewer 2 | uat-reviewer2@example.com | /c/uat-2027/login | Reviewer |
| Author 1 | uat-author1@example.com | /c/uat-2027/login | Author |
| Author 2 | uat-author2@example.com | /c/uat-2027/login | Author |
| Attendee 1 | uat-attendee1@example.com | /c/uat-2027/login | Attendee |
| Attendee 2 | uat-attendee2@example.com | /c/uat-2027/login | Attendee |

Speakers are not an account role: the convenor adds them under **People → Speakers** (scenario G-2).

**More synthetic accounts (same password), made by `scripts/uat-qr-tickets.mjs` for the camera test:**
`uat-qr01@example.com` … `uat-qr32@example.com` (attendees of UAT Conference 2027 in the states listed in
UAT_QR_CAMERA_CHECKLIST.md §2) and `uat-other1@example.com`, `uat-other2@example.com` (attendees of a second synthetic
conference, "UAT Other Conference 2027", `uat-other-2027`, also run by uat-convenor). Account names accept only
English letters, spaces, `.`, `'` and `-` (sign-up rule); Unicode names are tested on certificates instead
(UAT_CERTIFICATE_CHECKLIST.md).

**Starting state (UAT baseline 3, 2026-12-23):** "UAT Conference 2027" (25–26 January 2027) is published, with two tracks (Artificial Intelligence, Sustainable
Engineering), double-blind review with 2 reviews per paper, paid registration (category "General", NPR 2,500), a room
"Main Hall", submissions open for 21 days and registration for 44 days. There are **no papers, reviews, sessions or
certificates yet**: creating them is the test. The only registrations are the QR test attendees' (uat-qr*), which the
lifecycle scenarios can ignore. Submissions close on 2027-01-01 and registration on 2027-01-24 (the convenor can extend
them under **Conference setup → Key dates**).

**Event-day scenarios (check-in, live Q&A, polls, session attendance) need the conference to be running today:**
live questions open only when a session starts, and a session must fall within the conference dates. Before them the
convenor runs E-7 (dates moved to today). Check-in itself works on any day.

Tips: use a separate browser profile or a private window per account, so two people can be signed in at once.
After each step that should notify someone, open http://localhost:8026 and check the message arrived and makes
sense (names, dates, links). Links in those messages point to the test copy and can be clicked.

## 4. How to record results

For every scenario: mark **Pass**, **Fail** or **Blocked** in your copy of `UAT_FEEDBACK_TEMPLATE.md`
(section A), and file one bug report (section B) per problem, with the scenario ID. Opinions about wording,
layout or ease of use are welcome too (section C): they are not bugs, but they matter.

## 5. Scenarios: the full conference lifecycle

Run them in order; later steps use what earlier steps created. Each line says who does it and what to check.

### Conference set-up and team
| ID | Who | Do | Expected |
|---|---|---|---|
| E-1 | Super Admin | Conferences → create a new conference "UAT Team Conference <your initials>" (own slug, two dates next month, time zone Asia/Kathmandu) | Created as a draft; its public address (/c/<slug>) answers "not found" and it is not listed |
| E-2 | Super Admin | Appoint its convenor: invite a new address `uat-team-<initials>@example.com` as convenor | Invitation email at 8026; the link sets a password; the new convenor signs in with role Convenor |
| E-3 | Convenor (E-2's account) | Conference setup: Details, Key dates (submission and registration windows), Tracks (two), a registration category with a fee, a room | Each section saves; leaving a section with unsaved changes asks first |
| E-4 | Super Admin | Publish the E-1 conference; open the home page as a visitor | Listed publicly; the conference page shows the dates, tracks and sign-up |
| E-5 | Convenor | People → Members and roles: invite a manager and a reviewer with new `@example.com` addresses | Invitation emails at 8026; after accepting, each signs in with that role only |
| E-6 | Convenor | Change E-5's reviewer to manager, then remove the role; the person refreshes their page | The access changes at once; after removal the conference pages refuse them |
| E-7 | Convenor | (only before the event-day scenarios) Conference setup → Details: start date today, end date tomorrow | Saved; the programme accepts sessions today |

### Registration and accounts
| ID | Who | Do | Expected |
|---|---|---|---|
| R-1 | (visitor) | Open http://localhost:8090, find "UAT Conference 2027", open it | Public page with dates, tracks, sign-up button |
| R-2 | (visitor) | Sign up as an **Author** with a new `@example.com` address | Account created; the convenor sees a role request |
| R-3 | Convenor | People → Role requests: approve R-2's request | Request approved; the new author gets an email (8026) and can sign in |
| R-4 | (visitor) | Sign up as an **Attendee** (choose a category) | Registration created with payment due |
| R-5 | Any | "Forgot password" for one UAT account; open the email; set a new password; sign in | Works; the old password no longer does. Write the new password down |
| R-6 | Any | Sign in with a wrong password 3 times | A clear message; no hint whether the address exists |
| R-7 | Any | Profile: change your name; click "My portal" **before saving** | "Discard changes?" is asked; "Keep editing" keeps the text |

### Paper submission
| ID | Who | Do | Expected |
|---|---|---|---|
| S-1 | Author 1 | My submissions → new submission in "Artificial Intelligence"; title, abstract, a PDF file; submit | Status "Submitted"; confirmation email |
| S-2 | Author 2 | Submit a paper in "Sustainable Engineering", with Author 1 as a co-author | Both authors see it |
| S-3 | Author 1 | Try to open Author 2's paper (copy its address from Author 2) | Refused |
| S-4 | Author 1 | Edit the draft of a second paper, leave the page without saving | "Discard changes?" |
| S-5 | Convenor | Papers → Submissions | Both papers listed, with files downloadable |
| S-6 | Author 2 | Start a submission with only the title, abstract and authors (an abstract submission); save; later add the full-paper file and submit | The draft keeps the abstract; the file is added as a new version; submitting needs the required parts only |

### Reviews
| ID | Who | Do | Expected |
|---|---|---|---|
| V-1 | Convenor | Papers → Reviews and decisions: assign Reviewer 1 and Reviewer 2 to Author 1's paper (or use Auto-assign) | Assignment emails to both reviewers |
| V-2 | Reviewer 1 | My reviews → accept the assignment; open the paper | Paper and file visible; **no author names** (double-blind) |
| V-3 | Reviewer 1 | Submit a review: scores, "Minor revision", comments to author and confidential comments | Saved; the convenor sees it |
| V-4 | Reviewer 2 | Decline the assignment with a reason | The convenor sees the decline; can assign someone else |
| V-5 | Reviewer 1 | Try to open Author 2's paper (not assigned) | Refused |

### Decisions and revision
| ID | Who | Do | Expected |
|---|---|---|---|
| D-1 | Convenor | Record "Revision required" on Author 1's paper | Author 1 gets an email; sees reviewer comments, **not** the confidential ones |
| D-2 | Author 1 | Revise (new file) and resubmit | Round 2 begins; reviewers can be assigned again |
| D-3 | Convenor + Reviewer 1 | Assign, review "Accept", then record **Accepted** | Acceptance email to the author |
| D-4 | Convenor | Record **Rejected** on Author 2's paper | Rejection email; Author 2 sees the decision (note whether the paper can still be edited) |
| D-5 | Manager | Open Papers and Reviews and decisions | Visible and usable; **no** "Members and roles", "Role requests" or "Activity log" |
| D-6 | Author 1 | After D-3, when the final-paper window is open (the convenor opens it under Key dates), upload the camera-ready file | Listed as the camera-ready version; earlier versions are kept, not replaced |

### Registration and payments
| ID | Who | Do | Expected |
|---|---|---|---|
| P-1 | Author 1, Attendee 1 | My ticket → register for the conference | "Payment due NPR 2,500" |
| P-2 | Convenor | Event → Attendance: find Author 1, record a payment of 2,500 (cash or bank) | Status "Confirmed"; payment email; a receipt is downloadable |
| P-3 | Convenor | Record a **partial** payment of 1,000 for Attendee 1 | Still "Pending", 1,500 left |
| P-4 | Author 1 | My ticket | A QR ticket is shown |
| P-5 | Attendee 2 | Try to register twice | The second time is refused |

### Scheduling (programme)
| ID | Who | Do | Expected |
|---|---|---|---|
| G-1 | Convenor | Event → Programme: create a session in "Main Hall" on the first conference day; put Author 1's accepted paper in it; make the session chair "UAT Session Chair" | Session visible; "presentation scheduled" email to the author |
| G-2 | Convenor | People → Speakers: add a keynote speaker (invented name) and a keynote session | Shown on the public programme once published |
| G-3 | Convenor | Publish the programme; open the public conference page | Programme visible to visitors in the conference's time zone (Kathmandu) |
| G-4 | Attendee 1 | Add sessions to "My agenda"; download the calendar file | Calendar entries at the right local times |
| G-5 | Convenor | Move the session to another time | Affected people are notified of the change |
| G-6 | Session chair | My sessions → mark the paper as presented | Saved; only for sessions they chair |

### Event day: check-in
| ID | Who | Do | Expected |
|---|---|---|---|
| C-1 | Staff | Check-in desk → search Author 1, check in | Marked present; a second check-in is recognised as a repeat |
| C-2 | Staff | Scan Author 1's QR ticket with a phone or webcam (show P-4's ticket on another screen) | Same result as C-1 |
| C-3 | Staff | Try to open Papers or Reports | Not available to staff |

### Certificates
| ID | Who | Do | Expected |
|---|---|---|---|
| T-1 | Convenor | Event → Certificates: issue **participation** and **reviewer** certificates | Participation: only people with a confirmed (fully paid) registration who were checked in, i.e. Author 1. Reviewer: Reviewer 1 |
| T-2 | Author 1, Reviewer 1 | My certificates → download the PDF | Correct name, conference, date; opens in a PDF reader |
| T-3 | (visitor) | Open the verification link or code printed on a certificate | "Valid", with the holder's name |
| T-4 | Attendee 1 (part-paid, not checked in) | My certificates | No participation certificate |

### QR attendance (new features)
| ID | Who | Do | Expected |
|---|---|---|---|
| Q-1 | Attendee 1 | Portal → My ticket | A QR ticket and a ticket code are shown; "Email me my ticket" is offered |
| Q-2 | Staff | Check-in desk → Scan: scan Attendee 1's ticket (phone camera on an HTTPS address, or **Upload QR image**) | "Checked in" with name and category; scanning again says it is a repeat for today, and no second record appears |
| Q-3 | Staff | Check-in desk → **Enter ticket code** for Author 1 | Same result as Q-2 |
| Q-4 | Convenor | Attendance → Author 1 → **Revoke ticket** (give a reason); then Staff scans Author 1's old ticket | The scan says the ticket is revoked; nobody is checked in |
| Q-5 | Convenor | Reissue Author 1's ticket; Staff scans the old ticket, then the new one | Old ticket: "replaced by a newer ticket"; new ticket: checked in |
| Q-6 | Staff | Scan a QR code that is not a ticket (e.g. any website QR) | A clear "not a ticket for this conference" message; nothing recorded |
| Q-7 | Session chair | Your session → session check-in for Attendee 1; if the check-in window is enforced, try outside it | Recorded once; outside the window the server refuses with the opening times |
| Q-8 | Convenor | Attendance → **Corrections**: remove one check-in and add one, each with a reason | Totals change at once; each correction is listed with who, when and why; nothing is deleted |
| Q-9 | Convenor | Attendance → export CSV and Excel | Both open; counts match the dashboard; cells that start with = are shown as text |

### Certificate verification and corrections (new features)
| ID | Who | Do | Expected |
|---|---|---|---|
| K-1 | Convenor | Certificates → eligibility of Attendee 2 | An explanation: confirmed registration, days checked in, sessions attended, required sessions |
| K-2 | Convenor | Issue participation certificates | Issued only to eligible people; skipped people are counted |
| K-3 | Author 1 | My certificates → download the PDF | Verification ID and QR code printed; on the UAT copy a "demonstration" band (not a public address) |
| K-4 | (visitor) | Scan the certificate's QR code, or open /verify and type the ID | "Valid", holder name, conference and dates; no e-mail address |
| K-5 | Convenor | Revoke Author 1's certificate with a reason; then the visitor verifies again | "Revoked" with the date; the reason is not shown publicly |
| K-6 | Convenor | **Correct** (reissue) a certificate with a reason; open its **History** | Old ID now revoked and superseded; new ID valid; history shows both versions |
| K-7 | (visitor) | Type a made-up verification ID several times | "Not recognised"; after many tries the page asks you to wait |
| K-8 | Convenor | **Manual exception**: issue a certificate to a person who is not eligible, with a reason | Issued; history shows it was manual and why |

### Live Q&A (new features)
| ID | Who | Do | Expected |
|---|---|---|---|
| L-1 | Session chair | Moderate your session: switch on pre-moderation, open Q&A | The room shows "open" |
| L-2 | Attendee 1 | Programme → your live session → ask a question, anonymously | "Will appear once a moderator approves it" |
| L-3 | Session chair | Approve and highlight the question | Shown to the audience within about 5 seconds, highlighted on top, without the name (anonymous) |
| L-4 | Attendee 2 | Upvote the question; tap again quickly | Count goes up once; tapping again removes your vote; you cannot upvote your own question |
| L-5 | Session chair | Mark it answered; close Q&A | New questions are refused with a clear message |
| L-6 | Session chair | History and CSV export | Who approved, hid, answered; anonymous questions stay anonymous in the export |
| L-7 | Author 1 | Open the moderation page of a session you do not chair | Refused |

### Live polls and projector (new features)
| ID | Who | Do | Expected |
|---|---|---|---|
| O-1 | Session chair | Create a single-choice poll (results after closing); edit the draft | Draft saved and editable; leaving with unsaved text asks first |
| O-2 | Session chair, Attendee 1, Attendee 2 | Open the poll; both attendees vote; Attendee 1 votes again | One vote each; the second vote is refused ("already voted") |
| O-3 | Session chair, Attendee 1 | Multiple-choice poll with at most 2 answers; choose 3 | Refused: at most 2 |
| O-4 | Session chair | **Projector** view on a second screen with live results | Totals update within a few seconds; no names anywhere |
| O-5 | Session chair, Attendee 2 | Set results to hidden; look at the attendee view | No totals shown until the setting changes |
| O-6 | Session chair, Attendee 1 | Close the poll; try to vote afterwards | Refused ("voting has closed"); final totals equal the votes cast |
| O-7 | Super Admin | View the conference as convenor and try to approve a question or open a poll | Refused: the admin view is read-only |

### Notifications and communication
| ID | Who | Do | Expected |
|---|---|---|---|
| N-1 | Any | The bell icon after the steps above | In-app notifications match the emails |
| N-2 | Convenor | Communication → Announcements: publish one | Visible on the public page |
| N-3 | Convenor | Bulk email to all authors | Arrives at 8026 for each author only |
| N-4 | Convenor | Communication → Email log | Every message from the test is listed with its status |
| N-5 | Convenor | Reports: download the submissions and registrations CSV; open in Excel | Correct rows; names readable (including non-English characters) |
| N-6 | Convenor | Reports: download each available report as CSV and as Excel (registrations, attendance, submissions, reviews); Conference report and Analytics pages | Every file opens; totals match the dashboard; nothing from another conference |
| N-7 | Manager | Reports: the same downloads | Same results, without member-management data |

### Platform administration and the end of the conference
| ID | Who | Do | Expected |
|---|---|---|---|
| A-1 | Super Admin | Dashboard, Users, Platform settings | Data shown; change a setting and switch section **before saving**: "Discard changes?" |
| A-2 | Super Admin | Open the UAT conference "view as" | Read-only: saving anything is refused |
| A-3 | Convenor | Event → Feedback: open the feedback survey; Attendee 1 answers it (Give feedback) | Answers visible to the convenor |
| A-5 | Platform administrator | Sign in; open Conferences and Users; then try Admins → add an administrator | Conferences and users visible; adding or removing administrators is not possible (refused or not offered) |
| A-6 | Convenor | Closing the event: close any open Q&A and polls; send the post-conference email (Communication → Post-conference email) to attendees | Questions and votes are refused afterwards; the emails arrive at 8026 for attendees only |
| A-7 | Convenor | Conference report; certificates released; final exports downloaded (N-6) | The report shows the final numbers; nothing is missing before archiving |
| A-4 | Super Admin | Archive the UAT conference (do this last) | No longer listed publicly; data still readable for the organisers |

### QR camera at the check-in desk (physical; UAT_QR_CAMERA_CHECKLIST.md has every step and the 34 tickets)
| ID | Who | Do | Expected |
|---|---|---|---|
| QC-1 | Staff | Camera permission: allow, deny, then allow again in the browser's site settings | The scanner starts only after "allow"; after "deny" a clear message and **Enter ticket code** still works |
| QC-2 | Staff | Scan the 24 valid tickets (uat-qr01…24) once each, with the rear camera | Each: "Checked in" with the name, within about 2 s; none missed (write down any that needs more than 3 tries) |
| QC-3 | Staff | Scan five of them again | "Already checked in today"; no second record (attendance count unchanged) |
| QC-4 | Staff | Cancelled (27), revoked (28), old reissued (29-old, 30-old), new reissued (29-new, 30-new), other conference (other-1, other-2) | Each answer as listed in the checklist; only the new reissued tickets check in |
| QC-5 | Staff | Unpaid registrations (25, 26) by **Enter ticket code**, then try to check in | Shown as not confirmed (payment pending); check-in refused: "This registration is not confirmed yet."; nothing recorded |
| QC-6 | Staff | Front camera, then **Switch camera** to the rear while scanning; **Stop camera** | Both cameras scan; Stop turns the camera light off |
| QC-7 | Staff | Dim light, a printed A4 sheet and a small printed badge, at an angle; screen brightness 100 %, 50 % and the lowest | Still decodes; record the conditions that fail |
| QC-8 | Staff | Aeroplane mode / Wi-Fi off during a scan; reconnect and scan again | A clear connection message, nothing recorded; after reconnecting checked in once |
| QC-9 | Staff | Leave the scanner page while the camera is starting; come back | The camera light goes off when you leave; the scanner starts again normally |

### Physical devices (PHYSICAL_DEVICE_TEST_PLAN.md: repeat on every device and browser)
| ID | Who | Do | Expected |
|---|---|---|---|
| DV-1 | Any | Home page, conference page and sign-in in portrait and landscape | Nothing cut off or overlapping; no sideways scrolling; text readable without zooming |
| DV-2 | Any | Menu and navigation by touch (portal sidebar, drawer, back button) | Every item reachable by touch; the drawer closes after choosing |
| DV-3 | Author | A form with the on-screen keyboard (submission or profile) | Fields stay visible above the keyboard; errors shown next to the field |
| DV-4 | Convenor | Wide tables (Submissions, Attendance, Registrations) | Readable; scroll inside the table, not the whole page; actions reachable |
| DV-5 | Author | Upload a PDF from the device (files app, camera roll, Google Drive or iCloud) | Uploaded with its name; a wrong type is refused with a clear message |
| DV-6 | Author, Attendee | Download a PDF (certificate, receipt, ticket) | Opens or saves on the device; the name and content are right |
| DV-7 | Attendee | My ticket: QR shown full size; "Email me my ticket" | The QR is large and sharp; the email arrives at 8026 |
| DV-8 | Session chair, Attendee | Live Q&A and a poll on a phone (after E-7) | Typing, voting and upvoting work by touch; results update |
| DV-9 | Any | Browser zoom 200 % or the largest system text size | Still usable; nothing hidden |

### Certificate acceptance (manual; UAT_CERTIFICATE_CHECKLIST.md)
| ID | Who | Do | Expected |
|---|---|---|---|
| CA-1 | Convenor | Issue participation certificates after check-in (T-1); include uat-qr31 (long name) | Issued; the long name wraps onto two lines without overlapping anything |
| CA-2 | Convenor | Correct (reissue) uat-qr32's certificate with the name "Ānanda Śrī Nguyễn Thị Hằng", then another with a Devanagari name (e.g. "राम बहादुर श्रेष्ठ") | Issued; letters and accents printed correctly (no "?") |
| CA-3 | Convenor | Try a name in an unsupported script (e.g. Bengali "অমিত", Tamil "அருண்", Arabic "محمد", Chinese "李明") | Refused with a message naming the characters; nothing issued |
| CA-4 | Author 1 | Open the PDF in Adobe Acrobat Reader and in a second reader (browser, Preview, Foxit, phone) | Same layout in each; text selectable; no font warnings |
| CA-5 | Author 1 | Print at 100 % ("Actual size") on A4; measure the margins; scan the printed QR with a phone | Nothing cut off; the QR opens the verification page |
| CA-6 | (visitor) | Verify by QR and by typing the ID at /verify | "Valid", holder name, conference and dates; no email address |
| CA-7 | Convenor, visitor | Revoke, then reissue (K-5, K-6); verify old and new IDs | Old: revoked and superseded; new: valid; history shows both |
| CA-8 | Convenor | Design: logo, signatories and the template text; compare with the preview | The PDF matches the preview; nothing overlaps; alignment centred |

### On every screen you visit
- Try it on a phone (or a narrow browser window) as well as a computer; nothing should be cut off or overlap.
- Use the keyboard only (Tab, Enter, Esc) on one form: every control reachable, the focus visible.
- Note any message that is unclear, any wrong date or time, any English mistake.
- Browsers: Chrome or Edge, plus Firefox or Safari for at least one full role.

## 6. What is deliberately different from real use

- Email is caught at 8026 instead of delivered; the sender address is a placeholder.
- Payments are recorded by the organiser (cash/bank); there is no online card payment in this system.
- The test copy uses `http://localhost`; the public server will use `https://` and a real domain.

## 7. Resetting the test environment

**2026-12-27:** the practice copy runs `final-4a28b30` (D-1 fix); its state just before that switch is backup
**`20261227-145712`** (KEEP, verified by a full restore: every row count, 24 triggers, 348/348 files).
**2026-12-26:** the practice copy ran the final images `final-8f295f2`; its state before that switch, including the
owner's own manual-test records, is backup **`20261226-210757`** (KEEP, verified by a full restore). The checklist version
of section 5 for testers is UAT_FINAL_ACCEPTANCE_PACK.md.

The owner keeps a backup called "UAT baseline" (made with `scripts\scalable.ps1 backup`, marked KEEP.txt). Current one:
**`%LOCALAPPDATA%\ConferenceCMS\scalable\backups\20261223-192117`** (UAT baseline 3: candidate schema 7/7 with the
feature permissions, 12 UAT accounts, 32 QR attendees, the second synthetic conference; before any tester action).
The QR ticket images in `…\scalable\uat-qr` belong to it. To start again from the beginning:
`powershell -File scripts\scalable.ps1 restore -Backup <that folder>` (asks first; replaces only the **test copy's**
data), then **`start-uat.bat`** (the restore itself restarts the older images). Older baselines (20261211-191320,
20261211-112812) are from before the schema changes: do not use them for this release. Tester's own copy: the same command with your own backup, or delete the
UAT conference as Super Admin and run `uat-setup.mjs` again.

## 8. When is UAT complete

All of the following, recorded in the returned templates:
1. Every scenario in section 5 run by at least one tester, and each role used by at least one person who did not
   build the system; the camera checks (QC) on at least one Android phone and one iPhone; the device checks (DV) on
   every device class in PHYSICAL_DEVICE_TEST_PLAN.md §1 that the team has; the certificate checks (CA) in at least
   two PDF readers and on paper.
2. No open bug of severity **Critical** or **High** (template section B); each Medium/Low either fixed or accepted by
   the owner in writing.
3. The owner has read every report and signed the summary (template section D).

Until then, this guide and the test accounts exist, but **UAT has not passed**.
