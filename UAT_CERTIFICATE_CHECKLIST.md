# Certificate acceptance checklist (manual)

Prepared 2026-12-23 for the final release candidate. **Nothing here has been done yet**; write a result only after
doing the check. Record results in UAT_TRACKER.xlsx (scenarios CA-1 … CA-8, plus T-1…T-4 and K-1…K-8) or in §5.

**Practice copy only** (UAT_GUIDE.md §2, synthetic people, e-mail caught at http://localhost:8026). Never issue,
reissue or revoke a certificate on the live copy (port 8080) for a test, and never type a real person's name. The
practice copy prints a "demonstration" band, because its address is not public: that is expected.

**Automated before (not a substitute for eyes, readers and paper):** CertificateUnicodeTest in the image (9/9 with
HarfBuzz shaping), 11 synthetic sample PDFs checked for text extraction, font embedding, fingerprints and QR decoding,
and a PDFium / pdf.js rendering check (CERTIFICATE_VERIFICATION_GUIDE.md "PDF inspection checklist").

## 1. Which letters certificates can print

| Script | Certificates | Badges, abstract book, programme and report PDFs |
|---|---|---|
| English letters (A–Z) | yes | yes |
| Accented Latin and Latin Extended (é, ñ, ā, ś, ṣ, ṇ, ū, ł, ő …), Vietnamese (ễ, ằ, ị …) | **yes** (bundled Noto fonts) | only the Windows-1252 subset (é, ñ, ü …); others print as "?" |
| Greek, Cyrillic | **yes** | no ("?") |
| Devanagari (Nepali, Hindi …), with conjuncts and vowel signs shaped | **yes** (HarfBuzz shaping in the image) | no ("?") |
| Bengali, Tamil, Telugu, Gujarati, Gurmukhi, Kannada, Malayalam, Sinhala, Tibetan, Arabic, Urdu, Hebrew, Thai, Chinese, Japanese, Korean, emoji and every other script | **not supported: refused** with a 400 that names the characters; bulk generation leaves those people out and lists them ("Not issued, because their name has characters certificates cannot print") | no ("?") |

**Where Unicode names come from:** account names accept only English letters, spaces, `.`, `'` and `-` (the sign-up,
profile and member forms all use the same rule, as in the original system). A certificate can still carry a Unicode
name through the convenor's **Correct (reissue)** dialog ("recipient name"), and through names already stored in
data moved from an older system. So the Unicode checks below use reissue.

Known small limit: copying a Devanagari name out of a PDF reader that ignores the PDF's ActualText may insert a space
after the vowel sign ि. Printing and on-screen display are correct.

## 2. Preparation (convenor, practice copy)

1. UAT_GUIDE.md T-1/K-2: participation certificates issued after check-in. For the long name, check in `uat-qr31`
   (scan qr-31 or Enter ticket code) first; for the Unicode cases use `uat-qr32`.
2. Event → Certificates → template: a logo, two signatories and your template text; save; open the **preview**.
3. Readers needed: **Adobe Acrobat Reader** (Windows or Mac) and at least one other: the browser's own viewer
   (Chrome/Edge/Firefox/Safari), Apple Preview, Foxit, SumatraPDF, or a phone's PDF viewer.
4. An A4 printer, a ruler and a phone with a camera.

## 3. Checks

| # | Check | How | Expected |
|---|---|---|---|
| 1 | Design and alignment | Compare the downloaded PDF with the template preview | Same layout; name centred on its line; logo and signatories not overlapping; nothing outside the page |
| 2 | Long name | uat-qr31's certificate (98 characters) | Wraps onto two lines; no overlap with the text below |
| 3 | Latin with accents and Vietnamese | Correct (reissue) uat-qr32's certificate to **"Ānanda Śrī Nguyễn Thị Hằng"** | Every letter and accent printed; no "?" or boxes |
| 4 | Devanagari | Correct it again to **"राम बहादुर श्रेष्ठ"** (and try "क्षितिज", "श्री") | Conjuncts (क्ष, श्र) and vowel signs (ि, ी) correct; no dotted circles |
| 5 | Greek / Cyrillic | Correct it again to "Αλέξανδρος Παπαδόπουλος" and "Иван Петров" | Printed correctly |
| 6 | Unsupported scripts | Correct to "অমিত দাস" (Bengali), "அருண் குமார்" (Tamil), "محمد علي" (Arabic), "李明" (Chinese) | Each refused with a message naming the characters; the old certificate stays valid; nothing new issued |
| 7 | Adobe Acrobat Reader | Open each certificate from 1–5 | Opens without warnings; File → Properties → Fonts: the Noto fonts used for non-English letters are "Embedded Subset" (English-only text may use the standard Helvetica/Times fonts, which every reader provides); text selectable |
| 8 | Second reader | The same files in another reader (and on a phone) | Same appearance as in Acrobat |
| 9 | Copy and search | Select the name and paste it into a text editor; search for it (Ctrl+F) | The original letters (see the Devanagari note in §1) |
| 10 | Print at 100 % | Print one certificate with "Actual size" (not "Fit") on A4 | Nothing cut off; margins equal left and right (±3 mm); text sharp |
| 11 | QR on screen | Scan the certificate's QR from the screen with a phone camera | Opens the verification page of that certificate |
| 12 | QR on paper | Scan the printed QR | Same |
| 13 | Public verification | Visitor: /verify, type the ID; and by QR | "Valid", holder name, conference, dates; no e-mail address or other private data |
| 14 | Wrong ID | Type a made-up ID several times | "Not recognised"; after many tries the page asks you to wait |
| 15 | Revocation | Convenor: revoke with a reason; verify again | "Revoked" with the date; the reason is not shown publicly |
| 16 | Reissue | Convenor: Correct (reissue) with a reason; verify old and new ID; open History | Old: revoked and superseded; new: valid; history lists both versions with who, when and why |
| 17 | Download names | The downloaded file name | Readable, contains the certificate number; no private data |

## 4. Safety

Do not generate, modify, revoke or reissue certificates of real people while testing. Do not test on the live copy.
The live copy has 0 certificates today; real certificates are made only after the release, by the convenors, from real
attendance.

## 5. Results (fill in only after doing the check)

| Check # | Reader / printer / phone | Result (Pass / Fail) | Notes (what you saw) | Tester | Date |
|---|---|---|---|---|---|
| | | | | | |

## 6. Acceptance criteria

- Checks 1–17 done; at least Acrobat Reader and one other reader; one printed copy at 100 %; QR scanned from screen and
  paper with a phone.
- Supported scripts print correctly; unsupported scripts are refused (never printed as "?").
- Verification never shows an e-mail address or the revocation reason; revoked and replaced certificates say so.
- Any layout fault is recorded with a screenshot or photo of the synthetic certificate (UAT_DEFECT_REPORT_TEMPLATE.md).
