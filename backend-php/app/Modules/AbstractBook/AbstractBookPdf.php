<?php

declare(strict_types=1);

namespace App\Modules\AbstractBook;

use App\Storage\Storage;
use Collator;
use DateTimeImmutable;
use TCPDF;

final class AbstractBookPdf
{
    private const MARGIN = 56;
    private const CONTENTS_LINES = 34;

    /** @return array{string, int} */
    public static function render(array $conference, array $groups): array
    {
        $pdf = new TCPDF('P', 'pt', 'A4', true, 'UTF-8', false);
        $pdf->setPrintHeader(false);
        $pdf->setPrintFooter(false);
        $pdf->SetTitle($conference['name'] . ' - Book of abstracts');
        $pdf->SetMargins(self::MARGIN, self::MARGIN, self::MARGIN);
        $pdf->SetAutoPageBreak(true, self::MARGIN);
        $pdf->SetCellPaddings(0, 0, 0, 0);
        $pdf->setCellHeightRatio(1.156);
        $pdf->AddPage();
        self::cover($pdf, $conference);
        $contentsPages = max(1, (int) ceil(array_sum(array_map(
            static fn (array $group): int => 1 + count($group['abstracts']), $groups,
        )) / self::CONTENTS_LINES));
        for ($page = 0; $page < $contentsPages; $page++) {
            $pdf->AddPage();
        }

        $contents = [];
        $authors = [];
        foreach ($groups as $group) {
            foreach ($group['abstracts'] as $index => $abstract) {
                $pdf->AddPage();
                $page = $pdf->getPage();
                if ($index === 0) {
                    $contents[] = [$group['heading'], $page, true];
                }
                $contents[] = [$abstract['title'], $page, false];
                self::abstract($pdf, $group, $abstract, $index === 0, $authors);
            }
        }
        $pdf->AddPage();
        self::authorIndex($pdf, $authors);
        $pageCount = $pdf->getNumPages();
        self::contents($pdf, $contents, $contentsPages, $pageCount);

        $pdf->SetAutoPageBreak(false, 0);
        for ($page = 2; $page <= $pageCount; $page++) {
            $pdf->setPage($page);
            $pdf->SetXY(self::MARGIN, $pdf->getPageHeight() - 36);
            self::font($pdf, 9, 119);
            $pdf->Cell($pdf->getPageWidth() - 2 * self::MARGIN, 0, (string) $page, _align: 'C');
        }
        return [$pdf->Output('', 'S'), $pageCount];
    }

    private static function cover(TCPDF $pdf, array $conference): void
    {
        if ($conference['logo_path']) {
            try {
                $logo = Storage::driver()->get('public', $conference['logo_path']);
                $image = $logo === null ? false : @imagecreatefromstring($logo);
                if ($image !== false) {
                    ob_start();
                    try {
                        imagepng($image);
                        $png = (string) ob_get_contents();
                    } finally {
                        ob_end_clean();
                        imagedestroy($image);
                    }
                    $pdf->Image('@' . $png, $pdf->getPageWidth() / 2 - 50, 120, 100, 100, 'PNG',
                        _fitbox: true);
                }
            } catch (\Throwable) {
                // Optional branding has no bearing on whether the book can be produced.
            }
        }
        $pdf->SetY(260);
        self::text($pdf, $conference['name'], 26, 17, 'B', 'C');
        $pdf->Ln(18);
        self::text($pdf, 'Book of abstracts', 18, 68, align: 'C');
        $pdf->Ln(42);
        $start = new DateTimeImmutable($conference['start_date']);
        $end = new DateTimeImmutable($conference['end_date']);
        $range = $start->format('j F Y');
        if ($conference['start_date'] !== $conference['end_date']) {
            $range .= ' - ' . $end->format('j F Y');
        }
        self::text($pdf, $range, 13, 34, align: 'C');
        $venue = implode(', ', array_filter([$conference['venue_name'], $conference['city']]));
        if ($venue !== '') {
            $pdf->Ln(6);
            self::text($pdf, $venue, 13, 34, align: 'C');
        }
    }

