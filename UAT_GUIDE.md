# User acceptance testing (UAT) guide

For project members testing the Conference CMS before real users. Prepared 2026-12-11.
**UAT has not been carried out yet.** It counts as passed only when the testers below have completed it and the
owner has reviewed their reports (section 8).

## 1. What you are testing, and where

- The **Docker test copy**: the same software and set-up as the real CMS, but with **synthetic data only** and
  **no real email**. Every message the system sends is caught by a local mailbox viewer instead of being delivered.
- Never use the real CMS (http://localhost:8080) for testing, and never type a real person's details. Use only the
  accounts in section 3, or new addresses ending in `@example.com`.

| What | Address |
|---|---|
| UAT conference (public page) | http://localhost:8090/c/uat-2027 |
| Conference sign-in (all conference roles) | http://localhost:8090/c/uat-2027/login |
| Super Admin sign-in | http://localhost:8090/super-admin/login |
| Caught email (every notification, invitation, receipt) | http://localhost:8026 |

## 2. Getting access (choose one)

**A. Your own copy (recommended; each tester is independent).** On a Windows computer with Docker Desktop (8 GB
RAM; TEAM_SETUP.md sections 2–3):
1. Get the code (branch `php-backend`) and run `npm ci` in the project folder and in `server/`.
2. Double-click `start-scalable.bat` (the first start takes about 10 minutes).
3. In the project folder: `node scripts/uat-setup.mjs`. It creates the UAT conference and the accounts, then checks
   that each of them can sign in. Run it again at any time: it only checks, it never duplicates.

**B. At the owner's computer**, in a session arranged with the owner (the test copy only listens on that computer).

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

Speakers are not an account role: the convenor adds them under **People → Speakers** (scenario P-3).

**Starting state:** "UAT Conference 2027" is published, with two tracks (Artificial Intelligence, Sustainable
Engineering), double-blind review with 2 reviews per paper, paid registration (category "General", NPR 2,500), a room
"Main Hall", submissions open for 21 days and registration for 44 days. There are **no papers, reviews, payments,
sessions or certificates yet**: creating them is the test.

Tips: use a separate browser profile or a private window per account, so two people can be signed in at once.
After each step that should notify someone, open http://localhost:8026 and check the message arrived and makes
sense (names, dates, links). Links in those messages point to the test copy and can be clicked.

## 4. How to record results

For every scenario: mark **Pass**, **Fail** or **Blocked** in your copy of `UAT_FEEDBACK_TEMPLATE.md`
(section A), and file one bug report (section B) per problem, with the scenario ID. Opinions about wording,
layout or ease of use are welcome too (section C): they are not bugs, but they matter.

## 5. Scenarios: the full conference lifecycle

Run them in order; later steps use what earlier steps created. Each line says who does it and what to check.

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

### Platform administration and the end of the conference
| ID | Who | Do | Expected |
|---|---|---|---|
| A-1 | Super Admin | Dashboard, Users, Platform settings | Data shown; change a setting and switch section **before saving**: "Discard changes?" |
| A-2 | Super Admin | Open the UAT conference "view as" | Read-only: saving anything is refused |
| A-3 | Convenor | Event → Feedback: open the feedback survey; Attendee 1 answers it (Give feedback) | Answers visible to the convenor |
| A-5 | Platform administrator | Sign in; open Conferences and Users; then try Admins → add an administrator | Conferences and users visible; adding or removing administrators is not possible (refused or not offered) |
| A-4 | Super Admin | Archive the UAT conference (do this last) | No longer listed publicly; data still readable for the organisers |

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

After `uat-setup.mjs`, the owner keeps a backup called "UAT baseline" (made with `scripts\scalable.ps1 backup`;
current one: `%LOCALAPPDATA%\ConferenceCMS\scalable\backups\20261211-191320`, 12 accounts, marked KEEP.txt).
To start again from the beginning: `powershell -File scripts\scalable.ps1 restore -Backup <that folder>` (asks
first; replaces only the **test copy's** data). Tester's own copy: the same command with your own backup, or delete the
UAT conference as Super Admin and run `uat-setup.mjs` again.

## 8. When is UAT complete

All of the following, recorded in the returned templates:
1. Every scenario in section 5 run by at least one tester, and each role used by at least one person who did not
   build the system.
2. No open bug of severity **Critical** or **High** (template section B); each Medium/Low either fixed or accepted by
   the owner in writing.
3. The owner has read every report and signed the summary (template section D).

Until then, this guide and the test accounts exist, but **UAT has not passed**.
