<?php

declare(strict_types=1);

namespace App\Modules\Analytics;

use TCPDF;

final class AnalyticsPdf
{
    public static function conference(string $name, array $data): string
    {
        $dateCounts = static fn (array $row): string => $row['date'] . ': ' . $row['count'];
        $nameCounts = static fn (array $row): string => $row['name'] . ': ' . $row['count'];
        $review = $data['review_progress'];
        return self::render('Analytics report', $name . ' — ' . self::range($data), [
            'Submissions per day' => array_map($dateCounts, $data['submissions_per_day']),
            'Submissions per track' => array_map($nameCounts, $data['submissions_per_track']),
            'Acceptance rate' => [self::rate($data['acceptance_rate'], 'decided submissions accepted')],
            'Review progress' => ["Assigned (in progress): {$review['assigned']}", "Submitted: {$review['submitted']}", "Overdue: {$review['overdue']}"],
            'Average review score per track' => array_map(static fn (array $row): string => $row['name'] . ': ' .
                ($row['avg_score'] === null ? 'no reviews yet' : number_format($row['avg_score'], 2, '.', '')), $data['avg_review_score_per_track']),
            'Registrations over time' => array_map($dateCounts, $data['registrations_over_time']),
            'Registrations by category' => array_map($nameCounts, $data['registrations_by_category']),
            'Check-ins per hour (event days)' => array_map(
                static fn (array $row): string => sprintf('%02d:00 — %d', $row['hour'], $row['count']),
                array_filter($data['checkins_per_hour'], static fn (array $row): bool => $row['count'] > 0),
            ),
            'Attendance rate' => [self::rate($data['attendance_rate'], 'confirmed registrants checked in')],
        ]);
    }

    public static function platform(array $data): string
    {
        return self::render('Platform analytics report', self::range($data), [
            'Conferences by status' => array_map(static fn (array $row): string =>
                $row['name'] . ': ' . $row['count'], $data['conferences_by_status']),
            'Users over time' => array_map(static fn (array $row): string =>
                $row['date'] . ': ' . $row['count'], $data['users_over_time']),
            'Emails sent/failed per day' => array_map(static fn (array $row): string =>
                "{$row['date']}: {$row['sent']} sent, {$row['failed']} failed", $data['emails_per_day']),
            'Suggestions per week' => array_map(static fn (array $row): string =>
                "Week of {$row['week_start']}: {$row['count']}", $data['suggestions_per_week']),
        ]);
    }

    private static function range(array $data): string
    {
        return $data['range']['from'] . ' to ' . $data['range']['to'];
    }

    private static function rate(array $data, string $description): string
    {
        $pct = number_format($data['rate'] * 100, 1, '.', '');
        return "{$data['numerator']} of {$data['denominator']} $description ($pct%)";
    }

    private static function render(string $title, string $subtitle, array $sections): string
    {
        $pdf = new TCPDF('P', 'pt', 'A4', true, 'UTF-8', false);
        $pdf->setPrintHeader(false);
        $pdf->setPrintFooter(false);
        $pdf->SetMargins(48, 48, 48);
        $pdf->SetAutoPageBreak(true, 48);
        $pdf->SetCellPaddings(0, 0, 0, 0);
        $pdf->setCellHeightRatio(1.156);
        $pdf->AddPage();
        self::text($pdf, $title, 18, 26, 'B');
        self::text($pdf, $subtitle, 11, 85);
        $pdf->Ln(12.7);
        foreach ($sections as $heading => $rows) {
            if ($pdf->GetY() > 700) {
                $pdf->AddPage();
            }
            self::text($pdf, $heading, 13, 26, 'B');
            $pdf->Ln(4);
            foreach ($rows as $row) {
                $pdf->SetX(58);
                self::text($pdf, $row, 10, 51);
            }
            $pdf->Ln(8.7);
        }
        return $pdf->Output('', 'S');
    }

    private static function text(TCPDF $pdf, string $text, float $size, int $gray, string $style = ''): void
    {
        $pdf->SetFont('helvetica', $style, $size);
        $pdf->SetTextColor($gray, $gray, $gray);
        $pdf->MultiCell(0, 0, $text, 0, 'L');
    }
}