    private static function abstract(TCPDF $pdf, array $group, array $paper, bool $first, array &$authors): void
    {
        self::text($pdf, $first ? mb_strtoupper($group['heading']) : $group['heading'], $first ? 10 : 9, $first ? 119 : 153, $first ? 'B' : '');
        if ($first && !empty($group['subheading'])) {
            self::text($pdf, $group['subheading'], 9, 119);
        }
        $pdf->Ln(8);
        self::text($pdf, $paper['title'], 15, 17, 'B');
        if ($paper['submission_code']) {
            self::text($pdf, $paper['submission_code'], 9, 119);
        }
        $pdf->Ln(6);

        $affiliations = [];
        $hasPresenter = false;
        $page = $pdf->getPage();
        foreach ($paper['authors'] as $index => $person) {
            $affiliation = $person['affiliation'];
            $label = $person['full_name'] . ($person['presenting'] ? '*' : '');
            if ($affiliation) {
                $affiliations[$affiliation] ??= count($affiliations) + 1;
                $label .= ' (' . $affiliations[$affiliation] . ')';
            }
            if ($index !== array_key_last($paper['authors'])) {
                $label .= ', ';
            }
            $hasPresenter = $hasPresenter || $person['presenting'];
            self::font($pdf, 11, 34, $person['presenting'] ? 'B' : '');
            $pdf->Write(0, $label);

            $parts = preg_split('/\s+/u', trim($person['full_name']));
            $surname = array_pop($parts);
            $rest = implode(' ', $parts);
            $key = mb_strtolower(trim("$surname $rest"));
            $authors[$key] ??= ['label' => $rest !== '' ? "$surname, $rest" : $surname, 'pages' => []];
            $authors[$key]['pages'][$page] = $page;
        }
        if ($paper['authors'] !== []) {
            $pdf->Ln(16);
        }
        foreach ($affiliations as $affiliation => $index) {
            self::text($pdf, "$index $affiliation", 9, 85, 'I');
        }
        if ($hasPresenter) {
            self::text($pdf, '* presenting author', 8, 119);
        }
        $pdf->Ln(9);
        $pdf->setCellHeightRatio(1.346);
        self::font($pdf, 10.5, 17);
        $width = $pdf->getPageWidth() - 2 * self::MARGIN;
        foreach (preg_split('/\R/u', $paper['abstract']) as $paragraph) {
            $words = preg_split('/\s+/u', trim($paragraph), -1, PREG_SPLIT_NO_EMPTY);
            $line = '';
            foreach ($words as $word) {
                $candidate = $line === '' ? $word : $line . ' ' . $word;
                if ($line !== '' && $pdf->GetStringWidth($candidate) > $width) {
                    $pdf->MultiCell($width, 0, $line, 0, 'J');
                    $line = $word;
                } else {
                    $line = $candidate;
                }
            }
            $pdf->MultiCell($width, 0, $line, 0, 'L');
        }
        $pdf->setCellHeightRatio(1.156);
        if ($paper['keywords'] !== []) {
            $pdf->Ln(9);
            self::font($pdf, 10, 17, 'B');
            $pdf->Write(0, 'Keywords: ');
            self::font($pdf, 10, 17);
            $pdf->Write(0, implode(', ', $paper['keywords']));
        }
    }

    private static function authorIndex(TCPDF $pdf, array $authors): void
    {
        self::text($pdf, 'Author index', 18, 17, 'B');
        $pdf->Ln(17);
        if ($authors === []) {
            self::text($pdf, 'No authors.', 11, 85);
            return;
        }
        $collator = new Collator('en_US');
        uksort($authors, static fn ($a, $b): int => (int) $collator->compare((string) $a, (string) $b));
        foreach ($authors as $entry) {
            self::text($pdf, $entry['label'] . '  ......  ' . implode(', ', $entry['pages']), 10, 34);
        }
    }

    private static function contents(TCPDF $pdf, array $entries, int $reserved, int $indexPage): void
    {
        $pdf->setPage(2);
        $pdf->SetXY(self::MARGIN, self::MARGIN);
        self::text($pdf, 'Contents', 18, 17, 'B');
        $pdf->Ln(17);
        if ($entries === []) {
            self::text($pdf, 'No abstracts match the chosen options.', 11, 85);
        }
        $entries[] = ['Author index', $indexPage, true];
        $width = $pdf->getPageWidth() - self::MARGIN * 2;
        foreach ($entries as $line => [$label, $target, $heading]) {
            if ($line > 0 && $line % self::CONTENTS_LINES === 0 && $pdf->getPage() < 1 + $reserved) {
                $pdf->setPage($pdf->getPage() + 1);
                $pdf->SetXY(self::MARGIN, self::MARGIN);
            }
            $y = $pdf->GetY();
            self::font($pdf, $heading ? 11 : 10, 34, $heading ? 'B' : '');
            $pdf->SetX(self::MARGIN + ($heading ? 0 : 12));
            $limit = $width - 50;
            if ($pdf->GetStringWidth($label) > $limit) {
                $label = mb_substr($label, 0, 150);
                while ($pdf->GetStringWidth($label . '…') > $limit) {
                    $label = mb_substr($label, 0, -1);
                }
                $label .= '…';
            }
            $pdf->Cell($limit, 0, $label);
            $pdf->SetXY(self::MARGIN + $width - 40, $y);
            $pdf->Cell(40, 0, (string) $target, _align: 'R');
            $pdf->SetXY(self::MARGIN, $y + ($heading ? 18 : 15));
        }
    }

    private static function font(TCPDF $pdf, float $size, int $gray, string $style = ''): void
    {
        $pdf->SetFont('helvetica', $style, $size);
        $pdf->SetTextColor($gray, $gray, $gray);
    }

    private static function text(TCPDF $pdf, string $text, float $size, int $gray, string $style = '', string $align = 'L'): void
    {
        self::font($pdf, $size, $gray, $style);
        $pdf->MultiCell(0, 0, $text, 0, $align);
    }
}
