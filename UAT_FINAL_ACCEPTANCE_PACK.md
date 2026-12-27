# Final UAT acceptance pack (for project members)

Version under test: **final candidate `final-4a28b30`** since 2026-12-27 (fix of D-1, §6; before: `final-8f295f2`).
Only the small statistic cards changed. **Please re-test D-1 on a real phone** (§6). FINAL_TEST_REPORT.md.
Prepared 2026-12-26. **Feature development is frozen:** during acceptance only confirmed defects are fixed (§6).
This pack is generated from UAT_GUIDE.md §5 (same IDs and wording; UAT_GUIDE.md stays the source). Record results in
`UAT_TRACKER.xlsx` (yellow cells) or in the last column below. **Nothing counts as passed unless a person did it.**

## 1. Where to test

| Way | Address | Notes |
|---|---|---|
| At the owner's computer | http://localhost:8090 | practice copy; caught e-mail at http://localhost:8026 |
| From elsewhere (demonstration) | the HTTPS address the owner sends you **privately** (an `*.ngrok-free.dev` address, the same every time) | first the testers' user name and password (also from the owner), then the accounts below; the owner opens it with `start-demo.bat` only for test sessions |

The practice copy runs the final images with made-up data. It cannot reach the real CMS or real people: e-mail goes only
to the local catcher and only to `@example.com`, `@example.test`, `@test.local` addresses.

## 2. Accounts (synthetic; password `UatTest!2027` for every one, practice copy only)

| Role | E-mail | Sign in at | Role to choose |
|---|---|---|---|
| Super Admin | uat-superadmin@example.com | /super-admin/login | — |
| Platform administrator | uat-admin@example.com | /super-admin/login | — |
| Convenor | uat-convenor@example.com | /c/uat-2027/login | Convenor |
| Manager | uat-manager@example.com | /c/uat-2027/login | Manager |
| Check-in staff | uat-staff@example.com | /c/uat-2027/login | Staff |
| Session chair | uat-chair@example.com | /c/uat-2027/login | Session chair |
| Reviewer 1 / 2 | uat-reviewer1@example.com / uat-reviewer2@example.com | /c/uat-2027/login | Reviewer |
| Author 1 / 2 | uat-author1@example.com / uat-author2@example.com | /c/uat-2027/login | Author |
| Attendee 1 / 2 (participants) | uat-attendee1@example.com / uat-attendee2@example.com | /c/uat-2027/login | Attendee |
| Camera test attendees | uat-qr01 … uat-qr32@example.com, uat-other1/2@example.com | as above | Attendee |

Seven roles of the acceptance plan → accounts: Super Admin (uat-superadmin), Platform Administrator (uat-admin),
Convenor, Manager, Reviewer, Author, Participant (attendee); staff and session chair are tested with them.
Use one browser profile or private window per account. Never type real names, real addresses or real documents.

