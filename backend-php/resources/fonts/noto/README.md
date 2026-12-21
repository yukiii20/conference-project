# Noto fonts for certificate PDFs

Certificates print names, conference names and signatories in the base-14 fonts (Times, Helvetica) as long as the
text fits Windows-1252, so existing designs are unchanged. Any other text (Latin Extended such as Ā ī Ś ṣ, Vietnamese,
Greek, Cyrillic, Devanagari for Nepali, Hindi, Marathi and Sanskrit) is printed in Noto instead
(`app/Modules/Certificates/UnicodePdf.php`). Devanagari is shaped by HarfBuzz (`hb-shape`), which forms conjuncts,
reph and vowel-sign positions that the PDF library cannot.

| Use | Fonts | Converted definitions (`../../pdf-fonts/`) |
|---|---|---|
| Serif text (Times design) | Noto Serif Regular, Bold, Italic, Bold Italic | `notoserif`, `notoserifb`, `notoserifi`, `notoserifbi` |
| Sans text (Helvetica design) | Noto Sans Regular, Bold | `notosans`, `notosansb` |
| Devanagari, serif | Noto Serif Devanagari Regular, Bold (TTF here: HarfBuzz reads them) | `notoserifdevanagari`, `notoserifdevanagarib` |
| Devanagari, sans | Noto Sans Devanagari Regular, Bold (TTF here) | `notosansdevanagari`, `notosansdevanagarib` |

- **Source:** https://github.com/notofonts/notofonts.github.io (`fonts/<Family>/hinted/ttf/`), downloaded
  2026-12-21; SHA-256 of every TTF in `SHA256SUMS.txt`.
- **Licence:** SIL Open Font License 1.1 (`OFL-latin-greek-cyrillic.txt`, `OFL-devanagari.txt`). The OFL allows
  bundling and embedding (subsets) in documents; the fonts are not sold on their own and keep their names.
- **Regenerating the definitions** (after replacing a TTF): for each file,
  `php -r 'require "vendor/autoload.php"; new Com\Tecnick\Pdf\Font\Import($argv[1], "resources/pdf-fonts/", "TrueTypeUnicode");' <file.ttf>`
  from `backend-php/`. The file name of the definition comes from the font's own name.
- **Not covered:** scripts other than Latin, Greek, Cyrillic and Devanagari (e.g. Bengali, Tamil, Arabic, Chinese)
  still print as "?" on certificates.