**Current state (2026-12-27, unchanged by the switch to `final-4a28b30`):** the UAT conference as in UAT_GUIDE.md §3, plus what the owner created while testing
manually (a conference "AI meet" and one account) — leave those records alone. Reset point for the owner:
backup `20261227-145712` (this state just before the switch, KEEP), `20261226-210757` (KEEP) or UAT baseline 3 `20261223-192117` (clean start, without the owner's records).

## 2a. The test plan at a glance (who does what)

Every row below is a **manual** test that you, the project members, must perform; none has been done yet
(2026-12-27). Automated checks exist for most areas, but they do not count as acceptance (§7).

| Area | Scenario IDs (§3, §4) | Roles to use | Suggested tester |
|---|---|---|---|
| Conference creation, publication, team, invitations | E-1 … E-7 | Super Admin, Platform administrator, Convenor | member 1 |
| Sign-up, sign-in, password reset, roles | R-1 … R-7 | visitor, Author, Attendee | member 2 |
| Abstract and paper submission, file uploads | S-1 … S-6, DV-5 | Author 1, Author 2, Convenor | member 2 |
| Review assignments and reviews | V-1 … V-5 | Convenor, Reviewer 1, Reviewer 2 | member 3 |
| Decisions and revision | D-1 … D-6 | Convenor, Manager, Author 1, Reviewer 1 | member 3 |
| Registration, payment receipts | P-1 … P-5, DV-6 | Author 1, Attendee 1/2, Convenor | member 4 |
| Scheduling and announcements | G-1 … G-6, N-1 … N-7 | Convenor, Session chair, Manager | member 1 |
| Check-in and QR attendance | C-1 … C-3, Q-1 … Q-9, QC-1 … QC-9 (real phone camera) | Staff, Convenor, Attendee 1 | member 4 |
| Live Q&A, polls, projector view | L-1 … L-7, O-1 … O-7, DV-8 | Session chair, Attendee 1/2 | members 2 + 4 together |
| Certificates, verification, corrections | T-1 … T-4, K-1 … K-8, CA-1 … CA-8 (PDF readers and paper) | Convenor, Author 1, Reviewer 1, visitor | member 3 |
| Platform administration, end of the conference | A-1 … A-7 | Super Admin, Convenor | member 1 |
| Phones, tablets, computers | DV-1 … DV-9 on every device class (small Android, iPhone, tablet/iPad, laptop) | any | everyone |
| Dark mode, automatic updates, images (cross-cutting) | X-1 … X-6 below | any | everyone, while doing the rows above |
| D-1 re-test (fixed defect) | §6 | Super Admin, Convenor, Staff | the person with the smallest phone |

**E-mail through the demonstration address:** the mail catcher (8026) is only on the owner's computer. When a step
says "email at 8026", ask the owner to confirm it (or test that step at the owner's computer). Do not use real
addresses to see the e-mails.

### Cross-cutting checks (X; do them during the scenarios, record them in the last column here)

| ✓ | ID | Who | Do | Expected | Result · tester · date |
|---|---|---|---|---|---|
| ☐ | X-1 | Any | ◐ theme button in the top bar: choose Dark, Light, then "System default"; reload; sign out and in | The choice is kept; every page readable in both themes (no white-on-white or invisible buttons); no white flash when a page opens | |
| ☐ | X-2 | Any, on a phone | Set the phone to dark mode, choose "System default" in the CMS | The CMS follows the phone; Samsung Internet's own forced dark mode does not make the pages unreadable | |
| ☐ | X-3 | Convenor + Attendee (two devices) | Convenor publishes an announcement; Attendee keeps any portal page open **without** reloading | The bell count rises by itself within about 1 minute (the page content itself updates when you open it again) | |
| ☐ | X-4 | Session chair + Attendees, Convenor | During L/O: questions, votes and poll results (projector view on a third screen); during C/Q: the convenor's Attendance overview | Q&A and polls update by themselves within about 5 s, the projector within about 4 s, the attendance overview within about 30 s; no reload needed | |
| ☐ | X-5 | Any | Pages with pictures: home and conference page (logo, banner, speakers, supporters), profile photo | Pictures load (no broken-image icon), sharp, not stretched; a slow connection shows a placeholder first | |
| ☐ | X-6 | Author, Convenor | Upload a profile photo / logo (JPG or PNG) and a too-large or wrong file | Accepted and shown right away; the wrong file is refused with a clear message | |

## 3. The 94 lifecycle scenarios

Run them in order (later steps use earlier results). Event-day scenarios need E-7 first (conference dates moved to today).

### Conference set-up and team

| ✓ | ID | Who | Do | Expected | Result · tester · date |
|---|---|---|---|---|---|
| ☐ | E-1 | Super Admin | Conferences → create a new conference "UAT Team Conference <your initials>" (own slug, two dates next month, time zone Asia/Kathmandu) | Created as a draft; its public address (/c/<slug>) answers "not found" and it is not listed | |
| ☐ | E-2 | Super Admin | Appoint its convenor: invite a new address `uat-team-<initials>@example.com` as convenor | Invitation email at 8026; the link sets a password; the new convenor signs in with role Convenor | |
| ☐ | E-3 | Convenor (E-2's account) | Conference setup: Details, Key dates (submission and registration windows), Tracks (two), a registration category with a fee, a room | Each section saves; leaving a section with unsaved changes asks first | |
| ☐ | E-4 | Super Admin | Publish the E-1 conference; open the home page as a visitor | Listed publicly; the conference page shows the dates, tracks and sign-up | |
| ☐ | E-5 | Convenor | People → Members and roles: invite a manager and a reviewer with new `@example.com` addresses | Invitation emails at 8026; after accepting, each signs in with that role only | |
| ☐ | E-6 | Convenor | Change E-5's reviewer to manager, then remove the role; the person refreshes their page | The access changes at once; after removal the conference pages refuse them | |
| ☐ | E-7 | Convenor | (only before the event-day scenarios) Conference setup → Details: start date today, end date tomorrow | Saved; the programme accepts sessions today | |

### Registration and accounts

| ✓ | ID | Who | Do | Expected | Result · tester · date |
|---|---|---|---|---|---|
| ☐ | R-1 | (visitor) | Open http://localhost:8090, find "UAT Conference 2027", open it | Public page with dates, tracks, sign-up button | |
| ☐ | R-2 | (visitor) | Sign up as an **Author** with a new `@example.com` address | Account created; the convenor sees a role request | |
| ☐ | R-3 | Convenor | People → Role requests: approve R-2's request | Request approved; the new author gets an email (8026) and can sign in | |
| ☐ | R-4 | (visitor) | Sign up as an **Attendee** (choose a category) | Registration created with payment due | |
| ☐ | R-5 | Any | "Forgot password" for one UAT account; open the email; set a new password; sign in | Works; the old password no longer does. Write the new password down | |
| ☐ | R-6 | Any | Sign in with a wrong password 3 times | A clear message; no hint whether the address exists | |
| ☐ | R-7 | Any | Profile: change your name; click "My portal" **before saving** | "Discard changes?" is asked; "Keep editing" keeps the text | |

### Paper submission

| ✓ | ID | Who | Do | Expected | Result · tester · date |
|---|---|---|---|---|---|
| ☐ | S-1 | Author 1 | My submissions → new submission in "Artificial Intelligence"; title, abstract, a PDF file; submit | Status "Submitted"; confirmation email | |
| ☐ | S-2 | Author 2 | Submit a paper in "Sustainable Engineering", with Author 1 as a co-author | Both authors see it | |
| ☐ | S-3 | Author 1 | Try to open Author 2's paper (copy its address from Author 2) | Refused | |
| ☐ | S-4 | Author 1 | Edit the draft of a second paper, leave the page without saving | "Discard changes?" | |
| ☐ | S-5 | Convenor | Papers → Submissions | Both papers listed, with files downloadable | |
| ☐ | S-6 | Author 2 | Start a submission with only the title, abstract and authors (an abstract submission); save; later add the full-paper file and submit | The draft keeps the abstract; the file is added as a new version; submitting needs the required parts only | |

### Reviews

| ✓ | ID | Who | Do | Expected | Result · tester · date |
|---|---|---|---|---|---|
| ☐ | V-1 | Convenor | Papers → Reviews and decisions: assign Reviewer 1 and Reviewer 2 to Author 1's paper (or use Auto-assign) | Assignment emails to both reviewers | |
| ☐ | V-2 | Reviewer 1 | My reviews → accept the assignment; open the paper | Paper and file visible; **no author names** (double-blind) | |
| ☐ | V-3 | Reviewer 1 | Submit a review: scores, "Minor revision", comments to author and confidential comments | Saved; the convenor sees it | |
| ☐ | V-4 | Reviewer 2 | Decline the assignment with a reason | The convenor sees the decline; can assign someone else | |
| ☐ | V-5 | Reviewer 1 | Try to open Author 2's paper (not assigned) | Refused | |

### Decisions and revision

| ✓ | ID | Who | Do | Expected | Result · tester · date |
|---|---|---|---|---|---|
| ☐ | D-1 | Convenor | Record "Revision required" on Author 1's paper | Author 1 gets an email; sees reviewer comments, **not** the confidential ones | |
| ☐ | D-2 | Author 1 | Revise (new file) and resubmit | Round 2 begins; reviewers can be assigned again | |
| ☐ | D-3 | Convenor + Reviewer 1 | Assign, review "Accept", then record **Accepted** | Acceptance email to the author | |
| ☐ | D-4 | Convenor | Record **Rejected** on Author 2's paper | Rejection email; Author 2 sees the decision (note whether the paper can still be edited) | |
| ☐ | D-5 | Manager | Open Papers and Reviews and decisions | Visible and usable; **no** "Members and roles", "Role requests" or "Activity log" | |
| ☐ | D-6 | Author 1 | After D-3, when the final-paper window is open (the convenor opens it under Key dates), upload the camera-ready file | Listed as the camera-ready version; earlier versions are kept, not replaced | |

### Registration and payments

| ✓ | ID | Who | Do | Expected | Result · tester · date |
|---|---|---|---|---|---|
| ☐ | P-1 | Author 1, Attendee 1 | My ticket → register for the conference | "Payment due NPR 2,500" | |
| ☐ | P-2 | Convenor | Event → Attendance: find Author 1, record a payment of 2,500 (cash or bank) | Status "Confirmed"; payment email; a receipt is downloadable | |
| ☐ | P-3 | Convenor | Record a **partial** payment of 1,000 for Attendee 1 | Still "Pending", 1,500 left | |
| ☐ | P-4 | Author 1 | My ticket | A QR ticket is shown | |
| ☐ | P-5 | Attendee 2 | Try to register twice | The second time is refused | |

### Scheduling (programme)

| ✓ | ID | Who | Do | Expected | Result · tester · date |
|---|---|---|---|---|---|
| ☐ | G-1 | Convenor | Event → Programme: create a session in "Main Hall" on the first conference day; put Author 1's accepted paper in it; make the session chair "UAT Session Chair" | Session visible; "presentation scheduled" email to the author | |
| ☐ | G-2 | Convenor | People → Speakers: add a keynote speaker (invented name) and a keynote session | Shown on the public programme once published | |
| ☐ | G-3 | Convenor | Publish the programme; open the public conference page | Programme visible to visitors in the conference's time zone (Kathmandu) | |
| ☐ | G-4 | Attendee 1 | Add sessions to "My agenda"; download the calendar file | Calendar entries at the right local times | |
| ☐ | G-5 | Convenor | Move the session to another time | Affected people are notified of the change | |
| ☐ | G-6 | Session chair | My sessions → mark the paper as presented | Saved; only for sessions they chair | |

### Event day: check-in

| ✓ | ID | Who | Do | Expected | Result · tester · date |
|---|---|---|---|---|---|
| ☐ | C-1 | Staff | Check-in desk → search Author 1, check in | Marked present; a second check-in is recognised as a repeat | |
| ☐ | C-2 | Staff | Scan Author 1's QR ticket with a phone or webcam (show P-4's ticket on another screen) | Same result as C-1 | |
| ☐ | C-3 | Staff | Try to open Papers or Reports | Not available to staff | |

### Certificates

| ✓ | ID | Who | Do | Expected | Result · tester · date |
|---|---|---|---|---|---|
| ☐ | T-1 | Convenor | Event → Certificates: issue **participation** and **reviewer** certificates | Participation: only people with a confirmed (fully paid) registration who were checked in, i.e. Author 1. Reviewer: Reviewer 1 | |
| ☐ | T-2 | Author 1, Reviewer 1 | My certificates → download the PDF | Correct name, conference, date; opens in a PDF reader | |
| ☐ | T-3 | (visitor) | Open the verification link or code printed on a certificate | "Valid", with the holder's name | |
| ☐ | T-4 | Attendee 1 (part-paid, not checked in) | My certificates | No participation certificate | |

### QR attendance (new features)

| ✓ | ID | Who | Do | Expected | Result · tester · date |
|---|---|---|---|---|---|
| ☐ | Q-1 | Attendee 1 | Portal → My ticket | A QR ticket and a ticket code are shown; "Email me my ticket" is offered | |
| ☐ | Q-2 | Staff | Check-in desk → Scan: scan Attendee 1's ticket (phone camera on an HTTPS address, or **Upload QR image**) | "Checked in" with name and category; scanning again says it is a repeat for today, and no second record appears | |
| ☐ | Q-3 | Staff | Check-in desk → **Enter ticket code** for Author 1 | Same result as Q-2 | |
| ☐ | Q-4 | Convenor | Attendance → Author 1 → **Revoke ticket** (give a reason); then Staff scans Author 1's old ticket | The scan says the ticket is revoked; nobody is checked in | |
| ☐ | Q-5 | Convenor | Reissue Author 1's ticket; Staff scans the old ticket, then the new one | Old ticket: "replaced by a newer ticket"; new ticket: checked in | |
| ☐ | Q-6 | Staff | Scan a QR code that is not a ticket (e.g. any website QR) | A clear "not a ticket for this conference" message; nothing recorded | |
| ☐ | Q-7 | Session chair | Your session → session check-in for Attendee 1; if the check-in window is enforced, try outside it | Recorded once; outside the window the server refuses with the opening times | |
| ☐ | Q-8 | Convenor | Attendance → **Corrections**: remove one check-in and add one, each with a reason | Totals change at once; each correction is listed with who, when and why; nothing is deleted | |
| ☐ | Q-9 | Convenor | Attendance → export CSV and Excel | Both open; counts match the dashboard; cells that start with = are shown as text | |

### Certificate verification and corrections (new features)

| ✓ | ID | Who | Do | Expected | Result · tester · date |
|---|---|---|---|---|---|
| ☐ | K-1 | Convenor | Certificates → eligibility of Attendee 2 | An explanation: confirmed registration, days checked in, sessions attended, required sessions | |
| ☐ | K-2 | Convenor | Issue participation certificates | Issued only to eligible people; skipped people are counted | |
| ☐ | K-3 | Author 1 | My certificates → download the PDF | Verification ID and QR code printed; on the UAT copy a "demonstration" band (not a public address) | |
| ☐ | K-4 | (visitor) | Scan the certificate's QR code, or open /verify and type the ID | "Valid", holder name, conference and dates; no e-mail address | |
| ☐ | K-5 | Convenor | Revoke Author 1's certificate with a reason; then the visitor verifies again | "Revoked" with the date; the reason is not shown publicly | |
| ☐ | K-6 | Convenor | **Correct** (reissue) a certificate with a reason; open its **History** | Old ID now revoked and superseded; new ID valid; history shows both versions | |
| ☐ | K-7 | (visitor) | Type a made-up verification ID several times | "Not recognised"; after many tries the page asks you to wait | |
| ☐ | K-8 | Convenor | **Manual exception**: issue a certificate to a person who is not eligible, with a reason | Issued; history shows it was manual and why | |

### Live Q&A (new features)

| ✓ | ID | Who | Do | Expected | Result · tester · date |
|---|---|---|---|---|---|
| ☐ | L-1 | Session chair | Moderate your session: switch on pre-moderation, open Q&A | The room shows "open" | |
| ☐ | L-2 | Attendee 1 | Programme → your live session → ask a question, anonymously | "Will appear once a moderator approves it" | |
| ☐ | L-3 | Session chair | Approve and highlight the question | Shown to the audience within about 5 seconds, highlighted on top, without the name (anonymous) | |
| ☐ | L-4 | Attendee 2 | Upvote the question; tap again quickly | Count goes up once; tapping again removes your vote; you cannot upvote your own question | |
| ☐ | L-5 | Session chair | Mark it answered; close Q&A | New questions are refused with a clear message | |
| ☐ | L-6 | Session chair | History and CSV export | Who approved, hid, answered; anonymous questions stay anonymous in the export | |
| ☐ | L-7 | Author 1 | Open the moderation page of a session you do not chair | Refused | |

### Live polls and projector (new features)

| ✓ | ID | Who | Do | Expected | Result · tester · date |
|---|---|---|---|---|---|
| ☐ | O-1 | Session chair | Create a single-choice poll (results after closing); edit the draft | Draft saved and editable; leaving with unsaved text asks first | |
| ☐ | O-2 | Session chair, Attendee 1, Attendee 2 | Open the poll; both attendees vote; Attendee 1 votes again | One vote each; the second vote is refused ("already voted") | |
| ☐ | O-3 | Session chair, Attendee 1 | Multiple-choice poll with at most 2 answers; choose 3 | Refused: at most 2 | |
| ☐ | O-4 | Session chair | **Projector** view on a second screen with live results | Totals update within a few seconds; no names anywhere | |
| ☐ | O-5 | Session chair, Attendee 2 | Set results to hidden; look at the attendee view | No totals shown until the setting changes | |
| ☐ | O-6 | Session chair, Attendee 1 | Close the poll; try to vote afterwards | Refused ("voting has closed"); final totals equal the votes cast | |
| ☐ | O-7 | Super Admin | View the conference as convenor and try to approve a question or open a poll | Refused: the admin view is read-only | |

### Notifications and communication

| ✓ | ID | Who | Do | Expected | Result · tester · date |
|---|---|---|---|---|---|
| ☐ | N-1 | Any | The bell icon after the steps above | In-app notifications match the emails | |
| ☐ | N-2 | Convenor | Communication → Announcements: publish one | Visible on the public page | |
| ☐ | N-3 | Convenor | Bulk email to all authors | Arrives at 8026 for each author only | |
| ☐ | N-4 | Convenor | Communication → Email log | Every message from the test is listed with its status | |
| ☐ | N-5 | Convenor | Reports: download the submissions and registrations CSV; open in Excel | Correct rows; names readable (including non-English characters) | |
| ☐ | N-6 | Convenor | Reports: download each available report as CSV and as Excel (registrations, attendance, submissions, reviews); Conference report and Analytics pages | Every file opens; totals match the dashboard; nothing from another conference | |
| ☐ | N-7 | Manager | Reports: the same downloads | Same results, without member-management data | |

### Platform administration and the end of the conference

| ✓ | ID | Who | Do | Expected | Result · tester · date |
|---|---|---|---|---|---|
| ☐ | A-1 | Super Admin | Dashboard, Users, Platform settings | Data shown; change a setting and switch section **before saving**: "Discard changes?" | |
| ☐ | A-2 | Super Admin | Open the UAT conference "view as" | Read-only: saving anything is refused | |
| ☐ | A-3 | Convenor | Event → Feedback: open the feedback survey; Attendee 1 answers it (Give feedback) | Answers visible to the convenor | |
| ☐ | A-5 | Platform administrator | Sign in; open Conferences and Users; then try Admins → add an administrator | Conferences and users visible; adding or removing administrators is not possible (refused or not offered) | |
| ☐ | A-6 | Convenor | Closing the event: close any open Q&A and polls; send the post-conference email (Communication → Post-conference email) to attendees | Questions and votes are refused afterwards; the emails arrive at 8026 for attendees only | |
| ☐ | A-7 | Convenor | Conference report; certificates released; final exports downloaded (N-6) | The report shows the final numbers; nothing is missing before archiving | |
| ☐ | A-4 | Super Admin | Archive the UAT conference (do this last) | No longer listed publicly; data still readable for the organisers | |

## 4. The 26 physical checks (real cameras, devices, paper)

Details: UAT_QR_CAMERA_CHECKLIST.md (QC), PHYSICAL_DEVICE_TEST_PLAN.md (DV), UAT_CERTIFICATE_CHECKLIST.md (CA).

### QR camera at the check-in desk (physical; UAT_QR_CAMERA_CHECKLIST.md has every step and the 34 tickets)

| ✓ | ID | Who | Do | Expected | Result · tester · date |
|---|---|---|---|---|---|
| ☐ | QC-1 | Staff | Camera permission: allow, deny, then allow again in the browser's site settings | The scanner starts only after "allow"; after "deny" a clear message and **Enter ticket code** still works | |
| ☐ | QC-2 | Staff | Scan the 24 valid tickets (uat-qr01…24) once each, with the rear camera | Each: "Checked in" with the name, within about 2 s; none missed (write down any that needs more than 3 tries) | |
| ☐ | QC-3 | Staff | Scan five of them again | "Already checked in today"; no second record (attendance count unchanged) | |
| ☐ | QC-4 | Staff | Cancelled (27), revoked (28), old reissued (29-old, 30-old), new reissued (29-new, 30-new), other conference (other-1, other-2) | Each answer as listed in the checklist; only the new reissued tickets check in | |
| ☐ | QC-5 | Staff | Unpaid registrations (25, 26) by **Enter ticket code**, then try to check in | Shown as not confirmed (payment pending); check-in refused: "This registration is not confirmed yet."; nothing recorded | |
| ☐ | QC-6 | Staff | Front camera, then **Switch camera** to the rear while scanning; **Stop camera** | Both cameras scan; Stop turns the camera light off | |
| ☐ | QC-7 | Staff | Dim light, a printed A4 sheet and a small printed badge, at an angle; screen brightness 100 %, 50 % and the lowest | Still decodes; record the conditions that fail | |
| ☐ | QC-8 | Staff | Aeroplane mode / Wi-Fi off during a scan; reconnect and scan again | A clear connection message, nothing recorded; after reconnecting checked in once | |
| ☐ | QC-9 | Staff | Leave the scanner page while the camera is starting; come back | The camera light goes off when you leave; the scanner starts again normally | |

### Physical devices (PHYSICAL_DEVICE_TEST_PLAN.md: repeat on every device and browser)

| ✓ | ID | Who | Do | Expected | Result · tester · date |
|---|---|---|---|---|---|
| ☐ | DV-1 | Any | Home page, conference page and sign-in in portrait and landscape | Nothing cut off or overlapping; no sideways scrolling; text readable without zooming | |
| ☐ | DV-2 | Any | Menu and navigation by touch (portal sidebar, drawer, back button) | Every item reachable by touch; the drawer closes after choosing | |
| ☐ | DV-3 | Author | A form with the on-screen keyboard (submission or profile) | Fields stay visible above the keyboard; errors shown next to the field | |
| ☐ | DV-4 | Convenor | Wide tables (Submissions, Attendance, Registrations) | Readable; scroll inside the table, not the whole page; actions reachable | |
| ☐ | DV-5 | Author | Upload a PDF from the device (files app, camera roll, Google Drive or iCloud) | Uploaded with its name; a wrong type is refused with a clear message | |
| ☐ | DV-6 | Author, Attendee | Download a PDF (certificate, receipt, ticket) | Opens or saves on the device; the name and content are right | |
| ☐ | DV-7 | Attendee | My ticket: QR shown full size; "Email me my ticket" | The QR is large and sharp; the email arrives at 8026 | |
| ☐ | DV-8 | Session chair, Attendee | Live Q&A and a poll on a phone (after E-7) | Typing, voting and upvoting work by touch; results update | |
| ☐ | DV-9 | Any | Browser zoom 200 % or the largest system text size | Still usable; nothing hidden | |

### Certificate acceptance (manual; UAT_CERTIFICATE_CHECKLIST.md)

| ✓ | ID | Who | Do | Expected | Result · tester · date |
|---|---|---|---|---|---|
| ☐ | CA-1 | Convenor | Issue participation certificates after check-in (T-1); include uat-qr31 (long name) | Issued; the long name wraps onto two lines without overlapping anything | |
| ☐ | CA-2 | Convenor | Correct (reissue) uat-qr32's certificate with the name "Ānanda Śrī Nguyễn Thị Hằng", then another with a Devanagari name (e.g. "राम बहादुर श्रेष्ठ") | Issued; letters and accents printed correctly (no "?") | |
| ☐ | CA-3 | Convenor | Try a name in an unsupported script (e.g. Bengali "অমিত", Tamil "அருண்", Arabic "محمد", Chinese "李明") | Refused with a message naming the characters; nothing issued | |
| ☐ | CA-4 | Author 1 | Open the PDF in Adobe Acrobat Reader and in a second reader (browser, Preview, Foxit, phone) | Same layout in each; text selectable; no font warnings | |
| ☐ | CA-5 | Author 1 | Print at 100 % ("Actual size") on A4; measure the margins; scan the printed QR with a phone | Nothing cut off; the QR opens the verification page | |
| ☐ | CA-6 | (visitor) | Verify by QR and by typing the ID at /verify | "Valid", holder name, conference and dates; no email address | |
| ☐ | CA-7 | Convenor, visitor | Revoke, then reissue (K-5, K-6); verify old and new IDs | Old: revoked and superseded; new: valid; history shows both | |
| ☐ | CA-8 | Convenor | Design: logo, signatories and the template text; compare with the preview | The PDF matches the preview; nothing overlaps; alignment centred | |

## 5. Known limitations (not defects; do not report them as bugs)

- E-mail is caught locally (http://localhost:8026), not delivered; the sender is a placeholder. Links in it point to
  the practice copy (`http://localhost:8090` or the demonstration address).
- Payments are recorded by organisers from uploaded receipts; there is no online card payment.
- Account names accept English letters, spaces and `. ' -` only; other scripts are tested on certificates (CA).
  Certificates refuse scripts the PDF fonts cannot show; badges, the abstract book and reports print unsupported
  letters as "?".
- The demonstration address is a free ngrok tunnel: an ngrok notice/password prompt comes first, it can be slower than
  the local copy, and it exists only while the owner has it open.
- Sign-in protection: at most 20 sign-ins per 15 minutes per network address (a security feature). Everyone testing
  **at the owner's computer shares one address**, so switching accounts very often there can briefly answer "Too many
  attempts" — wait 15 minutes or use fewer account switches. Through the demonstration address each tester counts
  separately.
- Member lists load everyone at once (fine for a conference, slow for many thousands).
- The conference end time is interpreted in Nepal time.
- In emulation the QR scanner works with uploaded images; live camera frames are what QC tests.
- Search engines are kept out on purpose (noindex everywhere on the practice copy).

## 6. Defects during acceptance (freeze rules)

1. Report each problem with UAT_DEFECT_REPORT_TEMPLATE.md (steps, expected, actual, screenshot, account, browser/device).
2. Severity: **Critical** (data loss, security, a role cannot do its main job, wrong person sees data) · **High** (a
   lifecycle step fails with no workaround) · **Medium** (workaround exists) · **Low** (cosmetic, wording).
3. Only confirmed defects are fixed — no new features or redesigns. Each fix: a new candidate, the automated suites
   again, and re-test of the affected scenarios by the reporter.
4. Feature ideas go to the "Feature requests" sheet for after the release.

### Defects already known (found by the automated checks on 2026-12-26)

**D-1 re-test (2026-12-27, on `final-4a28b30`), by a tester on a real phone 320–375 px wide (e.g. iPhone SE, small
Android), Safari and Chrome:** sign in as uat-superadmin → dashboard: every card's small icon is inside its card (above
the label on a phone), no word is split, the page does not move sideways. Repeat as uat-convenor → Event → Attendance
(overview cards) and as uat-staff → check-in desk ("Today" cards, also on a computer). Record pass/fail with the
device and browser in the tracker. The automated check passes; that does **not** count as this re-test.

| ID | Severity | Where | What | Status |
|---|---|---|---|---|
| D-1 | Low | Platform administrator dashboard (320 px, Safari engine: page 5 px too wide); **also** every phone width up to ≈ 375 px in all engines, the convenor Attendance overview on phones, and the staff check-in desk's "Today" cards at **every** width | **Corrected cause (measured 2026-12-27):** not the header (it fits with 16 px to spare). In the small statistic cards a long word ("submissions", "registrations") could not wrap, so the card's icon was pushed up to 21 px out of the card; at 320 px in Safari's engine that made the page scroll sideways | **Fixed** in commit 4a28b30, images `final-4a28b30`: in a narrow card the icon sits above the label, whole words, nothing outside the card; wider cards unchanged. Automated regression test added (fails on the old code, passes on the fix in Chromium, Firefox and WebKit). **Still to do: re-test by a tester on a real 320–375 px phone** (§7 point 4) once the practice copy runs `final-4a28b30` |

## 7. Release acceptance criteria

The release is accepted only when **all** hold:
1. Each of the 94 lifecycle scenarios was run by at least one tester; every role was used by at least one person who
   did not build the system.
2. The physical checks: QC on at least one Android phone and one iPhone; DV on every device class the team has
   (small Android, iPhone, tablet/iPad, laptop/desktop); CA in two PDF readers and on paper.
3. No open **Critical** or **High** defect; every Medium/Low fixed or accepted by the owner in writing.
4. Every fixed defect re-tested and passed by its reporter on the new candidate.
5. The owner has read every returned tracker and signed UAT_SIGNOFF_FORM.md.
6. Then, separately and with the owner's approvals: the steps in DEPLOYMENT_GUIDE.md Part 1.

## 8. Returning results

Return `UAT_TRACKER-<your name>.xlsx` (or this file with the last column filled) and your defect reports to the owner.
